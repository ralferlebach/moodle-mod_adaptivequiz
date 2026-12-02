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
 * Work that really runs at the same time, in processes of its own.
 *
 * The same pattern as in the CAT model's plugin, kept here so the host depends on nothing of it.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs a piece of work in several forked processes that start at the same instant.
 *
 * Each process opens a database connection of its own, waits for the common start, runs the work and writes
 * its answer - or the class and message of what it threw - to a file. It then replaces itself with /bin/true,
 * so that nothing of the parent - its connection, its destructors - is touched on exit. The races are real
 * ones, against the real database; nothing is run one after another.
 *
 * A test using it calls $this->preventResetByRollback(): inside the test's transaction the processes would
 * not see what the parent wrote, nor the parent what they wrote.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait mod_adaptivequiz_concurrent_processes {
    /** @var string Directory of the barriers of the test (barriers()). */
    private string $barrierdir = '';

    /**
     * The directory of the barriers of this test, made before the first fork so that every process sees it.
     *
     * Barriers order two processes where a test needs a certain interleaving (host #27): a process signals a name,
     * another one waits for it. Never a sleep for an order.
     *
     * @return string
     */
    protected function barriers(): string {
        if ($this->barrierdir === '') {
            $this->barrierdir = make_request_directory();
        }
        return $this->barrierdir;
    }

    /**
     * Signals a barrier.
     *
     * @param string $name
     */
    protected function signal(string $name): void {
        file_put_contents($this->barriers() . '/' . $name, '1');
    }

    /**
     * Waits for a barrier - at most a bound against a hanging test, not a timing of the test.
     *
     * @param string $name
     * @param int $seconds
     * @return bool whether it was signalled
     */
    protected function wait_for(string $name, int $seconds = 20): bool {
        $deadline = microtime(true) + $seconds;
        while (!is_file($this->barriers() . '/' . $name)) {
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(2000);
        }
        return true;
    }

    /**
     * Whether a barrier has been signalled, without waiting.
     *
     * @param string $name
     * @return bool
     */
    protected function signalled(string $name): bool {
        return is_file($this->barriers() . '/' . $name);
    }

    /**
     * Waits until some connection waits for a lock - a row lock, an advisory lock (PostgreSQL) or a user lock
     * (MariaDB/MySQL). The handshake that shows another process is blocked by what this one holds, instead of a pause.
     *
     * On MariaDB/MySQL the waits are only visible with the PROCESS privilege (the CI's root user has it). Without
     * it the handshake cannot be observed: then the caller pauses (see hold_until_waited()) and the test says so.
     * INFORMATION_SCHEMA.INNODB_LOCK_WAITS is not enough there: on MariaDB 11.4 a locking read that waits while the
     * optimizer reads a row by its primary key (state `Statistics`) is missing from INNODB_TRX and INNODB_LOCK_WAITS
     * (measured 02.12.2026), so the InnoDB monitor (`SHOW ENGINE INNODB STATUS`), which lists every lock wait, is
     * read as well.
     *
     * @param int $seconds bound against a hanging test
     * @return bool|null whether a waiting connection was seen; null when waits cannot be observed here
     */
    protected function wait_for_lock_waiter(int $seconds = 10): ?bool {
        global $DB;
        if ($DB->get_dbfamily() === 'postgres') {
            $sql = 'SELECT COUNT(1) FROM pg_locks WHERE NOT granted';
        } else {
            $sql = "SELECT (SELECT COUNT(1) FROM information_schema.INNODB_LOCK_WAITS)
                         + (SELECT COUNT(1) FROM information_schema.PROCESSLIST
                             WHERE STATE IN ('User lock', 'Waiting for user lock'))";
        }
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            try {
                $waiting = (int) $DB->get_field_sql($sql);
            } catch (\dml_exception $e) {
                return null;
            }
            if ($waiting > 0 || ($DB->get_dbfamily() === 'mysql' && $this->innodb_lock_wait())) {
                return true;
            }
            usleep(5000);
        }
        return false;
    }

    /**
     * MariaDB/MySQL: whether the InnoDB monitor lists a transaction waiting for a lock.
     *
     * @return bool
     */
    private function innodb_lock_wait(): bool {
        global $DB;
        try {
            $status = $DB->get_records_sql('SHOW ENGINE INNODB STATUS');
        } catch (\dml_exception $e) {
            return false;
        }
        foreach ($status as $row) {
            foreach ((array) $row as $value) {
                if (strpos((string) $value, 'FOR THIS LOCK TO BE GRANTED') !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Holds on until another process waits for a lock this one holds - observed where possible, else a pause of half a
     * second (the only interleaving that cannot be shown here; recorded in the result).
     *
     * @return string 'seen', 'unobservable' or 'notseen'
     */
    protected function hold_until_waited(): string {
        $seen = $this->wait_for_lock_waiter();
        if ($seen === null) {
            usleep(500000);
            return 'unobservable';
        }
        return $seen ? 'seen' : 'notseen';
    }

    /**
     * In the process that removes: signals each step of taking a person's locks (`person:locking`, `person:locked`).
     */
    protected function announce_person_locks(): void {
        \mod_adaptivequiz\local\attempt\lifecycle::simulate_fault(function (string $name): void {
            if (strpos($name, 'person:') === 0 && !$this->signalled($name)) {
                $this->signal($name);
            }
        });
    }

    /**
     * In the process that holds a person's lock: holds on until the other process is taking the person's locks
     * (announce_person_locks()) and shows that it has not got them while this one holds the item lock. Moodle's lock
     * factories poll; their waits leave no trace in the database, so the handshake runs over the barriers.
     *
     * @return string 'seen' or 'notseen'
     */
    protected function hold_until_person_waits(): string {
        if (!$this->wait_for('person:locking', 10)) {
            return 'notseen';
        }
        usleep(200000);
        return $this->signalled('person:locked') ? 'notseen' : 'seen';
    }

    /**
     * Skips the test where processes cannot be forked.
     */
    protected function require_concurrent_processes(): void {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_exec') || !is_executable('/bin/true')) {
            // In CI the concurrency tests are required (audit 18.10.): a skip there would pass for green.
            if (getenv('CATQUIZ_REQUIRE_CONCURRENCY') === '1') {
                $this->fail('CATQUIZ_REQUIRE_CONCURRENCY=1, but pcntl or /bin/true is missing: the concurrency test cannot run.');
            }
            $this->markTestSkipped('Needs pcntl and /bin/true to run requests at the same time.');
        }
    }

    /**
     * Runs the work in several processes at the same instant.
     *
     * @param int $processes
     * @param callable $work Gets the number of the process; returns something json can encode.
     * @return array[] One answer per process, in their order: ['ok' => mixed] or ['error' => string].
     */
    protected function at_the_same_time(int $processes, callable $work): array {
        global $CFG;
        $dir = make_request_directory();
        $start = microtime(true) + 0.4;
        $children = [];
        for ($i = 0; $i < $processes; $i++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('Could not fork.');
            }
            if ($pid === 0) {
                try {
                    global $DB;
                    $DB = \moodle_database::get_driver_instance($CFG->dbtype, $CFG->dblibrary);
                    $DB->connect($CFG->dbhost, $CFG->dbuser, $CFG->dbpass, $CFG->dbname, $CFG->prefix, $CFG->dboptions);
                    while (microtime(true) < $start) {
                        usleep(200);
                    }
                    $answer = ['ok' => $work($i)];
                } catch (\Throwable $e) {
                    $answer = ['error' => get_class($e) . ': ' . $e->getMessage()];
                }
                file_put_contents("$dir/$i.json", json_encode($answer));
                pcntl_exec('/bin/true');
                exit(0);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        // The reset after the test empties only the tables this process wrote to; what the processes wrote
        // it does not know. Every table counts as written, or their rows would stay for the next tests.
        global $DB;
        foreach ($DB->get_tables(false) as $table) {
            \testing_util::set_table_modified_by_sql('UPDATE ' . $DB->get_prefix() . $table . ' SET');
        }
        $answers = [];
        for ($i = 0; $i < $processes; $i++) {
            $file = "$dir/$i.json";
            $answers[] = is_file($file) ? json_decode(file_get_contents($file), true) : ['error' => 'no answer'];
        }
        return $answers;
    }
}
