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

/**
 * Some utility functions for the adaptive quiz activity.
 *
 * @copyright  2013 onwards Remote-Learner {@link http://www.remote-learner.ca/}
 * @copyright  2022 onwards Vitaly Potenko <potenkov@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');
require_once($CFG->dirroot . '/question/editlib.php');
require_once($CFG->dirroot . '/lib/questionlib.php');
require_once($CFG->dirroot . '/question/engine/lib.php');

use core_question\local\bank\question_edit_contexts;
use mod_adaptivequiz\event\attempt_completed;
use mod_adaptivequiz\local\attempt\attempt_state;
use mod_adaptivequiz\local\result\result_service;
use qbank_managecategories\helper as qbank_managecategories_helper;

// Default tagging used.
define('ADAPTIVEQUIZ_QUESTION_TAG', 'adpq_');

// Number of attempts to display on the reporting page.
define('ADAPTIVEQUIZ_REC_PER_PAGE', 30);
// Number of questions to display for review on the page at one time.
define('ADAPTIVEQUIZ_REV_QUEST_PER_PAGE', 10);

// Attempt stopping criteria.
// The maximum number of question, defined by the adaptive parameters was achieved.
define('ADAPTIVEQUIZ_STOPCRI_MAXQUEST', 'maxqest');
// The standard error value, defined by the adaptive parameters, was achieved.
define('ADAPTIVEQUIZ_STOPCRI_STANDERR', 'stderr');
// Unable to retrieve a question, because the user either answered all of the questions in the level or no questions were found.
define('ADAPTIVEQUIZ_STOPCRI_NOQUESTFOUND', 'noqest');
// The user achieved the maximum difficulty level defined by the adaptive parameters, unable to retrieve another question.
define('ADAPTIVEQUIZ_STOPCRI_MAXLEVEL', 'maxlevel');
// The user achieved the minimum difficulty level defined by the adaptive parameters, unable to retrieve another question.
define('ADAPTIVEQUIZ_STOPCRI_MINLEVEL', 'minlevel');

/**
 * This function returns an array of question bank categories accessible to the
 * current user in the given context
 * @param context $context A context object
 * @return array An array whose keys are the question category ids and values
 * are the name of the question category
 */
function adaptivequiz_get_question_categories(context $context) {
    if (empty($context)) {
        return array();
    }

    $options      = array();
    $qesteditctx  = new question_edit_contexts($context);
    $contexts     = $qesteditctx->having_one_edit_tab_cap('editq');
    $questioncats = qbank_managecategories_helper::question_category_options($contexts);

    if (!empty($questioncats)) {
        foreach ($questioncats as $questioncatcourse) {
            foreach ($questioncatcourse as $key => $questioncat) {
                // Key format is [question cat id, question cat context id], we need to explode it.
                $questidcontext = explode(',', $key);
                $questid = array_shift($questidcontext);
                $options[$questid] = $questioncat;
            }
        }
    }

    return $options;
}

/**
 * This function is healper method to create default
 * @param object $context A context object
 * @return mixed The default category in the course context or false
 */
function adaptivequiz_make_default_categories($context) {
    if (empty($context)) {
        return false;
    }

    // Create default question categories.
    $defaultcategoryobj = question_make_default_categories(array($context));

    return $defaultcategoryobj;
}

/**
 * This function returns an array of question categories that were
 * selected for use for the activity instance
 * @param int $instance Instance id
 * @return array an array of question category ids
 */
function adaptivequiz_get_selected_question_cateogires($instance) {
    global $DB;

    $selquestcat = array();

    if (empty($instance)) {
        return array();
    }

    $records = $DB->get_records('adaptivequiz_question', array('instance' => $instance));

    if (empty($records)) {
        return array();
    }

    foreach ($records as $record) {
        $selquestcat[] = $record->questioncategory;
    }

    return $selquestcat;
}

/**
 * This function returns a count of the user's previous attempts that have been marked
 * as completed
 * @param int $instanceid activity instance id
 * @param int $userid user id
 * @return int a count of the user's previous attempts
 */
function adaptivequiz_count_user_previous_attempts($instanceid = 0, $userid = 0) {
    global $DB;

    if (empty($instanceid) || empty($userid)) {
        return 0;
    }

    $param = array('instance' => $instanceid, 'userid' => $userid, 'attemptstate' => attempt_state::COMPLETED);
    $count = $DB->count_records('adaptivequiz_attempt', $param);

    return $count;
}

/**
 * This function determins if the user has used up all of their attempts
 * @param int $maxattempts The maximum allowed attempts, 0 denotes unlimited attempts
 * @param int $attempts The number of attempts taken thus far
 * @return bool true if the attempt is allowed, otherwise false
 */
function adaptivequiz_allowed_attempt($maxattempts = 0, $attempts = 0) {
    if (0 == $maxattempts || $maxattempts > $attempts) {
        return true;
    } else {
        return false;
    }
}

/**
 * This functions validates that the unique id belongs to a user attempt of the activity instance
 * @param int $uniqueid uniqueid value of the adaptivequiz_attempt record
 * @param int $instance instance value of the adaptivequiz_attempt record
 * @param int $userid unerid value of the adaptivequiz_attempt record
 * @return bool true if the unique is part of an attempt of the activity instance, otherwise false
 */
function adaptivequiz_uniqueid_part_of_attempt($uniqueid, $instance, $userid) {
    global $DB;

    // Host #27 (preflight 02.12.2026): an attempt whose first usage is not bound yet holds 0. No usage has that id,
    // so 0 (or a request without one) is never part of an attempt - else it matched the person's own starting attempt.
    if ((int) $uniqueid <= 0) {
        return false;
    }
    $param = array('uniqueid' => $uniqueid, 'instance' => $instance, 'userid' => $userid);
    return $DB->record_exists('adaptivequiz_attempt', $param);
}

/**
 * Returns the attempt whose result page the user may see, or throws.
 *
 * The attempt must belong to the activity of the course module - not merely to the instance id
 * the request names - and to the user. Everything the result page and its event use comes from
 * the stored row this returns, never from the request (issue #15).
 *
 * @param stdClass $cm The course module of the activity.
 * @param int $uniqueid The question usage id of the attempt, as passed to the page.
 * @param int $instance The instance id as passed to the page.
 * @param int $userid The user asking for the page.
 * @return stdClass The row of adaptivequiz_attempt.
 * @throws moodle_exception If the attempt is not this user's attempt of this activity.
 */
function adaptivequiz_result_page_attempt(stdClass $cm, int $uniqueid, int $instance, int $userid): stdClass {
    global $DB;

    $attempt = $DB->get_record('adaptivequiz_attempt', ['uniqueid' => $uniqueid]);
    if (
        !$attempt
        || $instance !== (int) $cm->instance
        || (int) $attempt->instance !== (int) $cm->instance
        || (int) $attempt->userid !== $userid
    ) {
        $url = new moodle_url('/mod/adaptivequiz/attempt.php', ['cmid' => $cm->id]);
        throw new moodle_exception('notyourattempt', 'adaptivequiz', $url);
    }

    return $attempt;
}

/**
 * This function increments the difficultysum value and the number of questions attempted for the adaptivequiz_attempt record
 * @throws dml_exception A DML specific exception
 * @param int $uniqueid uniqueid value of the adaptivequiz_attempt record
 * @param int $instance instance value of the adaptivequiz_attempt record
 * @param int $userid unerid value of the adaptivequiz_attempt record
 * @param float $level the logit of the difficulty level
 * @param float $standarderror the standard error of the user's attempt
 * @param float $measure the measure of ability for the attempt
 * @return bool true of update successful, otherwise false
 */
function adaptivequiz_update_attempt_data($uniqueid, $instance, $userid, $level, $standarderror, $measure) {
    global $DB;

    // Check if the is an infinity.
    if (is_infinite($level)) {
        return false;
    }

    $param = array('uniqueid' => $uniqueid, 'instance' => $instance, 'userid' => $userid);
    try {
        $fields = 'id,difficultysum,questionsattempted,timemodified,standarderror,measure';
        $attempt = $DB->get_record('adaptivequiz_attempt', $param, $fields, MUST_EXIST);
    } catch (dml_exception $e) {
        $debuginfo = '';

        if (!empty($e->debuginfo)) {
            $debuginfo = $e->debuginfo;
        }

        throw new moodle_exception('updateattempterror', 'adaptivequiz', '', $e->getMessage(), $debuginfo);
    }

    $attempt->difficultysum = (float) $attempt->difficultysum + (float) $level;
    $attempt->questionsattempted = (int) $attempt->questionsattempted + 1;
    $attempt->standarderror = (float) $standarderror;
    $attempt->measure = (float) $measure;
    $attempt->timemodified = time();

    $DB->update_record('adaptivequiz_attempt', $attempt);

    return true;
}

/**
 * Deletes an attempt, its answers and its grade, and tells the CAT model about it.
 *
 * One transaction with the CAT model's deletion: if the CAT model cannot delete
 * its data, the attempt stays as it was and the deletion can run again. Before, delattempt.php deleted the attempt
 * first and stopped without regrading when the CAT model had no callback.
 *
 * @package mod_adaptivequiz
 * @param stdClass $adaptivequiz The activity instance record.
 * @param stdClass $attempt The attempt to delete.
 * @param bool $personlocked the caller holds the person's locks already (lifecycle::lock_person())
 * @throws moodle_exception attemptbusy when a request of the person does not end within the lock timeout
 */
function adaptivequiz_delete_attempt(stdClass $adaptivequiz, stdClass $attempt, bool $personlocked = false): void {
    global $DB;

    // Host #27: the person's requests first (lifecycle contract, point 1) - a phase running for this attempt (an
    // answer with the CAT model's callback, a completion) ends before, none starts during the deletion.
    $locks = [];
    if (!$personlocked) {
        $locks = \mod_adaptivequiz\local\attempt\lifecycle::lock_person((int) $adaptivequiz->id, (int) $attempt->userid);
        if ($locks === null) {
            throw new moodle_exception('attemptbusy', 'adaptivequiz', '', null, 'lifecycle:busy:' . (int) $attempt->id);
        }
    }
    try {
        $transaction = $DB->start_delegated_transaction();
        try {
            // The row as it is now, held for the deletion. Already gone (a reset, a second click): nothing to delete.
            $attempt = \mod_adaptivequiz\local\attempt\lifecycle::claim_attempt(
                (int) $adaptivequiz->id,
                (int) $attempt->id
            );
            if ($attempt === null) {
                $transaction->allow_commit();
                return;
            }
            question_engine::delete_questions_usage_by_activity($attempt->uniqueid);
            // On MySQL and MariaDB the question engine deletes a usage together with its question attempts through
            // an inner join - a usage that never received a question stays behind. Removing it here leaves no orphan.
            $DB->delete_records('question_usages', ['id' => $attempt->uniqueid]);
            $DB->delete_records('adaptivequiz_attempt', ['id' => $attempt->id]);

            // Allow sub-plugins to run their code when relevant.
            if (!empty($adaptivequiz->catmodel)) {
                $component = 'adaptivequizcatmodel_' . $adaptivequiz->catmodel;
                $functions = get_plugin_list_with_function('adaptivequizcatmodel', 'post_delete_attempt_callback');
                if (array_key_exists($component, $functions)) {
                    $functions[$component]($adaptivequiz, $attempt);
                }
            }

            adaptivequiz_update_grades($adaptivequiz, $attempt->userid);
            $transaction->allow_commit();
        } catch (Throwable $e) {
            $transaction->rollback($e);
        }
    } finally {
        \mod_adaptivequiz\local\attempt\lifecycle::release($locks);
    }
}

/**
 * This function sets the complete status for an attempt.
 *
 * @param int $uniqueid
 * @param stdClass $adaptivequiz
 * @param context_module $context
 * @param int $userid
 * @param string $statusmessage
 * @param string|null $stopcode Why, as a code (issue #20); see \mod_adaptivequiz\local\attempt\stop_reason.
 */
function adaptivequiz_complete_attempt(
    int $uniqueid,
    stdClass $adaptivequiz,
    context_module $context,
    int $userid,
    string $statusmessage,
    ?string $stopcode = null
): void {
    global $DB;

    $attempt = $DB->get_record('adaptivequiz_attempt',
        ['uniqueid' => $uniqueid, 'instance' => $adaptivequiz->id, 'userid' => $userid], '*', MUST_EXIST);
    // An attempt completed already stays as it is, as with the completion by id (re-audit of 22.11.2026, issue #25):
    // called again, this overwrote the message of the end and told the CAT model, the gradebook and the log once more.
    // The callers check it before; this keeps the layer below from depending on that.
    if ($attempt->attemptstate === attempt_state::COMPLETED) {
        return;
    }
    adaptivequiz_complete_attempt_record($attempt, $adaptivequiz, $context, $userid, $statusmessage, $stopcode);
}

/**
 * Completes an attempt given by its id (issue #5).
 *
 * The same completion as any other end - time, stop code, CAT model, grades, event - for an attempt the
 * question usage cannot name: one without a question has uniqueid 0, and several of those exist side by
 * side. An attempt completed already stays as it is.
 *
 * @param int $attemptid adaptivequiz_attempt.id
 * @param stdClass $adaptivequiz
 * @param context_module $context
 * @param string $statusmessage
 * @param string|null $stopcode One of the stop_reason codes.
 * @return bool Whether the attempt was completed now.
 */
function adaptivequiz_complete_attempt_by_id(
    int $attemptid,
    stdClass $adaptivequiz,
    context_module $context,
    string $statusmessage,
    ?string $stopcode = null
): bool {
    global $DB;

    $attempt = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid, 'instance' => $adaptivequiz->id], '*', MUST_EXIST);
    if ($attempt->attemptstate === attempt_state::COMPLETED) {
        return false;
    }
    adaptivequiz_complete_attempt_record($attempt, $adaptivequiz, $context, (int) $attempt->userid, $statusmessage, $stopcode);
    return true;
}

/**
 * Completes an attempt record: the part shared by every way an attempt ends.
 *
 * @param stdClass $attempt adaptivequiz_attempt record.
 * @param stdClass $adaptivequiz
 * @param context_module $context
 * @param int $userid
 * @param string $statusmessage
 * @param string|null $stopcode
 */
function adaptivequiz_complete_attempt_record(
    stdClass $attempt,
    stdClass $adaptivequiz,
    context_module $context,
    int $userid,
    string $statusmessage,
    ?string $stopcode = null
): void {
    global $DB;

    $now = time();
    $attempt->attemptstate = attempt_state::COMPLETED;
    $attempt->attemptstopcriteria = $statusmessage;
    // The first code given stays (issue #20): a later, repeated completion does not rewrite why it ended.
    if ($stopcode !== null && $stopcode !== '' && empty($attempt->stopcode)) {
        $attempt->stopcode = $stopcode;
    }
    // Issue #5: the completion timestamp is authoritative and immutable. Set it
    // exactly once, at the transition to COMPLETED; never overwrite it on a
    // repeated completion (which keeps the whole finalisation idempotent).
    if (empty($attempt->timefinished)) {
        $attempt->timefinished = $now;
    }
    $attempt->timemodified = $now;
    $DB->update_record('adaptivequiz_attempt', $attempt);

    // Issue #5: hand the just-completed attempt to the CAT model so it can run
    // its idempotent finaliser (persist endtime/result) from the authoritative
    // status change, independently of whether the attempt-finished page is ever
    // reached. Only the attempt's own catmodel is invoked; plain attempts
    // without a catmodel are unaffected.
    if (!empty($adaptivequiz->catmodel)) {
        $catmodelcomponentname = 'adaptivequizcatmodel_' . $adaptivequiz->catmodel;
        $pluginswithfunction = get_plugin_list_with_function('adaptivequizcatmodel', 'post_complete_attempt_callback');
        if (array_key_exists($catmodelcomponentname, $pluginswithfunction)) {
            $functionname = $pluginswithfunction[$catmodelcomponentname];
            $functionname($adaptivequiz, $context, $userid, $attempt);
        }
    }

    // The result as the engine reports it now, kept with the attempt: the gradebook and the
    // completion rules read this snapshot and nothing else (issue #14).
    result_service::snapshot($adaptivequiz, $attempt);

    adaptivequiz_update_grades($adaptivequiz, $userid);

    $event = attempt_completed::create([
        'objectid' => $attempt->id,
        'context' => $context,
        'userid' => $userid
    ]);
    // The attempt as it stands now: completed, with the result the CAT model has written. The
    // snapshot used to be cloned before the change of state, so the event described an attempt
    // that was not yet completed (issue #121).
    $attemptrecordsnapshot = $DB->get_record('adaptivequiz_attempt', ['id' => $attempt->id]);
    $event->add_record_snapshot('adaptivequiz_attempt', $attemptrecordsnapshot);
    $event->add_record_snapshot('adaptivequiz', $adaptivequiz);
    $event->trigger();
}

/**
 * This function checks whether the minimum number of attmepts have been achieved for an attempt
 * @param int $uniqueid uniqueid value of the adaptivequiz_attempt record
 * @param int $instance instance value of the adaptivequiz_attempt record
 * @param int $userid unerid value of the adaptivequiz_attempt record
 * @return bool true of record exists, otherwise false
 */
function adaptivequiz_min_attempts_reached($uniqueid, $instance, $userid) {
    global $DB;

    $sql = "SELECT adpq.id
             FROM {adaptivequiz} adpq
             JOIN {adaptivequiz_attempt} adpqa ON adpq.id = adpqa.instance
            WHERE adpqa.uniqueid = :uniqueid
                  AND adpqa.instance = :instance
                  AND adpqa.userid = :userid
                  AND adpq.minimumquestions <= adpqa.questionsattempted
         ORDER BY adpq.id ASC";

    $param = array('uniqueid' => $uniqueid, 'instance' => $instance, 'userid' => $userid);
    $exists = $DB->record_exists_sql($sql, $param);

    return $exists;
}

/**
 * This checks if the session property, needed to beging an attempt with a password, has been initialized
 * @param int $instance the activity instance id
 * @return bool true
 */
function adaptivequiz_user_entered_password($instance) {
    global $SESSION;

    $conditions = isset($SESSION->passwordcheckedadpq) && is_array($SESSION->passwordcheckedadpq) &&
            array_key_exists($instance, $SESSION->passwordcheckedadpq) && true === $SESSION->passwordcheckedadpq[$instance];
    return $conditions;
}

/**
 * Given a list of tags on a question, answer the question's difficulty.
 *
 * @param array $tags the tags on a question.
 * @return int|null the difficulty level or null if unknown.
 */
function adaptivequiz_get_difficulty_from_tags(array $tags) {
    foreach ($tags as $tag) {
        if (preg_match('/^'.ADAPTIVEQUIZ_QUESTION_TAG.'([0-9]+)$/', $tag, $matches)) {
            return (int) $matches[1];
        }
    }
    return null;
}


/**
 * @return array int => lang string the options for calculating the quiz grade
 *      from the individual attempt grades.
 */
function adaptivequiz_get_grading_options() {
    return array(
        ADAPTIVEQUIZ_GRADEHIGHEST => get_string('gradehighest', 'adaptivequiz'),
        ADAPTIVEQUIZ_ATTEMPTFIRST => get_string('attemptfirst', 'adaptivequiz'),
        ADAPTIVEQUIZ_ATTEMPTLAST  => get_string('attemptlast', 'adaptivequiz')
    );
}

/**
 * Return grade for given user or all users.
 *
 * The grade is the percentage of the result snapshot (issue #14): 0-100, taken only from attempts
 * with a valid result. A user whose completed attempts have no valid result gets null - never 0,
 * which would read as a measured result at the bottom of the range. First and last refer to the
 * valid attempts in the order they were finished; highest compares percentages.
 *
 * @param stdClass $adaptivequiz The adaptivequiz
 * @param int $userid optional user id, 0 means all users
 * @return array Grade objects with userid and rawgrade, keyed by user id.
 */
function adaptivequiz_get_user_grades($adaptivequiz, $userid = 0) {
    global $DB;

    $params = [
        'instance' => $adaptivequiz->id,
        'attemptstate' => attempt_state::COMPLETED,
    ];
    $userwhere = '';
    if ($userid) {
        $params['userid'] = $userid;
        $userwhere = 'AND userid = :userid';
    }
    $records = $DB->get_records_select(
        'adaptivequiz_attempt',
        "instance = :instance AND attemptstate = :attemptstate $userwhere",
        $params,
        'id',
        'id, userid, resultvalid, resultpercent, timefinished, timemodified'
    );

    $grades = [];
    $chosen = [];
    foreach ($records as $attempt) {
        $grades[$attempt->userid] ??= (object) ['userid' => (int) $attempt->userid, 'rawgrade' => null];

        if (empty($attempt->resultvalid) || $attempt->resultpercent === null) {
            continue;
        }
        $attempt->percent = (float) $attempt->resultpercent;
        $attempt->finished = (int) ($attempt->timefinished ?: $attempt->timemodified);

        $current = $chosen[$attempt->userid] ?? null;
        if ($current === null || adaptivequiz_attempt_counts_before($adaptivequiz, $attempt, $current)) {
            $chosen[$attempt->userid] = $attempt;
            $grades[$attempt->userid]->rawgrade = $attempt->percent;
        }
    }
    return $grades;
}

/**
 * Whether one valid attempt replaces another as the one that is graded.
 *
 * @param stdClass $adaptivequiz The instance, for its grading method.
 * @param stdClass $candidate Attempt with percent and finished.
 * @param stdClass $current Attempt with percent and finished.
 * @return bool
 */
function adaptivequiz_attempt_counts_before(stdClass $adaptivequiz, stdClass $candidate, stdClass $current): bool {
    $order = [$candidate->finished, $candidate->id] <=> [$current->finished, $current->id];
    if ($adaptivequiz->grademethod == ADAPTIVEQUIZ_ATTEMPTFIRST) {
        return $order < 0;
    }
    if ($adaptivequiz->grademethod == ADAPTIVEQUIZ_ATTEMPTLAST) {
        return $order > 0;
    }
    // Highest: the better percentage; of two equal ones, the earlier attempt.
    return $candidate->percent > $current->percent || ($candidate->percent == $current->percent && $order < 0);
}

/**
 * The activity's own attempt feedback as HTML for the page (issue #21): cleaned unless a trusted author wrote it.
 *
 * @param stdClass $adaptivequiz The activity record.
 * @param context $context Its module context.
 * @return string Empty when the activity has no feedback.
 */
function adaptivequiz_format_attempt_feedback(stdClass $adaptivequiz, context $context): string {
    if (trim((string) ($adaptivequiz->attemptfeedback ?? '')) === '') {
        return '';
    }
    return \mod_adaptivequiz\local\feedback\feedback_trust::format(
        $adaptivequiz->attemptfeedback,
        (int) $adaptivequiz->attemptfeedbackformat,
        !empty($adaptivequiz->attemptfeedbacktrusted),
        $context
    );
}
