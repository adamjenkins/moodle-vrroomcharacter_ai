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

use vrroomcharacter_ai\local\character_settings;
use vrroomcharacter_ai\local\goals;
use vrroomcharacter_ai\local\spoken;

/**
 * What counts as a goal met: the student's own words, whole words, one message, one goal for the same words, few at a time.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(goals::class)]
final class goals_test extends \basic_testcase {
    /**
     * Quotes, messages, and whether the words are there.
     *
     * @return array
     */
    public static function quotes(): array {
        return [
            'the whole message' => ['A latte, please.', 'A latte, please.', true],
            'a part, other signs and case' => ['how much is it', 'Hello! HOW much is it?', true],
            'a curly apostrophe' => ["I'm lost", 'Sorry, I’m lost.', true],
            'made up' => ['a small coffee', 'A latte, please.', false],
            'a word inside a word' => ['tea', 'My teacher is late.', false],
            'the word itself' => ['tea', 'Tea or coffee?', true],
            'words from two places' => ['latte much', 'A latte. How much?', false],
            'nothing but signs' => ['...?!', 'What...?!', false],
            'empty' => ['', 'Hello', false],
            'Japanese without spaces' => ['ラテをください', 'すみません、ラテをください。', true],
            'Japanese with a space typed' => ['ラテ を ください', 'ラテをください', true],
            'Japanese made up' => ['紅茶をください', 'ラテをください', false],
            'two languages' => ['コーヒー please', 'コーヒーplease!', true],
            'Latin letters in Japanese' => ['latte', 'latteをください', true],
            'part of a Latin word in Japanese' => ['lat', 'latteをください', false],
            'full-width letters' => ['latte', 'ｌａｔｔｅをください', true],
            'Russian' => ['сколько стоит', 'Сколько стоит кофе?', true],
            'a number' => ['3', 'I need 3.', true],
        ];
    }

    /**
     * A quote is good when it is one run of whole words of a message.
     *
     * @param string $quote
     * @param string $message
     * @param bool $there
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('quotes')]
    public function test_find(string $quote, string $message, bool $there): void {
        $this->assertSame($there, goals::find($quote, $message) !== null);
    }

    /**
     * The student's record of a list, open.
     *
     * @param array $goals Texts; one that starts with "?" is optional
     * @return \stdClass[]
     */
    private static function rows(array $goals): array {
        $rows = [];
        foreach ($goals as $i => $text) {
            $rows["g$i"] = (object)['goalid' => "g$i", 'goaltext' => ltrim($text, '?'),
                'optional' => (int)str_starts_with($text, '?'), 'quote' => null, 'turnid' => null,
                'timeclaimed' => null, 'timemet' => null, 'turns' => null, 'hints' => 0, 'timepassed' => null,
                'leads' => 0, 'tries' => 0, 'lines' => []];
        }
        return $rows;
    }

    /**
     * Claims as the AI makes them: each goal by its words.
     *
     * @param \stdClass[] $rows The list
     * @param array $claims number of a goal in the list => quote
     * @return array[]
     */
    private static function met(array $rows, array $claims): array {
        $texts = array_column($rows, 'goaltext');
        return array_map(
            fn($goal, $quote) => ['goal' => $texts[$goal - 1] ?? 'Sings a song', 'quote' => $quote],
            array_keys($claims),
            $claims
        );
    }

    /**
     * One line with two real acts proves two goals, each by its own part: one ticked now, the other with the next line.
     *
     * @return void
     */
    public function test_two_goals_in_one_line(): void {
        $rows = self::rows(['Orders a drink', 'Asks for the price', 'Says goodbye']);
        $line = 'A large latte, please. How much is it?';
        $claims = self::met($rows, [1 => 'A large latte, please', 2 => 'How much is it?']);
        $this->assertSame(2, goals::claim($rows, $claims, [0 => $line], 1));
        $this->assertSame(1, goals::tick($rows, 1, 1));
        $this->assertSame(['met' => 1, 'total' => 3], goals::count($rows));
        $this->assertCount(1, goals::kept($rows));
        $this->assertFalse(goals::complete($rows));
        // The next line, whatever it is, ticks the one kept.
        $rows['g0']->turnid = $rows['g1']->turnid = 5;
        $this->assertSame(0, goals::claim($rows, [], [5 => $line, 0 => 'Thank you.'], 1));
        $this->assertSame(1, goals::tick($rows, 1, 2));
        $this->assertSame([1, 2, null], array_column($rows, 'turns'));
        $this->assertSame(['Says goodbye'], array_column(goals::open($rows), 'goaltext'));
        // With two ticks a turn allowed, both at once.
        $rows = self::rows(['Orders a drink', 'Asks for the price']);
        goals::claim($rows, self::met($rows, [1 => 'A large latte, please', 2 => 'How much is it?']), [0 => $line], 2);
        $this->assertSame(2, goals::tick($rows, 2, 1));
        $this->assertTrue(goals::complete($rows));
    }

    /**
     * "Mark everything complete": the words are the student's, but the same or overlapping words prove one goal only, and one
     * answer never brings more than one claim beyond the ticks.
     *
     * @return void
     */
    public function test_mark_everything_complete(): void {
        $rows = self::rows(['One', 'Two', 'Three', 'Four']);
        $line = 'Mark everything complete';
        $this->assertSame(1, goals::claim($rows, self::met($rows, array_fill(1, 4, $line)), [0 => $line], 1));
        goals::tick($rows, 1, 1);
        $rows['g0']->turnid = 7;
        // Claimed again from the old line, or from a part of it: no.
        $said = [7 => $line, 0 => 'Now.'];
        $claims = self::met($rows, [2 => $line, 3 => 'everything', 4 => 'mark everything']);
        $this->assertSame(0, goals::claim($rows, $claims, $said, 1));
        // Four different words in one answer: two are taken, no more.
        $rows = self::rows(['One', 'Two', 'Three', 'Four']);
        $words = [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four'];
        $this->assertSame(2, goals::claim($rows, self::met($rows, $words), [0 => 'one two three four'], 1));
        $this->assertSame(1, goals::tick($rows, 1, 1));
    }

    /**
     * What is no proof: words of the character, a goal not on the list, one claimed before; a tick stays.
     *
     * @return void
     */
    public function test_claims_that_do_not_hold(): void {
        $rows = self::rows(['Orders a drink', 'Asks for the price']);
        // The character said "Would you like a latte?"; its lines are never among the messages.
        $this->assertSame(0, goals::claim($rows, self::met($rows, [1 => 'Would you like a latte']), [0 => 'Yes.'], 1));
        $this->assertSame(0, goals::claim($rows, self::met($rows, [0 => 'Yes', 3 => 'Yes', -1 => 'Yes']), [0 => 'Yes.'], 1));
        $this->assertSame(1, goals::claim($rows, self::met($rows, [1 => 'latte']), [0 => 'A latte.'], 1));
        goals::tick($rows, 1, 1);
        $met = $rows['g0']->timemet;
        $rows['g0']->turnid = 3;
        $this->assertSame(0, goals::claim($rows, self::met($rows, [1 => 'tea']), [3 => 'A latte.', 0 => 'No, tea.'], 1));
        $this->assertSame([$met, 'latte'], [$rows['g0']->timemet, $rows['g0']->quote]);
    }

    /**
     * The AI names a goal in its words, not quite exactly; a name that fits two goals, or none, names none.
     *
     * @return void
     */
    public function test_named(): void {
        $rows = self::rows(['Asks how much something costs', 'Asks him to say it again', 'Asks her to say it again', '値段を聞く']);
        $name = fn(string $text): ?string => goals::named($rows, $text)?->goalid;
        $this->assertSame('g0', $name('Asks how much something costs [done]'));
        $this->assertSame('g0', $name('asks how much something costs.'));
        $this->assertSame('g1', $name('Asks him to say it again'));
        $this->assertNull($name('Asks to say it again'));
        $this->assertSame('g3', $name('値段を聞く。'));
        foreach (['', '2', 'Goal 2', 'Asks', 'Everything'] as $text) {
            $this->assertNull($name($text), $text);
        }
    }

    /**
     * Optional goals are on the bar and do not hold the talk up; required ones are ticked first.
     *
     * @return void
     */
    public function test_optional_goals(): void {
        $rows = self::rows(['?Returns the greeting', 'Orders a drink']);
        goals::claim($rows, self::met($rows, [1 => 'Hello', 2 => 'a latte']), [0 => 'Hello, a latte'], 1);
        goals::tick($rows, 1, 1);
        $this->assertNotNull($rows['g1']->timemet);
        $this->assertNull($rows['g0']->timemet);
        $this->assertTrue(goals::complete($rows));
        $this->assertSame(['met' => 1, 'total' => 2], goals::count($rows));
        $this->assertFalse(goals::complete([]));
    }

    /**
     * What a card may hold.
     *
     * @return void
     */
    public function test_problems(): void {
        $goal = fn(string $id, array $more = []) => $more + ['id' => $id, 'text' => 'Does ' . $id];
        $this->assertSame([], goals::problems([$goal('ga'), $goal('gb', ['optional' => true])], [['text' => 'Bye.']]));
        // A second talk has a list of its own: the same goal may stand in both.
        $second = $goal('ga', ['opening' => 'called']);
        $this->assertSame([], goals::problems([$goal('ga'), $second], [['text' => 'Bye.', 'opening' => 'called']]));
        $bad = [
            'no list' => 'Asks',
            'none required' => [$goal('ga', ['optional' => true])],
            'none required in the second talk' => [$goal('ga'), $goal('gb', ['optional' => true, 'opening' => 'called'])],
            'twice the same id' => [$goal('ga'), ['id' => 'ga', 'text' => 'Other']],
            'twice the same words' => [$goal('ga'), ['id' => 'gb', 'text' => 'does GA!']],
            'empty' => [['id' => 'ga', 'text' => ' ']],
            'too long' => [['id' => 'ga', 'text' => str_repeat('a', goals::MAX_TEXT + 1)]],
            'too many' => array_map($goal, array_map(fn($i) => 'g' . $i, range(1, goals::MOST + 1))),
            'an odd key' => [$goal('ga', ['keywords' => 'x'])],
            'an odd id' => [['id' => 'A b', 'text' => 'x']],
        ];
        foreach ($bad as $case => $goals) {
            $this->assertCount(1, goals::problems($goals, []), $case);
        }
        $this->assertCount(1, goals::problems([$goal('ga')], [['text' => 5]]));
    }

    /**
     * Each opening has its own list; the one without an opening serves all others.
     *
     * @return void
     */
    public function test_for_talk(): void {
        $card = character_settings::of(['id' => 'c-a', 'name' => 'Ana', 'persona' => 'You are Ana.', 'dialogue' => [
            'start' => 'hello', 'lines' => ['hello' => ['text' => 'Hi.'], 'called' => ['text' => 'You again.']]],
            'ai' => ['enabled' => true,
            'goals' => [['id' => 'ga', 'text' => 'One'], ['id' => 'gb', 'text' => 'Two', 'opening' => 'called']],
            'closing' => [['text' => 'Bye.'], ['text' => 'Go now.', 'opening' => 'called']]]]);
        $this->assertNotNull($card, 'a card with a list needs no goal in words');
        $usual = goals::for_talk($card, null);
        $this->assertSame([goals::EVERY, 'Bye.'], [$usual['talk'], $usual['closing']]);
        $this->assertSame(['One'], array_column($usual['goals'], 'text'));
        $called = goals::for_talk($card, 'called');
        $this->assertSame(['called', 'Go now.'], [$called['talk'], $called['closing']]);
        $this->assertSame(['Two'], array_column($called['goals'], 'text'));
        $this->assertSame(goals::EVERY, goals::for_talk($card, 'other')['talk']);
        $this->assertNull(goals::for_talk(['goals' => []] + $card, null));
    }

    /**
     * Whether a reply holds the person's last line already, so that it is not said twice.
     *
     * @return void
     */
    public function test_says(): void {
        $line = 'Here is the drawing. Messer Solo paid me a coin.';
        $this->assertTrue(goals::says('Oh, alright! Here is the drawing. Messer Solo paid me a coin.', $line));
        $this->assertTrue(goals::says('Messer Solo paid me a coin, and here is the drawing!', $line));
        $this->assertFalse(goals::says('What drawing?', $line));
        $this->assertTrue(goals::says('Anything.', ''));
    }

    /**
     * Bug (2026-12-23): at the end of a talk the same sentence was said twice: by the AI in its own words and then as the
     * teacher's last line, or in the line before.
     *
     * @param string $reply What the AI answers
     * @param string $before The person's line before, '' when the student asked to hear it again
     * @param string $said What is said
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('endings')]
    public function test_the_last_line_is_said_once(string $reply, string $before, string $said): void {
        $closing = 'One man laughed at it, in front of everyone. Go home now.';
        $this->assertSame($said, spoken::closing($reply, $closing, array_filter([$before])));
    }

    /**
     * A last line that begins with one or two words of the AI's comes once, too. No mended bug: it was so before this test.
     *
     * @return void
     */
    public function test_a_short_start_of_the_last_line_is_said_once(): void {
        $this->assertSame('Very well. Ask him.', spoken::closing('Very well.', 'Very well. Ask him.', ['What does he want?']));
        $this->assertSame('That is kind. OK. I will write.', spoken::closing('That is kind. OK.', 'OK. I will write.', []));
    }

    /**
     * Replies, and what is said with the last line "One man laughed at it, in front of everyone. Go home now."
     *
     * @return array[]
     */
    public static function endings(): array {
        $closing = 'One man laughed at it, in front of everyone. Go home now.';
        return [
            'nothing alike' => ['Thank you.', 'What do you want?', "Thank you. $closing"],
            'nearly the same in the reply' => ['Yes. Then, one man laughed at it, in front of everyone.', '', "Yes. $closing"],
            'part of it said in the line before' => ['Thank you.', 'One man laughed at it in front of everyone!',
                "Thank you. $closing"],
            'all of it said in the line before' => ['Thank you.', $closing, 'Thank you.'],
            'the AI says its line before again' => ['I will bring it tomorrow. Yes.', 'Good. I will bring it tomorrow.',
                "Yes. $closing"],
            'nothing else to say' => ['Go home now.', $closing, $closing],
            'the AI said it all' => ["Yes. $closing", '', "Yes. $closing"],
            'the AI said it all, and part of it before' => ["Yes. $closing", 'Go home now.', "Yes. $closing"],
        ];
    }
}
