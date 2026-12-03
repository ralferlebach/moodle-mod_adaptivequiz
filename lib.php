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
 * Plugin's system and internal functions.
 *
 * @package    mod_adaptivequiz
 * @copyright  2013 Remote-Learner {@link http://www.remote-learner.ca/}
 * @copyright  2022 onwards Vitaly Potenko <potenkov@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_adaptivequiz\local\catmodel\catmodel_resolver;
use mod_adaptivequiz\local\catmodel\instance\catmodel_add_instance_handler;
use mod_adaptivequiz\local\catmodel\instance\catmodel_delete_instance_handler;
use mod_adaptivequiz\local\catmodel\instance\catmodel_update_instance_handler;
use mod_adaptivequiz\local\result\result_service;

require_once($CFG->dirroot . '/question/engine/lib.php');

use mod_adaptivequiz\local\attempt\attempt_state;

/**
 * Option controlling what options are offered on the quiz settings form.
 */
define('ADAPTIVEQUIZMAXATTEMPT', 10);
define('ADAPTIVEQUIZNAME', 'adaptivequiz');

/**
 * Options determining how the grades from individual attempts are combined to give
 * the overall grade for a user
 */
define('ADAPTIVEQUIZ_GRADEHIGHEST', '1');
define('ADAPTIVEQUIZ_ATTEMPTFIRST', '3');
define('ADAPTIVEQUIZ_ATTEMPTLAST', '4');

/**
 * Returns the information on whether the module supports a feature
 *
 * @see plugin_supports() in lib/moodlelib.php
 * @param string $feature FEATURE_xx constant for requested feature
 * @return mixed true if the feature is supported, null if unknown
 */
function adaptivequiz_supports($feature) {
    switch ($feature) {
        case FEATURE_GROUPS:
            return true;
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_SHOW_DESCRIPTION:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return true;
        case FEATURE_USES_QUESTIONS:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ASSESSMENT;
        case FEATURE_COMPLETION_HAS_RULES:
            return true;
        default:
            return null;
    }
}

/**
 * Saves a new instance of the adaptivequiz into the database.
 *
 * Given an object containing all the necessary data (defined by the form in mod_form.php), this function will create
 * a new instance and return the id number of the new instance.
 *
 * @param stdClass $adaptivequiz An object from the form in mod_form.php.
 * @param mod_adaptivequiz_mod_form|null $mform
 * @return int The id of the newly inserted adaptivequiz record.
 */
function adaptivequiz_add_instance(stdClass $adaptivequiz, ?mod_adaptivequiz_mod_form $mform = null) {
    global $DB;

    $context = context_module::instance($adaptivequiz->coursemodule);

    $time = time();
    $adaptivequiz->timecreated = $time;
    $adaptivequiz->timemodified = $time;

    // The activity form always submits these, everything that creates an instance
    // programmatically usually does not. All of them are NOT NULL in the database (issue #9),
    // and a char column cannot carry an empty string as a default in XMLDB.
    $adaptivequiz->attemptfeedbackenable = empty($adaptivequiz->attemptfeedbackenable) ? 0 : 1;
    $adaptivequiz->password = $adaptivequiz->password ?? '';

    $attemptfeedbacktext = '';
    $attemptfeedbackformat = FORMAT_MOODLE;
    if ($adaptivequiz->attemptfeedbackenable && isset($adaptivequiz->attemptfeedbackeditor)) {
        $attemptfeedbacktext = $adaptivequiz->attemptfeedbackeditor['text'];
        if (isset($adaptivequiz->attemptfeedbackeditor['itemid'])) {
            $attemptfeedbacktext = file_save_draft_area_files(
                $adaptivequiz->attemptfeedbackeditor['itemid'],
                $context->id,
                'mod_adaptivequiz',
                'attemptfeedback',
                0,
                ['subdirs' => true],
                $adaptivequiz->attemptfeedbackeditor['text']
            );
        }

        $attemptfeedbackformat = $adaptivequiz->attemptfeedbackeditor['format'];
    }
    $adaptivequiz->attemptfeedback = $attemptfeedbacktext;
    $adaptivequiz->attemptfeedbackformat = $attemptfeedbackformat;
    // Issue #21: who may store scripts is decided here, not by the request.
    \mod_adaptivequiz\local\feedback\feedback_trust::apply_on_save($adaptivequiz, $context);

    $instance = $DB->insert_record('adaptivequiz', $adaptivequiz);

    if (empty($instance) && is_int($instance)) {
        return $instance;
    }
    $adaptivequiz->id = $instance;

    $handler = catmodel_resolver::handler($adaptivequiz->catmodel ?? null, catmodel_add_instance_handler::class);
    if ($handler !== null) {
        $handler->add_instance_callback($adaptivequiz, $mform);
    }

    // Update related grade item.
    adaptivequiz_grade_item_update($adaptivequiz);

    return $instance;
}

/**
 * Updates fields related to item administration settings.
 *
 * @param stdClass $adaptivequiz An instance of the 'adaptivequiz' activity.
 */
function adaptivequiz_update_item_administration_params(stdClass $adaptivequiz): void {
    global $DB;

    // Clean up the passed data to contain only what's related to the function's scope.
    $settings = ['highestlevel', 'lowestlevel', 'startinglevel',
        'minimumquestions', 'maximumquestions', 'standarderror'];

    foreach ($adaptivequiz as $field => $unused) {
        if ($field == 'id') {
            continue;
        }

        if (!in_array($field, $settings)) {
            unset($adaptivequiz->{$field});
        }
    }

    $DB->update_record('adaptivequiz', $adaptivequiz);
}

/**
 * This function creates question category association record(s).
 *
 * @deprecated Since version 2.6.0.
 * @param int $instance Activity instance id.
 * @param stdClass $adaptivequiz An object from the form in mod_form.php.
 */
function adaptivequiz_add_questcat_association(int $instance, stdClass $adaptivequiz): void {
    global $DB;

    if (0 != $instance && !empty($adaptivequiz->questionpool)) {
        $qtag = new stdClass();
        $qtag->instance = $instance;

        foreach ($adaptivequiz->questionpool as $questioncatid) {
            $qtag->questioncategory = $questioncatid;
            $DB->insert_record('adaptivequiz_question', $qtag);
        }
    }
}

/**
 * This function updates the question category association records.
 *
 * @param int $instance Activity instance id.
 * @param stdClass $adaptivequiz An object from the form in mod_form.php.
 */
function adaptivequiz_update_questcat_association(int $instance, stdClass $adaptivequiz): void {
    global $DB;

    // Remove old references.
    if (!empty($instance)) {
        $DB->delete_records('adaptivequiz_question', ['instance' => $instance]);
    }

    // Insert new references.
    adaptivequiz_add_questcat_association($instance, $adaptivequiz);
}

/**
 * Updates an instance of the adaptivequiz in the database.
 *
 * Given an object containing all the necessary data (defined by the form in mod_form.php), this function will update
 * an existing instance with new data.
 *
 * @param stdClass $adaptivequiz An object from the form in mod_form.php.
 * @param mod_adaptivequiz_mod_form|null $mform
 * @return bool
 */
function adaptivequiz_update_instance(stdClass $adaptivequiz, ?mod_adaptivequiz_mod_form $mform = null) {
    global $DB;

    $context = context_module::instance($adaptivequiz->coursemodule);

    $adaptivequiz->timemodified = time();
    $adaptivequiz->id = $adaptivequiz->instance;

    // Get the current value, so we can see what changed.
    $oldquiz = $DB->get_record('adaptivequiz', ['id' => $adaptivequiz->instance]);

    // See adaptivequiz_add_instance(): the fields are optional outside the activity form.
    $adaptivequiz->attemptfeedbackenable = empty($adaptivequiz->attemptfeedbackenable) ? 0 : 1;

    if ($adaptivequiz->attemptfeedbackenable && isset($adaptivequiz->attemptfeedbackeditor)) {
        $attemptfeedbacktext = $adaptivequiz->attemptfeedbackeditor['text'];
        if (isset($adaptivequiz->attemptfeedbackeditor['itemid'])) {
            $attemptfeedbacktext = file_save_draft_area_files(
                $adaptivequiz->attemptfeedbackeditor['itemid'],
                $context->id,
                'mod_adaptivequiz',
                'attemptfeedback',
                0,
                ['subdirs' => true],
                $adaptivequiz->attemptfeedbackeditor['text']
            );
        }

        $adaptivequiz->attemptfeedback = $attemptfeedbacktext;
        $adaptivequiz->attemptfeedbackformat = $adaptivequiz->attemptfeedbackeditor['format'];
    }
    // Issue #21: who may store scripts is decided here, not by the request. A save that does not touch
    // the feedback keeps text and mark as stored.
    if (property_exists($adaptivequiz, 'attemptfeedback')) {
        \mod_adaptivequiz\local\feedback\feedback_trust::apply_on_save($adaptivequiz, $context, $oldquiz);
    } else {
        unset($adaptivequiz->attemptfeedbacktrusted);
    }

    $instanceid = $DB->update_record('adaptivequiz', $adaptivequiz);

    $handler = catmodel_resolver::handler($adaptivequiz->catmodel ?? null, catmodel_update_instance_handler::class);
    if ($handler !== null) {
        $handler->update_instance_callback($adaptivequiz, $mform);
    }

    // Save question tag association data.
    adaptivequiz_update_questcat_association($adaptivequiz->id, $adaptivequiz);

    // Update related grade item. The grading method is optional outside the activity form; an
    // update that does not mention it keeps the stored one.
    $adaptivequiz->grademethod = $adaptivequiz->grademethod ?? $oldquiz->grademethod;

    if ($oldquiz->grademethod != $adaptivequiz->grademethod) {
        adaptivequiz_update_grades($adaptivequiz);
    } else {
        adaptivequiz_grade_item_update($adaptivequiz);
    }

    // The attempts that already exist follow the settings just saved - switching grading on, another
    // grading method, other result settings - in a background task: the grades are rebuilt from the
    // result snapshots, missing snapshots are taken. Without it they stayed as they were until someone
    // ran cli/regrade_results.php.
    // Issue #25: unless the activity keeps its existing grades. Then nothing is computed again - neither
    // snapshots nor gradebook; cli/regrade_results.php --relink does it on request, with a preview. A changed
    // grading setting (on/off, link function, pass score, steepness) computes every grade again from its score.
    $keepgrades = !empty($adaptivequiz->keepgrades ?? $oldquiz->keepgrades ?? 0);
    $completed = $DB->record_exists('adaptivequiz_attempt', ['instance' => $adaptivequiz->id, 'attemptstate' => 'complete']);
    if (!$keepgrades && $completed) {
        $relink = false;
        foreach (['gradingmode', 'linkfunction', 'linksteepness', 'passscore'] as $field) {
            $changed = (string) ($adaptivequiz->$field ?? '') !== (string) ($oldquiz->$field ?? '');
            if (property_exists($adaptivequiz, $field) && $changed) {
                $relink = true;
            }
        }
        \mod_adaptivequiz\task\regrade_activity::queue((int) $adaptivequiz->id, $relink);
    }

    return $instanceid;
}

/**
 * Removes an instance of the adaptivequiz from the database
 *
 * Given an ID of an instance of this module,
 * this function will permanently delete the instance
 * and any data that depends on it.
 *
 * @param int $id Id of the module instance
 * @return boolean Success/Failure
 */
function adaptivequiz_delete_instance($id) {
    global $DB;

    $adaptivequiz = $DB->get_record('adaptivequiz', ['id' => $id]);
    if (!$adaptivequiz) {
        return false;
    }

    // One transaction with the CAT model's deletion: if the CAT model cannot
    // delete its data, nothing is deleted and the deletion can run again.
    $transaction = $DB->start_delegated_transaction();
    try {
        adaptivequiz_delete_instance_data($adaptivequiz);
        $transaction->allow_commit();
    } catch (Throwable $e) {
        $transaction->rollback($e);
    }
    return true;
}

/**
 * The deletion of an activity, inside the transaction of adaptivequiz_delete_instance().
 *
 * @param stdClass $adaptivequiz The instance record.
 */
function adaptivequiz_delete_instance_data(stdClass $adaptivequiz): void {
    global $DB;
    $id = $adaptivequiz->id;

    // Host #27: the requests of everyone with an attempt end first (lifecycle contract, point 1) - no CAT write, no
    // counter and no grade runs for an attempt while it is removed. Then the activity is held exclusively: no start and
    // no write of a usage runs in it while it is deleted. Busy beyond the lock timeout: nothing is deleted, the deletion
    // can run again.
    // Re-audit 02.12.2026: the people are read again once the activity is held - a person who started after the first
    // read has an attempt now (a start commits before the claim returns) and a phase of theirs may still run. Their
    // locks are tried without waiting (no Moodle lock is waited for under a database lock; their phase may wait for the
    // activity row held here): busy, nothing is deleted. The people's locks are released once the activity is held: a
    // phase that starts after it waits in lifecycle::admit() until the deletion is visible - also when an outer
    // transaction of Moodle holds it - and finds the activity gone before it writes anything.
    $lifecycle = \mod_adaptivequiz\local\attempt\lifecycle::class;
    $people = array_map('intval', $DB->get_fieldset_select('adaptivequiz_attempt', 'DISTINCT userid', 'instance = ?', [$id]));
    sort($people);
    $lifecycle::checkpoint('delete:people');
    $locks = [];
    try {
        foreach ($people as $userid) {
            $personlocks = $lifecycle::lock_person((int) $id, $userid);
            if ($personlocks === null) {
                throw new moodle_exception('attemptbusy', 'adaptivequiz', '', null, 'lifecycle:busy:activity:' . (int) $id);
            }
            $locks = array_merge($locks, $personlocks);
        }
        $lifecycle::claim_activity((int) $id);
        $lifecycle::checkpoint('delete:claimed');
        $now = array_map('intval', $DB->get_fieldset_select('adaptivequiz_attempt', 'DISTINCT userid', 'instance = ?', [$id]));
        $newcomers = array_diff($now, $people);
        sort($newcomers);
        foreach ($newcomers as $userid) {
            $personlocks = $lifecycle::lock_person((int) $id, $userid, 0);
            if ($personlocks === null) {
                throw new moodle_exception('attemptbusy', 'adaptivequiz', '', null, 'lifecycle:busy:activity:' . (int) $id);
            }
            $locks = array_merge($locks, $personlocks);
        }
    } finally {
        $lifecycle::release($locks);
    }
    $lifecycle::checkpoint('delete:held');

    $handler = catmodel_resolver::handler($adaptivequiz->catmodel ?? null, catmodel_delete_instance_handler::class);
    if ($handler !== null) {
        $handler->delete_instance_callback($adaptivequiz);
    }

    // Remove the attempts with their question usages (host #27): each row with its own usage, by the rows read. The
    // activity is held exclusively first (lifecycle contract): starts and writes running have committed and are read
    // here, new ones wait and then find the activity gone. One read is complete.
    $attempts = $DB->get_records('adaptivequiz_attempt', ['instance' => $id]);
    foreach ($attempts as $attempt) {
        question_engine::delete_questions_usage_by_activity($attempt->uniqueid);
        // On MySQL and MariaDB a usage without question attempts stays behind (see adaptivequiz_delete_attempt()).
        $DB->delete_records('question_usages', ['id' => $attempt->uniqueid]);
    }
    if ($attempts) {
        $DB->delete_records_list('adaptivequiz_attempt', 'id', array_keys($attempts));
    }

    // Remove association table data.
    if ($DB->record_exists('adaptivequiz_question', ['instance' => $id])) {
        $DB->delete_records('adaptivequiz_question', ['instance' => $id]);
    }

    // Delete the grade item while the activity still exists: grade_item::delete() looks up the activity's context and,
    // with an outdated course cache, would no longer find it ("The instance of this module does not exist").
    adaptivequiz_grade_item_delete($adaptivequiz);

    // Delete the quiz record itself.
    $DB->delete_records('adaptivequiz', ['id' => $id]);
}

/**
 * Returns a small object with summary information about what a
 * user has done with a given particular instance of this module
 * Used for user activity reports.
 * $return->time = the time they did it
 * $return->info = a short text description
 *
 * @param mixed $course Course.
 * @param mixed $user User.
 * @param mixed $mod Mod.
 * @param mixed $adaptivequiz Adaptivequiz.
 * @return stdClass|null
 */
function adaptivequiz_user_outline($course, $user, $mod, $adaptivequiz) {
    $return = new stdClass();
    $return->time = 0;
    $return->info = '';
    return $return;
}

/**
 * Prints a detailed representation of what a user has done with
 * a given particular instance of this module, for user activity reports.
 *
 * @param stdClass $course the current course record
 * @param stdClass $user the record of the user we are generating report for
 * @param cm_info $mod course module info
 * @param stdClass $adaptivequiz the module instance record
 * @return void, is supposed to echp directly
 */
function adaptivequiz_user_complete($course, $user, $mod, $adaptivequiz) {
}

/**
 * Given a course and a time, this module should find recent activity
 * that has occurred in adaptivequiz activities and print it out.
 * Return true if there was output, or false is there was none.
 *
 * @param mixed $course Course.
 * @param mixed $viewfullnames Viewfullnames.
 * @param mixed $timestart Timestart.
 * @return boolean
 */
function adaptivequiz_print_recent_activity($course, $viewfullnames, $timestart) {
    return false;  // True if anything was printed, otherwise false.
}

/**
 * Prepares the recent activity data
 *
 * This callback function is supposed to populate the passed array with
 * custom activity records. These records are then rendered into HTML via
 * {@see adaptivequiz_print_recent_mod_activity}.
 *
 * @param array $activities sequentially indexed array of objects with the 'cmid' property
 * @param int $index the index in the $activities to use for the next record
 * @param int $timestart append activity since this time
 * @param int $courseid the id of the course we produce the report for
 * @param int $cmid course module id
 * @param int $userid check for a particular user's activity only, defaults to 0 (all users)
 * @param int $groupid check for a particular group's activity only, defaults to 0 (all groups)
 * @return void adds items into $activities and increases $index
 */
function adaptivequiz_get_recent_mod_activity(&$activities, &$index, $timestart, $courseid, $cmid, $userid = 0, $groupid = 0) {
    global $COURSE, $DB, $USER;

    if ($COURSE->id == $courseid) {
        $course = $COURSE;
    } else {
        $course = $DB->get_record('course', ['id' => $courseid]);
    }

    $modinfo = get_fast_modinfo($course);

    $cm = $modinfo->cms[$cmid];
    $adaptivequiz = $DB->get_record('adaptivequiz', ['id' => $cm->instance]);

    if ($userid) {
        $userselect = "AND u.id = :userid";
        $params['userid'] = $userid;
    } else {
        $userselect = '';
    }

    if ($groupid) {
        $groupselect = 'AND gm.groupid = :groupid';
        $groupjoin   = 'JOIN {groups_members} gm ON  gm.userid=u.id';
        $params['groupid'] = $groupid;
    } else {
        $groupselect = '';
        $groupjoin   = '';
    }

    $params['timestart'] = $timestart;
    $params['instance'] = $adaptivequiz->id;

    $sql = "SELECT aa.*, u.firstname, u.lastname, u.email, u.picture, u.imagealt
              FROM {adaptivequiz_attempt} aa
                   JOIN {user} u ON u.id = aa.userid
                   $groupjoin
             WHERE aa.timemodified > :timestart
                   AND aa.instance = :instance
                   $userselect
                   $groupselect
          ORDER BY aa.timemodified ASC";
    $rs = $DB->get_recordset_sql($sql, $params);

    // Check if recordset contains records.
    if (!$rs->valid()) {
        return;
    }

    $context         = context_module::instance($cm->id);
    $accessallgroups = has_capability('moodle/site:accessallgroups', $context);
    $viewfullnames   = has_capability('moodle/site:viewfullnames', $context);
    $viewreport      = has_capability('mod/adaptivequiz:viewreport', $context);
    $groupmode       = groups_get_activity_groupmode($cm, $course);

    if (is_null($modinfo->groups)) {
        // Load all my groups and cache it in modinfo.
        $modinfo->groups = groups_get_user_groups($course->id);
    }

    $usersgroups = null;
    $aname = format_string($cm->name, true);

    foreach ($rs as $attempt) {
        if ($attempt->userid != $USER->id) {
            if (!$viewreport) {
                // View report permission required to view activity other user attempts.
                continue;
            }

            if ($groupmode == SEPARATEGROUPS && !$accessallgroups) {
                if (is_null($usersgroups)) {
                    $usersgroups = groups_get_all_groups($course->id, $attempt->userid, $cm->groupingid);
                    if (is_array($usersgroups)) {
                        $usersgroups = array_keys($usersgroups);
                    } else {
                        $usersgroups = [];
                    }
                }
                if (!array_intersect($usersgroups, $modinfo->groups[$cm->id])) {
                    continue;
                }
            }
        }

        $tmpactivity = new stdClass();
        $tmpactivity->content = new stdClass();
        $tmpactivity->user = new stdClass();

        $tmpactivity->type       = 'adaptivequiz';
        $tmpactivity->cmid       = $cm->id;
        $tmpactivity->name       = $aname;
        $tmpactivity->sectionnum = $cm->sectionnum;
        $tmpactivity->timestamp  = $attempt->timemodified;

        $tmpactivity->content->attemptid = $attempt->id;
        $tmpactivity->content->attemptstate = get_string('recent' . $attempt->attemptstate, 'adaptivequiz');
        $tmpactivity->content->questionsattempted = $attempt->questionsattempted;

        $tmpactivity->user->id        = $attempt->userid;
        $tmpactivity->user->firstname = $attempt->firstname;
        $tmpactivity->user->lastname  = $attempt->lastname;
        $tmpactivity->user->picture   = $attempt->picture;
        $tmpactivity->user->imagealt  = $attempt->imagealt;
        $tmpactivity->user->email     = $attempt->email;

        $activities[$index++] = $tmpactivity;
    }

    $rs->close();

    return;
}

/**
 * Prints single activity item prepared by {@see adaptivequiz_get_recent_mod_activity()}
 * @param stdClass $activity an object whose properties come from {@see adaptivequiz_get_recent_mod_activity()}
 * @param int $courseid the id of the course we produce the report for
 * @param bool $detail set to true to show more detail for the recent activity
 * @param array $modnames an array of module names
 * @param bool $viewfullnames true if the user has the capability to view full names
 * @param bool $return set to true to return output, else false to echo the output
 * @return string|void HTML markup
 */
function adaptivequiz_print_recent_mod_activity($activity, $courseid, $detail, $modnames, $viewfullnames, $return = false) {
    global $CFG, $OUTPUT;

    $output = '';
    $cols = '';
    $contect = '';

    // Define table.
    $attr = ['border' => '0', 'cellpadding' => '3', 'cellspacing' => '0', 'class' => 'adaptivequiz-recent'];
    $output .= html_writer::start_tag('table', $attr);

    // Define table columns.
    $attr = ['class' => 'userpicture', 'valign' => 'top'];
    $content = $OUTPUT->user_picture($activity->user, ['courseid' => $courseid]);
    $cols .= html_writer::tag('td', $content, $attr);

    $content = '';

    if ($detail) {
        $modname = $modnames[$activity->type];
        // Start div.
        $attr = ['class' => 'title'];
        $content .= html_writer::start_tag('div', $attr);
        // Create img markup.
        $attr = ['src' => $OUTPUT->image_url('icon', $activity->type), 'class' => 'icon', 'alt' => $modname];
        $content .= html_writer::empty_tag('img', $attr);
        // Create anchor markup.
        $attr = ['href' => "{$CFG->wwwroot}/mod/adaptivequiz/view.php?id={$activity->cmid}",
            'class' => 'icon', 'alt' => $modname];
        $content .= html_writer::tag('a', $activity->name, $attr);
        // End div.
        $content .= html_writer::end_tag('div');
    }

    // Create div with the state of the attempt.
    $attr = ['class' => 'attemptstate'];
    $string = get_string('recentattemptstate', 'adaptivequiz');
    $content .= html_writer::tag('div', $string . '&nbsp;' . $activity->content->attemptstate, $attr);
    // Create div with the number of questions attempted.
    $attr = ['class' => 'questionsattempted'];
    $string = get_string('recentactquestionsattempted', 'adaptivequiz', $activity->content->questionsattempted);
    $content .= html_writer::tag('div', $string, $attr);

    // Start div.
    $attr = ['class' => 'user'];
    $content .= html_writer::start_tag('div', $attr);
    // Create anchor for link to user's profile. A moodle_url: html_writer escapes it once - the string
    // with "&amp;" in it was escaped a second time.
    $attr = ['href' => new moodle_url('/user/view.php', ['id' => $activity->user->id, 'course' => $courseid])];
    $fullname = fullname($activity->user, $viewfullnames);
    $content .= html_writer::tag('a', $fullname, $attr);

    // Add timestamp.
    $content .= '&nbsp' . userdate($activity->timestamp);
    // End div.
    $content .= html_writer::end_tag('div');
    // Add all of the data for the columns to the table row.
    $cols .= html_writer::tag('td', $content);
    $output .= html_writer::tag('tr', $cols);
    // End table.
    $output .= html_writer::end_tag('table');

    if (!empty($return)) {
        // The return statemtn is not required, but it here so that this function can be PHPUnit testsed.
        return $output;
    } else {
        // Echo output to the page.
        echo $output;
    }
}

/**
 * Function to be run periodically according to the moodle cron
 * This function searches for things that need to be done, such
 * as sending out mail, toggling flags etc ...
 *
 * @return boolean
 **/
function adaptivequiz_cron() {
    return false;
}

/**
 * Returns all other caps used in the module
 *
 * Beispiel: return ['moodle/site:accessallgroups'];
 * @return array
 */
function adaptivequiz_get_extra_capabilities() {
    return [];
}

/**
 * Extends the global navigation tree by adding adaptivequiz nodes if there is a relevant content
 * This can be called by an AJAX request so do not rely on $PAGE as it might not be set up properly.
 *
 * @param navigation_node $navref An object representing the navigation tree node of the adaptivequiz module instance
 * @param stdclass $course Course.
 * @param stdclass $module Module.
 * @param cm_info $cm Cm.
 */
function adaptivequiz_extend_navigation(navigation_node $navref, stdclass $course, stdclass $module, cm_info $cm) {
}

/**
 * A system callback, allows to add custom nodes to the settings navigation.
 *
 * @param settings_navigation $settingsnav
 * @param navigation_node $adaptivequiznode
 */
function adaptivequiz_extend_settings_navigation(settings_navigation $settingsnav, navigation_node $adaptivequiznode): void {
    global $DB;

    if (!has_capability('mod/adaptivequiz:viewreport', $settingsnav->get_page()->cm->context)) {
        return;
    }

    $cmid = $settingsnav->get_page()->cm->id;

    $node = navigation_node::create(
        get_string('itembankbtn', 'adaptivequiz'),
        new moodle_url('/mod/adaptivequiz/itembank.php', ['id' => $cmid]),
        navigation_node::TYPE_SETTING,
        null,
        'mod_adaptivequiz_item_bank',
        new pix_icon('i/report', '')
    );

    $adaptivequiznode->add_node($node);

    // The question analysis reports on the built-in algorithm. An instance driven by a CAT model
    // produces its numbers elsewhere, so the link would show figures that do not belong to it.
    $instance = $DB->get_record('adaptivequiz', ['id' => $settingsnav->get_page()->cm->instance], 'id, catmodel');
    if ($instance !== false && !catmodel_resolver::is_configured($instance->catmodel)) {
        $node = navigation_node::create(
            get_string('questionanalysisbtn', 'adaptivequiz'),
            new moodle_url('/mod/adaptivequiz/questionanalysis/overview.php', ['cmid' => $cmid]),
            navigation_node::TYPE_SETTING,
            null,
            'mod_adaptivequiz_question_analysis',
            new pix_icon('i/report', '')
        );

        $adaptivequiznode->add_node($node);
    }
}

/**
 * Delete the grade item for given quiz
 *
 * @category grade
 * @param stdClass $adaptivequiz object
 * @return int 0 if ok, error code otherwise
 */
function adaptivequiz_grade_item_delete(stdClass $adaptivequiz) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $params = ['deleted' => 1];
    return grade_update('mod/adaptivequiz', $adaptivequiz->course, 'mod', 'adaptivequiz', $adaptivequiz->id, 0, null, $params);
}

/**
 * Create or update the grade item for given quiz.
 *
 * @param stdClass $adaptivequiz
 * @param mixed $grades Optional array/object of grade(s); 'reset' means reset grades in gradebook.
 * @return int 0 if ok, error code otherwise.
 */
function adaptivequiz_grade_item_update(stdClass $adaptivequiz, $grades = null) {
    global $CFG;

    require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
    require_once($CFG->libdir . '/gradelib.php');

    if (!empty($adaptivequiz->id)) {
        // May not be always present.
        $params = ['itemname' => $adaptivequiz->name, 'idnumber' => $adaptivequiz->id];
    } else {
        $params = ['itemname' => $adaptivequiz->name];
    }

    // Always 0-100: the host maps every result onto a percentage of its range (issue #14). Only a
    // source whose results are not meant for the gradebook has no grade item value at all.
    // Issue #25: an activity that is not graded has no value type - no grade, no pass mark, nothing for LTI.
    $definition = result_service::definition($adaptivequiz);
    if ($definition->supportsgrading && result_service::is_graded($adaptivequiz)) {
        $params['gradetype'] = GRADE_TYPE_VALUE;
        $params['grademax'] = 100;
        $params['grademin'] = 0;
    } else {
        $params['gradetype'] = GRADE_TYPE_NONE;
    }

    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }

    $status = grade_update(
        'mod/adaptivequiz',
        $adaptivequiz->course,
        'mod',
        'adaptivequiz',
        $adaptivequiz->id,
        0,
        $grades,
        $params
    );

    if (!empty($adaptivequiz->id) && property_exists($adaptivequiz, 'passscore')) {
        adaptivequiz_sync_gradepass($adaptivequiz);
    }

    return $status;
}

/**
 * Sets the pass mark of the grade item from the pass score of the activity.
 *
 * The pass score is set in the units of the result source and lies within its range; the
 * gradebook needs it as a percentage. grade_update() cannot carry a pass mark, so it is written to
 * the grade item directly. No pass score - or none that fits the range - means no pass mark.
 *
 * @param stdClass $adaptivequiz The instance record, with passscore.
 */
function adaptivequiz_sync_gradepass(stdClass $adaptivequiz): void {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $item = grade_item::fetch([
        'itemtype' => 'mod', 'itemmodule' => 'adaptivequiz', 'iteminstance' => $adaptivequiz->id,
        'itemnumber' => 0, 'courseid' => $adaptivequiz->course,
    ]);
    if (!$item) {
        return;
    }
    $gradepass = result_service::pass_percentage($adaptivequiz) ?? 0.0;
    if (abs((float) $item->gradepass - $gradepass) > 1e-9) {
        $item->gradepass = $gradepass;
        $item->update('mod/adaptivequiz');
        adaptivequiz_reevaluate_pass_completion($adaptivequiz, $item);
    }
}

/**
 * Re-evaluates the completion of everyone with a grade after the pass mark changed (issue #14).
 *
 * Moodle evaluates "receive a passing grade" when a grade changes, not when the pass mark does: a
 * participant who failed at the old mark stayed "failed" at a new, lower one. The grades
 * themselves do not change, so nothing else would ever ask again.
 *
 * @param stdClass $adaptivequiz The activity instance record.
 * @param grade_item $item Its grade item, with the new pass mark.
 */
function adaptivequiz_reevaluate_pass_completion(stdClass $adaptivequiz, grade_item $item): void {
    global $CFG, $DB;
    require_once($CFG->libdir . '/completionlib.php');

    $course = get_course($adaptivequiz->course);
    $completion = new completion_info($course);
    $cm = get_coursemodule_from_instance('adaptivequiz', $adaptivequiz->id, $course->id);
    if (!$cm || !$completion->is_enabled($cm) || empty($cm->completionpassgrade)) {
        return;
    }
    $userids = $DB->get_fieldset_select('grade_grades', 'userid', 'itemid = ? AND finalgrade IS NOT NULL', [$item->id]);
    foreach ($userids as $userid) {
        $completion->update_state($cm, COMPLETION_UNKNOWN, (int) $userid);
    }
}

/**
 * Update grades in the gradebook.
 *
 * @param stdClass $adaptivequiz The activity instance record.
 * @param int $userid Update the grade of a single user only, 0 means all participants.
 * @param bool $nullifnone Insert a grade of null for the user when no grade could be determined.
 */
function adaptivequiz_update_grades(stdClass $adaptivequiz, $userid = 0, $nullifnone = true) {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
    require_once($CFG->libdir . '/gradelib.php');

    if ($grades = adaptivequiz_get_user_grades($adaptivequiz, $userid)) {
        // Set all user grades.
        adaptivequiz_grade_item_update($adaptivequiz, $grades);
    } else if ($userid && $nullifnone) {
        // Reset all user grades.
        $grade = new stdClass();
        $grade->userid   = $userid;
        $grade->rawgrade = null;
        adaptivequiz_grade_item_update($adaptivequiz, $grade);
    } else {
        // Don't change user grades.
        adaptivequiz_grade_item_update($adaptivequiz);
    }
}

/**
 * Called by course/reset.php
 * @param mixed $mform Mform.
 */
function adaptivequiz_reset_course_form_definition(&$mform) {
    $mform->addElement('header', 'apaptivequizheader', get_string('modulenameplural', 'adaptivequiz'));
    $mform->addElement('checkbox', 'reset_adaptivequiz_all', get_string('resetadaptivequizsall', 'adaptivequiz'));
}

/**
 * Course reset form defaults.
 * @param mixed $course Course.
 */
function adaptivequiz_reset_course_form_defaults($course) {
    return ['reset_adaptivequiz_all' => 0];
}

/**
 * This function is used by the reset_course_userdata function in moodlelib.
 * This function will remove all attempts from the specified adaptivequiz
 * and clean up any related data.
 * @param mixed $data Data.
 * @return array status array
 */
function adaptivequiz_reset_userdata($data) {
    global $CFG, $DB;

    $componentstr = get_string('modulenameplural', 'adaptivequiz');
    $status = [];

    // Delete our attempts.
    if (!empty($data->reset_adaptivequiz_all)) {
        $adaptivequizes = $DB->get_records('adaptivequiz', ['course' => $data->courseid]);
        $busy = 0;
        foreach ($adaptivequizes as $adaptivequiz) {
            $busy += adaptivequiz_reset_activity_attempts($adaptivequiz);
        }
    }
    $status[] = [
        'component' => $componentstr,
        'item' => get_string('all_attempts_deleted', 'adaptivequiz'),
        'error' => false,
    ];
    if (!empty($busy)) {
        $status[] = [
            'component' => $componentstr,
            'item' => get_string('resetattemptsbusy', 'adaptivequiz', $busy),
            'error' => true,
        ];
    }

    // Delete our grades.
    if (!empty($data->reset_gradebook_grades)) {
        adaptivequiz_reset_gradebook($data->courseid);
        $status[] = [
            'component' => $componentstr,
            'item' => get_string('all_grades_removed', 'adaptivequiz'),
            'error' => false,
        ];
    }

    return $status;
}

/**
 * Resets the attempts of one activity (host #27): the generation is read first, then removed person by person.
 *
 * 1. The activity is held exclusively while its attempts are read: starts and writes running commit first and are
 *    read. That set is the generation of the reset; an attempt started after it is not touched.
 * 2. Per person of that generation: the person's locks (lifecycle contract, point 1), then in one transaction the
 *    rows as they are now, each held; removed with usage and CAT data. A phase running for one of them - an answer
 *    with the CAT model's callback, a completion - ends before; none starts while it is removed.
 * A person whose requests do not end within the lock timeout keeps the attempts; they are counted and the reset
 * reports them, to be run again.
 *
 * @param stdClass $adaptivequiz
 * @return int the attempts kept because their person was busy
 */
function adaptivequiz_reset_activity_attempts(stdClass $adaptivequiz): int {
    global $DB;
    $lifecycle = \mod_adaptivequiz\local\attempt\lifecycle::class;

    $transaction = $DB->start_delegated_transaction();
    try {
        $lifecycle::claim_activity((int) $adaptivequiz->id);
        $generation = $DB->get_records('adaptivequiz_attempt', ['instance' => $adaptivequiz->id], 'userid, id', 'id, userid');
        $transaction->allow_commit();
    } catch (Throwable $e) {
        $transaction->rollback($e);
    }

    $byperson = [];
    foreach ($generation as $attempt) {
        $byperson[(int) $attempt->userid][] = (int) $attempt->id;
    }
    ksort($byperson);
    $busy = 0;
    foreach ($byperson as $userid => $ids) {
        $locks = $lifecycle::lock_person((int) $adaptivequiz->id, $userid);
        if ($locks === null) {
            $busy += count($ids);
            continue;
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $current = [];
                foreach ($ids as $id) {
                    $row = $lifecycle::claim_attempt((int) $adaptivequiz->id, $id);
                    if ($row !== null) {
                        $current[$row->id] = $row;
                    }
                }
                if ($current) {
                    adaptivequiz_reset_attempts($adaptivequiz, $current);
                }
                $transaction->allow_commit();
            } catch (Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lifecycle::release($locks);
        }
    }
    return $busy;
}

/**
 * Deletes attempts read before, for a course reset, inside the transaction of adaptivequiz_reset_activity_attempts().
 *
 * @param stdClass $adaptivequiz The instance record.
 * @param stdClass[] $attempts Its attempts.
 */
function adaptivequiz_reset_attempts(stdClass $adaptivequiz, array $attempts): void {
    global $DB;
    // Remove question_usage_by_activity records.
    foreach ($attempts as $attempt) {
        question_engine::delete_questions_usage_by_activity($attempt->uniqueid);
        // On MySQL and MariaDB a usage without question attempts stays behind (see adaptivequiz_delete_attempt()).
        $DB->delete_records('question_usages', ['id' => $attempt->uniqueid]);
    }

    // Remove the attempts read before (host #27): an attempt started while the course is reset belongs to no
    // generation read here - its usage and its CAT data stay, so its row stays, too. Removed by the whole activity,
    // its row was gone and its usage and CAT data were left without it.
    if ($attempts) {
        $DB->delete_records_list('adaptivequiz_attempt', 'id', array_map(fn($attempt) => $attempt->id, $attempts));
    }
    // The CAT model removes what it keeps for each attempt - a reset left that behind.
    foreach ($attempts as $attempt) {
        \mod_adaptivequiz\local\catmodel\catmodel_resolver::callback(
            $adaptivequiz->catmodel ?? null,
            'post_delete_attempt_callback',
            $adaptivequiz,
            $attempt
        );
    }
}

/**
 * Removes all grades from gradebook
 *
 * @param int $courseid The ID of the course to reset
 */
function adaptivequiz_reset_gradebook($courseid) {
    global $CFG, $DB;

    $adaptivequizes = $DB->get_records('adaptivequiz', ['course' => $courseid]);
    foreach ($adaptivequizes as $adaptivequiz) {
        adaptivequiz_grade_item_update($adaptivequiz, 'reset');
    }
}

/**
 * Serves the module's files.
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param stdClass $context
 * @param string $filearea
 * @param array $args Extra arguments.
 * @param bool $forcedownload Whether force download.
 * @param array $options Additional options affecting the file serving.
 * @return bool|void
 */
function adaptivequiz_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    require_login($course, false, $cm);

    if ($filearea != 'attemptfeedback') {
        return false;
    }

    $relativepath = implode('/', $args);
    $fullpath = "/$context->id/mod_adaptivequiz/$filearea/$relativepath";

    $fs = get_file_storage();
    if (!($file = $fs->get_file_by_hash(sha1($fullpath))) || $file->is_directory()) {
        return false;
    }

    send_stored_file($file, 0, 0, true, $options);
}

/**
 * Called via pluginfile.php -> question_pluginfile to serve files belonging to a question in a question_attempt when that attempt
 * is a quiz attempt.
 *
 * @param stdClass $course Course settings object.
 * @param context $context
 * @param string $component The name of the component we are serving files for.
 * @param string $filearea The name of the file area.
 * @param int $qubaid The attempt usage id.
 * @param int $slot The id of a question in this quiz attempt.
 * @param array $args The remaining bits of the file path.
 * @param bool $forcedownload Whether the user must be forced to download the file.
 * @param array $options Additional options affecting the file serving.
 * @return bool False if file not found, does not return if found - just send the file.
 */
function mod_adaptivequiz_question_pluginfile(
    $course,
    context $context,
    $component,
    $filearea,
    $qubaid,
    $slot,
    $args,
    $forcedownload,
    array $options = []
) {
    // Access to the attempt, the file tied to its question (issues #16, #18).
    $file = \mod_adaptivequiz\local\question_file_access::file_for_request(
        $context,
        (string) $component,
        (string) $filearea,
        (int) $qubaid,
        (int) $slot,
        $args,
        (bool) $forcedownload
    );
    if (!$file) {
        send_file_not_found();
    }

    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * A system callback.
 *
 * Given a course_module object, this function returns any "extra" information that may be needed when printing this activity
 * in a course listing. See get_array_of_activities() in course/lib.php.
 *
 * @param stdClass $coursemodule the course module object (record).
 * @return false|cached_cm_info
 */
function adaptivequiz_get_coursemodule_info(stdClass $coursemodule) {
    global $DB;

    if (!$adaptivequiz = $DB->get_record('adaptivequiz', ['id' => $coursemodule->instance])) {
        return false;
    }

    $result = new cached_cm_info();
    $result->name = $adaptivequiz->name;

    if ($coursemodule->showdescription) {
        $result->content = format_module_intro('adaptivequiz', $adaptivequiz, $coursemodule->id, false);
    }

    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $result->customdata['customcompletionrules']['completionattemptcompleted'] = $adaptivequiz->completionattemptcompleted;
        $result->customdata['customcompletionrules']['completionvalidresult'] = $adaptivequiz->completionvalidresult;
    }

    return $result;
}

/**
 * Definition of user preferences used by the plugin.
 *
 * @return array[]
 */
function mod_adaptivequiz_user_preferences(): array {
    return [
        '/^mod_adaptivequiz_answers_distribution_chart_settings_(\d)+$/' => [
            'isregex' => true,
            'type' => PARAM_RAW, // JSON.
            'default' => null,
            'permissioncallback' => [core_user::class, 'is_current_user'],
        ],
    ];
}
