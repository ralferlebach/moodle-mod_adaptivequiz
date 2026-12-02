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
use context_system;
use mod_adaptivequiz\cat_session;
use question_engine;
use question_usage_by_activity;

/**
 * The answer of a request ends only the open question (mod_adaptivequiz #29): as finish_all_questions() did, for every
 * question type the host is used with, and with statements that do not grow with the length of the attempt.
 *
 * - Golden: for each question type, a usage answered right, wrong and not at all ends in the same state, fraction,
 *   mark, summaries and steps with cat_session::process_response() as with finish_all_questions() - slot by slot.
 * - Cost: saving the answer to the last of N slots writes the same number of statements at N = 1, 100, 625 and 2500
 *   (finish_all_questions() wrote one more per slot). With MOD_ADAPTIVEQUIZ_PROFILE_DIR set, the counts of both are
 *   written there as process-response-profile.json.
 *
 * @package    mod_adaptivequiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(cat_session::class)]
final class process_response_test extends advanced_testcase {
    /** @var string[] The question types, with the generator's template. */
    private const QTYPES = [
        'truefalse' => null,
        'multichoice' => 'one_of_four',
        'shortanswer' => null,
        'numerical' => null,
        'match' => null,
    ];

    /**
     * A question of a type.
     *
     * @param string $qtype
     * @return \question_definition
     */
    private function question(string $qtype): \question_definition {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        // Answers in a fixed order, so that two usages of the question are the same.
        $overrides = ['category' => $category->id] + ($qtype === 'multichoice' ? ['shuffleanswers' => 0] : []);
        $question = $generator->create_question($qtype, self::QTYPES[$qtype], $overrides);
        return \question_bank::load_question($question->id);
    }

    /**
     * The POST data of an answer to a slot, as a form sends it.
     *
     * @param question_usage_by_activity $quba
     * @param int $slot
     * @param bool $right the correct response, or a wrong one (the first answer field emptied)
     * @return array
     */
    private static function post(question_usage_by_activity $quba, int $slot, bool $right): array {
        $qa = $quba->get_question_attempt($slot);
        $post = ['slots' => (string) $slot, $qa->get_control_field_name('sequencecheck') => $qa->get_sequence_check_count()];
        $response = $qa->get_question()->get_correct_response();
        if (!$right) {
            $key = array_key_first($response);
            $type = $qa->get_question()->get_type_name();
            // A wrong answer that is an answer: the other choice; for typed answers an empty field; for a matching
            // question no choice at all (which stem comes first is shuffled per usage).
            $response[$key] = in_array($type, ['truefalse', 'multichoice'], true) ? (int) !$response[$key] : '';
            if ($type === 'match') {
                $response = array_map(fn() => '0', $response);
            }
        }
        foreach ($response as $name => $value) {
            $post[$qa->get_qt_field_name($name)] = $value;
        }
        return $post;
    }

    /**
     * A usage of N slots of one question: all but the last answered and finished, the last one open.
     *
     * @param \question_definition $question
     * @param int $slots
     * @return question_usage_by_activity saved
     */
    private function usage(\question_definition $question, int $slots): question_usage_by_activity {
        $quba = question_engine::make_questions_usage_by_activity('mod_adaptivequiz', context_system::instance());
        $quba->set_preferred_behaviour('deferredfeedback');
        for ($i = 1; $i <= $slots; $i++) {
            $slot = $quba->add_question($question);
            $quba->start_question($slot);
            if ($i < $slots) {
                $quba->process_all_actions(1000 + $i, self::post($quba, $slot, $i % 3 !== 0));
                $quba->finish_question($slot, 1000 + $i);
            }
        }
        question_engine::save_questions_usage_by_activity($quba);
        return $quba;
    }

    /**
     * What a slot ends in.
     *
     * @param question_usage_by_activity $quba
     * @return array slot => state, fraction, mark, summaries, steps
     */
    private static function ends(question_usage_by_activity $quba): array {
        $ends = [];
        foreach ($quba->get_slots() as $slot) {
            $qa = $quba->get_question_attempt($slot);
            $ends[$slot] = [
                'state' => (string) $qa->get_state(),
                // Loaded from the database the numbers come as strings: compared as numbers.
                'fraction' => $qa->get_fraction() === null ? null : round((float) $qa->get_fraction(), 7),
                'mark' => $qa->get_mark() === null ? null : round((float) $qa->get_mark(), 7),
                // Parts in a fixed order: a matching question shuffles its stems per usage.
                'response' => self::parts($qa->get_response_summary()),
                'right' => self::parts($qa->get_right_answer_summary()),
                'steps' => $qa->get_num_steps(),
            ];
        }
        return $ends;
    }

    /**
     * A summary with its parts (separated by "; ") sorted.
     *
     * @param string|null $summary
     * @return string|null
     */
    private static function parts(?string $summary): ?string {
        if ($summary === null) {
            return null;
        }
        $parts = explode('; ', $summary);
        sort($parts);
        return implode('; ', $parts);
    }

    /**
     * The question types.
     *
     * @return array
     */
    public static function qtypes(): array {
        return array_combine(array_keys(self::QTYPES), array_map(fn($qtype) => [$qtype], array_keys(self::QTYPES)));
    }

    /**
     * Golden: the same end as finish_all_questions(), slot by slot, in memory and as saved and loaded again.
     *
     * @dataProvider qtypes
     * @param string $qtype
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('qtypes')]
    public function test_the_answer_ends_as_finish_all_did(string $qtype): void {
        $this->resetAfterTest();
        $question = $this->question($qtype);
        foreach ([true, false, null] as $right) {
            $ends = [];
            foreach (['finish_all', 'process_response'] as $way) {
                $quba = question_engine::load_questions_usage_by_activity((int) $this->usage($question, 5)->get_id());
                $post = $right === null ? ['slots' => '5'] : self::post($quba, 5, $right);
                if ($way === 'finish_all') {
                    $quba->process_all_actions(2000, $post);
                    $quba->finish_all_questions(2000);
                } else {
                    cat_session::process_response($quba, 2000, $post);
                }
                question_engine::save_questions_usage_by_activity($quba);
                $memory = self::ends($quba);
                $this->assertSame($memory, self::ends(question_engine::load_questions_usage_by_activity((int) $quba->get_id())));
                $ends[$way] = $memory;
            }
            $this->assertSame($ends['finish_all'], $ends['process_response'], $qtype . ' ' . var_export($right, true));
            $this->assertTrue(question_engine::load_questions_usage_by_activity((int) $quba->get_id())
                ->get_question_state(5)->is_finished());
        }
    }

    /**
     * The statements written for the answer to the last slot, both ways.
     *
     * @param \question_definition $question
     * @param int $slots
     * @return array ['process_response' => n, 'finish_all' => n]
     */
    private function writes(\question_definition $question, int $slots): array {
        global $DB;
        $writes = [];
        foreach (['process_response', 'finish_all'] as $way) {
            $id = (int) $this->usage($question, $slots)->get_id();
            $quba = question_engine::load_questions_usage_by_activity($id);
            $post = self::post($quba, $slots, true);
            $before = $DB->perf_get_writes();
            if ($way === 'finish_all') {
                $quba->process_all_actions(3000, $post);
                $quba->finish_all_questions(3000);
            } else {
                cat_session::process_response($quba, 3000, $post);
            }
            question_engine::save_questions_usage_by_activity($quba);
            $writes[$way] = $DB->perf_get_writes() - $before;
        }
        return $writes;
    }

    /**
     * Cost: the same statements at 1, 100, 625 and 2500 slots for every question type; finish_all_questions() grew.
     *
     * @dataProvider qtypes
     * @param string $qtype
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('qtypes')]
    public function test_the_statements_of_an_answer_do_not_grow(string $qtype): void {
        $this->resetAfterTest();
        $question = $this->question($qtype);
        $profile = [];
        foreach ([1, 100, 625, 2500] as $slots) {
            $profile[$slots] = $this->writes($question, $slots);
        }
        $dir = getenv('MOD_ADAPTIVEQUIZ_PROFILE_DIR');
        if ($dir && is_dir($dir)) {
            $file = "$dir/process-response-profile.json";
            $all = file_exists($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
            $all[$qtype] = $profile;
            file_put_contents($file, json_encode($all, JSON_PRETTY_PRINT));
        }
        $now = array_column($profile, 'process_response');
        $this->assertSame(array_fill(0, 4, $now[0]), $now, json_encode($profile));
        // The fix is visible: before, each answered slot was written again.
        $this->assertGreaterThan($profile[100]['process_response'] + 50, $profile[100]['finish_all'], json_encode($profile));
    }
}
