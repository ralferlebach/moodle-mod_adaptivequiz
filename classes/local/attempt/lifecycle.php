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

namespace mod_adaptivequiz\local\attempt;

use coding_exception;
use mod_adaptivequiz\local\request_timing;
use moodle_exception;
use question_engine;
use question_usage_by_activity;
use stdClass;

/**
 * The lifecycle of an attempt: start, writes of its usage, abort, deletion (host #27).
 *
 * The contract, in the order the locks are taken:
 *
 * 1. The Moodle lock of the person (`adaptivequiz_itemadministration_<activity>_<user>`, then
 *    `adaptivequiz_attemptcreate_<activity>_<user>`), where a path needs one. No path waits for a Moodle lock while it
 *    holds a database lock of this contract.
 * 2. The row of the activity, inside a transaction: shared by everything that adds to an attempt - the first
 *    initialization and every write of a usage -, exclusive for a reset and the deletion of the activity. A reset waits
 *    for the writes running, and no write or start runs during a reset. Shared locks do not wait for each other: the
 *    starts of different people in one activity run side by side. A Moodle lock has no shared mode; one exclusive lock
 *    per activity would make all first starts of a class wait for each other.
 * 3. The row of the attempt: shared by a write of its usage, exclusive for the deletion of that attempt.
 *
 * The database sees every lock of 2. and 3.: a deadlock among them is detected and broken by it, not left to hang.
 *
 * Start (AK02), in two atomic steps:
 * - initialize(): the activity shared, the insert and the callback of the CAT model - one transaction. A failure leaves
 *   no row and no CAT row.
 * - bind(), with the first question: the usage saved and bound to the attempt - one transaction, with the attempt's
 *   row held and checked (still there, in progress, no usage yet). A failure leaves no usage.
 * Between the two, `uniqueid = 0` is a consistent state - no usage exists, none can be orphaned - and the next request
 * goes on from it. It is no proof of an abort (see abort_initialization()). Engine, adapter and tools rely on
 * `uniqueid = 0` before the first question; a usage created with the row would break that (tested 01.12.2026).
 *
 * What a transaction cannot take back: the session cache of the CAT model (the start time of the attempt id) and a
 * generation counter of its statistics. Neither is read for an attempt that does not exist; the id is not used again
 * on PostgreSQL. A CAT model can drop such state in `post_abort_attempt_callback($adaptivequiz, $attemptrow)`, called
 * after the rollback where it has one.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lifecycle {
    /** @var string[] The steps of a first initialization, in their order; a fault can be injected before each. */
    public const INIT_STEPS = ['lock', 'insert', 'callback', 'commit'];

    /** @var string[] The steps of a write of a usage, and of binding the first usage (prefix 'write:' or 'bind:'). */
    public const WRITE_STEPS = ['lock', 'write', 'commit'];

    /** @var int Seconds an attempt must be old before abort_initialization() may remove it. */
    public const ABORT_MINIMUM_AGE = 60;

    /** @var \Closure|null Unit tests only: called with the name of each step before it runs; may throw. */
    private static ?\Closure $fault = null;

    /**
     * Unit tests only: a function called before each step, which may throw.
     *
     * @param \Closure|null $fault gets the step name ('init:insert', 'write:commit', ...); null switches it off.
     */
    public static function simulate_fault(?\Closure $fault): void {
        self::$fault = $fault;
    }

    /**
     * Runs the fault hook for a step.
     *
     * @param string $step
     */
    private static function step(string $step): void {
        if (self::$fault !== null) {
            (self::$fault)($step);
        }
    }

    /**
     * Locks a row inside the transaction running and says whether it exists.
     *
     * @param string $table 'adaptivequiz' or 'adaptivequiz_attempt'
     * @param int $id
     * @param bool $exclusive
     * @return stdClass|null the row, null when there is none
     */
    private static function lock_row(string $table, int $id, bool $exclusive): ?stdClass {
        global $DB;
        if (!$DB->is_transaction_started()) {
            throw new coding_exception('A lifecycle lock is held by a transaction - start one first.');
        }
        $mode = 'row';
        $clause = '';
        switch ($DB->get_dbfamily()) {
            case 'postgres':
                $clause = $exclusive ? ' FOR UPDATE' : ' FOR SHARE';
                break;
            case 'mysql':
                $clause = $exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE';
                break;
            default:
                // Other databases are not supported by this plugin; the row is read without a lock.
                $mode = 'none';
        }
        request_timing::start('lifecycle_lock');
        $rows = $DB->get_records_sql("SELECT * FROM {{$table}} WHERE id = :id" . $clause, ['id' => $id]);
        $row = $rows ? reset($rows) : null;
        // Numbers and flags only reach a span: which row, which mode, whether it was locked and found.
        request_timing::stop('lifecycle_lock', [
            'activity' => $table === 'adaptivequiz',
            'exclusive' => $exclusive,
            'locked' => $mode !== 'none',
            'found' => $row !== null,
        ]);
        return $row;
    }

    /**
     * Holds the activity's row shared in the transaction running; the activity must exist.
     *
     * @param int $instanceid
     * @throws moodle_exception attemptlost when the activity is gone (deleted meanwhile)
     */
    public static function share_activity(int $instanceid): void {
        if (self::lock_row('adaptivequiz', $instanceid, false) === null) {
            throw self::lost('activity', $instanceid);
        }
    }

    /**
     * Holds the activity's row exclusively in the transaction running: for a reset or the deletion of the activity.
     * Returns when the writes and starts running in it have committed; new ones wait until this transaction ends.
     *
     * @param int $instanceid
     * @return bool whether the activity exists
     */
    public static function claim_activity(int $instanceid): bool {
        return self::lock_row('adaptivequiz', $instanceid, true) !== null;
    }

    /**
     * The error of a lost attempt, machine-readable in its debug info: `lifecycle:<what>:<id>`.
     *
     * @param string $what 'activity', 'attempt', 'usage', 'state'
     * @param int $id
     * @return moodle_exception
     */
    private static function lost(string $what, int $id): moodle_exception {
        return new moodle_exception('attemptlost', 'adaptivequiz', '', null, "lifecycle:{$what}:{$id}");
    }

    /**
     * The first initialization of an attempt (AK02): the row and the callback of the CAT model, in one transaction.
     *
     * The caller holds the creation lock of the person and has found no attempt in progress. The usage follows with
     * the first question, in bind().
     *
     * @param stdClass $row the attempt row to insert (instance, userid, ...); gets its id
     * @param callable|null $callback the CAT model's post_create_attempt_callback, as fn(stdClass $row): void
     * @param callable|null $onabort the CAT model's post_abort_attempt_callback, as fn(stdClass $row): void
     */
    public static function initialize(stdClass $row, ?callable $callback = null, ?callable $onabort = null): void {
        global $DB;
        $row->uniqueid = 0;
        $transaction = $DB->start_delegated_transaction();
        try {
            self::step('init:lock');
            self::share_activity((int) $row->instance);
            self::step('init:insert');
            $row->id = (int) $DB->insert_record('adaptivequiz_attempt', $row);
            self::step('init:callback');
            if ($callback !== null) {
                $callback($row);
            }
            self::step('init:commit');
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $aborted = clone $row;
            $row->id = null;
            try {
                $transaction->rollback($e);
            } finally {
                if ($onabort !== null && !empty($aborted->id)) {
                    try {
                        $onabort($aborted);
                    } catch (\Throwable $ignored) {
                        // The rollback stands; what the CAT model keeps outside the database is its own.
                        debugging('post_abort_attempt_callback failed: ' . $ignored->getMessage(), DEBUG_DEVELOPER);
                    }
                }
            }
        }
    }

    /**
     * Writes to the usage of a running attempt (AK01, AK05): in a transaction, with the activity shared and the
     * attempt's row shared, after checking that the attempt still exists, is in progress and owns the usage.
     *
     * A reset or a deletion that runs meanwhile waits for the write; one that ran before leaves the write nothing to
     * write to - it ends with `attemptlost` instead of question attempts for a usage that is gone.
     *
     * @param int $instanceid
     * @param int $usageid the usage written to
     * @param callable $write fn(stdClass $attemptrow): mixed
     * @return mixed what $write returns
     */
    public static function write(int $instanceid, int $usageid, callable $write) {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            self::step('write:lock');
            self::share_activity($instanceid);
            $id = $usageid > 0
                ? $DB->get_field('adaptivequiz_attempt', 'id', ['uniqueid' => $usageid, 'instance' => $instanceid])
                : false;
            $attempt = $id ? self::lock_row('adaptivequiz_attempt', (int) $id, false) : null;
            if ($attempt === null || (int) $attempt->uniqueid !== $usageid) {
                throw self::lost('usage', $usageid);
            }
            if ($attempt->attemptstate !== attempt_state::IN_PROGRESS) {
                throw self::lost('state', (int) $attempt->id);
            }
            self::step('write:write');
            $result = $write($attempt);
            self::step('write:commit');
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * Saves a usage of a running attempt under write().
     *
     * @param int $instanceid
     * @param question_usage_by_activity $quba
     */
    public static function save_usage(int $instanceid, question_usage_by_activity $quba): void {
        self::write($instanceid, (int) $quba->get_id(), fn() => question_engine::save_questions_usage_by_activity($quba));
    }

    /**
     * Saves the first usage of an attempt and binds it (AK01, AK02), in one transaction with the attempt's row held: it
     * must still exist, be in progress and have no usage yet. The usage of a reset or deleted attempt is not saved.
     *
     * @param int $instanceid
     * @param int $attemptid
     * @param question_usage_by_activity $quba
     */
    public static function bind(int $instanceid, int $attemptid, question_usage_by_activity $quba): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            self::step('bind:lock');
            self::share_activity($instanceid);
            $attempt = self::lock_row('adaptivequiz_attempt', $attemptid, true);
            if ($attempt === null || (int) $attempt->instance !== $instanceid) {
                throw self::lost('attempt', $attemptid);
            }
            if ($attempt->attemptstate !== attempt_state::IN_PROGRESS) {
                throw self::lost('state', $attemptid);
            }
            if ((int) $attempt->uniqueid !== 0) {
                throw new coding_exception('The question usage of this attempt is already set.');
            }
            self::step('bind:write');
            question_engine::save_questions_usage_by_activity($quba);
            $DB->set_field('adaptivequiz_attempt', 'uniqueid', $quba->get_id(), ['id' => $attemptid]);
            self::step('bind:commit');
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * Binds a usage saved by the caller to an attempt - the API `attempt::set_quba_id()` of tools and tests that build
     * their own usage (local_catquiz's tests, its benchmark). Under the lifecycle locks, for an attempt still in
     * progress. An attempt without a usage gets it; an empty usage that exists is replaced and deleted, which orphans
     * nothing. A usage with questions is never replaced.
     *
     * @param int $instanceid
     * @param int $attemptid
     * @param int $usageid the usage to bind, saved
     * @return bool false when the attempt has this or another usage with questions already (the caller refuses)
     */
    public static function adopt_usage(int $instanceid, int $attemptid, int $usageid): bool {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            self::share_activity($instanceid);
            $attempt = self::lock_row('adaptivequiz_attempt', $attemptid, true);
            if ($attempt === null || (int) $attempt->instance !== $instanceid) {
                throw self::lost('attempt', $attemptid);
            }
            if ($attempt->attemptstate !== attempt_state::IN_PROGRESS) {
                throw self::lost('state', $attemptid);
            }
            $current = (int) $attempt->uniqueid;
            // Replaced is only an empty usage that exists - the attempt's own from its start; never one with
            // questions, never the same one twice, and never a usage that is not there (it cannot be told apart).
            $replaceable = $current === 0 || ($current !== $usageid
                && $DB->record_exists('question_usages', ['id' => $current])
                && !$DB->record_exists('question_attempts', ['questionusageid' => $current]));
            if (!$replaceable) {
                $transaction->allow_commit();
                return false;
            }
            $DB->set_field('adaptivequiz_attempt', 'uniqueid', $usageid, ['id' => $attemptid]);
            if ($current > 0) {
                question_engine::delete_questions_usage_by_activity($current);
                $DB->delete_records('question_usages', ['id' => $current]);
            }
            $transaction->allow_commit();
            return true;
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * Holds an attempt for its own deletion: the activity shared, the attempt's row exclusive (AK03).
     *
     * @param int $instanceid
     * @param int $attemptid
     * @return stdClass|null the row as it is now, null when it is gone or of another activity
     */
    public static function claim_attempt(int $instanceid, int $attemptid): ?stdClass {
        global $DB;
        if (self::lock_row('adaptivequiz', $instanceid, false) === null) {
            return null;
        }
        $row = self::lock_row('adaptivequiz_attempt', $attemptid, true);
        return ($row !== null && (int) $row->instance === $instanceid) ? $row : null;
    }

    /**
     * Removes an attempt whose initialization truly failed (AK04) - safe to call from anywhere, also from the lab.
     *
     * `uniqueid = 0` alone is no proof: the attempt may be in its first initialization right now, or between its
     * start and its first question. An attempt is removed only when all of this holds, checked under its locks:
     * - it is in progress, of this activity and at least ABORT_MINIMUM_AGE seconds old;
     * - no request works on it: the item lock and the creation lock of its person are free;
     * - its usage has no question attempt (or it has no usage, from before this version);
     * - it is still the same row when it is removed (deleted as by delattempt.php, with the CAT model's callback).
     *
     * @param stdClass $adaptivequiz
     * @param int $attemptid
     * @param int|null $now for tests
     * @return string 'aborted' or why not: 'gone', 'state', 'young', 'busy', 'questions'
     */
    public static function abort_initialization(stdClass $adaptivequiz, int $attemptid, ?int $now = null): string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
        $row = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid, 'instance' => $adaptivequiz->id]);
        if (!$row) {
            return 'gone';
        }
        $factory = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz');
        $held = [];
        try {
            foreach (['adaptivequiz_itemadministration_', 'adaptivequiz_attemptcreate_'] as $prefix) {
                $lock = $factory->get_lock($prefix . $adaptivequiz->id . '_' . $row->userid, 0);
                if (!$lock) {
                    return 'busy';
                }
                $held[] = $lock;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $verdict = self::abortable(self::claim_attempt((int) $adaptivequiz->id, $attemptid), $now ?? time());
                if ($verdict === 'aborted') {
                    adaptivequiz_delete_attempt($adaptivequiz, $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid]));
                }
                $transaction->allow_commit();
                return $verdict;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            foreach (array_reverse($held) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Whether a locked attempt row may be removed as an aborted initialization.
     *
     * @param stdClass|null $row
     * @param int $now
     * @return string 'aborted' or the reason against it
     */
    private static function abortable(?stdClass $row, int $now): string {
        global $DB;
        if ($row === null) {
            return 'gone';
        }
        if ($row->attemptstate !== attempt_state::IN_PROGRESS) {
            return 'state';
        }
        if ($now - (int) $row->timecreated < self::ABORT_MINIMUM_AGE) {
            return 'young';
        }
        if ((int) $row->uniqueid > 0 && $DB->record_exists('question_attempts', ['questionusageid' => $row->uniqueid])) {
            return 'questions';
        }
        return 'aborted';
    }

    /**
     * A read-only inventory of what the lifecycle should never leave (AK05) - nothing is repaired.
     *
     * @param int|null $instanceid one activity, or all
     * @return array counts and up to 50 ids per kind: rows without their usage, usages of the module without a row,
     *     rows in progress without a usage (from before this version)
     */
    public static function inventory(?int $instanceid = null): array {
        global $DB;
        $where = $instanceid ? ' AND a.instance = :instance' : '';
        $params = $instanceid ? ['instance' => $instanceid] : [];
        $kinds = [
            'attempt_without_usage' => "SELECT a.id FROM {adaptivequiz_attempt} a
                LEFT JOIN {question_usages} qu ON qu.id = a.uniqueid
                WHERE a.uniqueid > 0 AND qu.id IS NULL{$where} ORDER BY a.id",
            'unbound_in_progress' => "SELECT a.id FROM {adaptivequiz_attempt} a
                WHERE a.uniqueid = 0 AND a.attemptstate = :inprogress{$where} ORDER BY a.id",
        ];
        if (!$instanceid) {
            $kinds['usage_without_attempt'] = "SELECT qu.id FROM {question_usages} qu
                LEFT JOIN {adaptivequiz_attempt} a ON a.uniqueid = qu.id
                WHERE qu.component = :component AND a.id IS NULL ORDER BY qu.id";
        }
        $params += ['inprogress' => attempt_state::IN_PROGRESS, 'component' => 'mod_adaptivequiz'];
        $result = [];
        foreach ($kinds as $kind => $sql) {
            $ids = array_map('intval', $DB->get_fieldset_sql($sql, $params));
            $result[$kind] = ['count' => count($ids), 'ids' => array_slice($ids, 0, 50)];
        }
        return $result;
    }
}
