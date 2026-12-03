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

namespace mod_adaptivequiz;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');
require_once($CFG->libdir . '/gradelib.php');

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * Deleting an activity removes its grade item while the activity still exists.
 *
 * grade_item::delete() looks up the context of the activity. With an outdated course cache Moodle rebuilds it, and if
 * the activity row is already gone the lookup fails with "The instance of this module does not exist" (seen in the
 * adapter CI, 03.12.2026, Moodle 5.1/MariaDB, second deletion in the attemptbusy branch of lifecycle_race_test).
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('adaptivequiz_delete_instance')]
#[CoversFunction('adaptivequiz_delete_instance_data')]
final class delete_instance_grade_item_test extends advanced_testcase {
    /**
     * A deletion with an outdated course cache removes the grade item and its grades without a debugging notice.
     */
    public function test_a_deletion_with_an_outdated_course_cache_removes_the_grade_item_quietly(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $adaptivequiz = $this->getDataGenerator()->get_plugin_generator('mod_adaptivequiz')->create_instance([
            'course' => $course->id,
            'questionpool' => [],
        ]);
        $adaptivequiz = $DB->get_record('adaptivequiz', ['id' => $adaptivequiz->id], '*', MUST_EXIST);
        adaptivequiz_grade_item_update($adaptivequiz, (object) ['userid' => $user->id, 'rawgrade' => 50]);

        $item = ['itemtype' => 'mod', 'itemmodule' => 'adaptivequiz', 'iteminstance' => $adaptivequiz->id,
            'courseid' => $course->id];
        $itemid = $DB->get_field('grade_items', 'id', $item, MUST_EXIST);
        $this->assertSame(1, $DB->count_records('grade_grades', ['itemid' => $itemid]), 'The user has a grade.');

        // The course cache is outdated, as after a write in another request: the next read rebuilds it.
        rebuild_course_cache($course->id, true);

        adaptivequiz_delete_instance($adaptivequiz->id);

        $this->assertDebuggingNotCalled();
        $this->assertFalse($DB->record_exists('adaptivequiz', ['id' => $adaptivequiz->id]));
        $this->assertFalse($DB->record_exists('grade_items', $item), 'The grade item is gone.');
        $this->assertSame(0, $DB->count_records('grade_grades', ['itemid' => $itemid]), 'The grades are gone.');
    }
}
