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

namespace mod_adaptivequiz\local\catmodel;

use adaptivequizcatmodel_testcatmodel\local\catmodel\itemadministration\serve_fixed_question_administration;
use advanced_testcase;
use context_module;
use mod_adaptivequiz\cat_session;
use mod_adaptivequiz\local\attempt;
use mod_adaptivequiz\local\attempt\attempt_state;
use mod_adaptivequiz\local\attempt\lifecycle;
use mod_adaptivequiz\local\request_timing;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/tests/fixtures/concurrent_processes.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/tests/fixtures/attempt_creation_lock_test_factory.php');

/**
 * The lifecycle of an attempt with a CAT model (host #27): atomic start, writes that find their attempt, a reset and
 * a deletion coordinated with both - with faults injected at each step and with real processes.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(lifecycle::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(attempt::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(cat_session::class)]
final class lifecycle_catmodel_test extends advanced_testcase {
    use \mod_adaptivequiz_concurrent_processes;

    /** @var int[] Questions of the activities. */
    private array $questionids = [];

    /**
     * Resets the hooks.
     */
    protected function tearDown(): void {
        unset(
            $GLOBALS['adaptivequizcatmodel_testcatmodel_oncreate'],
            $GLOBALS['adaptivequizcatmodel_testcatmodel_aborted'],
            $GLOBALS['adaptivequizcatmodel_testcatmodel_onresult'],
            $GLOBALS['lifecyclehandshake']
        );
        serve_fixed_question_administration::$questionsequence = [];
        adaptivequizcatmodel_testcatmodel_reset_created();
        adaptivequizcatmodel_testcatmodel_reset_deletions();
        serve_fixed_question_administration::$questionid = null;
        request_timing::reset_request();
        lifecycle::simulate_fault(null);
        parent::tearDown();
    }

    /**
     * A course with an activity of the test CAT model and four questions on its starting level.
     *
     * @return stdClass the activity, with context
     */
    private function activity(): stdClass {
        // The counters of the test CAT model live in globals that other tests leave behind.
        adaptivequizcatmodel_testcatmodel_reset_created();
        adaptivequizcatmodel_testcatmodel_reset_deletions();
        unset($GLOBALS['adaptivequizcatmodel_testcatmodel_aborted']);
        $generator = $this->getDataGenerator();
        $questions = $generator->get_plugin_generator('core_question');
        $course = $generator->create_course();
        $qbank = $generator->get_plugin_generator('mod_qbank')->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $category = question_get_default_category(context_module::instance($qbankcm->id)->id);
        for ($i = 0; $i < 4; $i++) {
            $question = $questions->create_question('truefalse', null, ['category' => $category->id]);
            $questions->create_question_tag(['questionid' => $question->id, 'tag' => 'adpq_5']);
            $this->questionids[] = (int) $question->id;
        }
        $modgenerator = $generator->get_plugin_generator('mod_adaptivequiz');
        $instance = $modgenerator->create_instance([
            'course' => $course->id, 'startinglevel' => 5, 'lowestlevel' => 1, 'highestlevel' => 10,
            'minimumquestions' => 1, 'maximumquestions' => 10, 'catmodel' => 'testcatmodel',
        ]);
        $modgenerator->create_link_with_question_bank(['adaptivequizid' => $instance->id, 'qbankid' => $qbank->id]);
        $adaptivequiz = clone($instance);
        $adaptivequiz->context = context_module::instance($instance->cmid);
        serve_fixed_question_administration::$questionid = $this->questionids[0];
        return $adaptivequiz;
    }

    /**
     * The first request of a person: attempt, usage, first question.
     *
     * @param stdClass $adaptivequiz
     * @param stdClass $user
     * @return attempt
     */
    private function first_request(stdClass $adaptivequiz, stdClass $user): attempt {
        $this->setUser($user);
        $attempt = new attempt($adaptivequiz, $user->id);
        $attempt->set_level(5);
        $attempt->get_attempt();
        $attempt->initialize_quba();
        cat_session::administer_next_item($adaptivequiz, $attempt);
        return $attempt;
    }

    /**
     * An answer to the question on the screen.
     *
     * @param attempt $attempt
     * @return callable
     */
    private function answer(attempt $attempt): callable {
        $slot = $attempt->get_question_slot_number();
        return function (\question_usage_by_activity $quba) use ($slot): void {
            $quba->process_all_actions(time(), $quba->prepare_simulated_post_data([$slot => ['answer' => true]]));
            $quba->finish_all_questions(time());
        };
    }

    /**
     * What the database holds for the attempts of a person: rows, usages, question attempts and steps.
     *
     * @param int $userid
     * @return int[]
     */
    private function held(int $userid): array {
        global $DB;
        $usages = $DB->get_fieldset_sql("SELECT id FROM {question_usages} WHERE component = 'mod_adaptivequiz'");
        $steps = $DB->count_records_sql('SELECT COUNT(1) FROM {question_attempt_steps} s
            JOIN {question_attempts} qa ON qa.id = s.questionattemptid');
        return [
            'rows' => $DB->count_records('adaptivequiz_attempt', ['userid' => $userid]),
            'usages' => count($usages),
            'questionattempts' => $DB->count_records('question_attempts'),
            'steps' => $steps,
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
     * A first request: the row and the CAT model in one transaction, the usage saved and bound with the first question
     * - a usage of the activity, bound before anything is rendered; the CAT model is told once (AK01, AK02). The usage
     * is not loaded again (host #29).
     */
    public function test_a_first_start_is_bound_to_its_usage(): void {
        global $DB;
        $this->resetAfterTest();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        request_timing::reset_request();
        set_config(request_timing::CONFIG, 1, 'adaptivequiz');

        $attempt = $this->first_request($adaptivequiz, $user);

        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $usage = $DB->get_record('question_usages', ['id' => $row->uniqueid], '*', MUST_EXIST);
        $this->assertSame('mod_adaptivequiz', $usage->component);
        $this->assertSame((int) $adaptivequiz->context->id, (int) $usage->contextid);
        $this->assertSame((int) $row->uniqueid, (int) $attempt->get_quba()->get_id());
        $this->assertSame(1, adaptivequizcatmodel_testcatmodel_created_attempts());
        $this->assertSame(1, $DB->count_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        $names = array_column(request_timing::get_spans(), 'name');
        $this->assertNotContains('quba_load', $names, 'The usage created with the attempt is not loaded again.');
        // The locks of the lifecycle are machine-readable in the timeline (AK06): the activity shared by the start.
        $locks = array_values(array_filter(request_timing::get_spans(), fn($span) => $span['name'] === 'lifecycle_lock'));
        $this->assertNotEmpty($locks);
        $this->assertTrue($locks[0]['meta']['activity']);
        $this->assertFalse($locks[0]['meta']['exclusive']);
        $this->assertTrue($locks[0]['meta']['locked']);
        $this->assertTrue($locks[0]['meta']['found']);
        $this->assertSame(
            ['unbound_valid', 'unbound_finished', 'unbound_failed', 'attempt_without_usage', 'usage_foreign',
                'usage_shared', 'usage_without_attempt', 'catmodel'],
            array_keys(lifecycle::inventory())
        );
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()));
    }

    /**
     * A CAT model that fails while it is told about the new attempt leaves nothing behind: no row, no usage, and the
     * person can start again (AK02, DoD01). RED before: the row stayed, without a usage.
     */
    public function test_a_failing_cat_model_leaves_no_attempt(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $GLOBALS['adaptivequizcatmodel_testcatmodel_oncreate'] = function (): void {
            throw new \moodle_exception('error', 'error', '', null, 'testcatmodel: start failed on purpose');
        };

        try {
            $this->first_request($adaptivequiz, $user);
            $this->fail('The failure of the CAT model was swallowed.');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('failed on purpose', (string) $e->debuginfo);
        }

        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $this->assertCount(1, $GLOBALS['adaptivequizcatmodel_testcatmodel_aborted'] ?? [], 'The CAT model hears of the abort.');
        $this->assertTrue($this->creation_lock_free($adaptivequiz, $user->id));

        unset($GLOBALS['adaptivequizcatmodel_testcatmodel_oncreate']);
        $this->first_request($adaptivequiz, $user);
        $this->assertSame(1, $DB->count_records('adaptivequiz_attempt', ['userid' => $user->id]));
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
     * A fault before any step of a first start leaves nothing, and the start can be repeated (DoD02).
     *
     * @param string $step
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('init_steps')]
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

        $attempt = new attempt($adaptivequiz, $user->id);
        try {
            $attempt->get_attempt();
            $this->fail('The fault was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fault at init:' . $step, $e->getMessage());
        }

        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $toldbefore = array_search($step, lifecycle::INIT_STEPS) > array_search('callback', lifecycle::INIT_STEPS);
        $this->assertSame($toldbefore ? 1 : 0, adaptivequizcatmodel_testcatmodel_created_attempts());
        $inserted = array_search($step, lifecycle::INIT_STEPS) > array_search('insert', lifecycle::INIT_STEPS);
        $this->assertCount($inserted ? 1 : 0, $GLOBALS['adaptivequizcatmodel_testcatmodel_aborted'] ?? []);
        $this->assertTrue($this->creation_lock_free($adaptivequiz, $user->id));
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()));

        lifecycle::simulate_fault(null);
        $this->first_request($adaptivequiz, $user);
        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $this->assertGreaterThan(0, (int) $row->uniqueid);
    }

    /**
     * A fault while the first usage is saved and bound leaves the attempt without a usage - nothing orphaned - and the
     * next request binds one (AK02, DoD02).
     *
     * @param string $step
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['lock'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['write'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['commit'])]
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
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()));
    }

    /**
     * A fault in a write of an answer leaves the usage as it was before the answer (DoD02).
     *
     * @param string $step
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['lock'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['found'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['write'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['commit'])]
    public function test_a_fault_in_a_write_leaves_the_usage_as_it_was(string $step): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $attempt = $this->first_request($adaptivequiz, $user);
        $before = $this->held($user->id);
        lifecycle::simulate_fault(function (string $name) use ($step): void {
            if ($name === 'write:' . $step) {
                throw new \RuntimeException('fault at ' . $name);
            }
        });

        try {
            cat_session::process_administered_item_result(
                (int) $attempt->get_quba()->get_id(),
                $adaptivequiz,
                $attempt,
                $this->answer($attempt)
            );
            $this->fail('The fault was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fault at write:' . $step, $e->getMessage());
        }

        $this->assertSame($before, $this->held($user->id));
        $this->assertTrue((new attempt($adaptivequiz, $user->id))->get_attempt()->attemptstate === attempt_state::IN_PROGRESS);
    }

    /**
     * An answer whose attempt is reset between loading its usage and saving it writes nothing: no question attempt
     * and no step for a usage that is gone (AK01, AK05). RED before: the steps of the answer were written for it.
     */
    public function test_an_answer_for_an_attempt_reset_meanwhile_writes_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $attempt = $this->first_request($adaptivequiz, $user);
        $usageid = (int) $attempt->get_quba()->get_id();
        $answer = $this->answer($attempt);

        try {
            cat_session::process_administered_item_result(
                $usageid,
                $adaptivequiz,
                $attempt,
                function (\question_usage_by_activity $quba) use ($answer, $adaptivequiz): void {
                    $answer($quba);
                    // Another request resets the course now - after the usage was loaded, before it is saved.
                    adaptivequiz_reset_userdata((object) ['courseid' => $adaptivequiz->course, 'reset_adaptivequiz_all' => 1]);
                }
            );
            $this->fail('The answer was written for an attempt that is gone.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptlost', $e->errorcode);
            $this->assertSame('lifecycle:usage:' . $usageid, $e->debuginfo);
        }

        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $this->assertSame(0, $DB->count_records('question_attempts', ['questionusageid' => $usageid]));
    }

    /**
     * An attempt without a usage - started by a request that ended before its first question, or from before this
     * version - is bound to its usage with its first question, and the CAT model is not told again.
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
        $this->assertSame(1, lifecycle::inventory()['unbound_valid']['count']);

        $attempt = $this->first_request($adaptivequiz, $user);

        $row = $DB->get_record('adaptivequiz_attempt', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame((int) $attempt->get_quba()->get_id(), (int) $row->uniqueid);
        $this->assertSame(1, $DB->count_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        $this->assertSame(0, adaptivequizcatmodel_testcatmodel_created_attempts(), 'A continued attempt is not new.');
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()));
    }

    /**
     * A reset that comes while a first start runs waits for it and removes it whole - row and CAT data; the start that
     * comes back saves no usage for it (DoD03, real processes). RED before: the reset removed the row in the middle of
     * the start, whose usage was then saved and bound to nothing.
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
            if ($process === 0) {
                $GLOBALS['adaptivequizcatmodel_testcatmodel_oncreate'] = function (): void {
                    // In the middle of the start: the reset comes now.
                    $this->signal('starting');
                    $this->wait_for('resetting');
                    // Handshake: on until the other process waits for a lock this start holds (observed; see
                    // hold_until_waited()). Without the lifecycle locks it would not wait and would read before this
                    // start commits.
                    $GLOBALS['lifecyclehandshake'] = $this->hold_until_waited();
                };
                try {
                    $attempt = $this->first_request($adaptivequiz, $user);
                    return ['slot' => $attempt->get_question_slot_number(), 'handshake' => $GLOBALS['lifecyclehandshake']];
                } catch (\moodle_exception $e) {
                    return ['lost' => $e->errorcode, 'handshake' => $GLOBALS['lifecyclehandshake']];
                }
            }
            $this->wait_for('starting');
            $this->signal('resetting');
            adaptivequiz_reset_userdata((object) ['courseid' => $adaptivequiz->course, 'reset_adaptivequiz_all' => 1]);
            return ['deleted' => adaptivequizcatmodel_testcatmodel_deleted_attempts()];
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertArrayHasKey('ok', $answers[1], json_encode($answers));
        $this->assertNotSame('notseen', $answers[0]['ok']['handshake'], 'The reset did not wait for the start.');
        // The reset read the attempt once its start had committed - row and CAT data - and the CAT model heard of it.
        $this->assertCount(1, $answers[1]['ok']['deleted'], json_encode($answers));
        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()), json_encode(lifecycle::inventory()));
    }

    /**
     * Deleting the activity while a first start runs (host #27): the deletion waits for the start's transaction, then
     * finds the person's first request still running (re-audit 02.12.2026: people read again after the activity is
     * held) and deletes nothing - a phase of that request could still write for the attempt. Run again once the
     * request has ended, it leaves nothing. RED before: the deletion removed the attempt while the request ran on.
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
                $GLOBALS['adaptivequizcatmodel_testcatmodel_oncreate'] = function (): void {
                    $this->signal('starting');
                    $this->wait_for('deleting');
                    // Handshake: on until the other process waits for a lock this start holds (observed; see
                    // hold_until_waited()). Without the lifecycle locks it would not wait and would read before this
                    // start commits.
                    $GLOBALS['lifecyclehandshake'] = $this->hold_until_waited();
                };
                lifecycle::simulate_fault(function (string $name): void {
                    if ($name === 'phase:admitting') {
                        // The first request goes on with a phase under the person's item lock.
                        $this->signal('phase');
                    } else if ($name === 'bind:lock') {
                        // It binds once the deletion has ended.
                        $this->wait_for('deleted');
                    }
                });
                try {
                    $this->first_request($adaptivequiz, $user);
                    return ['started', $GLOBALS['lifecyclehandshake']];
                } catch (\moodle_exception $e) {
                    return [$e->errorcode, $GLOBALS['lifecyclehandshake']];
                }
            }
            $this->wait_for('starting');
            $this->signal('deleting');
            lifecycle::simulate_fault(function (string $name): void {
                if ($name === 'delete:claimed') {
                    // The activity is held; the start has committed and its request goes on with its phase.
                    $this->wait_for('phase');
                }
            });
            try {
                adaptivequiz_delete_instance((int) $adaptivequiz->id);
                return 'deleted';
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            } finally {
                $this->signal('deleted');
            }
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertNotSame('notseen', $answers[0]['ok'][1], 'The deletion did not wait for the start.');
        $this->assertSame(['ok' => 'attemptbusy'], $answers[1], 'The deletion removed an attempt whose request ran on.');
        $this->assertSame('started', $answers[0]['ok'][0], json_encode($answers));
        $this->assertTrue($DB->record_exists('adaptivequiz', ['id' => $adaptivequiz->id]));
        $this->assertSame(1, $DB->count_records('adaptivequiz_attempt', ['instance' => $adaptivequiz->id]));

        // Run again once the request has ended: nothing left.
        adaptivequiz_delete_instance((int) $adaptivequiz->id);
        $this->assertFalse($DB->record_exists('adaptivequiz', ['id' => $adaptivequiz->id]));
        $this->assertSame(0, $DB->count_records('adaptivequiz_attempt', ['instance' => $adaptivequiz->id]));
        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
    }

    /**
     * Where a deletion of the activity runs: on its own (its transaction commits in adaptivequiz_delete_instance()) or
     * inside an outer transaction of Moodle.
     *
     * @return array
     */
    public static function deletion_transactions(): array {
        return ['own transaction' => [false], 'inside an outer transaction' => [true]];
    }

    /**
     * A phase of a person whose attempt is removed with the activity does not start between the release of the people's
     * locks and the commit of the deletion (host #27, re-audit 02.12.2026): it takes its item lock and then waits in
     * lifecycle::admit() on the activity row until the deletion is visible - also when the deletion runs inside an
     * outer transaction - and finds the activity gone before it writes anything. RED before: the locks were released
     * before the CAT model's callback and the commit, and the phase ran on.
     *
     * @param bool $outer
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deletion_transactions')]
    public function test_a_phase_waits_until_the_deletion_is_visible(bool $outer): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $attempt = $this->first_request($adaptivequiz, $user);
        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($adaptivequiz, $user, $attempt, $row, $outer) {
            global $DB;
            if ($process === 0) {
                $this->setUser($user);
                $this->wait_for('held');
                lifecycle::simulate_fault(function (string $name): void {
                    if ($name === 'phase:admitting') {
                        $this->signal('locking');
                    } else if ($name === 'phase:admitted') {
                        $this->signal('locked');
                    }
                });
                try {
                    $result = cat_session::process_administered_item_result(
                        (int) $row->uniqueid,
                        $adaptivequiz,
                        $attempt,
                        $this->answer($attempt)
                    );
                    return $result->processed ? 'answered' : 'notprocessed';
                } catch (\moodle_exception $e) {
                    return $e->errorcode;
                }
            }
            // The deletion, paused after it released the people's locks and before it is visible: the person's phase
            // has its item lock and must not be admitted.
            $observe = function (): bool {
                $this->signal('held');
                $this->wait_for('locking');
                return !$this->wait_for('locked', 2);
            };
            $waited = null;
            if ($outer) {
                $transaction = $DB->start_delegated_transaction();
                adaptivequiz_delete_instance((int) $adaptivequiz->id);
                $waited = $observe();
                $transaction->allow_commit();
            } else {
                lifecycle::simulate_fault(function (string $name) use (&$waited, $observe): void {
                    if ($name === 'delete:held') {
                        $waited = $observe();
                    }
                });
                adaptivequiz_delete_instance((int) $adaptivequiz->id);
            }
            return ['waited' => $waited];
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertArrayHasKey('ok', $answers[1], json_encode($answers));
        $this->assertTrue($answers[1]['ok']['waited'], 'The phase started before the deletion was visible.');
        // After the deletion the answer finds its attempt gone: nothing is written for it.
        $this->assertContains($answers[0]['ok'], ['attemptlost', 'notprocessed'], json_encode($answers));
        $this->assertFalse($DB->record_exists('adaptivequiz', ['id' => $adaptivequiz->id]));
        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()));
    }

    /**
     * The phases of a reset and of a deletion that come while an answer is processed - after its usage is saved, before
     * the CAT model's callback and the host's counters.
     *
     * @return array
     */
    public static function removals(): array {
        return ['course reset' => ['reset'], 'deleting the attempt' => ['delete']];
    }

    /**
     * A reset or a deletion that comes between saving an answer and the CAT model's callback waits until the phase of
     * the answer has ended - the CAT model never writes for an attempt that is gone - and then removes the attempt whole
     * (host #27, generation boundary; real processes, observed handshake). RED before 01.12.2026 evening: reset and
     * deletion took only database row locks; the item lock of the answer did not stop them.
     *
     * @param string $removal
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('removals')]
    public function test_a_removal_waits_for_the_phase_of_an_answer(string $removal): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $attempt = $this->first_request($adaptivequiz, $user);
        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($adaptivequiz, $user, $attempt, $row, $removal) {
            global $DB;
            if ($process === 0) {
                $this->setUser($user);
                $seen = null;
                $GLOBALS['adaptivequizcatmodel_testcatmodel_onresult'] = function () use (&$seen, $DB, $row): void {
                    // What the CAT model would write for: the attempt must still exist.
                    $seen = $DB->record_exists('adaptivequiz_attempt', ['id' => $row->id]);
                };
                $handshake = null;
                lifecycle::simulate_fault(function (string $name) use (&$handshake): void {
                    if ($name === 'answer:saved') {
                        $this->signal('saved');
                        $handshake = $this->hold_until_person_waits();
                    }
                });
                cat_session::process_administered_item_result(
                    (int) $row->uniqueid,
                    $adaptivequiz,
                    $attempt,
                    $this->answer($attempt)
                );
                return ['callbacksaw' => $seen, 'handshake' => $handshake];
            }
            $this->wait_for('saved');
            $this->announce_person_locks();
            if ($removal === 'reset') {
                adaptivequiz_reset_userdata((object) ['courseid' => $adaptivequiz->course, 'reset_adaptivequiz_all' => 1]);
            } else {
                adaptivequiz_delete_attempt($adaptivequiz, $row);
            }
            return ['deleted' => adaptivequizcatmodel_testcatmodel_deleted_attempts()];
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertArrayHasKey('ok', $answers[1], json_encode($answers));
        $this->assertSame('seen', $answers[0]['ok']['handshake'], 'The removal did not wait for the answer.');
        $this->assertTrue($answers[0]['ok']['callbacksaw'], 'The CAT model was called for an attempt that is gone.');
        $this->assertSame([(int) $row->uniqueid], $answers[1]['ok']['deleted'], json_encode($answers));
        $this->assertSame(['rows' => 0, 'usages' => 0, 'questionattempts' => 0, 'steps' => 0], $this->held($user->id));
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()));
    }

    /**
     * A usage loaded before the item lock is read again under it (host #27/#29, freshness): a request that loaded the
     * usage, then waited while another request of the person administered the next question, goes on with that question
     * instead of adding one to its stale copy. RED before: the stale copy got a second question in the same slot.
     */
    public function test_a_usage_loaded_before_the_lock_is_read_again_under_it(): void {
        global $DB;
        $this->resetAfterTest();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $first = $this->first_request($adaptivequiz, $user);
        cat_session::process_administered_item_result(
            (int) $first->get_quba()->get_id(),
            $adaptivequiz,
            $first,
            $this->answer($first)
        );
        $usageid = (int) $first->get_quba()->get_id();

        // Request A loads the usage before the lock (as attempt.php did) - then request B administers the next item.
        $stale = new attempt($adaptivequiz, $user->id);
        $stale->set_level(5);
        $stale->get_attempt();
        $stale->initialize_quba();
        $this->assertCount(1, $stale->get_quba()->get_slots());
        serve_fixed_question_administration::$questionsequence = [$this->questionids[1], $this->questionids[2]];
        $other = new attempt($adaptivequiz, $user->id);
        $other->set_level(5);
        $other->get_attempt();
        cat_session::administer_next_item($adaptivequiz, $other);
        $this->assertSame(2, $DB->count_records('question_attempts', ['questionusageid' => $usageid]));

        cat_session::administer_next_item($adaptivequiz, $stale);

        $this->assertSame(2, $stale->get_question_slot_number(), 'A goes on with the question B administered.');
        $this->assertCount(2, $stale->get_quba()->get_slots());
        $this->assertSame(2, $DB->count_records('question_attempts', ['questionusageid' => $usageid]));
    }

    /**
     * The page checks its attempt and slot and renders the question under the person's item lock (host #27): busy
     * while another request of the person runs, an error for a slot the stored usage does not hold, no form for a
     * completed attempt.
     */
    public function test_the_question_is_rendered_under_the_lock(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $adaptivequiz = $this->activity();
        $user = $this->getDataGenerator()->create_user();
        $attempt = $this->first_request($adaptivequiz, $user);
        $usageid = (int) $attempt->get_quba()->get_id();
        $CFG->lock_factory = '\\' . \mod_adaptivequiz\local\attempt_creation_lock_test_factory::class;
        $lockname = 'adaptivequiz_itemadministration_' . $adaptivequiz->id . '_' . $user->id;
        $factory = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz');
        $render = function () use ($factory, $lockname): string {
            // Under the lock: nobody else can take it now.
            $this->assertFalse($factory->get_lock($lockname, 0));
            return '<form/>';
        };
        $binding = \mod_adaptivequiz\local\attempt\page_binding::class;

        [$row, $form] = $binding::verify_and_render($adaptivequiz, (int) $user->id, $usageid, 1, 1, $render);
        $this->assertSame('<form/>', $form);
        $this->assertSame((int) $attempt->get_attempt()->id, (int) $row->id);

        try {
            $binding::verify_and_render($adaptivequiz, (int) $user->id, $usageid, 1, 2, $render);
            $this->fail('A slot the stored usage does not hold was rendered.');
        } catch (\moodle_exception $e) {
            $this->assertSame('lifecycle:slot:' . $usageid . ':2', $e->debuginfo);
        }

        $held = $factory->get_lock($lockname, 0);
        $timeout = cat_session::$locktimeout;
        cat_session::$locktimeout = 0;
        try {
            $binding::verify_and_render($adaptivequiz, (int) $user->id, $usageid, 1, 1, $render);
            $this->fail('A question was rendered while another request of the person held the lock.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptbusy', $e->errorcode);
        } finally {
            $held->release();
            cat_session::$locktimeout = $timeout;
        }

        $DB->set_field('adaptivequiz_attempt', 'attemptstate', attempt_state::COMPLETED, ['id' => $row->id]);
        [$row, $form] = $binding::verify_and_render(
            $adaptivequiz,
            (int) $user->id,
            $usageid,
            1,
            1,
            fn() => $this->fail('A completed attempt got a form.')
        );
        $this->assertNull($form);
    }

    /**
     * Starts, answers, a course reset and the deletion of single attempts, at the same time, across people and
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
        // In the other activity: one attempt to keep (user 3), one to delete (user 4).
        $kept = $this->first_request($foreign, $users[3]);
        $deleted = $this->first_request($foreign, $users[4]);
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
                    if (!$attempt->still_in_progress()) {
                        // The reset came before the first question: administer_next_item() found the attempt gone and
                        // bound nothing - the page shows no question to answer (attempt.php, evaluation null).
                        return 'removedbeforequestion';
                    }
                    cat_session::process_administered_item_result(
                        (int) $attempt->get_quba()->get_id(),
                        $reset,
                        $attempt,
                        $this->answer($attempt)
                    );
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
            $this->assertContains(
                $answer['ok'],
                ['answered', 'reset', 'deleted', 'attemptlost', 'removedbeforequestion'],
                json_encode($answers)
            );
        }
        $this->assertSame($before, $fingerprint(), 'The attempt of another person in another activity is unchanged.');
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $deletedrow->id]));
        $this->assertFalse($DB->record_exists('question_usages', ['id' => $deletedrow->uniqueid]));
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()), json_encode(lifecycle::inventory()));
        // Every attempt of the reset activity left is one started after the reset, whole and in progress.
        foreach ($DB->get_records('adaptivequiz_attempt', ['instance' => $reset->id]) as $row) {
            $this->assertGreaterThan(0, (int) $row->uniqueid);
            $this->assertSame(attempt_state::IN_PROGRESS, $row->attemptstate);
        }
    }
}
