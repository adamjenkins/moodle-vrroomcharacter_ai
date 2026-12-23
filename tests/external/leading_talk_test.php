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

use vrroomcharacter_ai\fixtures_trait;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\goals;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * A talk that leads: the person brings the student to the next goal, says nothing twice, and leaves nobody stuck. The cases are
 * the owner's own talks of week 1 (2026-12-24).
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
     * The owner's talk with Kuba: no turn of theirs meets a goal, and each answer brings the next line of the author's, once, for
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
     * Bug (the owner's talk with Kallias): "It is the way of things" in seven answers of eight. No sentence comes twice in a talk.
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
        $this->assertSame('My lab is a mess.', $this->say($talk, 'Can you say that again?')['text']);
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
            self::answer('Maybe.'), self::answer('Who knows?'),
            self::answer('Right. What do you think?') + ['help' => 'I told him a rule that he had not found yet.'],
        ]);
        $texts = array_map(fn($n) => $this->say($talk, "Line $n."), range(1, 6));
        $this->assertStringNotContainsString('"help": "<', $this->prompts[1]);
        $this->assertStringContainsString('"help": "<', $this->prompts[2]);
        $this->assertSame('You look worried about me, but I am all right. ' . self::WRONG[0], $texts[2]['text']);
        $this->assertSame('', $texts[4]['done']);
        $this->assertSame('goal', $texts[5]['done']);
        $this->assertSame('I told him a rule that he had not found yet. ' . self::CLOSING, $texts[5]['text']);
        $this->assertSame(['met' => 0, 'total' => 3], $texts[5]['goals']);
        $this->assertSame(0, $DB->count_records_select(goals::TABLE, 'timemet IS NOT NULL OR timeclaimed IS NOT NULL'));
        $this->assertSame(2, $DB->count_records_select(goals::TABLE, 'timepassed IS NOT NULL'));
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
