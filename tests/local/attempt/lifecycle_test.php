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
     * An attempt row as it is left by a start (and, if $failed, by a failed binding of its first usage).
     *
     * @param int $age seconds since the start and since the failure
     * @param bool $withusage a saved usage or none
     * @param string $state
     * @param bool $failed whether binding the first usage failed for a technical reason
     * @return stdClass
     */
    private function attempt(int $age, bool $withusage, string $state = attempt_state::IN_PROGRESS, bool $failed = true): stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $usageid = $withusage ? $this->usage() : 0;
        $time = time() - $age;
        $id = $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => $this->adaptivequiz->id, 'userid' => $user->id, 'uniqueid' => $usageid,
            'attemptstate' => $state, 'attemptstopcriteria' => '', 'questionsattempted' => 0,
            'difficultysum' => 0, 'standarderror' => 999, 'measure' => 0, 'timecreated' => $time, 'timemodified' => $time,
            'initfailed' => $failed ? $time : 0,
        ]);
        return $DB->get_record('adaptivequiz_attempt', ['id' => $id]);
    }

    /**
     * A saved, empty usage.
     *
     * @param \context|null $context default: the activity's
     * @param string $component
     * @return int its id
     */
    private function usage(?\context $context = null, string $component = 'mod_adaptivequiz'): int {
        $quba = \question_engine::make_questions_usage_by_activity(
            $component,
            $context ?? context_module::instance($this->adaptivequiz->cmid)
        );
        $quba->set_preferred_behaviour('deferredfeedback');
        \question_engine::save_questions_usage_by_activity($quba);
        return (int) $quba->get_id();
    }

    /**
     * Gives a usage a question attempt, as if a question had been administered.
     *
     * @param int $usageid
     */
    private function question_in(int $usageid): void {
        global $DB;
        $DB->insert_record('question_attempts', (object) [
            'questionusageid' => $usageid, 'slot' => 1, 'behaviour' => 'deferredfeedback', 'questionid' => 0,
            'variant' => 1, 'maxmark' => 1, 'minfraction' => 0, 'maxfraction' => 1, 'flagged' => 0,
            'questionsummary' => '', 'rightanswer' => '', 'responsesummary' => '', 'timemodified' => time(),
        ]);
    }

    /**
     * Aborts as an authorised caller does: naming owner and generation of the row it inspected.
     *
     * @param stdClass $attempt
     * @return string
     */
    private function abort(stdClass $attempt): string {
        return lifecycle::abort_initialization(
            $this->adaptivequiz,
            (int) $attempt->id,
            (int) $attempt->userid,
            (int) $attempt->timecreated
        );
    }

    /**
     * A start whose first binding failed - long enough ago, no request on it, no question - is removed with its usage.
     *
     * @param bool $withusage
     */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_an_aborted_start_is_removed(bool $withusage): void {
        global $DB;
        $attempt = $this->attempt(lifecycle::ABORT_MINIMUM_AGE, $withusage);

        $this->assertSame('aborted', $this->abort($attempt));

        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $attempt->id]));
        $this->assertFalse($withusage && $DB->record_exists('question_usages', ['id' => $attempt->uniqueid]));
        $this->assertSame('gone', $this->abort($attempt));
    }

    /**
     * Age, emptiness and `uniqueid = 0` are no proof (AK04): an attempt without the positive criterion - a start that
     * waits for its first question, e.g. for its CAT model's settings - stays however old it is; so do a young failure,
     * one a request works on, one with a question, a completed one and one of another owner or generation.
     */
    public function test_an_attempt_that_may_still_run_is_not_removed(): void {
        global $DB;
        $waiting = $this->attempt(86400, false, attempt_state::IN_PROGRESS, false);
        $this->assertSame('notfailed', $this->abort($waiting));

        $young = $this->attempt(lifecycle::ABORT_MINIMUM_AGE - 5, false);
        $this->assertSame('young', $this->abort($young));

        $completed = $this->attempt(3600, false, attempt_state::COMPLETED);
        $this->assertSame('state', $this->abort($completed));

        $other = $this->attempt(3600, false);
        $this->assertSame('generation', lifecycle::abort_initialization(
            $this->adaptivequiz,
            (int) $other->id,
            (int) $other->userid + 1,
            (int) $other->timecreated
        ));
        $this->assertSame('generation', lifecycle::abort_initialization(
            $this->adaptivequiz,
            (int) $other->id,
            (int) $other->userid,
            (int) $other->timecreated - 1
        ));

        foreach (lifecycle::PERSON_LOCKS as $prefix) {
            $busy = $this->attempt(3600, false);
            $lock = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz')
                ->get_lock($prefix . $this->adaptivequiz->id . '_' . $busy->userid, 0);
            $this->assertNotFalse($lock);
            try {
                $this->assertSame('busy', $this->abort($busy), $prefix);
            } finally {
                $lock->release();
            }
            $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $busy->id]));
        }

        $answered = $this->attempt(3600, true);
        $this->question_in((int) $answered->uniqueid);
        $this->assertSame('questions', $this->abort($answered));

        foreach ([$waiting, $young, $completed, $other, $answered] as $kept) {
            $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $kept->id]));
        }
        $this->assertSame('gone', lifecycle::abort_initialization($this->adaptivequiz, 0, 0, 0));
    }

    /**
     * Binding a usage built outside (set_quba_id()) refuses, and changes nothing: a missing usage, one of another
     * component or activity, one bound to another attempt, and replacing a usage with questions or a foreign one. It
     * adopts a usage of the activity, and replaces only the attempt's own empty usage.
     */
    public function test_adopting_a_usage_checks_its_identity(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $attempt = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $instance = (int) $this->adaptivequiz->id;
        $adopt = fn(int $usage) => lifecycle::adopt_usage($instance, (int) $attempt->id, $usage);
        $binding = fn() => (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $attempt->id]);

        $this->assertSame('missing', $adopt(0));
        $this->assertSame('missing', $adopt(999999));
        $othercomponent = $this->usage(null, 'mod_quiz');
        $this->assertSame('foreign', $adopt($othercomponent));
        $otheractivity = $this->usage(context_module::instance($elsewhere->cmid));
        $this->assertSame('foreign', $adopt($otheractivity));
        $taken = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $this->assertSame('bound', $adopt((int) $taken->uniqueid));
        $this->assertSame(0, $binding(), 'Nothing was bound.');

        $own = $this->usage();
        $this->assertSame('adopted', $adopt($own));
        $this->assertSame($own, $binding());
        $this->assertSame('occupied', $adopt($own));

        // The attempt's own empty usage is replaced and deleted; a usage with questions is never replaced.
        $next = $this->usage();
        $this->assertSame('adopted', $adopt($next));
        $this->assertFalse($DB->record_exists('question_usages', ['id' => $own]));
        $this->question_in($next);
        $this->assertSame('occupied', $adopt($this->usage()));
        $this->assertSame($next, $binding());

        // A foreign usage the attempt holds (an old inconsistency) is neither replaced nor deleted.
        $foreignheld = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $DB->set_field('adaptivequiz_attempt', 'uniqueid', $otheractivity, ['id' => $foreignheld->id]);
        $this->assertSame('occupied', lifecycle::adopt_usage($instance, (int) $foreignheld->id, $this->usage()));
        $this->assertTrue($DB->record_exists('question_usages', ['id' => $otheractivity]));
        foreach ([$othercomponent, $otheractivity, (int) $taken->uniqueid] as $untouched) {
            $this->assertTrue($DB->record_exists('question_usages', ['id' => $untouched]));
        }
    }

    /**
     * A usage in memory that is not one of the activity is neither written nor bound; nor is a usage bound to another
     * attempt bound a second time.
     */
    public function test_writing_or_binding_a_foreign_usage_is_refused(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $attempt = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $context = context_module::instance($elsewhere->cmid);
        $foreign = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $context);
        $foreign->set_preferred_behaviour('deferredfeedback');

        try {
            lifecycle::bind((int) $this->adaptivequiz->id, (int) $attempt->id, $foreign);
            $this->fail('A usage of another activity was bound.');
        } catch (\moodle_exception $e) {
            $this->assertSame('lifecycle:foreignusage:0', $e->debuginfo);
        }
        $this->assertSame(0, (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $attempt->id]));

        $taken = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $bound = \question_engine::load_questions_usage_by_activity((int) $taken->uniqueid);
        try {
            lifecycle::bind((int) $this->adaptivequiz->id, (int) $attempt->id, $bound);
            $this->fail('A usage of another attempt was bound a second time.');
        } catch (\moodle_exception $e) {
            $this->assertSame('lifecycle:boundusage:' . $taken->uniqueid, $e->debuginfo);
        }

        \question_engine::save_questions_usage_by_activity($foreign);
        try {
            lifecycle::save_usage((int) $this->adaptivequiz->id, $foreign);
            $this->fail('A usage of another activity was written.');
        } catch (\moodle_exception $e) {
            $this->assertSame('lifecycle:foreignusage:' . $foreign->get_id(), $e->debuginfo);
        }
    }

    /**
     * A binding that fails for a technical reason marks the attempt (the positive criterion of abort); the next
     * successful binding clears the mark. A lost attempt is not marked.
     */
    public function test_a_failed_binding_marks_the_attempt_and_a_binding_clears_it(): void {
        global $DB;
        $this->preventResetByRollback();
        $attempt = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $context = context_module::instance($this->adaptivequiz->cmid);
        $quba = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $context);
        $quba->set_preferred_behaviour('deferredfeedback');
        lifecycle::simulate_fault(function (string $name): void {
            if ($name === 'bind:write') {
                throw new \RuntimeException('fault at ' . $name);
            }
        });
        try {
            lifecycle::bind((int) $this->adaptivequiz->id, (int) $attempt->id, $quba);
            $this->fail('The fault was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fault at bind:write', $e->getMessage());
        } finally {
            lifecycle::simulate_fault(null);
        }
        $this->assertGreaterThan(0, (int) $DB->get_field('adaptivequiz_attempt', 'initfailed', ['id' => $attempt->id]));
        $this->assertSame(1, lifecycle::inventory((int) $this->adaptivequiz->id)['unbound_failed']['count']);

        $context = context_module::instance($this->adaptivequiz->cmid);
        $retry = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $context);
        $retry->set_preferred_behaviour('deferredfeedback');
        lifecycle::bind((int) $this->adaptivequiz->id, (int) $attempt->id, $retry);
        $row = $DB->get_record('adaptivequiz_attempt', ['id' => $attempt->id]);
        $this->assertSame(0, (int) $row->initfailed);
        $this->assertSame((int) $retry->get_id(), (int) $row->uniqueid);
    }

    /**
     * A reset deletes each attempt as it is when it holds it, not as it read the generation (host #27): an attempt bound
     * to its first usage after the read loses that usage, too; one deleted meanwhile is skipped. Nothing is left.
     */
    public function test_a_reset_removes_the_attempts_as_they_are_when_held(): void {
        global $DB;
        $bound = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $gone = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $usage = 0;
        lifecycle::simulate_fault(function (string $name) use ($DB, $bound, $gone, &$usage): void {
            if ($name === 'person:locking' && $usage === 0) {
                // After the generation was read: one start binds its first usage, another attempt is deleted.
                $usage = $this->usage();
                $DB->set_field('adaptivequiz_attempt', 'uniqueid', $usage, ['id' => $bound->id]);
                $DB->delete_records('adaptivequiz_attempt', ['id' => $gone->id]);
            }
        });
        try {
            $busy = adaptivequiz_reset_activity_attempts($this->adaptivequiz);
        } finally {
            lifecycle::simulate_fault(null);
        }
        $this->assertSame(0, $busy);
        $this->assertGreaterThan(0, $usage);
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['instance' => $this->adaptivequiz->id]));
        $this->assertFalse($DB->record_exists('question_usages', ['id' => $usage]), 'The usage bound meanwhile was left.');
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()));
    }

    /**
     * A write checks the attempt it found again once it holds it: when the attempt's usage changed in between, the
     * usage of the request is not written (AK01).
     */
    public function test_a_write_checks_the_attempt_again_under_its_lock(): void {
        global $DB;
        $attempt = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $other = $this->usage();
        lifecycle::simulate_fault(function (string $name) use ($DB, $attempt, $other): void {
            if ($name === 'write:found') {
                $DB->set_field('adaptivequiz_attempt', 'uniqueid', $other, ['id' => $attempt->id]);
            }
        });
        try {
            lifecycle::write(
                (int) $this->adaptivequiz->id,
                (int) $attempt->uniqueid,
                fn() => $this->fail('The usage of the request was written after the attempt changed it.')
            );
            $this->fail('No error for a usage the attempt no longer holds.');
        } catch (\moodle_exception $e) {
            $this->assertSame('lifecycle:usage:' . $attempt->uniqueid, $e->debuginfo);
        } finally {
            lifecycle::simulate_fault(null);
        }
    }

    /**
     * Nothing is written to the usage of an attempt that is no longer in progress (AK05).
     */
    public function test_writing_to_an_attempt_no_longer_running_is_refused(): void {
        $attempt = $this->attempt(10, true, attempt_state::COMPLETED, false);
        try {
            lifecycle::write(
                (int) $this->adaptivequiz->id,
                (int) $attempt->uniqueid,
                fn() => $this->fail('A completed attempt was written to.')
            );
            $this->fail('No error for a completed attempt.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptlost', $e->errorcode);
            $this->assertSame('lifecycle:state:' . $attempt->id, $e->debuginfo);
        }
    }

    /**
     * A first usage is bound only to an attempt of the activity that exists, is in progress and has no usage yet; else
     * nothing is saved (AK01, AK02).
     */
    public function test_binding_needs_an_attempt_in_progress_without_usage(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $other = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $DB->set_field('adaptivequiz_attempt', 'instance', $elsewhere->id, ['id' => $other->id]);
        $completed = $this->attempt(10, false, attempt_state::COMPLETED, false);
        $withusage = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $cases = [
            'missing' => [(int) $completed->id + 1000, 'lifecycle:attempt:' . ((int) $completed->id + 1000)],
            'other activity' => [(int) $other->id, 'lifecycle:attempt:' . $other->id],
            'completed' => [(int) $completed->id, 'lifecycle:state:' . $completed->id],
            'with usage' => [(int) $withusage->id, null],
        ];
        $usages = $DB->count_records('question_usages');
        foreach ($cases as $case => [$attemptid, $debuginfo]) {
            $context = context_module::instance($this->adaptivequiz->cmid);
            $quba = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $context);
            $quba->set_preferred_behaviour('deferredfeedback');
            try {
                lifecycle::bind((int) $this->adaptivequiz->id, $attemptid, $quba);
                $this->fail("Bound: {$case}.");
            } catch (\coding_exception $e) {
                $this->assertNull($debuginfo, "{$case}: " . $e->getMessage());
            } catch (\moodle_exception $e) {
                $this->assertSame($debuginfo, $e->debuginfo, $case);
            }
            $this->assertSame($usages, $DB->count_records('question_usages'), "A usage was saved: {$case}.");
        }
        $kept = (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $withusage->id]);
        $this->assertSame((int) $withusage->uniqueid, $kept);
        $this->assertSame(0, (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $completed->id]));
    }

    /**
     * The count of problems takes the rows a CAT model reports in the form of the inventory (lifecycle_inventory_callback)
     * and leaves out what is valid or not in that form.
     */
    public function test_problems_count_what_the_cat_models_report(): void {
        $inventory = [
            'unbound_valid' => ['class' => 'valid', 'count' => 4, 'ids' => []],
            'unbound_failed' => ['class' => 'failed', 'count' => 1, 'ids' => []],
            'catmodel' => [
                'adaptivequizcatmodel_a' => [
                    'cat_attempt_without_host' => ['class' => 'orphan', 'count' => 2, 'ids' => [7, 8]],
                    'checked' => ['class' => 'valid', 'count' => 9, 'ids' => []],
                ],
                'adaptivequizcatmodel_b' => ['error' => 'dml_exception'],
                'adaptivequizcatmodel_c' => ['free form' => 3],
            ],
        ];
        $this->assertSame(3, lifecycle::problems($inventory));
        $this->assertSame(0, lifecycle::problems(['catmodel' => []]));
    }

    /**
     * An answer for an attempt that no longer exists (reset or deleted meanwhile) is reported as a lost attempt, not as
     * a usage of another attempt; a usage that another attempt holds stays "not part of the attempt" (host #27).
     */
    public function test_an_answer_for_a_removed_attempt_is_a_lost_attempt(): void {
        global $DB;
        $attempt = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $this->setUser($attempt->userid);
        $DB->delete_records('adaptivequiz_attempt', ['id' => $attempt->id]);
        $call = fn(int $uniqueid) => \mod_adaptivequiz\cat_session::process_administered_item_result(
            $uniqueid,
            $this->adaptivequiz,
            new \mod_adaptivequiz\local\attempt($this->adaptivequiz, (int) $attempt->userid),
            fn() => $this->fail('A removed attempt was answered.')
        );
        try {
            $call((int) $attempt->uniqueid);
            $this->fail('No error.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptlost', $e->errorcode);
            $this->assertSame('lifecycle:usage:' . $attempt->uniqueid, $e->debuginfo);
        }
        $other = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        try {
            $call((int) $other->uniqueid);
            $this->fail('No error.');
        } catch (\moodle_exception $e) {
            $this->assertSame('uniquenotpartofattempt', $e->errorcode);
        }
    }

    /**
     * The inventory sorts by class and changes nothing (AK05).
     */
    public function test_the_inventory_only_reads(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $waiting = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $failed = $this->attempt(10, false);
        $stopped = $this->attempt(10, false, attempt_state::COMPLETED, false);
        $lostusage = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $DB->delete_records('question_usages', ['id' => $lostusage->uniqueid]);
        $orphan = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $DB->delete_records('adaptivequiz_attempt', ['id' => $orphan->id]);
        $foreign = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $DB->set_field(
            'adaptivequiz_attempt',
            'uniqueid',
            $this->usage(context_module::instance($elsewhere->cmid)),
            ['id' => $foreign->id]
        );
        $shareda = $this->attempt(10, true, attempt_state::IN_PROGRESS, false);
        $sharedb = $this->attempt(10, false, attempt_state::IN_PROGRESS, false);
        $DB->set_field('adaptivequiz_attempt', 'uniqueid', $shareda->uniqueid, ['id' => $sharedb->id]);
        $rows = $DB->count_records('adaptivequiz_attempt');
        $usages = $DB->count_records('question_usages');

        $inventory = lifecycle::inventory();

        $expect = fn(string $class, array $ids) => ['class' => $class, 'count' => count($ids), 'ids' => $ids];
        $this->assertSame($expect('valid', [(int) $waiting->id]), $inventory['unbound_valid']);
        $this->assertSame($expect('valid', [(int) $stopped->id]), $inventory['unbound_finished']);
        $this->assertSame($expect('failed', [(int) $failed->id]), $inventory['unbound_failed']);
        $this->assertSame($expect('orphan', [(int) $lostusage->id]), $inventory['attempt_without_usage']);
        $this->assertSame($expect('orphan', [(int) $orphan->uniqueid]), $inventory['usage_without_attempt']);
        $this->assertSame($expect('foreign', [(int) $foreign->id]), $inventory['usage_foreign']);
        $this->assertSame($expect('foreign', [(int) $shareda->id, (int) $sharedb->id]), $inventory['usage_shared']);
        $this->assertSame(1 + 1 + 1 + 1 + 2, lifecycle::problems($inventory));
        $this->assertIsArray($inventory['catmodel']);

        $scoped = lifecycle::inventory((int) $this->adaptivequiz->id);
        $this->assertSame(1, $scoped['usage_without_attempt']['count'], 'The orphan usage is in this activity\'s context.');
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory((int) $elsewhere->id)));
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
     * Deleting an attempt that is gone meanwhile - a reset, a second click - deletes nothing else (AK03).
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

    /**
     * While a request of the person runs, a deletion waits; beyond the timeout it fails as busy and deletes nothing.
     * A reset keeps that person's attempts, reports them and removes the others; an activity is not deleted.
     */
    public function test_deletions_wait_for_the_person_and_report_busy(): void {
        global $DB;
        $busy = $this->attempt(10, true);
        $free = $this->attempt(10, true);
        $lock = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz')
            ->get_lock('adaptivequiz_itemadministration_' . $this->adaptivequiz->id . '_' . $busy->userid, 0);
        $this->assertNotFalse($lock);
        lifecycle::$personlocktimeout = 0;
        try {
            try {
                adaptivequiz_delete_attempt($this->adaptivequiz, $busy);
                $this->fail('The deletion did not wait for the person.');
            } catch (\moodle_exception $e) {
                $this->assertSame('attemptbusy', $e->errorcode);
            }
            $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $busy->id]));

            $status = adaptivequiz_reset_userdata((object) ['courseid' => $this->adaptivequiz->course,
                'reset_adaptivequiz_all' => 1]);
            $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $busy->id]));
            $this->assertTrue($DB->record_exists('question_usages', ['id' => $busy->uniqueid]));
            $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $free->id]));
            $errors = array_values(array_filter($status, fn($entry) => $entry['error']));
            $this->assertCount(1, $errors);
            $this->assertSame(get_string('resetattemptsbusy', 'adaptivequiz', 1), $errors[0]['item']);

            $transaction = $DB->start_delegated_transaction();
            try {
                adaptivequiz_delete_instance_data($this->adaptivequiz);
                $this->fail('The activity was deleted while a person was busy.');
            } catch (\moodle_exception $e) {
                $this->assertSame('attemptbusy', $e->errorcode);
            }
            $transaction->allow_commit();
            $this->assertTrue($DB->record_exists('adaptivequiz', ['id' => $this->adaptivequiz->id]));
        } finally {
            $lock->release();
            lifecycle::$personlocktimeout = 30;
        }

        adaptivequiz_delete_attempt($this->adaptivequiz, $busy);
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $busy->id]));
    }

    /**
     * Administering an item of the built-in algorithm does not write the attempt row back as the request read it (host
     * #27): a counter another phase changed meanwhile stays. RED before: set_attempt_uniqueid() wrote the whole row
     * after saving the usage.
     */
    public function test_administering_an_item_keeps_counters_written_meanwhile(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $qbank = $generator->get_plugin_generator('mod_qbank')->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $category = question_get_default_category(context_module::instance($qbankcm->id)->id);
        $questions = $generator->get_plugin_generator('core_question');
        for ($i = 0; $i < 2; $i++) {
            $question = $questions->create_question('truefalse', null, ['category' => $category->id]);
            $questions->create_question_tag(['questionid' => $question->id, 'tag' => \ADAPTIVEQUIZ_QUESTION_TAG . 5]);
        }
        $modgenerator = $generator->get_plugin_generator('mod_adaptivequiz');
        $adaptivequiz = $modgenerator->create_instance(['course' => $course->id, 'startinglevel' => 5, 'lowestlevel' => 4,
            'highestlevel' => 6, 'minimumquestions' => 1, 'maximumquestions' => 3]);
        $modgenerator->create_link_with_question_bank(['adaptivequizid' => $adaptivequiz->id, 'qbankid' => $qbank->id]);
        $adaptivequiz->context = context_module::instance($adaptivequiz->cmid);
        $user = $generator->create_user();
        $this->setUser($user);
        lifecycle::simulate_fault(function (string $name) use ($DB, $user): void {
            if ($name === 'item:selected') {
                // Another phase writes the counters now - after this request read the row.
                $DB->set_field('adaptivequiz_attempt', 'difficultysum', 7.25, ['userid' => $user->id]);
            }
        });
        try {
            $attempt = new \mod_adaptivequiz\local\attempt($adaptivequiz, $user->id);
            $attempt->set_level(5);
            $attempt->get_attempt();
            \mod_adaptivequiz\cat_session::administer_next_item($adaptivequiz, $attempt);
        } finally {
            lifecycle::simulate_fault(null);
        }

        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $this->assertGreaterThan(0, (int) $row->uniqueid, 'No question was administered.');
        $this->assertEqualsWithDelta(7.25, (float) $row->difficultysum, 1e-9);
    }
}
