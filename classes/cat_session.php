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

use coding_exception;
use context_module;
use core\lock\lock_config;
use core_tag_tag;
use mod_adaptivequiz\local\attempt;
use mod_adaptivequiz\local\attempt\attempt_state;
use mod_adaptivequiz\local\attempt\lifecycle;
use mod_adaptivequiz\local\attempt\stop_reason;
use mod_adaptivequiz\local\catalgo;
use mod_adaptivequiz\local\fetchquestion;
use moodle_exception;
use mod_adaptivequiz\local\catmodel\catmodel_resolver;
use mod_adaptivequiz\local\itemadministration\default_item_administration_factory;
use mod_adaptivequiz\local\itemadministration\item_administration_evaluation;
use mod_adaptivequiz\local\itemadministration\item_administration_factory;
use mod_adaptivequiz\local\request_timing;
use question_bank;
use question_engine;
use question_out_of_sequence_exception;
use question_usage_by_activity;
use stdClass;

/**
 * The parts of a running CAT session that must not live inside attempt.php.
 *
 * attempt.php is a script: it cannot be instantiated in a test, so anything decided there is
 * decided untested. Whatever can be answered without the request context belongs here instead.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cat_session {
    /** @var int Seconds a request waits for the lock of its attempt (mod_adaptivequiz #17: settable for tests). */
    public static int $locktimeout = 10;

    /** @var int How often the CAT model is asked when it names an item already answered. */
    private const MAX_ASKS = 3;

    /**
     * Returns the item administration factory that drives the given activity.
     *
     * The CAT model of the activity if it offers one, the built-in algorithm otherwise. This is
     * the single place where the activity decides who picks the next question.
     *
     * @param stdClass $adaptivequiz The activity instance record.
     * @return item_administration_factory
     */
    public static function item_administration_factory_for(stdClass $adaptivequiz): item_administration_factory {
        $factory = catmodel_resolver::handler($adaptivequiz->catmodel ?? null, item_administration_factory::class);

        return $factory ?? new default_item_administration_factory();
    }

    /**
     * Administers the next item of a running attempt, whoever picks it.
     *
     * The whole step runs under a lock keyed on activity and user. Without it a double click or a
     * concurrent AJAX request can have two requests pick a question at the same time, each adding
     * its own slot for the same item. A CAT attempt only ever has one active unanswered slot.
     *
     * @param stdClass $adaptivequiz The activity instance record.
     * @param attempt $attempt The running attempt, with its question usage already initialised.
     * @return item_administration_evaluation|null The evaluation, or null when a concurrent
     *      request is already administering an item for this attempt, or has completed it.
     */
    public static function administer_next_item(stdClass $adaptivequiz, attempt $attempt): ?item_administration_evaluation {
        global $USER;

        // How long the request waited for the lock is measured on its own: up to ten seconds of it
        // would otherwise look like slow item selection.
        request_timing::start('lock_wait');
        $lock = lock_config::get_lock_factory('mod_adaptivequiz')
            ->get_lock('adaptivequiz_itemadministration_' . $adaptivequiz->id . '_' . $USER->id, self::$locktimeout);
        request_timing::stop('lock_wait', ['acquired' => (bool) $lock]);

        if (!$lock) {
            return null;
        }

        try {
            lifecycle::admit((int) $adaptivequiz->id);
            return self::administer_next_item_locked($adaptivequiz, $attempt);
        } finally {
            $lock->release();
        }
    }

    /**
     * Does the work of administer_next_item(), with the lock already held.
     *
     * @param stdClass $adaptivequiz The activity instance record.
     * @param attempt $attempt The running attempt.
     * @return item_administration_evaluation|null Null when the attempt is no longer in progress.
     */
    private static function administer_next_item_locked(
        stdClass $adaptivequiz,
        attempt $attempt
    ): ?item_administration_evaluation {
        // Another request may have completed the attempt while this one waited for the lock - a duplicate
        // POST of the answer that ended it (audit 18.10.). Nothing more is administered to it.
        if (!$attempt->still_in_progress()) {
            return null;
        }

        // A CAT model learns about a new attempt in the transaction that creates it (host #27 AK02, see
        // attempt::get_attempt()) - before the first item is administered, and never for an attempt rolled back.

        // The usage as it is now, under the lock: one loaded before may be stale (host #27/#29, freshness).
        $quba = $attempt->refresh_quba();
        $slots = $quba->get_slots();

        $administration = self::item_administration_factory_for($adaptivequiz)
            ->item_administration_implementation($quba, $attempt, $adaptivequiz);

        $evaluation = request_timing::measure('select_item', fn() => $administration->evaluate_ability_to_administer_next_item(
            !empty($slots) ? end($slots) : null
        ));

        if ($evaluation->item_administration_is_to_stop()) {
            return $evaluation;
        }

        $slot = $evaluation->next_item()->quba_slot();

        if ($slot !== null) {
            // The built-in algorithm has put the question into the usage itself and answers with
            // its slot. The number still has to be written back: attempt.php reads it from the
            // attempt to render the question.
            $attempt->set_question_slot_number($slot);

            return $evaluation;
        }

        // A CAT model only names the question - the usage belongs to the host, so the host puts it in.
        $questionid = $evaluation->next_item()->question_id();

        // On a reload the CAT model may name a different question than the one already sitting in
        // the active, unanswered slot. Reusing that slot is the intended outcome: appending a new
        // one would make the visible question number grow with every reload.
        $existing = self::active_slot_for_question($quba, $questionid) ?? self::any_active_slot($quba);

        if ($existing !== null) {
            $attempt->set_question_slot_number($existing);

            return $evaluation;
        }

        // A question already answered in this usage is asked for again, a few times (issue #126 of the
        // CAT model's plugin): a CAT model that keeps its own exclusion set names another one. The test
        // always goes on - if a CAT model insists, its item is administered once more and stays visible
        // as a technical duplicate in the attempt's history; ending the test is never the answer.
        $asked = 1;
        while (self::completed_slot_for_question($quba, (int) $questionid) !== null && $asked < self::MAX_ASKS) {
            debugging(
                "Question {$questionid} was named again by the CAT model although it was already administered "
                    . 'in this attempt; asking once more.',
                DEBUG_DEVELOPER
            );
            // Each further ask is a selection of its own in the timeline, numbered (mod_adaptivequiz #17).
            $evaluation = request_timing::measure(
                'select_item',
                fn() => $administration->evaluate_ability_to_administer_next_item(!empty($slots) ? end($slots) : null),
                ['retry' => $asked]
            );
            $asked++;
            if ($evaluation->item_administration_is_to_stop()) {
                return $evaluation;
            }
            if (($slot = $evaluation->next_item()->quba_slot()) !== null) {
                $attempt->set_question_slot_number($slot);
                return $evaluation;
            }
            $questionid = $evaluation->next_item()->question_id();
        }
        if (self::completed_slot_for_question($quba, (int) $questionid) !== null) {
            debugging(
                "Question {$questionid} was named again {$asked} times; it is administered once more as a "
                    . 'technical duplicate and the test continues.',
                DEBUG_DEVELOPER
            );
        }
        // The activity's maximum limits every question asked - productive, pilot and technical
        // duplicates alike (issue #19). A CAT model counts in its own way (each question once,
        // say); the usage is the host's, and it gets no slot beyond the maximum.
        if (self::maximum_reached($adaptivequiz, $quba)) {
            return item_administration_evaluation::with_stoppage_reason(
                get_string('maxquestattempted', 'adaptivequiz'),
                stop_reason::MAXIMUM
            );
        }

        // The question bank takes no lock while loading - the only lock on this path is the item lock
        // (lock_wait). dbreads 0: the question came from the cache (mod_adaptivequiz #17).
        $question = request_timing::measure_db('load_question', fn() => question_bank::load_question($questionid));
        request_timing::start('question_usage');
        $slot = request_timing::measure('quba_add', fn() => $quba->add_question($question));

        if (!$quba->get_question_state($slot)->is_active()) {
            lifecycle::checkpoint('item:selected');
            request_timing::measure('quba_start', fn() => $quba->start_question($slot));
            // Host #27: under the lifecycle contract - an attempt reset or deleted meanwhile gets no question
            // attempt for a usage that is gone. The first question binds the usage (atomically, lifecycle::bind()).
            request_timing::measure('quba_save', fn() => $attempt->save_usage($quba));
        }
        request_timing::stop('question_usage', ['slots' => count($quba->get_slots())]);

        $attempt->set_question_slot_number($slot);

        return $evaluation;
    }

    /**
     * Processes the answer of a request and finishes the questions it left open (mod_adaptivequiz #29).
     *
     * question_usage_by_activity::finish_all_questions() marks every question attempt of the usage as modified, also
     * the finished ones - the save then writes each of them again: one UPDATE per slot of the attempt, 103 statements
     * at 100 slots, 628 at 625 (an N+1). Finishing only the questions not finished yet changes the same: a second
     * finish of a finished question attempt is discarded by its behaviour (deferredfeedback).
     *
     * @param question_usage_by_activity $quba
     * @param int $time
     * @param array|null $postdata the request's answers; null reads them from the request
     */
    public static function process_response(question_usage_by_activity $quba, int $time, ?array $postdata = null): void {
        $quba->process_all_actions($time, $postdata);
        foreach ($quba->get_slots() as $slot) {
            if (!$quba->get_question_state($slot)->is_finished()) {
                $quba->finish_question($slot, $time);
            }
        }
    }

    /**
     * Whether the usage already holds as many questions as the activity allows.
     *
     * @param stdClass $adaptivequiz The activity instance record.
     * @param question_usage_by_activity $quba The question usage of the attempt.
     * @return bool
     */
    public static function maximum_reached(stdClass $adaptivequiz, question_usage_by_activity $quba): bool {
        $maximum = (int) ($adaptivequiz->maximumquestions ?? 0);
        return $maximum > 0 && count($quba->get_slots()) >= $maximum;
    }

    /**
     * Returns a slot of the usage in which the question has already been administered and closed.
     *
     * @param question_usage_by_activity $quba
     * @param int $questionid
     * @return int|null
     */
    private static function completed_slot_for_question(question_usage_by_activity $quba, int $questionid): ?int {
        foreach ($quba->get_slots() as $slot) {
            if ((int) $quba->get_question($slot)->id === $questionid && !$quba->get_question_state($slot)->is_active()) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Returns the active slot holding the given question, if there is one.
     *
     * @param question_usage_by_activity $quba The question usage of the attempt.
     * @param int $questionid Id of the question to look for.
     * @return int|null
     */
    private static function active_slot_for_question(question_usage_by_activity $quba, int $questionid): ?int {
        foreach ($quba->get_slots() as $slot) {
            if ((int) $quba->get_question($slot)->id === $questionid && $quba->get_question_state($slot)->is_active()) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Returns any active slot of the usage, if there is one.
     *
     * @param question_usage_by_activity $quba The question usage of the attempt.
     * @return int|null
     */
    private static function any_active_slot(question_usage_by_activity $quba): ?int {
        foreach ($quba->get_slots() as $slot) {
            if ($quba->get_question_state($slot)->is_active()) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Processes the answer to the item that was administered last.
     *
     * The host runs the question engine and then hands over: to the CAT model of the activity if
     * there is one, otherwise to the built-in algorithm, which recalculates the ability estimate
     * and decides whether the attempt goes on.
     *
     * Two POSTs of the same answer at once - a double click on "Submit", a second tab - ran side by side:
     * both loaded the usage, both wrote an answer step with the same sequence number, and one of them ended
     * on an error page (audit 18.10.). The answer is processed under the item lock now, and a POST whose
     * answer another request has already processed - the question engine sees it out of sequence - changes
     * nothing and reports processed = false; the caller goes on to the question the attempt is at.
     *
     * @param int $uniqueid Id of the question usage of the attempt.
     * @param stdClass $adaptivequiz The activity instance record.
     * @param attempt $attempt The running attempt.
     * @param callable $qubahelper Applies the submitted actions to the question usage.
     * @param context_module|null $context With it, an answer that ends the attempt completes it right here,
     *      under the same lock - a duplicate POST waiting for the lock then finds it completed (audit 18.10.).
     * @return item_result_processing
     */
    public static function process_administered_item_result(
        int $uniqueid,
        stdClass $adaptivequiz,
        attempt $attempt,
        callable $qubahelper,
        ?context_module $context = null
    ): item_result_processing {
        global $USER;

        if (!adaptivequiz_uniqueid_part_of_attempt($uniqueid, (int) $adaptivequiz->id, (int) $USER->id)) {
            global $DB;
            // Host #27: no attempt holds the usage any more - reset or deleted meanwhile. The person is told so; a
            // usage of another attempt stays a usage that is not part of the attempt.
            if (!$DB->record_exists('adaptivequiz_attempt', ['uniqueid' => $uniqueid])) {
                throw new moodle_exception('attemptlost', 'adaptivequiz', '', null, 'lifecycle:usage:' . (int) $uniqueid);
            }
            throw new moodle_exception('uniquenotpartofattempt', 'adaptivequiz');
        }

        request_timing::start('answer_lock_wait');
        $lock = lock_config::get_lock_factory('mod_adaptivequiz')
            ->get_lock('adaptivequiz_itemadministration_' . $adaptivequiz->id . '_' . $USER->id, self::$locktimeout);
        request_timing::stop('answer_lock_wait', ['acquired' => (bool) $lock]);

        if (!$lock) {
            // Another request has been working on this attempt all along. The answer is left alone - the
            // question it belongs to is shown again, still open, and can be submitted once more.
            $result = new item_result_processing();
            $result->processed = false;
            return $result;
        }

        try {
            lifecycle::admit((int) $adaptivequiz->id);
            return self::process_administered_item_result_locked($uniqueid, $adaptivequiz, $attempt, $qubahelper, $context);
        } finally {
            $lock->release();
        }
    }

    /**
     * Does the work of process_administered_item_result(), with the lock held.
     *
     * @param int $uniqueid Id of the question usage of the attempt.
     * @param stdClass $adaptivequiz The activity instance record.
     * @param attempt $attempt The running attempt.
     * @param callable $qubahelper Applies the submitted actions to the question usage.
     * @param context_module|null $context Completes an attempt the answer ends, when given.
     * @return item_result_processing
     */
    private static function process_administered_item_result_locked(
        int $uniqueid,
        stdClass $adaptivequiz,
        attempt $attempt,
        callable $qubahelper,
        ?context_module $context
    ): item_result_processing {
        global $USER;

        // Read under the lock: a request that waited must see what the one before it counted. The attempt
        // of this usage, never a new one: if another request has completed it meanwhile, this POST is the
        // duplicate of the answer that ended it (audit 18.10.).
        $attemptrecord = $attempt->continue_attempt($uniqueid);
        if ($attemptrecord === null) {
            $result = new item_result_processing();
            $result->processed = false;
            return $result;
        }

        // Each part of handling the answer on its own in the timeline (mod_adaptivequiz #17).
        $quba = request_timing::measure('quba_load', fn() => question_engine::load_questions_usage_by_activity($uniqueid));
        $result = new item_result_processing();
        try {
            request_timing::measure('quba_process', fn() => $qubahelper($quba));
        } catch (question_out_of_sequence_exception $e) {
            // The form was submitted before, and that answer is processed: this POST is its duplicate.
            $result->processed = false;
            return $result;
        }
        // Host #27: under the lifecycle contract - an attempt reset or deleted meanwhile gets nothing written.
        request_timing::measure('quba_save', fn() => lifecycle::save_usage((int) $adaptivequiz->id, $quba));
        // Saved: the CAT model and the counters follow under the same item lock - a reset or a deletion waits for them
        // (lifecycle contract, point 1).
        lifecycle::checkpoint('answer:saved');

        if (!empty($adaptivequiz->catmodel)) {
            // The CAT model keeps its own estimate; the host only records that a question was answered.
            request_timing::measure('catmodel_item_result', fn() => catmodel_resolver::callback(
                $adaptivequiz->catmodel,
                'post_process_item_result_callback',
                $quba,
                $adaptivequiz,
                $attempt
            ));
            adaptivequiz_update_attempt_data($uniqueid, $adaptivequiz->id, $USER->id, 0, 0, 0);

            return $result;
        }

        $result->answereddifficulty = self::difficulty_of_last_administered_item($quba);

        // Issue #14: the algorithm only estimates from the answer that reaches the minimum on, and
        // the attempt record does not count the answer being processed yet. The last answer the
        // maximum allows ends the attempt in any case, so it has to leave an estimate behind - a
        // fixed-length test (minimum = maximum) would otherwise end without one, at measure 0.
        $lastallowedanswer = (int) $attemptrecord->questionsattempted + 1 >= (int) $adaptivequiz->maximumquestions;
        $minattemptreached = $lastallowedanswer
            || adaptivequiz_min_attempts_reached($uniqueid, $adaptivequiz->id, $USER->id);
        $algorithm = new catalgo($quba, (int) $attemptrecord->id, $minattemptreached, $result->answereddifficulty);

        $result->nextdifficulty = $algorithm->perform_calculation_steps();
        $result->standarderror = (float) $algorithm->get_standarderror();

        $updated = adaptivequiz_update_attempt_data(
            $uniqueid,
            $adaptivequiz->id,
            $USER->id,
            $algorithm->get_levellogit(),
            $result->standarderror,
            $algorithm->get_measure()
        );

        if (!$updated) {
            throw new moodle_exception('unableupdatediffsum', 'adaptivequiz');
        }

        $result->stoppagereason = (string) $algorithm->get_status();
        $result->stopcode = $algorithm->get_stop_code();

        if ($result->attempt_is_to_stop()) {
            if ($context !== null) {
                $result->completed = self::complete_attempt_locked(
                    $uniqueid,
                    $adaptivequiz,
                    $context,
                    (int) $USER->id,
                    (string) $result->standarderror,
                    $result->stoppagereason,
                    $result->stopcode
                );
            }
            return $result;
        }

        // One question of that difficulty has been used up.
        $fetchquestion = new fetchquestion(
            $adaptivequiz,
            $result->answereddifficulty,
            (int) $adaptivequiz->lowestlevel,
            (int) $adaptivequiz->highestlevel
        );
        $tagquestcount = $fetchquestion->decrement_question_sum_from_difficulty(
            $fetchquestion->get_tagquestsum(),
            $result->answereddifficulty
        );
        $fetchquestion->set_tagquestsum($tagquestcount);
        $fetchquestion->store_tagquestsum_in_session();

        return $result;
    }

    /**
     * Completes the attempt once, under the item lock.
     *
     * Two requests could both end the same attempt - a duplicate POST of the last answer, a reload while
     * the first one completes it - and each ran the whole completion: CAT model, grades, event (audit
     * 18.10.). Under the lock the state is read again, and a completed attempt stays as it is.
     *
     * @param int $uniqueid Id of the question usage of the attempt.
     * @param stdClass $adaptivequiz The activity instance record.
     * @param context_module $context
     * @param int $userid
     * @param string $standarderror
     * @param string $message Why it ends.
     * @param string|null $stopcode One of the stop_reason codes.
     * @return bool Whether this request completed it; false when it was completed already, or another
     *      request held the attempt all along.
     */
    public static function complete_attempt(
        int $uniqueid,
        stdClass $adaptivequiz,
        context_module $context,
        int $userid,
        string $standarderror,
        string $message,
        ?string $stopcode
    ): bool {
        request_timing::start('complete_lock_wait');
        $lock = lock_config::get_lock_factory('mod_adaptivequiz')
            ->get_lock('adaptivequiz_itemadministration_' . $adaptivequiz->id . '_' . $userid, self::$locktimeout);
        request_timing::stop('complete_lock_wait', ['acquired' => (bool) $lock]);
        if (!$lock) {
            return false;
        }
        try {
            lifecycle::admit((int) $adaptivequiz->id);
            return self::complete_attempt_locked($uniqueid, $adaptivequiz, $context, $userid, $standarderror, $message, $stopcode);
        } finally {
            $lock->release();
        }
    }

    /**
     * Does the work of complete_attempt(), with the lock held.
     *
     * @param int $uniqueid
     * @param stdClass $adaptivequiz
     * @param context_module $context
     * @param int $userid
     * @param string $standarderror
     * @param string $message
     * @param string|null $stopcode
     * @return bool Whether the attempt was completed now.
     */
    private static function complete_attempt_locked(
        int $uniqueid,
        stdClass $adaptivequiz,
        context_module $context,
        int $userid,
        string $standarderror,
        string $message,
        ?string $stopcode
    ): bool {
        global $DB;

        $state = $DB->get_field(
            'adaptivequiz_attempt',
            'attemptstate',
            ['uniqueid' => $uniqueid, 'instance' => $adaptivequiz->id, 'userid' => $userid],
            MUST_EXIST
        );
        if ($state !== attempt_state::IN_PROGRESS) {
            return false;
        }
        request_timing::measure('complete_attempt', fn() => adaptivequiz_complete_attempt(
            $uniqueid,
            $adaptivequiz,
            $context,
            $userid,
            $standarderror,
            $message,
            $stopcode
        ));
        return true;
    }

    /**
     * Returns the difficulty level of the question in the last slot of the usage.
     *
     * Read from the tag of the question, not from the request: the level decides the whole
     * recalculation, and a posted value can say anything.
     *
     * @param question_usage_by_activity $quba The question usage of the attempt.
     * @return int
     */
    private static function difficulty_of_last_administered_item(question_usage_by_activity $quba): int {
        $slots = $quba->get_slots();

        if (empty($slots)) {
            throw new coding_exception('The question usage holds no administered item.');
        }

        $question = $quba->get_question(end($slots));
        $tags = core_tag_tag::get_item_tags('core_question', 'question', $question->id);

        foreach ($tags as $tag) {
            if (str_starts_with($tag->name, ADAPTIVEQUIZ_QUESTION_TAG)) {
                return (int) substr($tag->name, strlen(ADAPTIVEQUIZ_QUESTION_TAG));
            }
        }

        throw new coding_exception('The administered question carries no difficulty tag.');
    }
}
