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

namespace mod_adaptivequiz\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');

use advanced_testcase;
use context_module;
use mod_adaptivequiz\local\attempt\attempt_state;
use PHPUnit\Framework\Attributes\CoversClass;
use question_engine;
use stdClass;

/**
 * Tests for the attempt class.
 *
 * @package    mod_adaptivequiz
 * @copyright  2013 Remote-Learner {@link http://www.remote-learner.ca/}
 * @copyright  2022 onwards Vitaly Potenko <potenkov@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_adaptivequiz\local\attempt::class)]
final class attempt_test extends advanced_testcase {
    /** @var stdClass $activityinstance adaptivequiz activity instance object */
    protected $activityinstance = null;

    /** @var stdClass $cm a partially completed course module object */
    protected $cm = null;

    /** @var stdClass $user a user object */
    protected $user = null;

    /**
     * This function creates a default user and activity instance using generator classes
     * The activity parameters created are are follows:
     * lowest difficulty level: 1
     * highest difficulty level: 10
     * minimum question attempts: 2
     * maximum question attempts: 10
     * standard error: 1.1
     * starting level: 5
     * question category ids: 1
     * course id: 2
     * @return void
     */
    protected function setup_generator_data() {
        // Create test user.
        $this->user = $this->getDataGenerator()->create_user();
        $this->setUser($this->user);
        $this->setAdminUser();

        // Create activity.
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_adaptivequiz');
        $options = [
            'highestlevel' => 10,
            'lowestlevel' => 1,
            'minimumquestions' => 2,
            'maximumquestions' => 10,
            'standarderror' => 1.1,
            'startinglevel' => 5,
            'questionpool' => [1],
            'course' => 1,
        ];

        $this->activityinstance = $generator->create_instance($options);

        $this->cm = new stdClass();
        $this->cm->id = $this->activityinstance->cmid;
    }

    /**
     * This function tests retrieving an adaptivequiz attempt record.
     */
    public function test_get_attempt(): void {
        $this->resetAfterTest();

        $coregenerator = $this->getDataGenerator();
        /** @var \mod_adaptivequiz_generator $modgenerator */
        $modgenerator = $coregenerator->get_plugin_generator('mod_adaptivequiz');
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $coregenerator->get_plugin_generator('core_question');
        /** @var \mod_qbank_generator $qbankgenerator */
        $qbankgenerator = $coregenerator->get_plugin_generator('mod_qbank');

        $course = $coregenerator->create_course();

        $qbank = $qbankgenerator->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $qbankcontext = context_module::instance($qbankcm->id);
        $qcat = question_get_default_category($qbankcontext->id);

        $question = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);

        $startinglevel = 1;

        $questiongenerator->create_question_tag(['questionid' => $question->id, 'tag' => "adpq_$startinglevel"]);

        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id,
            'startinglevel' => $startinglevel,
            'lowestlevel' => 1,
            'highestlevel' => 10,
            'minimumquestions' => 1,
            'maximumquestions' => 2,
        ]);

        $modgenerator->create_link_with_question_bank([
            'adaptivequizid' => $adaptivequiz->id,
            'qbankid' => $qbank->id,
        ]);

        $context = context_module::instance($adaptivequiz->cmid);

        $adaptivequizforattempt = clone($adaptivequiz);
        $adaptivequizforattempt->context = $context;

        $user = $this->getDataGenerator()->create_user();

        // End of setup.

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();

        $uniqueid = $attempt->get_quba()->get_id();

        $data = $attempt->get_attempt();
        unset($data->id);
        unset($data->timecreated);
        unset($data->timemodified);
        unset($data->timefinished);
        unset($data->resultstatus);
        unset($data->resultvalid);
        // The result snapshot is taken at completion (issue #14); a started attempt has none.
        $snapshot = ['resultreason', 'resultscore', 'resultlower', 'resultupper', 'resultpercent', 'resultlink',
            'resultlinkversion', 'resulttime'];
        foreach ($snapshot as $field) {
            $this->assertNull($data->$field, $field);
            unset($data->$field);
        }
        // Why the attempt ended is recorded at its end (issue #20); a started attempt has none.
        foreach (['stopcode', 'stopnoticeack'] as $field) {
            $this->assertNull($data->$field, $field);
            unset($data->$field);
        }
        // No failed binding of a first usage (host #27).
        $this->assertSame(0, (int) $data->initfailed);
        unset($data->initfailed);

        // Cast the float values to eliminate the data representation issues.
        $data->difficultysum = (float) $data->difficultysum;
        $data->measure = (float) $data->measure;

        $this->assertEquals((object) [
            'instance' => $adaptivequiz->id,
            'userid' => $user->id,
            'uniqueid' => (string) $uniqueid,
            'attemptstate' => attempt_state::IN_PROGRESS,
            'questionsattempted' => '0',
            'attemptstopcriteria' => '',
            'standarderror' => '999.00000',
            'difficultysum' => '0.0000000',
            'measure' => '0.00000',
        ], $data);
    }

    /**
     * The question usage of an attempt is set once and cannot be replaced.
     *
     * Ported from the fork. It guards attempt::set_quba_id(), which the host needs when a CAT
     * model names the next question: the host puts it into the usage and records the id. Replacing
     * an existing usage would orphan every answer given so far.
     */
    public function test_quba_id_cannot_be_set_if_set_previously(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $adaptivequiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();

        $quba = \question_engine::make_questions_usage_by_activity(
            'mod_adaptivequiz',
            context_module::instance($adaptivequiz->cmid)
        );
        $quba->set_preferred_behaviour('deferredfeedback');
        \question_engine::save_questions_usage_by_activity($quba);

        $attempt = new attempt($adaptivequiz, $user->id);
        $attempt->get_attempt();
        $attempt->set_quba_id($quba->get_id());

        $this->expectException(\coding_exception::class);
        $this->expectExceptionMessageMatches('/already set/');

        $attempt->set_quba_id($quba->get_id());
    }

    public function test_it_fails_to_set_quba_for_an_attempt_with_an_invalid_argument(): void {
        $this->resetAfterTest(true);
        $this->setup_generator_data();

        $this->activityinstance->context = context_module::instance($this->cm->id);

        $adaptiveattempt = new attempt($this->activityinstance, $this->user->id);

        $this->expectException('coding_exception');
        $adaptiveattempt->set_quba(new stdClass());
    }

    /**
     * This function tests the accessor methods for question_usage_by_activity ($quba) property
     */
    public function test_set_get_quba(): void {
        $this->resetAfterTest(true);
        $this->setup_generator_data();

        $this->activityinstance->context = context_module::instance($this->cm->id);

        $adaptiveattempt = new attempt($this->activityinstance, $this->user->id);

        // Test a non initialized quba.
        $this->assertNull($adaptiveattempt->get_quba());

        // Test a property initializes quba.
        $mockquba = $this->getMockBuilder('question_usage_by_activity')
            ->disableOriginalConstructor()
            ->getMock();

        $adaptiveattempt->set_quba($mockquba);
        $this->assertInstanceOf('question_usage_by_activity', $adaptiveattempt->get_quba());
    }

    /**
     * This function tests whether the user's attempt has exceeded the maximum number of questions attempted.
     */
    public function test_max_questions_answered(): void {
        $this->resetAfterTest();

        $coregenerator = $this->getDataGenerator();
        /** @var \mod_adaptivequiz_generator $modgenerator */
        $modgenerator = $coregenerator->get_plugin_generator('mod_adaptivequiz');
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $coregenerator->get_plugin_generator('core_question');
        /** @var \mod_qbank_generator $qbankgenerator */
        $qbankgenerator = $coregenerator->get_plugin_generator('mod_qbank');

        $course = $coregenerator->create_course();

        $qbank = $qbankgenerator->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $qbankcontext = context_module::instance($qbankcm->id);
        $qcat = question_get_default_category($qbankcontext->id);

        $question = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);

        $startinglevel = 1;

        $questiongenerator->create_question_tag(['questionid' => $question->id, 'tag' => "adpq_$startinglevel"]);

        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id,
            'startinglevel' => $startinglevel,
            'lowestlevel' => 1,
            'highestlevel' => 10,
            'minimumquestions' => 1,
            'maximumquestions' => 3,
        ]);

        $modgenerator->create_link_with_question_bank([
            'adaptivequizid' => $adaptivequiz->id,
            'qbankid' => $qbank->id,
        ]);

        $context = context_module::instance($adaptivequiz->cmid);

        $adaptivequizforattempt = clone($adaptivequiz);
        $adaptivequizforattempt->context = $context;

        $user = $coregenerator->create_user();

        // End of setup.

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();

        $this->assertFalse($attempt->max_questions_answered());

        $uniqueid = $attempt->get_quba()->get_id();

        // These are not relevant for this test when updating an attempt.
        $difflogit = 0;
        $standarderror = 0;
        $measure = 0;

        adaptivequiz_update_attempt_data($uniqueid, $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        // This reloads the attempt.
        $attempt->get_attempt();

        $this->assertFalse($attempt->max_questions_answered());

        adaptivequiz_update_attempt_data($uniqueid, $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        $attempt->get_attempt();
        $this->assertFalse($attempt->max_questions_answered());

        adaptivequiz_update_attempt_data($uniqueid, $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        $attempt->get_attempt();
        $this->assertTrue($attempt->max_questions_answered());
    }

    /**
     * This function tests whether the user's attempt has met the minimum number of questions attempted.
     */
    public function test_min_questions_answered(): void {
        $this->resetAfterTest();

        $coregenerator = $this->getDataGenerator();
        /** @var \mod_adaptivequiz_generator $modgenerator */
        $modgenerator = $coregenerator->get_plugin_generator('mod_adaptivequiz');
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $coregenerator->get_plugin_generator('core_question');
        /** @var \mod_qbank_generator $qbankgenerator */
        $qbankgenerator = $coregenerator->get_plugin_generator('mod_qbank');

        $course = $coregenerator->create_course();

        $qbank = $qbankgenerator->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $qbankcontext = context_module::instance($qbankcm->id);
        $qcat = question_get_default_category($qbankcontext->id);

        $question = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);

        $startinglevel = 1;

        $questiongenerator->create_question_tag(['questionid' => $question->id, 'tag' => "adpq_$startinglevel"]);

        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id,
            'startinglevel' => $startinglevel,
            'lowestlevel' => 1,
            'highestlevel' => 10,
            'minimumquestions' => 2,
            'maximumquestions' => 10,
        ]);

        $modgenerator->create_link_with_question_bank([
            'adaptivequizid' => $adaptivequiz->id,
            'qbankid' => $qbank->id,
        ]);

        $context = context_module::instance($adaptivequiz->cmid);

        $adaptivequizforattempt = clone($adaptivequiz);
        $adaptivequizforattempt->context = $context;

        $user = $coregenerator->create_user();

        // End of setup.

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();

        $this->assertFalse($attempt->min_questions_answered());

        $uniqueid = $attempt->get_quba()->get_id();

        // These are not relevant for this test when updating an attempt.
        $difflogit = 0;
        $standarderror = 0;
        $measure = 0;

        adaptivequiz_update_attempt_data($uniqueid, $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        // This reloads the attempt.
        $attempt->get_attempt();

        $this->assertFalse($attempt->min_questions_answered());

        adaptivequiz_update_attempt_data($uniqueid, $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        $attempt->get_attempt();
        $this->assertFalse($attempt->min_questions_answered());

        adaptivequiz_update_attempt_data($uniqueid, $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        $attempt->get_attempt();
        $this->assertTrue($attempt->min_questions_answered());
    }

    /**
     * This function test that one value is returned or an empty array is returned
     */
    public function test_return_random_question(): void {
        $this->resetAfterTest(true);

        $dummy = new stdClass();
        $dummy->id = 220;
        $dummy->minimumquestions = 21;
        $userid = 2;

        $adaptiveattempt = new attempt($dummy, $userid);

        $result = $adaptiveattempt->return_random_question([]);
        $this->assertEquals(0, $result);

        $result = (string) $adaptiveattempt->return_random_question(
            [1 => 'quest 1', 2 => 'quest 2', 3 => 'quest 3', 4 => 'quest 4']
        );
        $this->assertMatchesRegularExpression('/[1-4]/', $result);
    }

    /**
     * This function tests the creation of a question_usage_by_activity object for an attempt
     */
    public function test_initialize_quba(): void {
        $this->resetAfterTest(true);
        $this->setup_generator_data();

        $this->activityinstance->context = context_module::instance($this->cm->id);

        $adaptiveattempt = new attempt($this->activityinstance, $this->user->id);
        $adaptiveattempt->get_attempt();
        $quba = $adaptiveattempt->initialize_quba();

        $this->assertInstanceOf('question_usage_by_activity', $quba);
    }

    /**
     * This function tests the re-using of the question_usage_by_activity object, due to an incomplete attempt
     */
    public function test_initialize_quba_with_existing_attempt_uniqueid(): void {
        $this->resetAfterTest();

        $coregenerator = $this->getDataGenerator();
        /** @var \mod_adaptivequiz_generator $modgenerator */
        $modgenerator = $coregenerator->get_plugin_generator('mod_adaptivequiz');
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $coregenerator->get_plugin_generator('core_question');
        /** @var \mod_qbank_generator $qbankgenerator */
        $qbankgenerator = $coregenerator->get_plugin_generator('mod_qbank');

        $course = $this->getDataGenerator()->create_course();

        $qbank = $qbankgenerator->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $qbankcontext = context_module::instance($qbankcm->id);
        $qcat = question_get_default_category($qbankcontext->id);

        $question = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);

        $startinglevel = 1;

        $questiongenerator->create_question_tag(['questionid' => $question->id, 'tag' => "adpq_$startinglevel"]);

        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id,
            'startinglevel' => $startinglevel,
            'lowestlevel' => 1,
            'highestlevel' => 10,
            'minimumquestions' => 2,
            'maximumquestions' => 10,
        ]);

        $modgenerator->create_link_with_question_bank([
            'adaptivequizid' => $adaptivequiz->id,
            'qbankid' => $qbank->id,
        ]);

        $context = context_module::instance($adaptivequiz->cmid);

        $adaptivequizforattempt = clone($adaptivequiz);
        $adaptivequizforattempt->context = $context;

        $user = $this->getDataGenerator()->create_user();

        // End of setup.

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();

        $uniqueid = $attempt->get_quba()->get_id();

        $adaptiveattempt = new attempt($adaptivequizforattempt, $user->id);
        $adaptiveattempt->get_attempt();
        $quba = $adaptiveattempt->initialize_quba();

        $this->assertInstanceOf('question_usage_by_activity', $quba);
        $this->assertEquals($uniqueid, $quba->get_id());
    }

    /**
     * This function tests retrieving the last question viewed by the student for a given attempt.
     */
    public function test_find_last_quest_used_by_attempt(): void {
        $this->resetAfterTest();

        $coregenerator = $this->getDataGenerator();
        /** @var \mod_adaptivequiz_generator $modgenerator */
        $modgenerator = $coregenerator->get_plugin_generator('mod_adaptivequiz');
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $coregenerator->get_plugin_generator('core_question');
        /** @var \mod_qbank_generator $qbankgenerator */
        $qbankgenerator = $coregenerator->get_plugin_generator('mod_qbank');

        $course = $coregenerator->create_course();

        $qbank = $qbankgenerator->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $qbankcontext = context_module::instance($qbankcm->id);
        $qcat = question_get_default_category($qbankcontext->id);

        $question1 = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);
        $question2 = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);

        $startinglevel = 1;

        $questiongenerator->create_question_tag(['questionid' => $question1->id, 'tag' => "adpq_$startinglevel"]);
        $questiongenerator->create_question_tag(['questionid' => $question2->id, 'tag' => "adpq_$startinglevel"]);

        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id,
            'startinglevel' => $startinglevel,
            'lowestlevel' => 1,
            'highestlevel' => 10,
            'minimumquestions' => 2,
            'maximumquestions' => 10,
        ]);

        $modgenerator->create_link_with_question_bank([
            'adaptivequizid' => $adaptivequiz->id,
            'qbankid' => $qbank->id,
        ]);

        $context = context_module::instance($adaptivequiz->cmid);

        $adaptivequizforattempt = clone($adaptivequiz);
        $adaptivequizforattempt->context = $context;

        $user = $coregenerator->create_user();

        // End of setup.

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();
        $attempt->get_attempt();
        $quba = $attempt->initialize_quba();
        $slot = $attempt->find_last_quest_used_by_attempt($quba);

        self::assertEquals(1, $slot);

        // Submit an answer to the question as the user.

        $time = time();
        $quba->process_all_actions($time, $quba->prepare_simulated_post_data([
            $slot => ['answer' => true],
        ]));
        $quba->finish_all_questions($time);
        question_engine::save_questions_usage_by_activity($quba);

        // These are not relevant for this test when updating an attempt.
        $difflogit = 0;
        $standarderror = 0;
        $measure = 0;

        adaptivequiz_update_attempt_data($quba->get_id(), $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();
        $attempt->get_attempt();
        $quba = $attempt->initialize_quba();
        $slot = $attempt->find_last_quest_used_by_attempt($quba);

        self::assertEquals(2, $slot);
    }

    public function test_it_fails_to_find_the_last_question_used_by_attempt_with_an_invalid_argument(): void {
        $this->resetAfterTest();

        $dummy = new stdClass();

        $adaptiveattempt = new attempt($dummy, 2);

        $this->expectException('coding_exception');
        $adaptiveattempt->find_last_quest_used_by_attempt($dummy);
    }

    /**
     * This function tests retrieving the last question viewed by the student for a given attempt, but using failing data
     */
    public function test_find_last_umarked_question_using_bad_data(): void {
        $this->resetAfterTest(true);

        $dummy = new stdClass();

        $adaptiveattempt = $this->getMockBuilder(attempt::class)
            ->disableOriginalConstructor()
            ->getMock();

        // Test passing an invalid object instance.
        $result = $adaptiveattempt->find_last_quest_used_by_attempt($dummy);
        $this->assertEquals(0, $result);

        // Test getting an empty slot value.
        $mockquba = $this->getMockBuilder('question_usage_by_activity')
            ->disableOriginalConstructor()
            ->getMock();

        $result = $adaptiveattempt->find_last_quest_used_by_attempt($mockquba);

        $this->assertEquals(0, $result);
    }

    /**
     * This function tests whether the user submitted an answer to the question
     */
    public function test_was_answer_submitted_to_question_with_graded_right(): void {
        $this->resetAfterTest(true);
        $dummy = new stdClass();
        $adaptiveattempt = new attempt($dummy, 1);

        $mockquba = $this->getMockBuilder('question_usage_by_activity')
            ->disableOriginalConstructor()
            ->getMock();

        $mockstate = $this->createMock('question_state_gradedright', [], [], '', false);

        $mockquba->expects($this->once())
            ->method('get_question_state')
            ->with(1)
            ->willReturn($mockstate);

        $mockquba->expects($this->never())
            ->method('get_id');

        $result = $adaptiveattempt->was_answer_submitted_to_question($mockquba, 1);
        $this->assertTrue($result);
    }

    /**
     * This function tests whether the user submitted an answer to the question
     */
    public function test_was_answer_submitted_to_question_with_graded_wrong(): void {
        $this->resetAfterTest(true);
        $dummy = new stdClass();
        $adaptiveattempt = new attempt($dummy, 1);

        $mockquba = $this->getMockBuilder('question_usage_by_activity')
            ->disableOriginalConstructor()
            ->getMock();

        $mockstate = $this->createMock('question_state_gradedwrong', [], [], '', false);

        $mockquba->expects($this->once())
            ->method('get_question_state')
            ->with(1)
            ->willReturn($mockstate);

        $mockquba->expects($this->never())
            ->method('get_id');

        $result = $adaptiveattempt->was_answer_submitted_to_question($mockquba, 1);
        $this->assertTrue($result);
    }

    /**
     * This function tests whether the user submitted an answer to the question
     */
    public function test_was_answer_submitted_to_question_with_graded_partial(): void {
        $this->resetAfterTest(true);
        $dummy = new stdClass();
        $adaptiveattempt = new attempt($dummy, 1);

        $mockquba = $this->getMockBuilder('question_usage_by_activity')
            ->disableOriginalConstructor()
            ->getMock();

        $mockstate = $this->createMock('question_state_gradedpartial', [], [], '', false);

        $mockquba->expects($this->once())
            ->method('get_question_state')
            ->with(1)
            ->willReturn($mockstate);

        $mockquba->expects($this->never())
            ->method('get_id');

        $result = $adaptiveattempt->was_answer_submitted_to_question($mockquba, 1);
        $this->assertTrue($result);
    }

    /**
     * This function tests whether the user submitted an answer to the question
     */
    public function test_was_answer_submitted_to_question_with_graded_gaveup(): void {
        $this->resetAfterTest(true);
        $dummy = new stdClass();
        $adaptiveattempt = new attempt($dummy, 1);

        $mockquba = $this->getMockBuilder('question_usage_by_activity')
            ->disableOriginalConstructor()
            ->getMock();

        $mockstate = $this->createMock('question_state_gaveup', [], [], '', false);

        $mockquba->expects($this->once())
            ->method('get_question_state')
            ->with(1)
            ->willReturn($mockstate);

        $mockquba->expects($this->never())
            ->method('get_id');

        $result = $adaptiveattempt->was_answer_submitted_to_question($mockquba, 1);
        $this->assertTrue($result);
    }

    /**
     * This function tests whether the user submitted an answer to the question
     */
    public function test_was_answer_submitted_to_question_with_graded_todo(): void {
        $this->resetAfterTest(true);
        $dummy = new stdClass();
        $adaptiveattempt = new attempt($dummy, 1);

        $mockquba = $this->getMockBuilder('question_usage_by_activity')
            ->disableOriginalConstructor()
            ->getMock();

        $mockstate = $this->createMock('question_state_todo', [], [], '', false);

        $mockquba->expects($this->once())
            ->method('get_question_state')
            ->with(1)
            ->willReturn($mockstate);

        $mockquba->expects($this->once())
            ->method('get_id')
            ->willReturn(1);

        $result = $adaptiveattempt->was_answer_submitted_to_question($mockquba, 1);
        $this->assertFalse($result);
    }

    /**
     * This function tests the accessor method for $slot
     */
    public function test_set_get_question_slot_number(): void {
        $this->resetAfterTest(true);

        $dummy = new stdClass();
        $userid = 1;
        $adaptiveattempt = new attempt($dummy, $userid);

        $adaptiveattempt->set_question_slot_number(2);
        $result = $adaptiveattempt->get_question_slot_number();

        $this->assertEquals(2, $result);
    }

    /**
     * This function tests the accessor method for $slot
     */
    public function test_set_get_question_level(): void {
        $this->resetAfterTest(true);

        $dummy = new stdClass();
        $userid = 1;
        $adaptiveattempt = new attempt($dummy, $userid);

        $adaptiveattempt->set_level(2);
        $result = $adaptiveattempt->get_level();

        $this->assertEquals(2, $result);
    }

    /**
     * This function tests results returned from get_question_mark()
     */
    public function test_get_question_mark_with_quba_return_float(): void {
        $this->resetAfterTest(true);

        // Test quba returning a mark of 1.0.
        $mockquba = $this->createMock('question_usage_by_activity', [], [], '', false);

        $mockquba->expects($this->once())
            ->method('get_question_mark')
            ->willReturn(1.0);

        $dummy = new stdClass();
        $userid = 1;
        $adaptiveattempt = new attempt($dummy, $userid);
        $result = $adaptiveattempt->get_question_mark($mockquba, 1);
        $this->assertEquals(1.0, $result);
    }

    /**
     * This function tests results returned from get_question_mark()
     */
    public function test_get_question_mark_with_quba_return_non_float(): void {
        $this->resetAfterTest(true);

        // Test quba returning a non float value.
        $mockqubatwo = $this->createMock('question_usage_by_activity', [], [], '', false);

        $mockqubatwo->expects($this->once())
            ->method('get_question_mark')
            ->willReturn(0);

        $dummy = new stdClass();
        $userid = 1;
        $adaptiveattempttwo = new attempt($dummy, $userid);
        $result = $adaptiveattempttwo->get_question_mark($mockqubatwo, 1);
        $this->assertEquals(0, $result);
    }

    /**
     * This function tests results returned from get_question_mark()
     */
    public function test_get_question_mark_with_quba_return_non_null(): void {
        $this->resetAfterTest(true);

        // Test quba returning null.
        $mockqubathree = $this->createMock('question_usage_by_activity', [], [], '', false);

        $mockqubathree->expects($this->once())
            ->method('get_question_mark')
            ->willReturn(null);

        $dummy = new stdClass();
        $userid = 1;
        $adaptiveattemptthree = new attempt($dummy, $userid);
        $result = $adaptiveattemptthree->get_question_mark($mockqubathree, 1);
        $this->assertEquals(0, $result);
    }

    /**
     * This function tests what happens when the maximum number of questions have been answered
     */
    public function test_start_attempt_max_num_of_quest_answered(): void {
        $this->resetAfterTest(true);

        $attempt = $this->createPartialMock(
            attempt::class,
            ['get_attempt', 'level_in_bounds', 'max_questions_answered']
        );
        $attempt->method('get_attempt')->willReturn(new stdClass());
        $attempt->method('level_in_bounds')->willReturn(true);
        $attempt->method('max_questions_answered')->willReturn(true);

        $this->assertFalse($attempt->start_attempt());
    }

    /**
     * This function tests what happens when a question slot number is not found, but the number of submitted answers is greater
     * than zero.
     */
    public function test_start_attempt_quest_slot_empty_quest_submit_greater_than_one(): void {
        $dummyadaptivequiz = new stdClass();
        $dummyadaptivequiz->lowestlevel = 1;
        $dummyadaptivequiz->highestlevel = 100;

        $mockattemptthree = $this
            ->getMockBuilder(attempt::class)
            ->onlyMethods(
                ['get_attempt', 'max_questions_answered', 'initialize_quba', 'find_last_quest_used_by_attempt',
                    'level_in_bounds']
            )
            ->setConstructorArgs(
                [$dummyadaptivequiz, 1]
            )
            ->getMock();

        $dummyattempt = new stdClass();
        $dummyattempt->questionsattempted = 1;

        $mockattemptthree->expects($this->once())
            ->method('get_attempt')
            ->willReturn($dummyattempt);
        $mockattemptthree->expects($this->once())
            ->method('level_in_bounds')
            ->willReturn(true);
        $mockattemptthree->expects($this->once())
            ->method('max_questions_answered')
            ->willReturn(false);
        $mockattemptthree->expects($this->once())
            ->method('initialize_quba');
        $mockattemptthree->expects($this->once())
            ->method('find_last_quest_used_by_attempt')
            ->willReturn(0);

        $this->assertFalse($mockattemptthree->start_attempt());
    }

    /**
     * This function tests the return values for level_in_bounds()
     */
    public function test_level_in_bounds(): void {
        $this->resetAfterTest(true);

        $dummy = new stdClass();
        $dummy->lowestlevel = 5;
        $dummy->highestlevel = 10;

        $userid = 1;
        $adaptiveattempt = new attempt($dummy, $userid);

        $adaptivequiz = $adaptiveattempt->get_adaptivequiz();

        $result = $adaptiveattempt->level_in_bounds(6, $adaptivequiz);

        $this->assertTrue($result);
    }

    /**
     * This function tests retrieving of question ids.
     */
    public function test_get_all_questions_in_attempt(): void {
        $this->resetAfterTest();

        $coregenerator = $this->getDataGenerator();
        /** @var \mod_adaptivequiz_generator $modgenerator */
        $modgenerator = $coregenerator->get_plugin_generator('mod_adaptivequiz');
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $coregenerator->get_plugin_generator('core_question');
        /** @var \mod_qbank_generator $qbankgenerator */
        $qbankgenerator = $coregenerator->get_plugin_generator('mod_qbank');

        $course = $coregenerator->create_course();

        $qbank = $qbankgenerator->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $qbankcontext = context_module::instance($qbankcm->id);
        $qcat = question_get_default_category($qbankcontext->id);

        $question1 = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);
        $question2 = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);

        $startinglevel = 1;

        $questiongenerator->create_question_tag(['questionid' => $question1->id, 'tag' => "adpq_$startinglevel"]);
        $questiongenerator->create_question_tag(['questionid' => $question2->id, 'tag' => "adpq_$startinglevel"]);

        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id,
            'startinglevel' => $startinglevel,
            'lowestlevel' => 1,
            'highestlevel' => 10,
            'minimumquestions' => 2,
            'maximumquestions' => 10,
        ]);

        $modgenerator->create_link_with_question_bank([
            'adaptivequizid' => $adaptivequiz->id,
            'qbankid' => $qbank->id,
        ]);

        $context = context_module::instance($adaptivequiz->cmid);

        $adaptivequizforattempt = clone($adaptivequiz);
        $adaptivequizforattempt->context = $context;

        $user = $coregenerator->create_user();

        // End of setup.

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();
        $attempt->get_attempt();
        $quba = $attempt->initialize_quba();
        $slot = $attempt->find_last_quest_used_by_attempt($quba);

        // Submit an answer to the question as the user.

        $time = time();
        $quba->process_all_actions($time, $quba->prepare_simulated_post_data([
            $slot => ['answer' => true],
        ]));
        $quba->finish_all_questions($time);
        question_engine::save_questions_usage_by_activity($quba);

        // These are not relevant for this test when updating an attempt.
        $difflogit = 0;
        $standarderror = 0;
        $measure = 0;

        adaptivequiz_update_attempt_data($quba->get_id(), $adaptivequiz->id, $user->id, $difflogit, $standarderror, $measure);

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();

        $questionidlist = $attempt->get_all_questions_in_attempt($quba->get_id());

        $this->assertEquals(2, count($questionidlist));
        $this->assertEqualsCanonicalizing([
            (string) $question1->id,
            (string) $question2->id,
        ], array_values($questionidlist));
    }

    public function test_it_can_check_if_a_user_has_a_completed_attempt_on_a_quiz(): void {
        $this->resetAfterTest();

        $coregenerator = $this->getDataGenerator();
        /** @var \mod_adaptivequiz_generator $modgenerator */
        $modgenerator = $coregenerator->get_plugin_generator('mod_adaptivequiz');
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $coregenerator->get_plugin_generator('core_question');
        /** @var \mod_qbank_generator $qbankgenerator */
        $qbankgenerator = $coregenerator->get_plugin_generator('mod_qbank');

        $course = $coregenerator->create_course();

        $qbank = $qbankgenerator->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $qbankcontext = context_module::instance($qbankcm->id);
        $qcat = question_get_default_category($qbankcontext->id);

        $question = $questiongenerator->create_question('truefalse', null, ['category' => $qcat->id]);

        $startinglevel = 1;

        $questiongenerator->create_question_tag(['questionid' => $question->id, 'tag' => "adpq_$startinglevel"]);

        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id,
            'startinglevel' => $startinglevel,
            'lowestlevel' => 1,
            'highestlevel' => 10,
            'minimumquestions' => 1,
            'maximumquestions' => 2,
        ]);

        $context = context_module::instance($adaptivequiz->cmid);

        $modgenerator->create_link_with_question_bank([
            'adaptivequizid' => $adaptivequiz->id,
            'qbankid' => $qbank->id,
        ]);

        $adaptivequizforattempt = clone($adaptivequiz);
        $adaptivequizforattempt->context = $context;

        $user = $coregenerator->create_user();

        // End of setup.

        $attempt = new attempt($adaptivequizforattempt, $user->id);
        $attempt->set_level($adaptivequiz->startinglevel);
        $attempt->start_attempt();

        $uniqueid = $attempt->get_quba()->get_id();
        adaptivequiz_complete_attempt(
            uniqueid: $uniqueid,
            adaptivequiz: $adaptivequiz,
            context: $context,
            userid: $user->id,
            standarderror: '',
            statusmessage: ''
        );

        $this->assertTrue(attempt::user_has_completed_on_quiz($adaptivequiz->id, $user->id));
    }
}
