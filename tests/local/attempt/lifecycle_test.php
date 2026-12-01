<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_adaptivequiz\local\attempt;

use advanced_testcase;
use context_module;
use mod_adaptivequiz\local\attempt_creation_lock_test_factory;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/tests/fixtures/attempt_creation_lock_test_factory.php');

/**
 * The lifecycle contract without a CAT model (host #27): the abort of a failed initialization (AK04), the inventory
 * (AK05), the locks and the deletion of an attempt gone meanwhile (AK03).
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(lifecycle::class)]
final class lifecycle_test extends advanced_testcase {
    /** @var stdClass */
    private stdClass $adaptivequiz;

    /**
     * An activity; locks that a test can hold against itself (the lock factory of the database would let the same
     * connection take its own lock again).
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->adaptivequiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $CFG->lock_factory = '\\' . attempt_creation_lock_test_factory::class;
        attempt_creation_lock_test_factory::$before = null;
    }

    /**
     * An attempt row as it is left by a failed or a running initialization.
     *
     * @param int $age seconds
     * @param bool $withusage a saved usage (from this version on) or none (from before)
     * @param string $state
     * @return stdClass
     */
    private function attempt(int $age, bool $withusage, string $state = attempt_state::IN_PROGRESS): stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $usageid = 0;
        if ($withusage) {
            $quba = \question_engine::make_questions_usage_by_activity(
                'mod_adaptivequiz',
                context_module::instance($this->adaptivequiz->cmid)
            );
            $quba->set_preferred_behaviour('deferredfeedback');
            \question_engine::save_questions_usage_by_activity($quba);
            $usageid = (int) $quba->get_id();
        }
        $time = time() - $age;
        $id = $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => $this->adaptivequiz->id, 'userid' => $user->id, 'uniqueid' => $usageid,
            'attemptstate' => $state, 'attemptstopcriteria' => '', 'questionsattempted' => 0,
            'difficultysum' => 0, 'standarderror' => 999, 'measure' => 0, 'timecreated' => $time, 'timemodified' => $time,
        ]);
        return $DB->get_record('adaptivequiz_attempt', ['id' => $id]);
    }

    /**
     * An aborted initialization - old enough, no request on it, no question - is removed with its usage.
     *
     * @param bool $withusage
     */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_an_aborted_initialization_is_removed(bool $withusage): void {
        global $DB;
        $attempt = $this->attempt(lifecycle::ABORT_MINIMUM_AGE, $withusage);

        $this->assertSame('aborted', lifecycle::abort_initialization($this->adaptivequiz, (int) $attempt->id));

        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $attempt->id]));
        $this->assertFalse($withusage && $DB->record_exists('question_usages', ['id' => $attempt->uniqueid]));
        $this->assertSame('gone', lifecycle::abort_initialization($this->adaptivequiz, (int) $attempt->id));
    }

    /**
     * `uniqueid = 0` alone is no proof (AK04): a young attempt, one a request works on, one with a question and one
     * that is completed stay.
     */
    public function test_an_attempt_that_may_still_run_is_not_removed(): void {
        global $DB;
        $young = $this->attempt(lifecycle::ABORT_MINIMUM_AGE - 5, false);
        $this->assertSame('young', lifecycle::abort_initialization($this->adaptivequiz, (int) $young->id));

        $completed = $this->attempt(3600, false, attempt_state::COMPLETED);
        $this->assertSame('state', lifecycle::abort_initialization($this->adaptivequiz, (int) $completed->id));

        foreach (['adaptivequiz_itemadministration_', 'adaptivequiz_attemptcreate_'] as $prefix) {
            $busy = $this->attempt(3600, false);
            $lock = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz')
                ->get_lock($prefix . $this->adaptivequiz->id . '_' . $busy->userid, 0);
            $this->assertNotFalse($lock);
            try {
                $this->assertSame('busy', lifecycle::abort_initialization($this->adaptivequiz, (int) $busy->id), $prefix);
            } finally {
                $lock->release();
            }
            $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $busy->id]));
        }

        $answered = $this->attempt(3600, true);
        $DB->insert_record('question_attempts', (object) [
            'questionusageid' => $answered->uniqueid, 'slot' => 1, 'behaviour' => 'deferredfeedback', 'questionid' => 0,
            'variant' => 1, 'maxmark' => 1, 'minfraction' => 0, 'maxfraction' => 1, 'flagged' => 0,
            'questionsummary' => '', 'rightanswer' => '', 'responsesummary' => '', 'timemodified' => time(),
        ]);
        $this->assertSame('questions', lifecycle::abort_initialization($this->adaptivequiz, (int) $answered->id));

        foreach ([$young, $completed, $answered] as $kept) {
            $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $kept->id]));
        }
        $this->assertSame('gone', lifecycle::abort_initialization($this->adaptivequiz, 0));
    }

    /**
     * The inventory counts and changes nothing (AK05).
     */
    public function test_the_inventory_only_reads(): void {
        global $DB;
        $unbound = $this->attempt(10, false);
        $lostusage = $this->attempt(10, true);
        $DB->delete_records('question_usages', ['id' => $lostusage->uniqueid]);
        $orphan = $this->attempt(10, true);
        $DB->delete_records('adaptivequiz_attempt', ['id' => $orphan->id]);
        $rows = $DB->count_records('adaptivequiz_attempt');
        $usages = $DB->count_records('question_usages');

        $inventory = lifecycle::inventory();

        $this->assertSame(['count' => 1, 'ids' => [(int) $lostusage->id]], $inventory['attempt_without_usage']);
        $this->assertSame(['count' => 1, 'ids' => [(int) $unbound->id]], $inventory['unbound_in_progress']);
        $this->assertSame(['count' => 1, 'ids' => [(int) $orphan->uniqueid]], $inventory['usage_without_attempt']);
        $this->assertSame([1, 1], [
            lifecycle::inventory((int) $this->adaptivequiz->id)['attempt_without_usage']['count'],
            lifecycle::inventory((int) $this->adaptivequiz->id)['unbound_in_progress']['count'],
        ]);
        $this->assertSame(0, lifecycle::inventory((int) $this->adaptivequiz->id + 1000)['unbound_in_progress']['count']);
        $this->assertSame([$rows, $usages], [$DB->count_records('adaptivequiz_attempt'), $DB->count_records('question_usages')]);
    }

    /**
     * A lifecycle lock without a transaction would end at once: refused.
     */
    public function test_a_lock_needs_a_transaction(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->assertFalse($DB->is_transaction_started());
        $this->expectException(\coding_exception::class);
        lifecycle::claim_activity((int) $this->adaptivequiz->id);
    }

    /**
     * Deleting an attempt that is gone meanwhile - a reset, a second click - deletes nothing else and tells the CAT
     * model nothing (AK03).
     */
    public function test_deleting_an_attempt_gone_meanwhile_changes_nothing(): void {
        global $DB;
        $gone = $this->attempt(10, true);
        $other = $this->attempt(10, true);
        $DB->delete_records('adaptivequiz_attempt', ['id' => $gone->id]);
        // The row read before, with the usage of another attempt now - deleting by it must not reach that usage.
        $gone->uniqueid = $other->uniqueid;

        adaptivequiz_delete_attempt($this->adaptivequiz, $gone);

        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $other->id]));
        $this->assertTrue($DB->record_exists('question_usages', ['id' => $other->uniqueid]));
    }

    /**
     * Deleting an attempt takes the usage the row has now, not the one of the copy the caller read (AK03).
     */
    public function test_deleting_an_attempt_takes_its_current_usage(): void {
        global $DB;
        $attempt = $this->attempt(10, true);
        $read = clone $attempt;
        $read->uniqueid = 0;

        adaptivequiz_delete_attempt($this->adaptivequiz, $read);

        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $attempt->id]));
        $this->assertFalse($DB->record_exists('question_usages', ['id' => $attempt->uniqueid]));
    }
}
