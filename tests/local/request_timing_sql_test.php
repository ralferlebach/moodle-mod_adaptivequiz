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

/**
 * The SQL of each span (mod_adaptivequiz #29): statements read and written.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(request_timing::class)]
final class request_timing_sql_test extends \advanced_testcase {
    /**
     * Leaves no timing behind.
     */
    protected function tearDown(): void {
        request_timing::reset_request();
        parent::tearDown();
    }

    /**
     * Each span counts the SQL statements read and written in it; a nested span counts in its parent, too.
     */
    public function test_a_span_counts_its_sql(): void {
        global $DB;
        $this->resetAfterTest();
        set_config(request_timing::CONFIG, 1, 'adaptivequiz');
        request_timing::reset_request();

        request_timing::measure('outer', function () use ($DB): void {
            $DB->get_record('user', ['id' => 2]);
            request_timing::measure('inner', fn() => set_config('timingprobe', 1, 'adaptivequiz'));
        });

        $spans = array_column(request_timing::get_spans(), null, 'name');
        $this->assertGreaterThanOrEqual(1, $spans['inner']['meta']['dbwrites']);
        $this->assertGreaterThanOrEqual(1 + $spans['inner']['meta']['dbreads'], $spans['outer']['meta']['dbreads']);
        $this->assertSame($spans['inner']['meta']['dbwrites'], $spans['outer']['meta']['dbwrites']);
        $this->assertArrayNotHasKey('startdb', $spans['outer']);
    }
}
