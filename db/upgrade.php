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
 * Contains function with the definition of upgrade steps for the plugin.
 *
 * @package   mod_adaptivequiz
 * @copyright 2013 Remote-Learner {@link http://www.remote-learner.ca/}
 * @copyright 2022 onwards Vitaly Potenko <potenkov@gmail.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines upgrade steps for the plugin.
 *
 * @param mixed $oldversion
 */
function xmldb_adaptivequiz_upgrade($oldversion) {
    global $CFG, $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2014020400) {
        // Define field grademethod.
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field('grademethod', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, 1, 'startinglevel');

        // Conditionally add field grademethod.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Quiz savepoint reached.
        upgrade_mod_savepoint(true, 2014020400, 'adaptivequiz');
    }

    if ($oldversion < 2022012600) {
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field(
            'showabilitymeasure',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            false,
            '0',
            'attemptfeedbackformat'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2022012600, 'adaptivequiz');
    }

    if ($oldversion < 2022092600) {
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field('completionattemptcompleted', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, false, 0);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2022092600, 'adaptivequiz');
    }

    if ($oldversion < 2022110200) {
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field(
            'showattemptprogress',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            0,
            'showabilitymeasure'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2022110200, 'adaptivequiz');
    }

    if ($oldversion < 2025092700) {
        $table = new xmldb_table('adaptivequiz');
        // The default value is set to '-1' to indicate the transition state of the setting for the existing instances.
        $field = new xmldb_field(
            'attemptfeedbackenable',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '-1',
            'attemptfeedbackformat'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2025092700, 'adaptivequiz');
    }

    if ($oldversion < 2025092701) {
        $table = new xmldb_table('adaptivequiz');

        $field = new xmldb_field(
            'showabilitymeasurefeedback',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'showabilitymeasure'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field(
            'showabilitymeasuresummary',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'showabilitymeasurefeedback'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2025092701, 'adaptivequiz');
    }

    if ($oldversion < 2025092702) {
        // Both new fields will acquire their values from the original 'showabilitymeasure'.
        $sql = "UPDATE {adaptivequiz}
                   SET showabilitymeasurefeedback = showabilitymeasure,
                       showabilitymeasuresummary = showabilitymeasure";
        $DB->execute($sql);

        upgrade_mod_savepoint(true, 2025092702, 'adaptivequiz');
    }

    if ($oldversion < 2026030100) {
        $table = new xmldb_table('adaptivequiz_qbank');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('adaptivequizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('qbankid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('qbankcontextid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('adaptivequizid', XMLDB_KEY_FOREIGN, ['adaptivequizid'], 'adaptivequiz', ['id']);
        $table->add_key('qbankid', XMLDB_KEY_FOREIGN, ['qbankid'], 'qbank', ['id']);
        $table->add_key('qbankcontextid', XMLDB_KEY_FOREIGN, ['qbankcontextid'], 'context', ['id']);

        $table->add_index('adaptivequiz-qbank', XMLDB_INDEX_UNIQUE, ['adaptivequizid', 'qbankid', 'qbankcontextid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026030100, 'adaptivequiz');
    }

    if ($oldversion < 2026030101) {
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field(
            'debuginfoenable',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'completionattemptcompleted'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026030101, 'adaptivequiz');
    }

    if ($oldversion < 2026090902) {
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field(
            'catmodel',
            XMLDB_TYPE_CHAR,
            '255',
            null,
            null,
            null,
            null,
            'debuginfoenable'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026090902, 'adaptivequiz');
    }

    if ($oldversion < 2026090909) {
        // Issue #9: these columns were NOT NULL without a default, so every insert that did not
        // mention them failed. Only the integer flags can carry one - XMLDB rejects an empty
        // string as a default for char and text columns, so name, intro, password and
        // attemptfeedback are filled by adaptivequiz_add_instance() instead.
        $table = new xmldb_table('adaptivequiz');
        $fields = [
            new xmldb_field('attemptfeedbackenable', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0'),
            new xmldb_field('showabilitymeasurefeedback', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0'),
            new xmldb_field('showabilitymeasuresummary', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0'),
            new xmldb_field('debuginfoenable', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0'),
        ];

        foreach ($fields as $field) {
            if ($dbman->field_exists($table, $field)) {
                $dbman->change_field_default($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026090909, 'adaptivequiz');
    }

    if ($oldversion < 2026091004) {
        $table = new xmldb_table('adaptivequiz');

        // A second completion rule: a valid result, not merely a technically completed attempt.
        $field = new xmldb_field(
            'completionvalidresult',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'completionattemptcompleted'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('adaptivequiz_attempt');

        // The completion time gets its own column: the reports used to show timemodified, which
        // drifts with every later change to the attempt. Existing completed attempts keep
        // timemodified as their best available value.
        $field = new xmldb_field('timefinished', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'timemodified');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);

            $DB->execute(
                "UPDATE {adaptivequiz_attempt} SET timefinished = timemodified WHERE attemptstate = ?",
                [\mod_adaptivequiz\local\attempt\attempt_state::COMPLETED]
            );
        }

        // Whether a result is valid is decided by the CAT model of the activity, which writes
        // these two onto the attempt. The host only stores and reads them.
        $fields = [
            new xmldb_field('resultstatus', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'timefinished'),
            new xmldb_field('resultvalid', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'resultstatus'),
        ];

        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026091004, 'adaptivequiz');
    }

    if ($oldversion < 2026100902) {
        // Issue #14: results go to the gradebook as 0-100 % of their range, from a snapshot taken
        // when the attempt is completed.
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field('passscore', XMLDB_TYPE_NUMBER, '15, 5', null, null, null, null, 'catmodel');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('adaptivequiz_attempt');
        $fields = [
            new xmldb_field('resultreason', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'resultvalid'),
            new xmldb_field('resultscore', XMLDB_TYPE_NUMBER, '15, 5', null, null, null, null, 'resultreason'),
            new xmldb_field('resultlower', XMLDB_TYPE_NUMBER, '15, 5', null, null, null, null, 'resultscore'),
            new xmldb_field('resultupper', XMLDB_TYPE_NUMBER, '15, 5', null, null, null, null, 'resultlower'),
            new xmldb_field('resultpercent', XMLDB_TYPE_NUMBER, '10, 5', null, null, null, null, 'resultupper'),
            new xmldb_field('resultlink', XMLDB_TYPE_CHAR, '50', null, null, null, null, 'resultpercent'),
            new xmldb_field('resulttime', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'resultlink'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // The snapshots of attempts completed before, and the regrade onto 0-100, need the result
        // providers of the CAT models - which may themselves still be upgrading. A task does it
        // once the upgrade is over.
        \core\task\manager::queue_adhoc_task(new \mod_adaptivequiz\task\snapshot_results(), true);

        upgrade_mod_savepoint(true, 2026100902, 'adaptivequiz');
    }

    if ($oldversion < 2026100906) {
        // Issue #20: why an attempt ended, as a code, and whether the participant confirmed the notice.
        $table = new xmldb_table('adaptivequiz_attempt');
        $fields = [
            new xmldb_field('stopcode', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'resulttime'),
            new xmldb_field('stopnoticeack', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'stopcode'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026100906, 'adaptivequiz');
    }

    if ($oldversion < 2026100907) {
        // Completed attempts of activities whose grading was switched on, or whose settings changed,
        // before the settings themselves queued a regrade: one pass over every activity brings their
        // grades in line with the result snapshots, taking the snapshots that are missing.
        \core\task\manager::queue_adhoc_task(new \mod_adaptivequiz\task\snapshot_results(), true);

        upgrade_mod_savepoint(true, 2026100907, 'adaptivequiz');
    }

    if ($oldversion < 2026100910) {
        // Issue #14: a snapshot records the version of the link function it was computed with, so a
        // later change of the mapping behind an identifier is visible and never applied silently.
        $table = new xmldb_table('adaptivequiz_attempt');
        $field = new xmldb_field('resultlinkversion', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'resultlink');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Every snapshot so far was computed with the only function there was: linear, version 1.
        $DB->execute(
            "UPDATE {adaptivequiz_attempt} SET resultlinkversion = 1 WHERE resultlink = :link AND resultpercent IS NOT NULL",
            ['link' => 'linear']
        );

        upgrade_mod_savepoint(true, 2026100910, 'adaptivequiz');
    }

    if ($oldversion < 2026100911) {
        // Issue #21: the feedback carries whether a trusted author saved it. Until now every feedback was
        // shown without cleaning, and only those allowed to edit the activity could write it: existing
        // feedback stays trusted, so nothing changes for it. Feedback written as HTML is marked as HTML,
        // so a script in it is no longer broken by line breaks turned into <br>.
        $table = new xmldb_table('adaptivequiz');
        $field = new xmldb_field(
            'attemptfeedbacktrusted',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'attemptfeedbackformat'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $DB->set_field('adaptivequiz', 'attemptfeedbacktrusted', 1);
        $DB->set_field_select(
            'adaptivequiz',
            'attemptfeedbackformat',
            FORMAT_HTML,
            'attemptfeedbackformat <> :html AND ' . $DB->sql_like('attemptfeedback', ':tag'),
            ['html' => FORMAT_HTML, 'tag' => '%<%']
        );

        upgrade_mod_savepoint(true, 2026100911, 'adaptivequiz');
    }

    if ($oldversion < 2026111701) {
        // Issue #25: grading can be switched off, the link function, its steepness and whether a settings change
        // computes existing grades again are settings of the activity. Existing activities stay as they were:
        // graded, the link function of their result source, steepness 1, and a settings change applies to existing
        // grades as before (keepgrades 0).
        $table = new xmldb_table('adaptivequiz');
        $fields = [
            new xmldb_field('gradingmode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'passscore'),
            new xmldb_field('linkfunction', XMLDB_TYPE_CHAR, '50', null, null, null, null, 'gradingmode'),
            new xmldb_field('linksteepness', XMLDB_TYPE_NUMBER, '15, 5', null, null, null, null, 'linkfunction'),
            new xmldb_field('keepgrades', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'linksteepness'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_mod_savepoint(true, 2026111701, 'adaptivequiz');
    }

    if ($oldversion < 2026120201) {
        // Host #27 AK04: the positive criterion of an aborted start. Set when binding the first question usage failed
        // for a technical reason, cleared when a later request binds it. Existing attempts: 0 - none of them counts
        // as aborted, none is removed by abort_initialization().
        $table = new xmldb_table('adaptivequiz_attempt');
        $field = new xmldb_field('initfailed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'stopnoticeack');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026120201, 'adaptivequiz');
    }

    return true;
}
