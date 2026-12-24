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

namespace vrroomcharacter_ai;

use vrroomcharacter_ai\local\glitches;
use vrroomcharacter_ai\local\story;
use vrroomcharacter_ai\local\understanding;

/**
 * Tests of what the server reads in a student's words (a strategy, signs of being lost) and of the glitch pattern.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(understanding::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(glitches::class)]
final class understanding_test extends \basic_testcase {
    /**
     * Lines and the strategy each uses.
     *
     * @return array
     */
    public static function lines(): array {
        return [
            ['Sorry, what was that?', 'ask-again'],
            ['Pardon?', 'ask-again'],
            ['Sorry?', 'ask-again'],
            ['Can you say that again, please?', 'ask-again'],
            ['Could you repeat the question?', 'ask-again'],
            ['Once more, please', 'ask-again'],
            ["I didn't catch the last word.", 'ask-again'],
            ['もう一度お願いします', 'ask-again'],
            ['Can you speak more slowly, please?', 'slower'],
            ['Please say it slower', 'slower'],
            ['Use easier words please', 'slower'],
            ["Slow down, please. I can't follow you.", 'slower'],
            ["I don't understand.", 'not-understood'],
            ['Sorry, I don’t understand', 'not-understood'],
            ['What does "ferry" mean?', 'not-understood'],
            ['わかりません', 'not-understood'],
            ["Sorry, I'm lost.", 'not-understood'],
            ["Yes, I'm lost. I'm looking for Madame Curie.", ''],
            ['I am sorry about that.', ''],
            ['What time does the ferry leave?', ''],
            ['I like the triangle again and again because it is strong.', ''],
            ["I don't know him.", ''],
            ['Sorry, I am late.', ''],
            ['What is your name?', ''],
            ['What is that?', ''],
            ['It is easier English for me.', ''],
            ['The slower ship is cheaper.', ''],
            ['', ''],
        ];
    }

    /**
     * A phrase that asks for a repeat, for slower words or says "I don't understand" is a strategy; the same words about
     * something else are not.
     *
     * @param string $line
     * @param string $strategy
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lines')]
    public function test_strategy(string $line, string $strategy): void {
        $this->assertSame($strategy, understanding::strategy($line));
    }

    /**
     * A student's stored line.
     *
     * @param int $progress
     * @param string|null $signs
     * @return \stdClass
     */
    private static function said(int $progress, ?string $signs = null): \stdClass {
        return (object)['speaker' => 'student', 'text' => 'x', 'progress' => $progress, 'signs' => $signs];
    }

    /**
     * Each sign alone, and what is none.
     *
     * @return void
     */
    public function test_signs(): void {
        $long = 'I would like to know more about the triangle.';
        $this->assertSame([], understanding::signs($long, [], 'en'));
        $this->assertSame(['dontknow'], understanding::signs("I don't know.", [], 'en'));
        $this->assertSame(['dontknow'], understanding::signs("I don't know the answer to that question.", [], 'en'));
        $this->assertSame([], understanding::signs('What should I do with this ticket?', [], 'en'));
        $this->assertSame(['dontknow'], understanding::signs("Sorry, I don't understand.", [], 'en'));
        // Asking what was meant is a question about one thing, not a lost student.
        $this->assertSame([], understanding::signs('Draw alone? What does that mean?', [], 'en'));
        $this->assertSame([], understanding::signs('Sorry, what do you mean?', [self::said(0), self::said(0)], 'en'));
        $this->assertSame([], understanding::signs("I don't know him but I know his sister.", [], 'en'));
        $this->assertSame(['language'], understanding::signs('これは何ですか', [], 'en'));
        $this->assertSame([], understanding::signs('これは何ですか', [], 'ja'));
        $this->assertSame(['language'], understanding::signs('What is this thing here?', [], 'ja-JP'));
        $this->assertSame([], understanding::signs('My name is 田中 and I am a student.', [], 'en'));

        // Two turns without progress; one is not enough, and asking the way is not one.
        $this->assertSame(['noprogress'], understanding::signs($long, [self::said(0), self::said(-1)], 'en'));
        $this->assertSame([], understanding::signs($long, [self::said(1), self::said(0)], 'en'));
        $this->assertSame([], understanding::signs($long, [self::said(0), self::said(0, 'way')], 'en'));
        $this->assertSame(['noprogress'], understanding::signs($long, [self::said(0), self::said(0, 'way'), self::said(0)], 'en'));

        // A very short answer only after a turn without progress: "Yes, please." is a good answer.
        $this->assertSame([], understanding::signs('Yes, please.', [self::said(1)], 'en'));
        $this->assertSame(['short'], understanding::signs('Yes.', [self::said(0)], 'en'));
        $this->assertSame(['noprogress', 'short'], understanding::signs('Yes.', [self::said(0), self::said(0)], 'en'));

        // Who asks something is not lost, with a question mark or (spoken) without; "I don't know?" still is.
        $stuck = [self::said(0), self::said(0)];
        $this->assertSame([], understanding::signs('How much is the ferry?', $stuck, 'en'));
        $this->assertSame([], understanding::signs('how much is the ferry', $stuck, 'en'));
        $this->assertSame([], understanding::signs('いくらですか', $stuck, 'ja'));
        $this->assertSame(['noprogress'], understanding::signs('I have a red bag.', $stuck, 'en'));
        $this->assertSame(['dontknow'], understanding::signs("I don't know?", $stuck, 'en'));

        // Who asks for one word knows what is missing.
        $this->assertSame([], understanding::signs("Sorry, I don't understand. What is a diagonal?", [], 'en'));
        $this->assertSame([], understanding::signs('What does ferry mean?', [], 'en'));
        $this->assertTrue(understanding::asks_word('What does "north pier" mean?'));
        $this->assertFalse(understanding::asks_word("I don't understand. What is that?"));
        $this->assertFalse(understanding::asks_word('What do you mean?'));
        $this->assertFalse(understanding::asks_word('What is your name?'));

        // What to do in the room.
        foreach (
            ['What should I do now?', 'What now?', 'OK, what next?', 'Where should I go?', "I'm lost.", 'Who should I talk to?',
            "Sorry, I don't know what to do.", 'Can you help me?', 'I need help.', 'Need a hint, please.',
            'So I need help.', 'I am lost and need help.', 'And need some help!',
            'どうすればいいですか'] as $line
        ) {
            $this->assertTrue(understanding::asks_next($line), $line);
        }
        foreach (
            ['What should I do with this ticket?', 'What do you do here?', "I'm lost in your words", 'What is next to the door?',
            'Can you help me with the bag?', 'Where do you go?', 'He need help.', 'My friend wants help.',
            'He is sick and need help.', 'The bird is ill, so need help.'] as $line
        ) {
            $this->assertFalse(understanding::asks_next($line), $line);
        }

        // Not twice in a row, and the count starts again after a check.
        $this->assertSame([], understanding::signs("I don't know.", [self::said(0, 'dontknow')], 'en'));
        $this->assertSame([], understanding::signs($long, [self::said(0, 'short'), self::said(0)], 'en'));
    }

    /**
     * Glitch lines with their kinds; the pattern is the same each time, never two replies in a row.
     *
     * @return void
     */
    public function test_glitches(): void {
        $text = "Kzzt... wel-- frie--\n\nstatic: Shhhk\nlanguage ja: すみません\nNote: not a kind";
        $this->assertSame([
            ['kind' => 'garbled', 'text' => 'Kzzt... wel-- frie--', 'lang' => ''],
            ['kind' => 'static', 'text' => 'Shhhk', 'lang' => ''],
            ['kind' => 'language', 'text' => 'すみません', 'lang' => 'ja'],
            ['kind' => 'garbled', 'text' => 'Note: not a kind', 'lang' => ''],
        ], glitches::parse($text));
        $this->assertTrue(glitches::valid($text));
        $this->assertTrue(glitches::valid(''));
        $this->assertFalse(glitches::valid(str_repeat("a\n", 21)));
        $this->assertFalse(glitches::valid(str_repeat('a', 201)));
        $this->assertFalse(glitches::valid(['a']));

        $card = ['glitches' => "one\ntwo", 'glitchfirst' => 2, 'glitchevery' => 3];
        $seen = array_map(fn($n) => glitches::before($card, $n)['text'] ?? '', range(1, 9));
        $this->assertSame(['', 'one', '', '', 'two', '', '', 'one', ''], $seen);
        $seen = array_map(fn($n) => (bool)glitches::before(['glitchevery' => 1] + $card, $n), range(1, 6));
        $this->assertSame([false, true, false, true, false, true], $seen, 'never two in a row');
        $this->assertNull(glitches::before(['glitches' => ''], 2));
    }

    /**
     * Bug (2026-12-24): a person whose talk was what the student had to do next sent them away to the guide.
     *
     * @return void
     */
    public function test_nobody_is_sent_away_from_the_talk_they_are_to_have(): void {
        $story = ['guide' => false, 'guides' => ['Kuba'], 'next' => null];
        $this->assertStringContainsString('Kuba', story::answer($story));
        $this->assertSame('', story::answer(['busy' => true] + $story));
    }

    /**
     * A guide who has no task to name says what lies beyond the open door; with an older mod_vrroom, which does not tell it,
     * nothing changes.
     *
     * @return void
     */
    public function test_a_guide_knows_what_lies_beyond_the_door(): void {
        $story = ['guide' => true, 'guides' => [], 'next' => null, 'done' => [], 'carries' => [], 'met' => [], 'waits' => false];
        $this->assertSame('', story::prompt($story));
        $this->assertSame('', story::answer($story));
        $this->assertSame('', story::prompt(['onward' => ''] + $story));
        $open = ['onward' => 'The far land'] + $story;
        $this->assertStringContainsString('"The far land"', story::prompt($open));
        $this->assertStringContainsString('Never make up', story::prompt($open));
        $this->assertStringContainsString('"The far land"', story::answer($open));
        $this->assertSame('', story::answer(['busy' => true] + $open), 'their own talk comes first');
        $task = ['title' => 'Find the vase', 'name' => 'The vase', 'room' => '', 'here' => true, 'self' => false];
        $this->assertStringNotContainsString('The far land', story::prompt(['next' => $task] + $open), 'a task here comes first');
        $this->assertStringNotContainsString('The far land', story::prompt(['guide' => false] + $open), 'only a guide');
    }

    /**
     * Bug (0.1.0, Leo at the bike shop, 2026-12-25): the transcript showed [[strategy_not-understood]]. Every strategy and every
     * sign that a line can carry has its words for the teacher.
     *
     * @return void
     */
    public function test_every_strategy_and_sign_has_words(): void {
        $values = array_filter((new \ReflectionClass(understanding::class))->getConstants(), 'is_string');
        $strategies = array_keys(understanding::STRATEGIES);
        $this->assertSame([], array_values(array_diff($strategies, $values)));
        $this->assertNotEmpty(array_diff($values, $strategies));
        $missing = [];
        foreach ($values as $value) {
            $name = (in_array($value, $strategies, true) ? 'strategy_' : 'sign_') . $value;
            if (!get_string_manager()->string_exists($name, 'vrroomcharacter_ai')) {
                $missing[] = $name;
            }
        }
        $this->assertSame([], $missing);
    }
}
