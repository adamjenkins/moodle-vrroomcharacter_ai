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

namespace vrroomcharacter_ai\external;

use mod_vrroom\local\character\host;
use vrroomcharacter_ai\fixtures_trait;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\goals;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * A talk that leads: the person brings the student to the next goal, says nothing twice, and leaves nobody stuck. The cases are
 * talks with the real AI (2026-12-24).
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(conversation_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(goals::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\local\spoken::class)]
final class leading_talk_test extends \advanced_testcase {
    use fixtures_trait;

    /** Kuba's lines that lead to his first goal. */
    const SORRY = ['I keep hearing how I shouted at him.', 'I feel terrible. Do I look all right to you?'];
    /** And to his second. */
    const WRONG = ['I said one thing to Pythagoras, and he was gone. What did I do wrong?'];
    /** How he ends. */
    const CLOSING = 'Come on. We have work to do.';

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * Kuba at home, with goals that lead or without lines of the author's.
     *
     * @param bool $leads
     * @return array
     */
    private static function kuba(bool $leads = true): array {
        $character = self::ai_character(['steps' => 1, 'effort' => 1, 'goals' => [
            ['id' => 'ok', 'text' => 'Asks Kuba if he is OK'] + ($leads ? ['leads' => self::SORRY] : []),
            ['id' => 'wrong', 'text' => 'Asks Kuba what went wrong with Pythagoras'] + ($leads ? ['leads' => self::WRONG] : []),
            ['id' => 'slide', 'text' => 'Tells Kuba that Pythagoras is back on the slide', 'optional' => true],
        ], 'closing' => [['text' => self::CLOSING]]]);
        unset($character['goal'], $character['ai']['steps'], $character['ai']['effort']);
        return $character;
    }

    /**
     * What the AI answers.
     *
     * @param string $reply
     * @param array $met goal number => quote
     * @param string $hint
     * @return array
     */
    private static function answer(string $reply, array $met = [], string $hint = ''): array {
        // As asked: each open goal by its number, empty when it was not met.
        $check = $met + array_fill(1, 3, '');
        return ['reply' => $reply, 'mood' => 'happy', 'gesture' => 'nod', 'check' => $check]
            + ($hint === '' ? [] : ['hint' => $hint]);
    }

    /**
     * Opens a talk as the student.
     *
     * @param \stdClass $fx
     * @param int $attemptid
     * @return array
     */
    private function open(\stdClass $fx, int $attemptid): array {
        return \core_external\external_api::clean_returnvalue(
            start::execute_returns(),
            start::execute((int)$fx->cm->id, $attemptid, 'c-officer')
        );
    }

    /**
     * Says a line.
     *
     * @param array $talk open()
     * @param string $text
     * @return array The turn
     */
    private function say(array $talk, string $text): array {
        return \core_external\external_api::clean_returnvalue(
            say::execute_returns(),
            say::execute($talk['conversationid'], $text)
        );
    }

    /**
     * A talk with Kuba.
     *
     * @param array $replies What the AI answers
     * @param bool $leads
     * @return array open(), with the attempt
     */
    private function kuba_talks(array $replies, bool $leads = true): array {
        $fx = $this->setup_room([self::kuba($leads)]);
        $this->fake_ai($replies);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        return $this->open($fx, $attempt) + ['attempt' => $attempt, 'fx' => $fx];
    }

    /**
     * A talk the character had to help along ends as any other and counts in full, though a goal was never said.
     *
     * @return void
     */
    public function test_a_talk_with_a_goal_left_out_counts(): void {
        $fx = $this->setup_room([self::kuba()]);
        $this->fake_ai([
            self::answer('Thank you.', [1 => 'Are you OK?']),
            self::answer('Oh.') + ['help' => 'I shouted at Pythagoras.'],
            self::answer('Well.') + ['help' => 'I shouted at Pythagoras.'],
            self::answer('Hm.') + ['help' => 'I shouted at Pythagoras.'],
        ]);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $talk = $this->open($fx, $attempt) + ['attempt' => $attempt];
        $turn = $this->say($talk, 'Are you OK?');
        foreach (['Nice slide.', 'It is cold.', 'I like tea.'] as $line) {
            if ($turn['listen']) {
                $turn = $this->say($talk, $line);
            }
        }
        $this->assertFalse($turn['listen'], 'the talk is over: nobody is stuck');
        $this->assertStringContainsString('I shouted at Pythagoras.', $turn['text'], 'the character helped');
        $this->assertSame(['goal', 1], [$turn['done'], $turn['goals']['met']]);
        $this->assertStringEndsWith(self::CLOSING, $turn['text']);
        $this->assertSame(1, $this->goal_endings($talk));
    }

    /**
     * How often the goal ending is recorded in the attempt.
     *
     * @param array $talk
     * @return int
     */
    private function goal_endings(array $talk): int {
        global $DB;
        return $DB->count_records('vrroom_events', ['attemptid' => $talk['attempt'], 'objectid' => 'c-officer-goal']);
    }

    /**
     * A goal met after a hint on the screen, after a lead line or after the Hint button is met in full, also in the very words
     * of the hint.
     *
     * @return void
     */
    public function test_a_goal_met_after_a_hint_is_met(): void {
        $words = 'What went wrong with Pythagoras?';
        foreach (['screen', 'line', 'button'] as $way) {
            $person = self::kuba($way === 'line');
            $person['ai']['goals'] = [($way === 'line' ? ['leads' => ['Ask me: ' . $words]] : []) + $person['ai']['goals'][1]];
            $fx = $this->setup_room([$person]);
            set_config('hintafter', 1, 'vrroomcharacter_ai');
            $this->fake_ai([
                self::answer('It is late.', [], 'Ask me: ' . $words) + ['help' => ''],
                self::answer('I shouted at him.', [1 => $words]),
            ]);
            $this->setUser($fx->student);
            $talk = ['attempt' => (int)$this->attempt($fx)->id];
            $talk += $this->open($fx, $talk['attempt']);
            $turn = $way === 'button' ? \core_external\external_api::clean_returnvalue(
                bring::execute_returns(),
                bring::execute($talk['conversationid'], true)
            ) : $this->say($talk, 'Nice slide.');
            $this->assertSame($way === 'screen', isset($turn['hint']), $way);
            $this->assertSame($way === 'line', str_contains($turn['text'], $words), $way);
            $turn = $this->say($talk, $words);
            $this->assertSame(['goal', 1, 1], [$turn['done'], $turn['goals']['met'], $turn['goals']['total']], $way);
            $this->assertEqualsWithDelta(1, $turn['progress'], 0.001, $way);
            $this->assertSame(1, $this->goal_endings($talk), $way);
        }
    }

    /**
     * A talk with Kuba: no turn of theirs meets a goal, and each answer brings the next line of the author's, once, for
     * the goal that is next; a second question of the AI's is dropped.
     *
     * @return void
     */
    public function test_a_turn_without_a_tick_brings_the_next_line(): void {
        $talk = $this->kuba_talks([
            self::answer('It feels like a dream. Can you tell me what you think happened, please?'),
            self::answer('We did, in a way. I feel terrible. Do I look all right to you?'),
            self::answer('Thank you, I will be fine.', [1 => 'Are you OK?']),
        ]);
        $this->assertSame('It feels like a dream. ' . self::SORRY[0], $this->say($talk, 'Were we ever really gone?')['text']);
        $this->assertStringContainsString(self::SORRY[0], $this->prompts[0]);
        $turn = $this->say($talk, 'We taught Pythagoras the importance of questions.');
        $this->assertSame('We did, in a way. ' . self::SORRY[1], $turn['text'], 'the AI said the line too: it is there once');
        $turn = $this->say($talk, 'Are you OK?');
        $this->assertSame(1, $turn['goals']['met']);
        $this->assertSame('Thank you, I will be fine. ' . self::WRONG[0], $turn['text'], 'the goal is met: on to the next');
    }

    /**
     * Bug (the first talk with the real AI, 2026-12-24): told which line comes after its answer, the AI said it itself; the goal
     * was met, and the next goal's line stood behind it.
     *
     * @return void
     */
    public function test_a_line_of_a_goal_just_met_is_not_said(): void {
        $talk = $this->kuba_talks([
            self::answer('Thank you. I keep hearing how I shouted at him.', [1 => 'Are you OK?']),
            self::answer(self::WRONG[0], [2 => 'what went wrong']),
        ]);
        $this->assertSame('Thank you. ' . self::WRONG[0], $this->say($talk, 'Are you OK?')['text']);
        $this->assertSame(self::CLOSING, $this->say($talk, 'So what went wrong?')['text']);
    }

    /**
     * "I don't know" is helped, never answered with "Did you understand me?", where the author has written no lines either.
     *
     * @return void
     */
    public function test_i_do_not_know_is_helped(): void {
        $talk = $this->kuba_talks([self::answer('Look at me.')], false);
        $this->say($talk, 'I don\'t know');
        $this->assertStringContainsString('The student is stuck: ', $this->prompts[0]);
        $this->assertStringContainsString('two things to choose from', $this->prompts[0]);
        $this->assertStringNotContainsString('"check_understanding"', $this->prompts[0]);
        $this->assertStringNotContainsString('CHECK THAT', $this->prompts[0]);
    }

    /**
     * Without lines of the author's the AI is told which goal it leads to, and which comes after it.
     *
     * @return void
     */
    public function test_without_lines_the_ai_leads(): void {
        $talk = $this->kuba_talks([self::answer('It feels like a dream.')], false);
        $this->assertSame('It feels like a dream.', $this->say($talk, 'Were we ever really gone?')['text']);
        $this->assertStringContainsString('makes them want to do this next: "Asks Kuba if he is OK"', $this->prompts[0]);
        $this->assertStringContainsString('then this: "Asks Kuba what went wrong with Pythagoras"', $this->prompts[0]);
    }

    /**
     * Bug (the first try with the real AI, 2026-12-24): the help was the question once more, that went as said before, and "Let me
     * explain." was all a lost student heard.
     *
     * @return void
     */
    public function test_a_lost_student_is_left_with_a_question(): void {
        $talk = $this->kuba_talks([
            self::answer('How do you think I feel about all of this tonight?'),
            self::answer('Let me explain. How do you think I feel about all of this tonight?')
                + ['stuck' => true],
            self::answer('I see. How do you think I feel about all of this tonight?') + ['stuck' => false],
        ], false);
        $this->say($talk, 'Hello');
        $text = $this->say($talk, 'No idea')['text'];
        $this->assertSame('Let me explain. How do you think I feel about all of this tonight?', $text);
        $this->assertSame('I see.', $this->say($talk, 'It is late')['text']);
    }

    /**
     * Where the author wrote no lines the person helps too, after five tries; the AI's own reply then goes on to the next goal.
     *
     * @return void
     */
    public function test_without_lines_the_person_helps_later(): void {
        $talk = $this->kuba_talks(array_map(fn($n) => self::answer("That is thing number $n of mine.")
            + ['help' => "I will tell you, for the $n. time."], range(1, 10)), false);
        $turns = array_map(fn($n) => $this->say($talk, "Well, whatever $n"), range(1, 10));
        $this->assertSame('That is thing number 4 of mine.', $turns[3]['text']);
        $this->assertSame('I will tell you, for the 5. time. That is thing number 5 of mine.', $turns[4]['text']);
        $this->assertStringContainsString('makes them want to do this next: "Asks Kuba what went wrong', $this->prompts[4]);
        $this->assertSame(['', 'goal', 0], [$turns[8]['done'], $turns[9]['done'], $turns[9]['goals']['met']]);
    }

    /**
     * Bug (2026-12-24): the line that leads stands last, so a student who cuts in has not heard it. It counted
     * as said, never came again, and their "Yes" was taken for an answer to it.
     *
     * @return void
     */
    public function test_a_line_cut_off_comes_again(): void {
        $talk = $this->kuba_talks([self::answer('It feels like a dream.'), self::answer('Wait.'), self::answer('Good.')]);
        $this->say($talk, 'Hello.');
        $turn = fn(string $text, int $heard) => \core_external\external_api::clean_returnvalue(
            say::execute_returns(),
            say::execute($talk['conversationid'], $text, $heard)
        )['text'];
        $this->assertSame('Wait. ' . self::SORRY[0], $turn('Yes', 25));
        $this->assertStringContainsString('answers this line of yours: "It feels like a dream. I"', $this->prompts[1]);
        $all = strlen('Wait. ' . self::SORRY[0]);
        $this->assertSame('Good. ' . self::SORRY[1], $turn('Yes', $all - 2), 'nearly all of it was heard');
    }

    /**
     * Bug (2026-12-24): an old "Yes" ticked a goal of now. A few old words prove nothing without the line they
     * answered; a question proves itself.
     *
     * @return void
     */
    public function test_an_old_yes_proves_nothing(): void {
        $talk = $this->kuba_talks([
            self::answer('Good.'),
            self::answer('Nice, yes.', [2 => 'Yes']),
            self::answer('You did.', [1 => 'Are you OK?']),
        ]);
        $this->say($talk, 'Yes. Are you OK?');
        $this->assertSame(0, $this->say($talk, 'Nice weather today.')['goals']['met']);
        $this->assertSame(1, $this->say($talk, 'I just did')['goals']['met']);
    }

    /**
     * Who met a goal by asking to hear it again is led on as well.
     *
     * @return void
     */
    public function test_a_tick_leads_on_after_a_repeat(): void {
        $talk = $this->kuba_talks([self::answer('My lab is a mess.', [1 => 'Can you say that again?'])]);
        $this->assertSame('My lab is a mess. ' . self::WRONG[0], $this->say($talk, 'Can you say that again?')['text']);
    }

    /**
     * Bug (the pharmacist, 2026-12-24: "Lunchtime, I guess?" got "Lunchtime is good."): before the author's line the AI's own
     * sentence says no yes to what may be wrong, and brings no numbers or names of its own.
     *
     * @return void
     */
    public function test_the_ais_own_sentence_does_no_harm(): void {
        $person = self::kuba();
        $person['ai']['holds'] = 'One in the morning and one in the evening, so two tablets a day.';
        $fx = $this->setup_room([$person]);
        $this->fake_ai([
            self::answer('Lunchtime is good.'),
            self::answer('Yes, that is right.', [1 => 'Are you OK?']),
        ]);
        $this->setUser($fx->student);
        $talk = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->assertSame(self::SORRY[0], $this->say($talk, 'Lunchtime, I guess?')['text']);
        $this->assertSame('Yes, that is right. ' . self::WRONG[0], $this->say($talk, 'Are you OK?')['text']);
    }

    /**
     * Bugs (2026-12-24): a right answer beside "I don't know" got an "Oh dear", and Kallias took "I don't know." for an answer.
     *
     * @return void
     */
    public function test_not_knowing_meets_nothing(): void {
        $person = self::kuba();
        $person['ai']['holds'] = 'One in the morning and one in the evening, so two tablets a day.';
        $fx = $this->setup_room([$person]);
        $this->fake_ai([
            self::answer('Oh dear.', [1 => 'Are you OK?']) + ['stuck' => true, 'lost' => "I don't know."],
        ]);
        $this->setUser($fx->student);
        $talk = $this->open($fx, (int)$this->attempt($fx)->id);
        $turn = $this->say($talk, "Are you OK? I don't know.");
        $this->assertSame(1, $turn['goals']['met']);
        $this->assertStringStartsWith('I see. Thank you.', $turn['text']);
        $this->assertCount(1, $this->prompts, 'the AI is asked once for each line');

        $talk = $this->kuba_talks([
            self::answer('Hm.', [1 => "I... I don't know."]) + ['stuck' => true, 'lost' => "I... I don't know."],
            self::answer('Hm.', [1 => 'Are you OK?']) + ['stuck' => true, 'lost' => "I don't know."],
        ]);
        $this->assertSame(0, $this->say($talk, "Tile? I... I don't know.")['goals']['met']);
        $this->assertSame(1, $this->say($talk, "Are you OK? I don't know.")['goals']['met'], 'an answer beside it counts');

        $claims = [['goal' => 'Says what Sam drinks with them: water, or no milk', 'quote' => "I don't know."]];
        $left = fn(string $text) => \vrroomcharacter_ai\local\goals::without_lost($claims, $text, "I... I don't know.");
        $this->assertSame('water', $left("Water? I... I don't know.")[0]['quote']);
        $this->assertSame([], $left("Tile? I... I don't know."));
    }

    /**
     * Bug (2026-12-24): what the student read off the card on the door met nothing, because the person is sure of something else.
     * The answers are gemma3:12b's.
     *
     * @return void
     */
    public function test_a_goal_is_met_also_when_the_person_disagrees(): void {
        $person = self::kuba();
        $person['ai']['holds'] = 'The rent is £700 a month, not more and not less: the £800 on the card is wrong.';
        $person['ai']['goals'][0]['text'] = 'Says that Flat C costs £800, or that it is too expensive';
        $fx = $this->setup_room([$person]);
        $this->fake_ai([self::answer('No, love!', [1 => "It's £800."])
            + ['sure' => 'the rent is £700 a month', 'against' => true, 'right' => 'No, love, £700 a month.']]);
        $this->setUser($fx->student);
        $turn = $this->say($this->open($fx, (int)$this->attempt($fx)->id), "It's £800.");
        $this->assertSame(1, $turn['goals']['met']);
        $this->assertStringNotContainsString('£700 a month.', $turn['text']);
        $this->assertStringContainsString('also when you disagree', $this->prompts[0]);

        // Bug: with "I don't know" beside it, she said "Yes, that is right." to an amount that she holds to be wrong.
        $this->fake_ai([self::answer('Oh dear.', [1 => '£800?']) + ['stuck' => true, 'lost' => "I don't know."]]);
        $another = $this->getDataGenerator()->create_and_enrol($fx->course, 'student');
        \core_ai\manager::user_policy_accepted((int)$another->id, $fx->context->id);
        $this->setUser($another);
        $turn = $this->say($this->open($fx, (int)$this->attempt($fx, $another)->id), "£800? I don't know.");
        $this->assertSame(1, $turn['goals']['met']);
        $this->assertStringStartsWith('I see. Thank you.', $turn['text']);
    }

    /**
     * Bug: a turn read the goals before it held the conversation, so what another request stored at that moment was lost with it.
     *
     * @return void
     */
    public function test_another_request_of_the_same_moment_waits(): void {
        global $DB;
        $talk = $this->kuba_talks([self::answer('Hm.')]);
        $other = new class ((int)$talk['conversationid']) extends \vrroomcharacter_ai\local\places {
            /** @var bool[] Whether the other request was let in, each time it tried. */
            public array $letin = [];

            /**
             * Constructor.
             *
             * @param int $convid
             */
            public function __construct(
                /** @var int The conversation. */
                private int $convid
            ) {
            }

            #[\Override]
            public function allowed_ids(\cm_info $cm, string $characterid, ?\stdClass $attempt): array {
                global $DB;
                // The other request, in the middle of this one: it does its work if it is let in.
                $lock = conversation_manager::pending_lock($DB->get_record('vrroomcharacter_ai_conv', ['id' => $this->convid]));
                $this->letin[] = (bool)$lock;
                if ($lock) {
                    $DB->set_field(goals::TABLE, 'timemet', 100, ['goalid' => 'ok']);
                    $lock->release();
                }
                return [];
            }
        };
        \core\di::set(\vrroomcharacter_ai\local\places::class, $other);
        say::execute($talk['conversationid'], 'Hello.', -1, [['id' => 'x', 'name' => 'Door', 'words' => 'left']]);
        $this->assertSame([false], $other->letin, 'it asked, and had to wait');
        $this->assertSame(0, $DB->count_records_select(goals::TABLE, 'timemet IS NOT NULL'));
    }

    /**
     * Bug: the silent way on took no notice of a line the AI was just answering: the person said something else meanwhile.
     *
     * @return void
     */
    public function test_no_silence_while_the_ai_answers(): void {
        global $DB;
        $talk = $this->kuba_talks([self::answer('Hm.')]);
        $said = null;
        $meanwhile = function () use ($talk, &$said): void {
            $said = $this->bring($talk, false)['text'];
        };
        $this->while_the_ai_answers($meanwhile);
        $this->assertSame('Hm. ' . self::SORRY[0], $this->say($talk, 'Hello.')['text']);
        $this->assertSame('', $said);
        $this->assertSame(3, $DB->count_records('vrroomcharacter_ai_turn', ['convid' => $talk['conversationid']]));
    }

    /**
     * An AI that says "Hm." and nothing else, and what happens meanwhile, once.
     *
     * @param \Closure $meanwhile
     * @return void
     */
    private function while_the_ai_answers(\Closure $meanwhile): void {
        \core\di::set(\core_ai\manager::class, new class ($meanwhile) extends \core_ai\manager {
            /**
             * Constructor (none of the parent's dependencies).
             *
             * @param \Closure $meanwhile
             */
            public function __construct(
                /** @var \Closure What happens while the AI thinks. */
                private \Closure $meanwhile
            ) {
            }

            #[\Override]
            public function is_action_available(string $actionclass): bool {
                return true;
            }

            #[\Override]
            public function process_action(\core_ai\aiactions\base $action): \core_ai\aiactions\responses\response_base {
                [$meanwhile, $this->meanwhile] = [$this->meanwhile, fn() => null];
                $meanwhile();
                $response = new \core_ai\aiactions\responses\response_generate_text(success: true);
                $response->set_response_data(['generatedcontent' => '{"reply": "Hm.", "check": {}}']);
                return $response;
            }
        });
    }

    /**
     * Bug: a new conversation with the same person did not wait for the old one's answer, which then took back its ticks.
     *
     * @return void
     */
    public function test_a_new_talk_waits_for_the_answer_of_the_old_one(): void {
        global $DB;
        $talk = $this->kuba_talks([]);
        $said = null;
        $this->while_the_ai_answers(function () use ($DB, $talk, &$said): void {
            $new = $DB->get_record('vrroomcharacter_ai_conv', ['id' => $talk['conversationid']]);
            unset($new->id);
            $new->id = $DB->insert_record('vrroomcharacter_ai_conv', $new);
            $said = $this->say(['conversationid' => $new->id], 'Are you OK?')['text'];
        });
        $this->assertStringStartsWith('Hm.', $this->say($talk, 'Hello.')['text']);
        $this->assertSame(get_string('stillthinking', 'vrroomcharacter_ai'), $said);
    }

    /**
     * Bug: a request that had read the conversation before another one ended it went on with it as if it were open.
     *
     * @return void
     */
    public function test_a_talk_ended_meanwhile_is_ended(): void {
        $talk = $this->kuba_talks([
            self::answer('Hm.', [1 => 'Are you OK?']),
            self::answer('Hm.', [2 => 'What went wrong?']),
            self::answer('Hm.'),
        ]);
        [$conv, $cm] = conversation_manager::own_conversation($talk['conversationid']);
        [$attempt, , $card] = conversation_manager::require_can_continue($conv, $cm);
        $this->say($talk, 'Are you OK?');
        $this->assertSame('goal', $this->say($talk, 'What went wrong?')['done']);
        $this->expectExceptionMessage(get_string('error:ended', 'vrroomcharacter_ai'));
        conversation_manager::say($conv, $attempt, $card, 'Hello?');
    }

    /**
     * Bug: a model that wrote "none" where it had no help to give let the person say it.
     *
     * @return void
     */
    public function test_an_empty_field_is_not_spoken(): void {
        $parser = new \vrroomcharacter_ai\local\ai\response_parser();
        foreach (['none', 'None.', 'empty', '<empty>', ' ', 'N/A'] as $nothing) {
            $answer = $parser->parse(json_encode(['reply' => 'Hm.', 'help' => $nothing, 'hint' => $nothing]));
            $this->assertSame(['', ''], [$answer['help'], $answer['hint']], $nothing);
        }
        $help = 'None of them knows it.';
        $this->assertSame($help, $parser->parse(json_encode(['reply' => 'Hm.', 'help' => $help]))['help']);
    }

    /**
     * A right answer that got no tick, because the AI gave no answer or did not see it, counts with the student's next line.
     *
     * @return void
     */
    public function test_a_right_answer_not_judged_counts_later(): void {
        $talk = $this->kuba_talks([
            'no answer in the form asked for',
            self::answer('Thank you.', [1 => 'Are you OK, Kuba?']),
            self::answer('Hm.'),
            self::answer('Oh.', [2 => 'What went wrong with him?']),
        ]);
        $this->assertSame(0, $this->say($talk, 'Are you OK, Kuba?')['goals']['met']);
        $this->assertSame(1, $this->say($talk, 'Hello?')['goals']['met'], 'the AI had given no answer');
        $this->assertSame(1, $this->say($talk, 'What went wrong with him?')['goals']['met']);
        $this->assertSame(2, $this->say($talk, 'I asked you something.')['goals']['met'], 'the AI had not seen it');
    }

    /**
     * Bug (2026-12-24): a call to the AI hung for two minutes and the talk was over. The person goes on with the author's next line
     * after 25 seconds, twice in a row at most, and nothing is ticked, counted as a try or lost.
     *
     * @return void
     */
    public function test_the_talk_goes_on_without_the_ai(): void {
        global $DB;
        $talk = $this->kuba_talks([self::answer('Hm.')]);
        $limit = new \stdClass();
        \core\di::set(\core_ai\manager::class, new class ($limit) extends \core_ai\manager {
            /**
             * Constructor.
             *
             * @param \stdClass $limit Receives the seconds
             */
            public function __construct(
                /** @var \stdClass Receives the seconds */
                private \stdClass $limit
            ) {
            }

            #[\Override]
            public function is_action_available(string $actionclass): bool {
                return true;
            }

            #[\Override]
            public function process_action(\core_ai\aiactions\base $action): \core_ai\aiactions\responses\response_base {
                $this->limit->seconds = \core\di::get(\core\http_client::class)->getConfig('timeout');
                throw new \RuntimeException('timed out');
            }
        });
        $turn = $this->say($talk, 'Are you OK?');
        $this->assertDebuggingCalled();
        $this->assertSame(self::SORRY[0], $turn['text']);
        $this->assertSame(0, $turn['goals']['met']);
        $this->assertSame(25, $limit->seconds);
        $this->assertSame(self::SORRY[1], $this->say($talk, 'Hello?')['text']);
        $this->assertDebuggingCalled();
        $conv = $DB->get_record('vrroomcharacter_ai_conv', ['id' => $talk['conversationid']]);
        $this->assertNull($conv->fallback, 'the script has not taken over');
        $this->assertSame(0, (int)$conv->turns);
        $count = fn(?int $group = null) => \vrroomcharacter_ai\local\goal_report::alone_count((int)$conv->vrroomid, $group);
        $this->assertSame(2, $count(), 'the report tells the teacher');
        $this->assertSame(0, $count(0), 'nobody of that group');
        try {
            $this->say($talk, 'Hello?');
            $this->fail('Expected error:aifailed');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:aifailed', $e->errorcode, 'the script takes over the third time');
        }
        $this->assertDebuggingCalled();

        $this->fake_ai([self::answer('Not really.', [1 => 'Are you OK?'])]);
        $this->assertSame(1, $this->say($talk, 'Are you OK?')['goals']['met'], 'the AI is back');
    }

    /**
     * Bug (Kallias, 2026-12-24): to "I do not understand." he said that he would say it again, and did not.
     *
     * @return void
     */
    public function test_who_promises_to_say_it_again_does(): void {
        $talk = $this->kuba_talks([
            self::answer('Hm.'),
            self::answer('Let me say it again, slower.'),
        ]);
        $this->assertSame('Hm. ' . self::SORRY[0], $this->say($talk, 'Nice weather.')['text']);
        $this->assertSame('Let me say it again, slower. ' . self::SORRY[0], $this->say($talk, 'I do not understand.')['text']);
    }

    /**
     * What is left of the AI's own sentence.
     *
     * @param string $reply
     * @param string $left
     * @param string $language
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('small_provider')]
    public function test_small(string $reply, string $left, string $language = 'en'): void {
        $facts = 'You are Hannah. Biscuit eats two times a day, since Wednesday. He weighs 580 grams.';
        $this->assertSame($left, \vrroomcharacter_ai\local\spoken::small($reply, $facts, 'His name is Birdbrain', $language));
    }

    /**
     * Sentences of the real AI's, and like them.
     *
     * @return array[]
     */
    public static function small_provider(): array {
        return [
            'a reaction' => ['Oh dear, poor bird.', 'Oh dear, poor bird.'],
            'a number nobody gave it' => ['Oh dear. He eats three times a day.', 'Oh dear.'],
            'a number of its card, in figures' => ['Only 2 times!', 'Only 2 times!'],
            'in another language' => ['Pobre. Come tres veces.', 'Pobre.', 'es'],
            'a name of the student\'s' => ['Oh, Birdbrain!', 'Oh, Birdbrain!'],
            'a name nobody gave it' => ['That was surely Monos.', ''],
            'long' => ['Think of the bird, who sits there all day long and waits for somebody who speaks with him.', ''],
        ];
    }

    /**
     * No new sentence begins after "Dr."
     *
     * @return void
     */
    public function test_a_title_ends_no_sentence(): void {
        $this->assertSame(
            ['Good morning.', 'Dr. Koch is busy.', 'はい。', 'どうぞ。'],
            \vrroomcharacter_ai\local\spoken::sentences('Good morning. Dr. Koch is busy. はい。どうぞ。')
        );
    }

    /**
     * Bug (the vet's, 2026-12-24): the AI said the last words in its own way, and the author's came behind them. It is told that
     * they are added.
     *
     * @return void
     */
    public function test_the_last_words_are_not_left_to_the_ai(): void {
        $talk = $this->kuba_talks([
            self::answer('Thank you.', [1 => 'Are you OK?']),
            self::answer('I was too loud.', [2 => 'what went wrong']),
        ]);
        $this->say($talk, 'Are you OK?');
        $this->assertSame('I was too loud. ' . self::CLOSING, $this->say($talk, 'So what went wrong?')['text']);
        $this->assertStringContainsString('they are added for you, so do not write them: "' . self::CLOSING, $this->prompts[1]);
    }

    /**
     * Bug (a talk with Kallias): "It is the way of things" in seven answers of eight. No sentence comes twice in a talk.
     *
     * @return void
     */
    public function test_no_sentence_comes_twice(): void {
        $talk = $this->kuba_talks([
            self::answer('Pupils do not ask questions here. It is the way of things.'),
            self::answer('The Master spoke it long ago. It is the way of things.'),
            self::answer('It is the way of things!'),
        ], false);
        $this->say($talk, 'Let Lykon ask his question');
        $this->assertSame('The Master spoke it long ago.', $this->say($talk, 'Since when?')['text']);
        $this->assertStringContainsString("- It is the way of things.", $this->prompts[1]);
        $this->assertSame('It is the way of things!', $this->say($talk, 'Bullshit')['text'], 'better that than silence');
    }

    /**
     * Who asks to hear it again hears it again.
     *
     * @return void
     */
    public function test_asked_to_repeat_the_person_repeats(): void {
        $talk = $this->kuba_talks([self::answer('My lab is a mess.'), self::answer('My lab is a mess.')]);
        $this->say($talk, 'Hello.');
        $again = 'My lab is a mess. ' . self::SORRY[0];
        $this->assertSame($again, $this->say($talk, 'Can you say that again?')['text'], 'the author\'s line too');
    }

    /**
     * The words of a student who is stuck.
     *
     * @return array[]
     */
    public static function stuck_provider(): array {
        return [
            'Kuba, want' => ['What do you want me to say?'],
            'Kuba, answered' => ['I just did'],
            'Kuba, lost' => ['What isn\'t?'],
            'Theano' => ['I don\'t know'],
            'Glaukos' => ['What should I do?'],
            'Polish' => ['Nie wiem, czego chcesz.'],
        ];
    }

    /**
     * A student who is stuck gets the next line in the same answer, with one call of the AI, which is told to take the blame.
     *
     * @param string $text
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stuck_provider')]
    public function test_who_is_stuck_gets_the_next_line_at_once(string $text): void {
        $talk = $this->kuba_talks([['stuck' => true] + self::answer('Sorry, I am not being clear.')]);
        $this->assertSame('Sorry, I am not being clear. ' . self::SORRY[0], $this->say($talk, $text)['text']);
        $this->assertCount(1, $this->prompts);
        $this->assertStringContainsString('"stuck": <', $this->prompts[0]);
        $this->assertStringContainsString('it is your fault, not theirs', $this->prompts[0]);
    }

    /**
     * Nobody is stuck for ever: after the last line and one more try the person helps, and the talk goes on to its end. The goals
     * are not met, and nothing says they are.
     *
     * @return void
     */
    public function test_the_talk_ends_without_the_goals(): void {
        global $DB;
        $talk = $this->kuba_talks([
            self::answer('Hm.'), self::answer('Yes.'),
            self::answer('Well.') + ['help' => 'You look worried about me, but I am all right.'],
            self::answer('Maybe.'),
            self::answer('Right. What do you think?') + ['help' => 'I told him a rule that he had not found yet.'],
        ]);
        $texts = array_map(fn($n) => $this->say($talk, "Line $n."), range(1, 5));
        $this->assertStringNotContainsString('"help": "<', $this->prompts[1]);
        $this->assertStringContainsString('"help": "<', $this->prompts[2]);
        $this->assertSame('You look worried about me, but I am all right. ' . self::WRONG[0], $texts[2]['text']);
        $this->assertSame('', $texts[3]['done']);
        $this->assertSame('goal', $texts[4]['done']);
        $this->assertSame('I told him a rule that he had not found yet. ' . self::CLOSING, $texts[4]['text']);
        $this->assertSame(['met' => 0, 'total' => 3], $texts[4]['goals']);
        $this->assertSame(0, $DB->count_records_select(goals::TABLE, 'timemet IS NOT NULL OR timeclaimed IS NOT NULL'));
        $this->assertSame(2, $DB->count_records_select(goals::TABLE, 'timepassed IS NOT NULL'));
    }

    /**
     * Bug (the first talks with the real AI, 2026-12-24): a line that came with the tick before it left the student without one for
     * two turns; and a hint beside the lines drew them away from it.
     *
     * @return void
     */
    public function test_after_the_last_line_the_person_helps(): void {
        $talk = $this->kuba_talks([
            self::answer('Hm.'), self::answer('Thank you.', [2 => 'what went wrong'], 'Try to watch me.'),
            self::answer('Yes.', [], 'Try to watch me.') + ['help' => 'I am tired, but I am all right.'],
        ]);
        $this->say($talk, 'Hello.');
        $turns = [$this->say($talk, 'So what went wrong?'), $this->say($talk, 'It is late.')];
        $this->assertSame('Thank you. ' . self::SORRY[1], $turns[0]['text']);
        $this->assertSame(['goal', 'I am tired, but I am all right. ' . self::CLOSING], [$turns[1]['done'], $turns[1]['text']]);
        $this->assertSame([], array_column($turns, 'hint'));
        $this->assertStringNotContainsString('"hint": "<', implode('', $this->prompts));
    }

    /**
     * Bug (the vet's, 2026-12-24): "He talks all the time", said again, was taken for how often he eats. Goals done before keep
     * their place in what is asked, and words that do one of them again tick no other.
     *
     * @return void
     */
    public function test_a_goal_done_again_ticks_no_other(): void {
        $talk = $this->kuba_talks([
            self::answer('I was too loud.', [2 => 'what went wrong']),
            self::answer('Yes, I was.', [1 => 'what went wrong', 2 => 'So what went wrong?']),
            self::answer('I am.', [1 => 'So what went wrong?']),
        ]);
        $this->assertSame(1, $this->say($talk, 'So what went wrong?')['goals']['met']);
        $this->assertSame(1, $this->say($talk, 'So what went wrong?')['goals']['met']);
        $this->assertStringNotContainsString('you said the student did this', $this->prompts[1]);
        $this->say($talk, 'Well?');
        $this->assertStringContainsString('you said the student did this: Asks Kuba if he is OK', $this->prompts[2]);
        $this->assertStringNotContainsString('done before: ', $this->prompts[0]);
        $this->assertStringContainsString('"2": "<done before: Asks Kuba what', $this->prompts[1]);
    }

    /**
     * The goal's own words are no proof: taken for one, they ticked "A drawing in the sand" for a question (2026-12-24).
     *
     * @return void
     */
    public function test_the_goals_own_words_prove_nothing(): void {
        $talk = $this->kuba_talks([self::answer('Yes.', [2 => 'what went wrong with Pythagoras'])]);
        $this->assertSame(0, $this->say($talk, 'A drawing in the sand.')['goals']['met']);
        $this->assertStringContainsString('latest turn that did exactly this: Asks Kuba what', $this->prompts[0]);
    }

    /**
     * Bug (the vet's, 2026-12-24): Hannah said her last words, which send the student on, with a goal still open. They wait for the
     * end; the student is told what is open when nothing else is left to answer.
     *
     * @return void
     */
    public function test_no_last_words_while_a_goal_is_open(): void {
        $talk = $this->kuba_talks([
            self::answer('I was too loud. Come on. We have work to do now.', [2 => 'what went wrong']),
            self::answer('Come on, we have work to do.'),
            self::answer('I am.', [1 => 'Are you OK?']),
        ], false);
        $turn = $this->say($talk, 'So what went wrong?');
        $this->assertSame('I was too loud.', $turn['text']);
        $this->assertSame(get_string('hintgoal', 'vrroomcharacter_ai', 'Asks Kuba if he is OK'), $turn['hint']);
        $this->assertSame('I was too loud.', $this->say($talk, 'And now?')['text'], 'better that than silence');
        $this->assertSame('I am. ' . self::CLOSING, $this->say($talk, 'Are you OK?')['text']);
        $this->assertStringContainsString('send the student nowhere yet', $this->prompts[0]);
    }

    /**
     * Bug (Theano, Lykon, Kallias): a question right before the last line, and a last line said twice.
     *
     * @return void
     */
    public function test_the_end_asks_nothing_and_comes_once(): void {
        $talk = $this->kuba_talks([
            self::answer('Thank you.', [1 => 'Are you OK?']),
            self::answer('I was rude. What is your wish? Come on. We have work to do.', [2 => 'What went wrong?']),
        ], false);
        $this->say($talk, 'Are you OK?');
        $turn = $this->say($talk, 'What went wrong?');
        $this->assertSame(['goal', 'I was rude. ' . self::CLOSING], [$turn['done'], $turn['text']]);
    }

    /**
     * Bug (Theano): opened again, the person said the whole old line once more. Now a short new way in: the author's next line,
     * or only what was said last of all.
     *
     * @return void
     */
    public function test_back_again(): void {
        $talk = $this->kuba_talks([self::answer('It feels like a dream.'), self::answer('Yes.')]);
        $this->say($talk, 'Were we ever really gone?');
        $back = $this->open($talk['fx'], $talk['attempt']);
        $this->assertSame('You are back! ' . self::SORRY[1], $back['turn']['text']);
        $this->assertSame($back['turn']['text'], $this->open($talk['fx'], $talk['attempt'])['turn']['text']);
    }

    /**
     * As test_back_again(), without lines of the author's.
     *
     * @return void
     */
    public function test_back_again_is_short(): void {
        $talk = $this->kuba_talks([self::answer('You do not know what he meant? Let us try again. What did he wish?')], false);
        $this->say($talk, 'I don\'t know');
        $this->assertStringEndsNotWith(
            'Let us try again. What did he wish?',
            $this->open($talk['fx'], $talk['attempt'])['turn']['text']
        );
    }

    /**
     * Bug (Lykon): a line cut in the middle of a name was read as the name: he said "Kalli" from then on.
     *
     * @return void
     */
    public function test_a_name_is_not_cut(): void {
        $talk = $this->kuba_talks([self::answer('I am not allowed to ask. Kallias says so.'), self::answer('Yes.')], false);
        $this->say($talk, 'Hello.');
        say::execute($talk['conversationid'], 'Why?', 30);
        $this->assertStringNotContainsString('Kalli —', $this->prompts[1]);
        $this->assertStringContainsString('I am not allowed to ask. —', $this->prompts[1]);
    }

    /**
     * "Yes" is proof enough when the AI finds that it answers the very question; it is shown that question beside the student's
     * words. Found to answer something else, it proves nothing.
     *
     * @return void
     */
    public function test_yes_counts_with_the_question(): void {
        $talk = $this->kuba_talks([
            self::answer('Hm.'),
            self::answer('It was a long day.', [1 => '']),
            self::answer('Thank you.', [1 => 'Yes, of course']),
        ]);
        $this->say($talk, 'Hello.');
        $this->assertSame(0, $this->say($talk, 'Yes.')['goals']['met']);
        $this->assertSame(1, $this->say($talk, 'Yes, of course.')['goals']['met']);
        $this->assertStringContainsString(
            'answers this line of yours: "It was a long day. ' . self::SORRY[1] . '"',
            $this->prompts[2]
        );
    }

    /**
     * What the person says by themselves.
     *
     * @param array $talk
     * @param bool $pressed
     * @return array The turn
     */
    private function bring(array $talk, bool $pressed): array {
        return \core_external\external_api::clean_returnvalue(
            bring::execute_returns(),
            bring::execute($talk['conversationid'], $pressed)
        );
    }

    /**
     * Hint: the person brings up the next goal, with one call; no line of the student's, no tick whatever the AI claims,
     * closer each time; the report can count it. Not where the teacher has switched it off.
     *
     * @return void
     */
    public function test_hint_pressed(): void {
        global $DB;
        if (!$DB->get_manager()->field_exists('vrroom', 'characterhint')) {
            $this->markTestSkipped('This mod_vrroom has no Hint button');
        }
        $talk = $this->kuba_talks([
            self::answer('Come closer.', [1 => 'waits']),
            self::answer('Look at me.'),
            self::answer('My hands are shaking.'),
            self::answer('See?'),
        ]);
        $texts = array_map(fn() => $this->bring($talk, true), range(1, 3));
        $this->assertSame(
            ['Come closer. ' . self::SORRY[0], 'Look at me. ' . self::SORRY[1], 'My hands are shaking.'],
            array_column($texts, 'text')
        );
        $this->assertCount(3, $this->prompts);
        $this->assertStringContainsString('be plainer and closer', $this->prompts[2]);
        $this->assertSame([0, true, ''], [$texts[2]['goals']['met'], $texts[2]['listen'], $texts[2]['done']]);
        $this->assertArrayNotHasKey('hint', $texts[2]);
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_turn', ['speaker' => 'student']));
        $goal = $DB->get_record(goals::TABLE, ['goalid' => 'ok']);
        $this->assertEquals([3, 2, 0], [$goal->asked, $goal->leads, $goal->tries]);
        $DB->set_field('vrroom', 'characterhint', 0, ['id' => $talk['fx']->vrroom->id]);
        $this->expectExceptionMessage(get_string('error:nohint', 'vrroomcharacter_ai'));
        $this->bring($talk, true);
    }

    /**
     * The activity's setting "Hint button": with No the room gets no button; the character still helps who gets no further.
     *
     * @return void
     */
    public function test_without_the_hint_button_the_character_still_helps(): void {
        global $DB;
        $person = self::kuba();
        $fx = $this->setup_room([$person]);
        $this->fake_ai(array_fill(0, 4, self::answer('Oh.') + ['help' => 'My hands are shaking.']));
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $button = fn() => host::prepare_characters([$person], $fx->cm, $attempt)[0][host::LAUNCH_KEY]['config']['hint'];
        $this->assertTrue($button());
        $DB->set_field('vrroom', 'characterhint', 0, ['id' => $fx->vrroom->id]);
        $this->assertFalse($button());
        $talk = $this->open($fx, (int)$attempt->id);
        $texts = array_column(array_map(fn($line) => $this->say($talk, $line), ['Nice slide.', 'It is cold.', 'Tea?']), 'text');
        $this->assertStringContainsString(self::SORRY[0], $texts[0]);
        $this->assertStringContainsString(self::SORRY[1], $texts[1]);
        $this->assertStringContainsString('My hands are shaking.', $texts[2]);
        $this->assertStringContainsString(self::WRONG[0], $texts[2], 'and goes on');
    }

    /**
     * Silence: the next line of the author's, without the AI, once until the student speaks again.
     *
     * @return void
     */
    public function test_silence(): void {
        $talk = $this->kuba_talks([self::answer('Hm.')]);
        $this->assertSame(self::SORRY[0], $this->bring($talk, false)['text']);
        $this->assertSame('', $this->bring($talk, false)['text']);
        $this->assertCount(0, $this->prompts);
        $this->assertSame('Hm. ' . self::SORRY[1], $this->say($talk, 'Oh.')['text']);
        $this->assertSame('', $this->bring($talk, false)['text'], 'no line is left');
    }

    /**
     * Somebody else's talk is not theirs to go on with.
     *
     * @return void
     */
    public function test_bring_is_for_ones_own_talk(): void {
        $talk = $this->kuba_talks([self::answer('Hm.')]);
        $this->setUser($this->getDataGenerator()->create_and_enrol($talk['fx']->course, 'student'));
        $this->expectException(\moodle_exception::class);
        $this->bring($talk, false);
    }

    /**
     * What a person wants is in the prompt: the wish of this talk.
     *
     * @return void
     */
    public function test_what_they_want(): void {
        $card = ['wants' => [['text' => 'You want to say sorry.'], ['text' => 'No questions now.', 'opening' => 'phone']]];
        $this->assertSame('You want to say sorry.', goals::wants($card, null));
        $this->assertSame('No questions now.', goals::wants($card, 'phone'));
        $kuba = self::kuba();
        $kuba['ai']['wants'] = $card['wants'];
        $fx = $this->setup_room([$kuba]);
        $this->fake_ai([self::answer('Hm.')]);
        $this->setUser($fx->student);
        $this->say($this->open($fx, (int)$this->attempt($fx)->id), 'Hello.');
        $this->assertStringContainsString('You want to say sorry.', $this->prompts[0]);
        $this->assertTrue(goals::good_wants($card['wants']));
        foreach (['x', [['text' => '']], [['text' => str_repeat('x', 301)]], [['text' => 'x', 'more' => 1]]] as $bad) {
            $this->assertFalse(goals::good_wants($bad));
        }
    }
}
