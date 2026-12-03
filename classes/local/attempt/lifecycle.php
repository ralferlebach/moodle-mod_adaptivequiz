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
 * 1. The Moodle locks of the person (`adaptivequiz_itemadministration_<activity>_<user>`, then
 *    `adaptivequiz_attemptcreate_<activity>_<user>`). A request holds the item lock for a whole phase of an attempt:
 *    selecting and binding an item, processing an answer with the CAT model's callback and the host's counters,
 *    completing, resuming. A reset and every deletion take both locks of each person whose attempts they remove
 *    (lock_person(), 01.12.2026 evening): they wait until the phase running has ended, and no phase of that person
 *    starts while they remove - no CAT write, no counter, no grade for an attempt that is gone. No path waits for a
 *    Moodle lock while it holds a database lock of this contract; the locks of several people are taken in the order
 *    of their user ids.
 * 2. The row of the activity, inside a transaction: shared by everything that adds to an attempt - the first
 *    initialization and every write of a usage -, exclusive while a reset reads its generation and for the deletion of
 *    the activity. Shared locks do not wait for each other: the starts of different people in one activity run side
 *    by side. A Moodle lock has no shared mode; one exclusive lock per activity would make all first starts of a class
 *    wait for each other.
 * 3. The row of the attempt: shared by a write of its usage, exclusive for binding its first usage and for its
 *    deletion.
 *
 * The database sees every lock of 2. and 3.: a deadlock among them is detected and broken by it, not left to hang.
 * Every usage written or bound is checked to be one of the activity (component, context of its course module) and, on
 * binding, to belong to no other attempt.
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

    /** @var string[] The steps of a write of a usage (prefix 'write:'); binding the first usage has all but 'found' ('bind:'). */
    public const WRITE_STEPS = ['lock', 'found', 'write', 'commit'];

    /** @var int Seconds since binding the first usage failed before abort_initialization() may remove the attempt. */
    public const ABORT_MINIMUM_AGE = 60;

    /** @var string[] Prefixes of the Moodle locks of a person in an activity, in the order they are taken. */
    public const PERSON_LOCKS = ['adaptivequiz_itemadministration_', 'adaptivequiz_attemptcreate_'];

    /** @var int Seconds a reset or a deletion waits for the requests of a person to end (lock_person()). */
    public static int $personlocktimeout = 30;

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
     * A named point of a phase outside this class (`answer:saved`, `item:selected`): the fault hook of tests runs there,
     * as before each step here. Nothing happens in production.
     *
     * @param string $name
     */
    public static function checkpoint(string $name): void {
        self::step($name);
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
     * Whether an exception says the attempt is gone (as opposed to a technical failure).
     *
     * @param \Throwable $e
     * @return bool
     */
    public static function is_lost(\Throwable $e): bool {
        return $e instanceof moodle_exception && $e->errorcode === 'attemptlost';
    }

    /**
     * Takes the Moodle locks of a person in an activity: item administration, then creation (point 1 of the contract).
     *
     * For a reset and every deletion - before any database lock of this contract is held.
     *
     * @param int $instanceid
     * @param int $userid
     * @param int|null $timeout seconds per lock; null: $personlocktimeout
     * @return \core\lock\lock[]|null the locks held, to be given to release(); null when one was not had in time
     */
    public static function lock_person(int $instanceid, int $userid, ?int $timeout = null): ?array {
        $factory = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz');
        $held = [];
        self::step('person:locking');
        request_timing::start('lifecycle_person');
        foreach (self::PERSON_LOCKS as $prefix) {
            $lock = $factory->get_lock($prefix . $instanceid . '_' . $userid, $timeout ?? self::$personlocktimeout);
            if (!$lock) {
                self::release($held);
                request_timing::stop('lifecycle_person', ['acquired' => false]);
                return null;
            }
            $held[] = $lock;
        }
        request_timing::stop('lifecycle_person', ['acquired' => true]);
        self::step('person:locked');
        return $held;
    }

    /**
     * The start of a phase of a person, under their item lock (host #27, re-audit 02.12.2026): waits until a deletion of
     * the activity that holds its row is visible, and fails with attemptlost when the activity is gone - before the
     * phase writes anything (a CAT write, a counter, a grade).
     *
     * A deletion of the activity releases the people's locks once it holds the activity; it commits later, inside an
     * outer transaction of Moodle perhaps much later. A phase that takes the item lock in between waits here, on the
     * activity row, until that commit - a database lock, held exactly as long as the deletion's transaction. The
     * shared lock is held for this check only (its own short transaction), or until the caller's transaction ends.
     *
     * @param int $instanceid
     * @throws moodle_exception attemptlost when the activity is gone
     */
    public static function admit(int $instanceid): void {
        global $DB;
        self::step('phase:admitting');
        $transaction = $DB->start_delegated_transaction();
        try {
            self::share_activity($instanceid);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        self::step('phase:admitted');
    }

    /**
     * Releases locks of lock_person(), the last first.
     *
     * @param \core\lock\lock[] $locks
     */
    public static function release(array $locks): void {
        foreach (array_reverse($locks) as $lock) {
            $lock->release();
        }
    }

    /**
     * Whether a usage belongs to the activity: component mod_adaptivequiz, context of the activity's course module. One
     * indexed read; not cached - ids of deleted activities and contexts can come back (a restored site, the tests).
     *
     * @param int $instanceid
     * @param int $contextid
     * @param string $component
     * @return bool
     */
    private static function usage_of_activity(int $instanceid, int $contextid, string $component): bool {
        global $DB;
        if ($component !== 'mod_adaptivequiz') {
            return false;
        }
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {context} ctx
               JOIN {course_modules} cm ON cm.id = ctx.instanceid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'adaptivequiz'
              WHERE ctx.id = :contextid AND ctx.contextlevel = :level AND cm.instance = :instance",
            ['contextid' => $contextid, 'level' => CONTEXT_MODULE, 'instance' => $instanceid]
        );
    }

    /**
     * Whether a usage in memory has been saved: an unsaved usage carries a temporary, non-numeric id.
     *
     * @param question_usage_by_activity $quba
     * @return bool
     */
    public static function is_saved(question_usage_by_activity $quba): bool {
        return ctype_digit((string) $quba->get_id());
    }

    /**
     * Refuses a usage in memory that is not one of the activity.
     *
     * @param int $instanceid
     * @param question_usage_by_activity $quba
     */
    private static function require_usage_of_activity(int $instanceid, question_usage_by_activity $quba): void {
        if (!self::usage_of_activity($instanceid, (int) $quba->get_owning_context()->id, $quba->get_owning_component())) {
            throw self::lost('foreignusage', self::is_saved($quba) ? (int) $quba->get_id() : 0);
        }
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
     * @param question_usage_by_activity|null $quba the usage in memory, checked to be one of the activity
     * @return mixed what $write returns
     */
    public static function write(int $instanceid, int $usageid, callable $write, ?question_usage_by_activity $quba = null) {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            self::step('write:lock');
            if ($quba !== null) {
                self::require_usage_of_activity($instanceid, $quba);
            }
            self::share_activity($instanceid);
            $id = $usageid > 0
                ? $DB->get_field('adaptivequiz_attempt', 'id', ['uniqueid' => $usageid, 'instance' => $instanceid])
                : false;
            // Found without a lock; held, the row is checked again - a binding may have changed it in between.
            self::step('write:found');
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
        self::write(
            $instanceid,
            (int) $quba->get_id(),
            fn() => question_engine::save_questions_usage_by_activity($quba),
            $quba
        );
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
            self::require_usage_of_activity($instanceid, $quba);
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
            if (self::is_saved($quba) && $DB->record_exists('adaptivequiz_attempt', ['uniqueid' => $quba->get_id()])) {
                // A usage saved before and bound to another attempt is never bound a second time.
                throw self::lost('boundusage', (int) $quba->get_id());
            }
            self::step('bind:write');
            question_engine::save_questions_usage_by_activity($quba);
            // The binding clears the mark of an earlier failed binding (abort_initialization()).
            $DB->execute(
                'UPDATE {adaptivequiz_attempt} SET uniqueid = :usage, initfailed = 0 WHERE id = :id',
                ['usage' => $quba->get_id(), 'id' => $attemptid]
            );
            self::step('bind:commit');
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } finally {
                if (!self::is_lost($e) && !($e instanceof coding_exception)) {
                    self::mark_initfailed($attemptid);
                }
            }
        }
    }

    /**
     * Marks an attempt whose first usage could not be bound for a technical reason (AK04): the positive criterion of
     * abort_initialization(). Only an attempt still without a usage and in progress is marked; the next successful
     * binding clears the mark.
     *
     * @param int $attemptid
     */
    private static function mark_initfailed(int $attemptid): void {
        global $DB;
        try {
            if ($DB->is_transaction_started()) {
                // Inside a caller's transaction the mark would go with its rollback; the attempt stays unmarked.
                return;
            }
            $DB->execute(
                'UPDATE {adaptivequiz_attempt} SET initfailed = :now
                  WHERE id = :id AND uniqueid = 0 AND attemptstate = :inprogress',
                ['now' => time(), 'id' => $attemptid, 'inprogress' => attempt_state::IN_PROGRESS]
            );
        } catch (\Throwable $ignored) {
            // The binding failed already; a failed mark leaves the attempt as a valid one without a usage.
            debugging('lifecycle: marking a failed binding failed: ' . $ignored->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Binds a usage saved by the caller to an attempt - the API `attempt::set_quba_id()` of tools and tests that build
     * their own usage (local_catquiz's tests, its benchmark). Under the lifecycle locks, for an attempt still in
     * progress. Refused, with the reason, and nothing written:
     * - `missing`: the usage does not exist;
     * - `foreign`: it is not one of this activity (component, context of its course module);
     * - `bound`: another attempt has it;
     * - `occupied`: the attempt has this usage already, or one that holds questions, or one that is not of this
     *   activity. Replaced - and deleted, which orphans nothing - is only an empty usage of this activity that the
     *   attempt itself holds.
     *
     * @param int $instanceid
     * @param int $attemptid
     * @param int $usageid the usage to bind, saved
     * @return string 'adopted' or the reason against it
     */
    public static function adopt_usage(int $instanceid, int $attemptid, int $usageid): string {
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
            $verdict = self::adoptable($instanceid, $attempt, $usageid);
            if ($verdict === 'adopted') {
                $current = (int) $attempt->uniqueid;
                $DB->execute(
                    'UPDATE {adaptivequiz_attempt} SET uniqueid = :usage, initfailed = 0 WHERE id = :id',
                    ['usage' => $usageid, 'id' => $attemptid]
                );
                if ($current > 0) {
                    question_engine::delete_questions_usage_by_activity($current);
                    $DB->delete_records('question_usages', ['id' => $current]);
                }
            }
            $transaction->allow_commit();
            return $verdict;
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * Whether a usage may be bound to a locked attempt (see adopt_usage()).
     *
     * @param int $instanceid
     * @param stdClass $attempt
     * @param int $usageid
     * @return string 'adopted' or the reason against it
     */
    private static function adoptable(int $instanceid, stdClass $attempt, int $usageid): string {
        global $DB;
        $usage = $usageid > 0 ? $DB->get_record('question_usages', ['id' => $usageid], 'id, contextid, component') : false;
        if (!$usage) {
            return 'missing';
        }
        if (!self::usage_of_activity($instanceid, (int) $usage->contextid, (string) $usage->component)) {
            return 'foreign';
        }
        $current = (int) $attempt->uniqueid;
        if ($current === $usageid) {
            return 'occupied';
        }
        $bound = $DB->record_exists_select(
            'adaptivequiz_attempt',
            'uniqueid = :usage AND id <> :id',
            ['usage' => $usageid, 'id' => $attempt->id]
        );
        if ($bound) {
            return 'bound';
        }
        if ($current > 0) {
            $own = $DB->get_record('question_usages', ['id' => $current], 'id, contextid, component');
            $replaceable = $own && self::usage_of_activity($instanceid, (int) $own->contextid, (string) $own->component)
                && !$DB->record_exists('question_attempts', ['questionusageid' => $current]);
            if (!$replaceable) {
                return 'occupied';
            }
        }
        return 'adopted';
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
     * Removes an attempt whose start failed (AK04) - the one way to do it, also for the lab; nothing goes around it.
     *
     * `uniqueid = 0`, age and emptiness are no proof: a start may be waiting for its first question (a CAT model that
     * cannot go on until its settings are corrected), or be resumed by a later request. Removed is only an attempt
     * that all of this describes, checked under its locks:
     * - the caller names its owner and its generation (`timecreated`) - the exact attempt it inspected;
     * - positive criterion: binding its first usage failed for a technical reason (`initfailed`, set by bind()), at
     *   least ABORT_MINIMUM_AGE seconds ago, and no binding has succeeded since;
     * - in progress, of this activity; no request works on it (the person's locks are free);
     * - its usage, if any, holds no question attempt.
     * It is deleted as by delattempt.php, with the CAT model's callback.
     *
     * @param stdClass $adaptivequiz
     * @param int $attemptid
     * @param int $userid the owner the caller expects
     * @param int $timecreated the generation the caller expects
     * @param int|null $now for tests
     * @return string 'aborted' or why not: 'gone', 'generation', 'state', 'notfailed', 'young', 'busy', 'questions'
     */
    public static function abort_initialization(
        stdClass $adaptivequiz,
        int $attemptid,
        int $userid,
        int $timecreated,
        ?int $now = null
    ): string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
        $row = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid, 'instance' => $adaptivequiz->id]);
        if (!$row) {
            return 'gone';
        }
        if ((int) $row->userid !== $userid || (int) $row->timecreated !== $timecreated) {
            return 'generation';
        }
        $locks = self::lock_person((int) $adaptivequiz->id, $userid, 0);
        if ($locks === null) {
            return 'busy';
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $verdict = self::abortable(
                    self::claim_attempt((int) $adaptivequiz->id, $attemptid),
                    $userid,
                    $timecreated,
                    $now ?? time()
                );
                if ($verdict === 'aborted') {
                    adaptivequiz_delete_attempt(
                        $adaptivequiz,
                        $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid]),
                        true
                    );
                }
                $transaction->allow_commit();
                return $verdict;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            self::release($locks);
        }
    }

    /**
     * Whether a locked attempt row may be removed as an aborted start.
     *
     * @param stdClass|null $row
     * @param int $userid
     * @param int $timecreated
     * @param int $now
     * @return string 'aborted' or the reason against it
     */
    private static function abortable(?stdClass $row, int $userid, int $timecreated, int $now): string {
        global $DB;
        if ($row === null) {
            return 'gone';
        }
        if ((int) $row->userid !== $userid || (int) $row->timecreated !== $timecreated) {
            return 'generation';
        }
        if ($row->attemptstate !== attempt_state::IN_PROGRESS) {
            return 'state';
        }
        if (empty($row->initfailed)) {
            return 'notfailed';
        }
        if ($now - (int) $row->initfailed < self::ABORT_MINIMUM_AGE) {
            return 'young';
        }
        if ((int) $row->uniqueid > 0 && $DB->record_exists('question_attempts', ['questionusageid' => $row->uniqueid])) {
            return 'questions';
        }
        return 'aborted';
    }

    /**
     * A read-only inventory (AK05) - nothing is repaired, nothing is deleted.
     *
     * Each kind has a class:
     * - `valid`: allowed states - in progress without a usage and no failed binding (between start and first question,
     *   or waiting for its CAT model), finished without a usage (stopped before a first question);
     * - `failed`: in progress, binding its first usage failed (abort_initialization() may remove it);
     * - `orphan`: a row whose usage is gone, a usage of the module that no row holds;
     * - `foreign`: a row whose usage is not one of its activity, a usage held by more than one row.
     * Under `catmodel`, what each installed CAT model reports about its own rows (`lifecycle_inventory_callback`).
     *
     * @param int|null $instanceid one activity, or all
     * @return array kind => ['class' => ..., 'count' => n, 'ids' => up to 50 ids]; 'catmodel' => [component => array]
     */
    public static function inventory(?int $instanceid = null): array {
        global $DB;
        $where = $instanceid ? ' AND a.instance = :instance' : '';
        $params = ['inprogress' => attempt_state::IN_PROGRESS, 'component' => 'mod_adaptivequiz', 'level' => CONTEXT_MODULE,
            'module' => 'adaptivequiz'] + ($instanceid ? ['instance' => $instanceid] : []);
        $kinds = [
            'unbound_valid' => ['valid', "SELECT a.id FROM {adaptivequiz_attempt} a
                WHERE a.uniqueid = 0 AND a.attemptstate = :inprogress AND a.initfailed = 0{$where} ORDER BY a.id"],
            'unbound_finished' => ['valid', "SELECT a.id FROM {adaptivequiz_attempt} a
                WHERE a.uniqueid = 0 AND a.attemptstate <> :inprogress{$where} ORDER BY a.id"],
            'unbound_failed' => ['failed', "SELECT a.id FROM {adaptivequiz_attempt} a
                WHERE a.uniqueid = 0 AND a.attemptstate = :inprogress AND a.initfailed > 0{$where} ORDER BY a.id"],
            'attempt_without_usage' => ['orphan', "SELECT a.id FROM {adaptivequiz_attempt} a
                LEFT JOIN {question_usages} qu ON qu.id = a.uniqueid
                WHERE a.uniqueid > 0 AND qu.id IS NULL{$where} ORDER BY a.id"],
            'usage_foreign' => ['foreign', "SELECT a.id FROM {adaptivequiz_attempt} a
                JOIN {question_usages} qu ON qu.id = a.uniqueid
                LEFT JOIN {context} ctx ON ctx.id = qu.contextid AND ctx.contextlevel = :level
                LEFT JOIN {course_modules} cm ON cm.id = ctx.instanceid AND cm.instance = a.instance
                LEFT JOIN {modules} m ON m.id = cm.module AND m.name = :module
                WHERE a.uniqueid > 0 AND (qu.component <> :component OR m.id IS NULL){$where} ORDER BY a.id"],
            'usage_shared' => ['foreign', "SELECT a.id FROM {adaptivequiz_attempt} a
                WHERE a.uniqueid > 0{$where} AND a.uniqueid IN (
                    SELECT b.uniqueid FROM {adaptivequiz_attempt} b WHERE b.uniqueid > 0
                     GROUP BY b.uniqueid HAVING COUNT(1) > 1) ORDER BY a.id"],
        ];
        if (!$instanceid) {
            $kinds['usage_without_attempt'] = ['orphan', "SELECT qu.id FROM {question_usages} qu
                LEFT JOIN {adaptivequiz_attempt} a ON a.uniqueid = qu.id
                WHERE qu.component = :component AND a.id IS NULL ORDER BY qu.id"];
        } else {
            $kinds['usage_without_attempt'] = ['orphan', "SELECT qu.id FROM {question_usages} qu
                JOIN {context} ctx ON ctx.id = qu.contextid AND ctx.contextlevel = :level
                JOIN {course_modules} cm ON cm.id = ctx.instanceid AND cm.instance = :instance
                JOIN {modules} m ON m.id = cm.module AND m.name = :module
                LEFT JOIN {adaptivequiz_attempt} a ON a.uniqueid = qu.id
                WHERE qu.component = :component AND a.id IS NULL ORDER BY qu.id"];
        }
        $result = [];
        foreach ($kinds as $kind => [$class, $sql]) {
            // Only the parameters this query names: the database layer refuses others.
            $used = array_filter($params, fn($key) => strpos($sql, ':' . $key) !== false, ARRAY_FILTER_USE_KEY);
            $ids = array_map('intval', $DB->get_fieldset_sql($sql, $used));
            $result[$kind] = ['class' => $class, 'count' => count($ids), 'ids' => array_slice($ids, 0, 50)];
        }
        $result['catmodel'] = [];
        foreach (get_plugin_list_with_function('adaptivequizcatmodel', 'lifecycle_inventory_callback') as $component => $fn) {
            try {
                $result['catmodel'][$component] = (array) $fn($instanceid);
            } catch (\Throwable $e) {
                $result['catmodel'][$component] = ['error' => get_class($e)];
            }
        }
        return $result;
    }

    /**
     * How many rows of an inventory are not allowed: classes failed, orphan and foreign - the host's and those its CAT
     * models report in the same form (a kind with 'class' and 'count'; an entry without them is not counted).
     *
     * @param array $inventory of inventory()
     * @return int
     */
    public static function problems(array $inventory): int {
        $count = 0;
        $entries = array_diff_key($inventory, ['catmodel' => true]);
        foreach ($inventory['catmodel'] ?? [] as $kinds) {
            $entries = array_merge($entries, array_values(array_filter((array) $kinds, 'is_array')));
        }
        foreach ($entries as $entry) {
            if (isset($entry['class'], $entry['count']) && $entry['class'] !== 'valid') {
                $count += (int) $entry['count'];
            }
        }
        return $count;
    }
}
