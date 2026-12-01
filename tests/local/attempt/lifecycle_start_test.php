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
use context_course;
use context_module;
use mod_adaptivequiz\cat_session;
use mod_adaptivequiz\local\attempt;
use mod_adaptivequiz\local\request_timing;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/tests/fixtures/concurrent_processes.php');

/**
 * The lifecycle of an attempt through the item administration (host #27): atomic start, writes that find their
 * attempt, a reset and a deletion coordinated with both - with faults injected at each step and with real processes.
 *
 * This branch carries no test CAT model: the built-in algorithm drives the path. The step of the CAT model's callback
 * is still a step of the transaction; the fault hook stands in for a CAT model that fails there.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_adaptivequiz\local\attempt\lifecycle
 * @covers     \mod_adaptivequiz\local\attempt
 * @covers     \mod_adaptivequiz\cat_session
 */
final class lifecycle_start_test extends advanced_testcase {
    use \mod_adaptivequiz_concurrent_processes;

    /**
     * Resets the hooks.
     */
    protected function tearDown(): void {
        request_timing::reset_request();
        lifecycle::simulate_fault(null);
        parent::tearDown();
    }

    /**
     * An activity of the built-in algorithm with two questions on its starting level.
     *
     * @return stdClass the activity, with context
     */
    private function activity(): stdClass {
        $generator = $this->getDataGenerator();
        $questions = $generator->get_plugin_generator('core_question');
        $course = $generator->create_course();
        $category = $questions->create_question_category(['contextid' => context_course::instance($course->id)->id]);
        for ($i = 0; $i < 2; $i++) {
            $question = $questions->create_question('truefalse', null, ['category' => $category->id]);
            $questions->create_question_tag(['questionid' => $question->id, 'tag' => 'adpq_3']);
        }
        $adaptivequiz = $generator->get_plugin_generator('mod_adaptivequiz')->create_instance([
            'course' => $course->id, 'questionpool' => [$category->id], 'lowestlevel' => 1, 'highestlevel' => 5,
            'startinglevel' => 3, 'minimumquestions' => 1, 'maximumquestions' => 3, 'standarderror' => 5,
        ]);
        $adaptivequiz->context = context_module::instance($adaptivequiz->cmid);
        return $adaptivequiz;
    }

    /**
     * The first request of a person, as attempt.php makes it.
     *
     * @param stdClass $adaptivequiz
     * @param stdClass $user
     * @return attempt
     */
    private function first_request(stdClass $adaptivequiz, stdClass $user): attempt {
        $this->setUser($user);
        $attempt = new attempt($adaptivequiz, $user->id);
        $attempt->set_level(3);
        cat_session::run_item_administration(0, $adaptivequiz, $adaptivequiz->context, $attempt);
        return $attempt;
    }

    /**
     * Answers the question on the screen, as attempt.php does.
     *
     * @param stdClass $adaptivequiz
     * @param attempt $attempt
     * @param callable|null $between runs after the usage is loaded and the answer processed, before it is saved
     * @return bool
     */
    private function answer(stdClass $adaptivequiz, attempt $attempt, ?callable $between = null): bool {
        $slot = $attempt->get_question_slot_number();
        return cat_session::process_administered_item_result(
            (int) $attempt->get_quba()->get_id(),
            $adaptivequiz,
            $attempt,
            function (\question_usage_by_activity $quba) use ($slot, $between): void {
                $quba->process_all_actions(time(), $quba->prepare_simulated_post_data([$slot => ['answer' => true]]));
                $quba->finish_all_questions(time());
                if ($between !== null) {
                    $between();
                }
            },
            $adaptivequiz->context
        );
    }

    /**
     * What the database holds for the attempts of a person: rows, usages, question attempts and steps.
     *
     * @param int $userid
     * @return int[]
     */
    private function held(int $userid): array {
        global $DB;
        return [
            'rows' => $DB->count_records('adaptivequiz_attempt', ['userid' => $userid]),
            'usages' => $DB->count_records('question_usages', ['component' => 'mod_adaptivequiz']),
            'questionattempts' => $DB->count_records('question_attempts'),
            'steps' => $DB->count_records('question_attempt_steps'),
        ];
    }

    /**
     * Whether the creation lock of the person is free.
     *
     * @param stdClass $adaptivequiz
     * @param int $userid
     * @return bool
     */
    private function creation_lock_free(stdClass $adaptivequiz, int $userid): bool {
        $lock = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz')
            ->get_lock('adaptivequiz_attemptcreate_' . $adaptivequiz->id . '_' . $userid, 0);
        if ($lock) {
            $lock->release();
        }
        return (bool) $lock;
    }

    /**
     * A first request: the row in one transaction, the usage saved and bound with the first question - a usage of the
     * activity, bound before anything is rendered (AK01, AK02). The usage is not loaded again in the same request
     * (host #29).
     */
    public function test_a_first_start_is_bound_to_its_usage(): void {
        global $DB;
        $this->resetAfterTest();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        set_config(request_timing::CONFIG, 1, 'adaptivequiz');
        request_timing::reset_request();

        $attempt = $this->first_request($adaptivequiz, $user);

        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $usage = $DB->get_record('question_usages', ['id' => $row->uniqueid], '*', MUST_EXIST);
        $this->assertSame('mod_adaptivequiz', $usage->component);
        $this->assertSame((int) $adaptivequiz->context->id, (int) $usage->contextid);
        $this->assertSame((int) $row->uniqueid, (int) $attempt->get_quba()->get_id());
        $this->assertSame(1, $DB->count_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        $this->assertNotContains('quba_load', array_column(request_timing::get_spans(), 'name'));
        // The locks of the lifecycle are machine-readable in the timeline (AK06): the activity shared by the start.
        $locks = array_values(array_filter(request_timing::get_spans(), fn($span) => $span['name'] === 'lifecycle_lock'));
        $this->assertNotEmpty($locks);
        $this->assertTrue($locks[0]['meta']['activity']);
        $this->assertFalse($locks[0]['meta']['exclusive']);
        $this->assertTrue($locks[0]['meta']['locked']);
        $this->assertTrue($locks[0]['meta']['found']);
        $this->assertSame(0, array_sum(array_column(lifecycle::inventory(), 'count')));
    }

    /**
     * The steps of a first start.
     *
     * @return array
     */
    public static function init_steps(): array {
        return array_combine(lifecycle::INIT_STEPS, array_map(fn($step) => [$step], lifecycle::INIT_STEPS));
    }

    /**
     * A fault before any step of a first start leaves nothing, and the start can be repeated (AK02, DoD02). Before
     * host #27, a CAT model failing after the insert left the row behind.
     *
     * @dataProvider init_steps
     * @param string $step
     */
    public function test_a_fault_in_a_first_start_leaves_nothing(string $step): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        lifecycle::simulate_fault(function (string $name) use ($step): void {
            if ($name === 'init:' . $step) {
                throw new \RuntimeException('fault at ' . $name);
            }
        });

        try {
            $this->first_request($adaptivequiz, $user);
            $this->fail('The fault was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fault at init:' . $step, $e->getMessage());
        }

        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $this->assertTrue($this->creation_lock_free($adaptivequiz, $user->id));
        $this->assertSame(0, array_sum(array_column(lifecycle::inventory(), 'count')));

        lifecycle::simulate_fault(null);
        $this->first_request($adaptivequiz, $user);
        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $this->assertGreaterThan(0, (int) $row->uniqueid);
    }

    /**
     * A fault while the first usage is saved and bound leaves the attempt without a usage - nothing orphaned - and the
     * next request binds one (AK02, DoD02).
     *
     * @testWith ["lock"]
     *           ["write"]
     *           ["commit"]
     * @param string $step
     */
    public function test_a_fault_while_binding_the_first_usage_leaves_no_usage(string $step): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        lifecycle::simulate_fault(function (string $name) use ($step): void {
            if ($name === 'bind:' . $step) {
                throw new \RuntimeException('fault at ' . $name);
            }
        });

        try {
            $this->first_request($adaptivequiz, $user);
            $this->fail('The fault was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fault at bind:' . $step, $e->getMessage());
        }

        $this->assertSame(['rows' => 1, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $this->assertSame(0, (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['userid' => $user->id]));

        lifecycle::simulate_fault(null);
        $this->first_request($adaptivequiz, $user);
        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $this->assertGreaterThan(0, (int) $row->uniqueid);
        $this->assertSame(1, $DB->count_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        $this->assertSame(0, array_sum(array_column(lifecycle::inventory(), 'count')));
    }

    /**
     * A fault in a write of an answer leaves the usage as it was before the answer (DoD02).
     *
     * @testWith ["lock"]
     *           ["write"]
     *           ["commit"]
     * @param string $step
     */
    public function test_a_fault_in_a_write_leaves_the_usage_as_it_was(string $step): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $attempt = $this->first_request($adaptivequiz, $user);
        $before = $this->held($user->id);
        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        lifecycle::simulate_fault(function (string $name) use ($step): void {
            if ($name === 'write:' . $step) {
                throw new \RuntimeException('fault at ' . $name);
            }
        });

        try {
            $this->answer($adaptivequiz, $attempt);
            $this->fail('The fault was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fault at write:' . $step, $e->getMessage());
        }

        $this->assertSame($before, $this->held($user->id));
        $this->assertEquals($row, $DB->get_record('adaptivequiz_attempt', ['id' => $row->id]));
    }

    /**
     * An answer whose attempt is reset between loading its usage and saving it writes nothing: no question attempt
     * and no step for a usage that is gone (AK01, AK05). Before host #27, its steps were written for it.
     */
    public function test_an_answer_for_an_attempt_reset_meanwhile_writes_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $attempt = $this->first_request($adaptivequiz, $user);
        $usageid = (int) $attempt->get_quba()->get_id();

        try {
            $this->answer($adaptivequiz, $attempt, function () use ($adaptivequiz): void {
                // Another request resets the course now - after the usage was loaded, before it is saved.
                adaptivequiz_reset_userdata((object) ['courseid' => $adaptivequiz->course, 'reset_adaptivequiz_all' => 1]);
            });
            $this->fail('The answer was written for an attempt that is gone.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptlost', $e->errorcode);
            $this->assertSame('lifecycle:usage:' . $usageid, $e->debuginfo);
        }

        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
    }

    /**
     * An attempt without a usage - started by a request that ended before its first question, or from before this
     * version - is bound to its usage with its first question.
     */
    public function test_an_unbound_attempt_from_before_is_bound_with_its_first_question(): void {
        global $DB;
        $this->resetAfterTest();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $id = $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => $adaptivequiz->id, 'userid' => $user->id, 'uniqueid' => 0,
            'attemptstate' => attempt_state::IN_PROGRESS, 'attemptstopcriteria' => '', 'questionsattempted' => 0,
            'difficultysum' => 0, 'standarderror' => 999, 'measure' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $attempt = $this->first_request($adaptivequiz, $user);

        $row = $DB->get_record('adaptivequiz_attempt', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame((int) $attempt->get_quba()->get_id(), (int) $row->uniqueid);
        $this->assertSame(1, $DB->count_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        $this->assertSame(0, array_sum(array_column(lifecycle::inventory(), 'count')));
    }

    /**
     * A reset that comes while a first start runs waits for it and removes it whole; the start that comes back saves
     * no usage for it (DoD03, real processes).
     */
    public function test_a_reset_during_a_first_start_takes_the_attempt_whole(): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($adaptivequiz, $user) {
            global $DB;
            if ($process === 0) {
                $first = null;
                lifecycle::simulate_fault(function (string $name) use (&$first, $DB): void {
                    if ($name === 'init:callback' && $first === null) {
                        // The attempt this start inserted - the one the reset has to take.
                        $first = (int) $DB->get_field_sql('SELECT MAX(id) FROM {adaptivequiz_attempt}');
                        // In the middle of the start: the reset comes now.
                        $this->signal('starting');
                        $this->wait_for('resetting');
                        // Time for the reset to reach its lock: without the lifecycle locks it would read now, before
                        // this start commits. With them the outcome does not depend on this pause - it only lets a
                        // missing lock show (tooth tests).
                        usleep(500000);
                    }
                });
                try {
                    $this->first_request($adaptivequiz, $user);
                    return ['first' => $first, 'outcome' => 'started'];
                } catch (\moodle_exception $e) {
                    return ['first' => $first, 'outcome' => $e->errorcode];
                }
            }
            $this->wait_for('starting');
            $this->signal('resetting');
            $read = $DB->get_records('adaptivequiz_attempt', ['instance' => $adaptivequiz->id]);
            adaptivequiz_reset_userdata((object) ['courseid' => $adaptivequiz->course, 'reset_adaptivequiz_all' => 1]);
            return count($read);
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertArrayHasKey('ok', $answers[1], json_encode($answers));
        $this->assertContains($answers[0]['ok']['outcome'], ['started', 'attemptlost'], json_encode($answers));
        // The attempt the reset read is gone whole: the reset waited for the start and took its attempt.
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $answers[0]['ok']['first']]));
        // In this line start_attempt() looks for the attempt once more: when
        // the reset has removed it by then, the request starts a new one - after the reset, a generation of its own,
        // and whole: bound to its usage with its question.
        $rows = $DB->get_records('adaptivequiz_attempt', ['userid' => $user->id]);
        $this->assertLessThanOrEqual(1, count($rows), json_encode($answers));
        foreach ($rows as $row) {
            $this->assertGreaterThan(0, (int) $row->uniqueid, json_encode($answers));
            $this->assertSame(1, $DB->count_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        }
        $this->assertSame(count($rows), $DB->count_records('question_usages', ['component' => 'mod_adaptivequiz']));
        $this->assertSame(0, array_sum(array_column(lifecycle::inventory(), 'count')), json_encode(lifecycle::inventory()));
    }

    /**
     * Deleting the activity while a first start runs waits for the start and removes its attempt with the activity -
     * nothing of the activity is left (DoD03, real processes).
     */
    public function test_deleting_the_activity_during_a_first_start_leaves_nothing(): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($adaptivequiz, $user) {
            if ($process === 0) {
                lifecycle::simulate_fault(function (string $name): void {
                    if ($name === 'init:callback') {
                        $this->signal('starting');
                        $this->wait_for('deleting');
                        // Time for the other process to reach its lock: without the lifecycle locks it would read now, before
                        // this start commits. With them the outcome does not depend on this pause - it only lets a missing
                        // lock show (tooth tests).
                        usleep(500000);
                    }
                });
                try {
                    $this->first_request($adaptivequiz, $user);
                    return 'started';
                } catch (\moodle_exception $e) {
                    return $e->errorcode;
                }
            }
            $this->wait_for('starting');
            $this->signal('deleting');
            return adaptivequiz_delete_instance((int) $adaptivequiz->id);
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertSame(['ok' => true], $answers[1], json_encode($answers));
        $this->assertFalse($DB->record_exists('adaptivequiz', ['id' => $adaptivequiz->id]));
        $this->assertSame(0, $DB->count_records('adaptivequiz_attempt', ['instance' => $adaptivequiz->id]));
        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
    }

    /**
     * Starts, answers, a course reset and the deletion of a single attempt, at the same time, across people and
     * activities: no deadlock, no orphan, and nothing of another activity or person touched (DoD03).
     */
    public function test_lifecycle_paths_at_the_same_time_keep_foreign_data(): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $reset = $this->activity();
        $foreign = $this->activity();
        $users = [];
        for ($i = 0; $i < 5; $i++) {
            $users[] = $this->getDataGenerator()->create_user();
        }
        $kept = $this->first_request($foreign, $users[3]);
        $this->first_request($foreign, $users[4]);
        $fingerprint = fn() => md5(json_encode([
            $DB->get_records('adaptivequiz_attempt', ['userid' => $users[3]->id], 'id', 'id, uniqueid, attemptstate'),
            $DB->get_records_sql(
                'SELECT s.id, s.state, s.sequencenumber FROM {question_attempt_steps} s
                JOIN {question_attempts} qa ON qa.id = s.questionattemptid WHERE qa.questionusageid = ? ORDER BY s.id',
                [(int) $kept->get_quba()->get_id()]
            ),
        ]));
        $before = $fingerprint();
        $deletedrow = $DB->get_record('adaptivequiz_attempt', ['userid' => $users[4]->id], '*', MUST_EXIST);

        $answers = $this->at_the_same_time(5, function (int $process) use ($reset, $foreign, $users, $deletedrow) {
            try {
                if ($process <= 2) {
                    $attempt = $this->first_request($reset, $users[$process]);
                    $this->answer($reset, $attempt);
                    return 'answered';
                }
                if ($process === 3) {
                    adaptivequiz_reset_userdata((object) ['courseid' => $reset->course, 'reset_adaptivequiz_all' => 1]);
                    return 'reset';
                }
                adaptivequiz_delete_attempt($foreign, $deletedrow);
                return 'deleted';
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        });

        foreach ($answers as $process => $answer) {
            $this->assertArrayHasKey('ok', $answer, "Process $process: " . json_encode($answers));
            $this->assertContains($answer['ok'], ['answered', 'reset', 'deleted', 'attemptlost'], json_encode($answers));
        }
        $this->assertSame($before, $fingerprint(), 'The attempt of another person in another activity is unchanged.');
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $deletedrow->id]));
        $this->assertFalse($DB->record_exists('question_usages', ['id' => $deletedrow->uniqueid]));
        $this->assertSame(0, array_sum(array_column(lifecycle::inventory(), 'count')), json_encode(lifecycle::inventory()));
        foreach ($DB->get_records('adaptivequiz_attempt', ['instance' => $reset->id]) as $row) {
            $this->assertGreaterThan(0, (int) $row->uniqueid);
        }
    }
}
