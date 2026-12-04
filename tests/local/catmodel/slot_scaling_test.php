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
use mod_adaptivequiz\local\request_timing;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');

/**
 * How the host's share of a request grows with the length of the attempt (mod_adaptivequiz #29).
 *
 * One answer and one next item, each as its own request, at 1, 100 and 625 slots. Per phase the SQL statements (read,
 * written) and the memory are taken from the host's spans. The SQL of the host must not grow with the slots: the
 * question engine reads a usage with a fixed number of statements, however many rows they return; a statement per slot
 * would be an N+1. The usage is loaded once per request. Memory is recorded, not judged: its growth with the rows of a
 * usage is the question engine's (a peak alone is no leak, AK05).
 *
 * With MOD_ADAPTIVEQUIZ_PROFILE_DIR set, the profile is written there as slot-profile-<branch>.json.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(cat_session::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(attempt::class)]
final class slot_scaling_test extends advanced_testcase {
    /**
     * Resets the fixture.
     */
    protected function tearDown(): void {
        serve_fixed_question_administration::$questionid = null;
        request_timing::reset_request();
        parent::tearDown();
    }

    /**
     * The phases of the two requests at a length of the attempt.
     *
     * @param int $slots slots before the request: answered ones and the one on the screen
     * @return array phase => [count, dbreads, dbwrites, peakgrewkb, memdeltakb]
     */
    private function profile(int $slots): array {
        global $DB;
        $generator = $this->getDataGenerator();
        $questions = $generator->get_plugin_generator('core_question');
        $course = $generator->create_course();
        $qbank = $generator->get_plugin_generator('mod_qbank')->create_instance(['course' => $course->id]);
        $qbankcm = get_coursemodule_from_instance('qbank', $qbank->id, 0, false, MUST_EXIST);
        $category = question_get_default_category(context_module::instance($qbankcm->id)->id);
        $question = $questions->create_question('truefalse', null, ['category' => $category->id]);
        $questions->create_question_tag(['questionid' => $question->id, 'tag' => 'adpq_5']);
        $modgenerator = $generator->get_plugin_generator('mod_adaptivequiz');
        $adaptivequiz = $modgenerator->create_instance([
            'course' => $course->id, 'startinglevel' => 5, 'lowestlevel' => 1, 'highestlevel' => 10,
            'minimumquestions' => 1, 'maximumquestions' => 20000, 'catmodel' => 'testcatmodel',
        ]);
        $modgenerator->create_link_with_question_bank(['adaptivequizid' => $adaptivequiz->id, 'qbankid' => $qbank->id]);
        $adaptivequiz->context = context_module::instance($adaptivequiz->cmid);
        serve_fixed_question_administration::$questionid = (int) $question->id;
        $user = $generator->create_user();
        $this->setUser($user);

        // The first question, as a first request; then the attempt is grown to the length - outside of any span.
        $attempt = new attempt($adaptivequiz, $user->id);
        $attempt->set_level(5);
        $row = $attempt->get_attempt();
        $attempt->initialize_quba();
        cat_session::administer_next_item($adaptivequiz, $attempt);
        $quba = \question_engine::load_questions_usage_by_activity((int) $row->uniqueid);
        $definition = \question_bank::load_question($question->id);
        for ($i = 1; $i < $slots; $i++) {
            $last = max($quba->get_slots());
            $quba->process_action($last, ['answer' => $i % 2, '-submit' => 1]);
            $quba->finish_question($last);
            $quba->start_question($quba->add_question($definition));
        }
        \question_engine::save_questions_usage_by_activity($quba);
        $DB->set_field('adaptivequiz_attempt', 'questionsattempted', $slots - 1, ['id' => $row->id]);
        $this->assertCount($slots, $DB->get_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        unset($quba);

        set_config(request_timing::CONFIG, 1, 'adaptivequiz');
        $phases = [];

        // The answer to the question on the screen, as its own request.
        request_timing::reset_request();
        $sqlfrom = $this->sql_log_start();
        $answering = new attempt($adaptivequiz, $user->id);
        $slot = $slots;
        cat_session::process_administered_item_result(
            (int) $row->uniqueid,
            $adaptivequiz,
            $answering,
            // As attempt.php processes it.
            fn(\question_usage_by_activity $quba) => cat_session::process_response(
                $quba,
                time(),
                $quba->prepare_simulated_post_data([$slot => ['answer' => true]])
            )
        );
        $phases += $this->phases('answer', request_timing::get_spans());
        $phases += $this->sql_log_end('answer', $sqlfrom);

        // The next item, as its own request.
        request_timing::reset_request();
        $sqlfrom = $this->sql_log_start();
        $next = new attempt($adaptivequiz, $user->id);
        $next->set_level(5);
        $next->get_attempt();
        // As attempt.php does now: the usage is loaded under the item lock, by administer_next_item() (host #27).
        $this->assertNotNull(cat_session::administer_next_item($adaptivequiz, $next));
        // The fixture names the same question each time: the host asks again and administers it as a duplicate.
        $this->resetDebugging();
        $phases += $this->phases('next', request_timing::get_spans());
        $phases += $this->sql_log_end('next', $sqlfrom);
        $this->assertCount($slots + 1, $DB->get_records('question_attempts', ['questionusageid' => $row->uniqueid]));
        return $phases;
    }

    /**
     * #29 AK01 (Nacharbeitsauftrag 03.12.2026): with MOD_ADAPTIVEQUIZ_SQLLOG=1 the statements of a measured request are
     * logged by Moodle's own query log (dboptions logall: text, type, time, backtrace) - off otherwise, as in operation.
     *
     * @return int|null the last id of the query log before the request; null when not logging
     */
    private function sql_log_start(): ?int {
        global $DB;
        if (!getenv('MOD_ADAPTIVEQUIZ_SQLLOG')) {
            return null;
        }
        $from = (int) $DB->get_field_sql('SELECT MAX(id) FROM {log_queries}');
        $this->pgss = $this->pgss_snapshot();
        $this->sql_log(true);
        return $from;
    }

    /** @var array|null pg_stat_statements before the measured request, null without it (#29 AK01 rows, blocks, WAL) */
    private ?array $pgss = null;

    /**
     * #29 AK01 (Nacharbeitsauftrag 04.12.2026): rows per statement are not in Moodle's query log; where the
     * test database has pg_stat_statements (PostgreSQL, loaded by the server), its counters are read before and after
     * the request and the difference is kept - per statement: rows, shared blocks hit/read/dirtied/written (8 KiB) and
     * the WAL bytes written. Not the bytes of the result sets: pg_stat_statements does not count them (konsolidierter
     * Nacharbeitsauftrag 04.12.2026). Read only; nothing is reset and no right is needed beyond reading one's own
     * statements.
     *
     * @return array|null queryid => counters, null when the statistics are not there
     */
    private function pgss_snapshot(): ?array {
        global $DB;
        if ($DB->get_dbfamily() !== 'postgres') {
            return null;
        }
        $exists = $DB->get_field_sql("SELECT COUNT(1) FROM pg_extension WHERE extname = 'pg_stat_statements'");
        if (!$exists) {
            return null;
        }
        $rows = $DB->get_records_sql(
            "SELECT queryid::text AS id, query, calls, rows, shared_blks_hit AS hit, shared_blks_read AS readblks,
                    shared_blks_dirtied AS dirtied, shared_blks_written AS written, wal_bytes AS walbytes
               FROM pg_stat_statements
              WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
                AND userid = (SELECT oid FROM pg_roles WHERE rolname = current_user)"
        );
        return array_map(fn($row) => (array) $row, $rows);
    }

    /**
     * The statement text of the query log and of pg_stat_statements, made comparable: prefix, placeholders, literals.
     *
     * @param string $sql
     * @return string
     */
    private static function sql_shape(string $sql): string {
        global $CFG;
        $sql = str_replace($CFG->prefix, '', $sql);
        $sql = preg_replace("~'(?:[^']|'')*'~", '?', $sql);
        $sql = preg_replace('~\\$\\d+|\\b\\d+\\b|:\\w+~', '?', $sql);
        return strtolower(trim(preg_replace('~\\s+~', ' ', $sql)));
    }

    /**
     * The statements of the request by fingerprint: the text with numbers and the table prefix normalised, its type, how
     * often, the time in the database and where the host called it (the first frame outside the DML layer). Rows, blocks
     * and WAL are not in the query log; with pg_stat_statements they come from there (pgss) - result set bytes do not.
     *
     * @param string $request
     * @param int|null $from
     * @return array ["$request:sql" => fingerprint => [type, count, ms, callsite]]
     */
    private function sql_log_end(string $request, ?int $from): array {
        global $DB, $CFG;
        if ($from === null) {
            return [];
        }
        $this->sql_log(false);
        $out = [];
        foreach ($DB->get_records_select('log_queries', 'id > ?', [$from], 'id') as $row) {
            $sql = preg_replace('~\\s+~', ' ', str_replace($CFG->prefix, '', (string) $row->sqltext));
            $sql = trim(preg_replace('~\\b\\d+\\b~', 'N', $sql));
            $callsite = '';
            foreach (explode("\n", (string) $row->backtrace) as $frame) {
                if ($frame !== '' && !preg_match('~lib/dml/|lib/ddl/|query_log|format_backtrace~', $frame)) {
                    $callsite = trim(strip_tags($frame));
                    break;
                }
            }
            $key = substr(sha1($sql), 0, 12);
            $out[$key] = $out[$key] ?? ['type' => (int) $row->qtype, 'count' => 0, 'ms' => 0.0, 'callsite' => $callsite,
                'sql' => substr($sql, 0, 160)];
            $out[$key]['count']++;
            $out[$key]['ms'] = round($out[$key]['ms'] + 1000 * (float) $row->exectime, 3);
            $out[$key]['shape'] = self::sql_shape((string) $row->sqltext);
        }
        // Rows, blocks and WAL per statement from pg_stat_statements, joined by the shape of the text (#29 AK01).
        $after = $this->pgss !== null ? $this->pgss_snapshot() : null;
        if ($after !== null) {
            $byshape = [];
            foreach ($after as $id => $now) {
                $was = $this->pgss[$id] ?? ['calls' => 0, 'rows' => 0, 'hit' => 0, 'readblks' => 0, 'dirtied' => 0,
                    'written' => 0, 'walbytes' => 0];
                $calls = (int) $now['calls'] - (int) $was['calls'];
                if ($calls <= 0 || preg_match('~pg_stat_statements|log_queries|pg_extension~i', (string) $now['query'])) {
                    continue;
                }
                $shape = self::sql_shape((string) $now['query']);
                $byshape[$shape] = $byshape[$shape] ?? ['calls' => 0, 'rows' => 0, 'blockshit' => 0, 'blocksread' => 0,
                    'blocksdirtied' => 0, 'blockswritten' => 0, 'walbytes' => 0];
                $byshape[$shape]['calls'] += $calls;
                $byshape[$shape]['rows'] += (int) $now['rows'] - (int) $was['rows'];
                $byshape[$shape]['blockshit'] += (int) $now['hit'] - (int) $was['hit'];
                $byshape[$shape]['blocksread'] += (int) $now['readblks'] - (int) $was['readblks'];
                $byshape[$shape]['blocksdirtied'] += (int) $now['dirtied'] - (int) $was['dirtied'];
                $byshape[$shape]['blockswritten'] += (int) $now['written'] - (int) $was['written'];
                $byshape[$shape]['walbytes'] += (int) $now['walbytes'] - (int) $was['walbytes'];
            }
            foreach ($out as $key => $entry) {
                $out[$key]['pgss'] = $byshape[$entry['shape']] ?? null;
                unset($byshape[$entry['shape']]);
            }
            if ($byshape) {
                $out['unmatched'] = $byshape;
            }
        }
        $this->pgss = null;
        return ["$request:sql" => $out];
    }

    /**
     * Switches Moodle's query log for every statement on or off for this connection.
     *
     * @param bool $on
     */
    private function sql_log(bool $on): void {
        global $DB;
        $property = new \ReflectionProperty(\moodle_database::class, 'dboptions');
        $options = $property->getValue($DB);
        $options['logall'] = $on;
        $property->setValue($DB, $options);
    }

    /**
     * Sums the spans of a request by name.
     *
     * @param string $request
     * @param array $spans
     * @return array
     */
    private function phases(string $request, array $spans): array {
        $phases = [];
        foreach ($spans as $span) {
            if ($span['ms'] === null || $span['name'] === 'lifecycle_lock') {
                continue;
            }
            $key = $request . ':' . $span['name'];
            $phases[$key] = $phases[$key] ?? ['count' => 0, 'dbreads' => 0, 'dbwrites' => 0, 'peakgrewkb' => 0, 'memdeltakb' => 0];
            $phases[$key]['count']++;
            foreach (['dbreads', 'dbwrites', 'peakgrewkb', 'memdeltakb'] as $field) {
                $phases[$key][$field] += (int) ($span['meta'][$field] ?? 0);
            }
        }
        return $phases;
    }

    /**
     * The host's SQL per phase is the same at 1, 100 and 625 slots, and the usage is loaded once per request.
     */
    public function test_the_sql_of_a_request_does_not_grow_with_the_slots(): void {
        global $DB;
        $this->resetAfterTest();
        // The column lists of the tables written are read once per process; read them before anything is counted.
        foreach (
            ['question_usages', 'question_attempts', 'question_attempt_steps', 'question_attempt_step_data',
                'adaptivequiz_attempt'] as $table
        ) {
            $DB->get_columns($table);
        }
        $profiles = [];
        foreach ([1, 100, 625] as $slots) {
            $profiles[$slots] = $this->profile($slots);
        }

        $dir = getenv('MOD_ADAPTIVEQUIZ_PROFILE_DIR');
        if ($dir && is_dir($dir)) {
            file_put_contents("$dir/slot-profile-v-3.0.json", json_encode($profiles, JSON_PRETTY_PRINT));
        }

        foreach ($profiles as $slots => $phases) {
            $this->assertSame(1, $phases['answer:quba_load']['count'], "$slots slots: the answer loads the usage once.");
            $this->assertSame(1, $phases['next:quba_load']['count'], "$slots slots: the next item loads the usage once.");
        }
        $sql = fn(array $phases) => array_map(
            fn($phase) => [$phase['count'], $phase['dbreads'], $phase['dbwrites']],
            array_filter($phases, fn($key) => !str_ends_with($key, ':sql'), ARRAY_FILTER_USE_KEY)
        );
        $this->assertSame($sql($profiles[1]), $sql($profiles[100]), json_encode([$profiles[1], $profiles[100]]));
        $this->assertSame($sql($profiles[1]), $sql($profiles[625]), json_encode([$profiles[1], $profiles[625]]));
    }

    /**
     * #29 DoD01/AK05 (Nacharbeitsauftrag 03.12.2026): the memory profile of a request up to 10,000 slots - a long run,
     * only with MOD_ADAPTIVEQUIZ_SLOTPROFILE=1 (no costly benchmark in every push). At 1, 100, 625, 2,500 and 10,000
     * slots: the SQL of every phase stays that of one slot, and of the memory only the load of the usage grows with the
     * slots (the question engine's rows: a required core cost). A phase of the host that grows with the slots would be
     * a materialisation of its own. Peaks and RSS are written to MOD_ADAPTIVEQUIZ_PROFILE_DIR.
     */
    public function test_the_memory_of_a_request_up_to_10000_slots(): void {
        global $DB;
        if (!getenv('MOD_ADAPTIVEQUIZ_SLOTPROFILE')) {
            $this->markTestSkipped('Long run: set MOD_ADAPTIVEQUIZ_SLOTPROFILE=1.');
        }
        $this->resetAfterTest();
        foreach (
            ['question_usages', 'question_attempts', 'question_attempt_steps', 'question_attempt_step_data',
                'adaptivequiz_attempt'] as $table
        ) {
            $DB->get_columns($table);
        }
        $profiles = [];
        foreach ([1, 100, 625, 2500, 10000] as $slots) {
            gc_collect_cycles();
            $profiles[$slots] = $this->profile($slots);
            $profiles[$slots]['process'] = ['peakkb' => intdiv(memory_get_peak_usage(true), 1024), 'rsskb' => $this->rss()];
        }
        $dir = getenv('MOD_ADAPTIVEQUIZ_PROFILE_DIR');
        if ($dir && is_dir($dir)) {
            file_put_contents("$dir/slot-memory-profile-v-3.0.json", json_encode($profiles, JSON_PRETTY_PRINT));
        }

        $sql = fn(array $phases) => array_map(
            fn($phase) => [$phase['count'], $phase['dbreads'], $phase['dbwrites']],
            array_filter($phases, fn($key) => $key !== 'process' && !str_ends_with($key, ':sql'), ARRAY_FILTER_USE_KEY)
        );
        foreach ([100, 625, 2500, 10000] as $slots) {
            $this->assertSame($sql($profiles[1]), $sql($profiles[$slots]), "SQL at $slots slots");
        }
        // Only the load of the usage may grow with the slots; every other phase of the host stays within 1 MB of its
        // value at one slot.
        foreach ($profiles[10000] as $phase => $values) {
            if ($phase === 'process' || str_ends_with($phase, ':quba_load') || str_ends_with($phase, ':sql')) {
                continue;
            }
            $this->assertLessThanOrEqual(
                ($profiles[1][$phase]['peakgrewkb'] ?? 0) + 1024,
                $values['peakgrewkb'],
                "$phase grows with the slots: " . json_encode([$profiles[1][$phase] ?? null, $values])
            );
        }
    }

    /**
     * The resident memory of this process.
     *
     * @return int|null kB
     */
    private function rss(): ?int {
        $status = @file_get_contents('/proc/self/status');
        return $status && preg_match('~^VmRSS:\s+(\d+)~m', $status, $m) ? (int) $m[1] : null;
    }
}
