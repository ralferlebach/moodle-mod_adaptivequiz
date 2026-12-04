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

use advanced_testcase;
use context_course;
use context_module;
use mod_adaptivequiz\cat_session;
use stdClass;

/**
 * How the host's share of a request grows with the length of the attempt (mod_adaptivequiz #29).
 *
 * One answer and one next item, each as its own request, at 1, 100 and 625 slots, through the built-in algorithm (this
 * branch carries no test CAT model). Per phase the SQL statements (read, written) and the memory are taken from the
 * host's spans. The host's SQL must not grow with the slots: the question engine reads a usage with a fixed number of
 * statements, however many rows they return; a statement per slot would be an N+1. The usage is loaded once per
 * request. Memory is recorded, not judged (AK05).
 *
 * With MOD_ADAPTIVEQUIZ_PROFILE_DIR set, the profile is written there as slot-profile-ALiSe-v-1.2.0-legacy.json.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_adaptivequiz\cat_session
 * @covers     \mod_adaptivequiz\local\attempt
 */
final class slot_scaling_test extends advanced_testcase {
    /** @var stdClass */
    private stdClass $course;

    /** @var int */
    private int $categoryid;

    /** @var int[] Questions of the pool - more than the longest attempt. */
    private array $questionids = [];

    /**
     * Resets the timing.
     */
    protected function tearDown(): void {
        request_timing::reset_request();
        parent::tearDown();
    }

    /**
     * The phases of the two requests at a length of the attempt.
     *
     * @param int $slots slots before the request: answered ones and the one on the screen
     * @param int $length minimum and maximum number of questions of the activity
     * @return array phase => [count, dbreads, dbwrites, peakgrewkb, memdeltakb]
     */
    private function profile(int $slots, int $length = 1000): array {
        global $DB;
        $adaptivequiz = $this->getDataGenerator()->get_plugin_generator('mod_adaptivequiz')->create_instance([
            'course' => $this->course->id, 'questionpool' => [$this->categoryid], 'lowestlevel' => 1, 'highestlevel' => 5,
            'startinglevel' => 3, 'minimumquestions' => $length, 'maximumquestions' => $length, 'standarderror' => 0.001,
        ]);
        $adaptivequiz->context = context_module::instance($adaptivequiz->cmid);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // The first question, as a first request; then the attempt is grown to the length - outside of any span.
        $attempt = new attempt($adaptivequiz, $user->id);
        $attempt->set_level(3);
        cat_session::run_item_administration(0, $adaptivequiz, $adaptivequiz->context, $attempt);
        $row = $DB->get_record('adaptivequiz_attempt', ['userid' => $user->id], '*', MUST_EXIST);
        $quba = \question_engine::load_questions_usage_by_activity((int) $row->uniqueid);
        $used = array_map(fn($slot) => (int) $quba->get_question($slot)->id, $quba->get_slots());
        $free = array_values(array_diff($this->questionids, $used));
        // Setup, not measured: the definitions of the questions the attempt grows by, read in one go into the cache the
        // question bank reads them from, instead of one query each.
        \cache::make('core', 'questiondata')->get_many(array_slice($free, 0, max(0, $slots - 1)));
        for ($i = 1; $i < $slots; $i++) {
            $last = max($quba->get_slots());
            $quba->process_action($last, ['answer' => $i % 2, '-submit' => 1]);
            $quba->finish_question($last);
            $quba->start_question($quba->add_question(\question_bank::load_question(array_shift($free))));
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
        $slot = $slots;
        cat_session::process_administered_item_result(
            (int) $row->uniqueid,
            $adaptivequiz,
            new attempt($adaptivequiz, $user->id),
            // As attempt.php processes it.
            fn(\question_usage_by_activity $quba) => cat_session::process_response(
                $quba,
                time(),
                $quba->prepare_simulated_post_data([$slot => ['answer' => true]])
            ),
            $adaptivequiz->context
        );
        $phases += $this->phases('answer', request_timing::get_spans());
        $phases += $this->sql_log_end('answer', $sqlfrom);

        // The next item, as its own request.
        request_timing::reset_request();
        $sqlfrom = $this->sql_log_start();
        $next = new attempt($adaptivequiz, $user->id);
        $next->set_level(3);
        cat_session::run_item_administration((int) $row->uniqueid, $adaptivequiz, $adaptivequiz->context, $next);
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
     * A course with a pool of questions on every level, so that the algorithm finds a question wherever its estimate
     * goes; the column lists of the tables written are read once per process - read before anything is counted.
     *
     * @param int $questions
     */
    private function pool(int $questions): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $this->course = $generator->create_course();
        $category = $questiongenerator->create_question_category(
            ['contextid' => context_course::instance($this->course->id)->id]
        );
        $this->categoryid = (int) $category->id;
        // Setup, not measured: the observers of the question bank (local_catquiz looks up whether a new question is a CAT
        // item) are kept out; with 10,000 questions in one test transaction they dominate the run.
        $sink = $this->redirectEvents();
        for ($i = 0; $i < $questions; $i++) {
            $question = $questiongenerator->create_question('truefalse', null, ['category' => $category->id]);
            $questiongenerator->create_question_tag(['questionid' => $question->id, 'tag' => 'adpq_' . (1 + $i % 5)]);
            $this->questionids[] = (int) $question->id;
            if ($i % 500 === 499) {
                $this->analyze();
            }
        }
        $sink->close();
        $this->analyze();
        foreach (
            ['question_usages', 'question_attempts', 'question_attempt_steps', 'question_attempt_step_data',
                'adaptivequiz_attempt'] as $table
        ) {
            $DB->get_columns($table);
        }
    }

    /**
     * A database in use has statistics of its tables; this test transaction writes thousands of rows, and PostgreSQL
     * would plan the loads of questions as for empty tables. Taken in, as autovacuum would (setup, not measured).
     */
    private function analyze(): void {
        global $DB;
        if ($DB->get_dbfamily() !== 'postgres') {
            return;
        }
        foreach (['question', 'question_versions', 'question_bank_entries', 'question_categories', 'tag', 'tag_instance'] as $t) {
            $DB->execute('ANALYZE {' . $t . '}');
        }
    }

    /**
     * The host's SQL per phase of the usage is the same at 1, 100 and 625 slots, and the usage is loaded once per
     * request. The built-in algorithm's own steps (selecting, estimating) are recorded, not judged here.
     */
    public function test_the_sql_of_a_request_does_not_grow_with_the_slots(): void {
        $this->resetAfterTest();
        $this->pool(650);

        $profiles = [];
        foreach ([1, 100, 625] as $slots) {
            $profiles[$slots] = $this->profile($slots);
        }

        $dir = getenv('MOD_ADAPTIVEQUIZ_PROFILE_DIR');
        if ($dir && is_dir($dir)) {
            file_put_contents("$dir/slot-profile-ALiSe-v-1.2.0-legacy.json", json_encode($profiles, JSON_PRETTY_PRINT));
        }

        $host = ['answer:quba_load', 'answer:quba_save', 'next:quba_load', 'next:quba_save', 'next:quba_add',
            'next:quba_start'];
        $sql = fn(array $phases) => array_map(
            fn($name) => [$name, $phases[$name]['count'] ?? 0, $phases[$name]['dbreads'] ?? 0, $phases[$name]['dbwrites'] ?? 0],
            $host
        );
        foreach ($profiles as $slots => $phases) {
            $this->assertSame(1, $phases['answer:quba_load']['count'], "$slots slots: the answer loads the usage once.");
            $this->assertSame(1, $phases['next:quba_load']['count'], "$slots slots: the next item loads the usage once.");
        }
        $this->assertSame($sql($profiles[1]), $sql($profiles[100]), json_encode([$profiles[1], $profiles[100]]));
        $this->assertSame($sql($profiles[1]), $sql($profiles[625]), json_encode([$profiles[1], $profiles[625]]));
    }

    /**
     * #29 DoD01/AK05 (Nacharbeitsauftrag 03.12.2026): the memory profile of a request up to 10,000 slots - a long run,
     * only with MOD_ADAPTIVEQUIZ_SLOTPROFILE=1 (no costly benchmark in every push). At 1, 100, 625, 2,500 and 10,000
     * slots the SQL of the host's phases of the usage stays that of one slot; of their memory only the load of the usage
     * grows with the slots (the question engine's rows: a required core cost). Peaks and RSS are written to
     * MOD_ADAPTIVEQUIZ_PROFILE_DIR. The built-in algorithm's own steps are recorded, not judged.
     */
    public function test_the_memory_of_a_request_up_to_10000_slots(): void {
        if (!getenv('MOD_ADAPTIVEQUIZ_SLOTPROFILE')) {
            $this->markTestSkipped('Long run: set MOD_ADAPTIVEQUIZ_SLOTPROFILE=1.');
        }
        $this->resetAfterTest();
        $this->pool(10050);
        $profiles = [];
        foreach ([1, 100, 625, 2500, 10000] as $slots) {
            gc_collect_cycles();
            $profiles[$slots] = $this->profile($slots, 20000);
            $profiles[$slots]['process'] = ['peakkb' => intdiv(memory_get_peak_usage(true), 1024), 'rsskb' => $this->rss()];
        }
        $dir = getenv('MOD_ADAPTIVEQUIZ_PROFILE_DIR');
        if ($dir && is_dir($dir)) {
            file_put_contents("$dir/slot-memory-profile-ALiSe-v-1.2.0-legacy.json", json_encode($profiles, JSON_PRETTY_PRINT));
        }
        $host = ['answer:quba_load', 'answer:quba_save', 'next:quba_load', 'next:quba_save', 'next:quba_add',
            'next:quba_start'];
        $sql = fn(array $phases) => array_map(
            fn($name) => [$name, $phases[$name]['count'] ?? 0, $phases[$name]['dbreads'] ?? 0, $phases[$name]['dbwrites'] ?? 0],
            $host
        );
        foreach ([100, 625, 2500, 10000] as $slots) {
            $this->assertSame($sql($profiles[1]), $sql($profiles[$slots]), "SQL at $slots slots");
        }
        foreach (['answer:quba_save', 'next:quba_save', 'next:quba_add', 'next:quba_start'] as $phase) {
            $this->assertLessThanOrEqual(
                ($profiles[1][$phase]['peakgrewkb'] ?? 0) + 1024,
                $profiles[10000][$phase]['peakgrewkb'] ?? 0,
                "$phase grows with the slots: " . json_encode([$profiles[1][$phase] ?? null, $profiles[10000][$phase] ?? null])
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
