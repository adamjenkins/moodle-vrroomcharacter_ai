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

use vrroomcharacter_ai\local\ai\prompt_builder;
use vrroomcharacter_ai\local\character_settings;
use vrroomcharacter_ai\local\lostwords;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of the words a student has lost: every form in which one is taken, what is left alone, and what an author may set.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(lostwords::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(character_settings::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(prompt_builder::class)]
final class lostwords_test extends \advanced_testcase {
    use fixtures_trait;

    /**
     * What is said, and what is heard of it.
     *
     * @param string[] $words The words lost
     * @param string $said
     * @param string $heard
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lines_provider')]
    public function test_what_is_heard(array $words, string $said, string $heard): void {
        $taken = (new lostwords($words))->take($said);
        $this->assertSame($heard, $taken['heard']);
        $this->assertSame($said, $taken['said']);
        $this->assertSame($said, implode('', array_column(lostwords::parts($said, $taken['places']), 'text')));
        $this->assertCount(count($taken['places']), $taken['words']);
        $this->assertSame($taken['places'], lostwords::stored(json_encode($taken['places']), $said));
    }

    /**
     * Lines for test_what_is_heard().
     *
     * @return array[]
     */
    public static function lines_provider(): array {
        $sorry = ['sorry'];
        return [
            'as it is written' => [$sorry, 'I am sorry about the jar.', 'I am [...] about the jar.'],
            'case' => [$sorry, 'SORRY! Sorry. sOrRy', '[...]'],
            'signs around it' => [$sorry, 'Oh,sorry!!! "Sorry", he said... (sorry)', 'Oh,[...]", he said... ([...])'],
            'signs that cling' => [$sorry, '_sorry_ *sorry* sorry-ish I broke it', '_[...]-ish I broke it'],
            'only whole words' => [$sorry, 'A sorrylike notsorry sorryness', 'A sorrylike notsorry sorryness'],
            'another way to say it' => [$sorry, 'I apologise, please forgive me.', 'I apologise, please forgive me.'],
            'its other forms' => [$sorry, 'I am sorrier, the sorriest.', 'I am [...], the [...].'],
            'possessive, both apostrophes' => [['jar'], "The jar's lid, the jar’s lid and the jars' lids",
                'The [...] lid, the [...] lid and the [...]\' lids'],
            'in quotes of one stroke' => [$sorry, "‘sorry’ and 'sorry'", "‘[...]’ and '[...]'"],
            'full width' => [$sorry, 'Ｓｏｒｒｙ！ My fault.', '[...]！ My fault.'],
            'signs nobody sees' => [$sorry, "I am so\u{200B}r\u{00AD}ry.", 'I am [...].'],
            'verbs' => [['steal', 'break', 'stop by', 'carry', 'die', 'admit', 'bake'],
                'He steals, is stealing; breaking and carried, dying, dies, admitted, baking, baked, baker.',
                'He [...], is [...] and [...], baker.'],
            'nouns' => [['box', 'wife', 'city', 'potato'], 'Boxes for wives in cities: potatoes', '[...] for [...] in [...]'],
            'no other word of the same beginning' => [['star', 'see', 'be', 'car', 'plan'],
                'He stared at a seed in bed with care, planed.', 'He stared at a seed in bed with care, planed.'],
            'a phrase' => [['forgive me'], 'Please, FORGIVE,  me! Forgive my friend.', 'Please, [...]! Forgive my friend.'],
            'a phrase and one of its words' => [['very sorry', 'sorry'], 'Very sorry, sorry.', '[...].'],
            'a contraction for its words' => [['I am'], "I'm here, I’m late, im sad, I am sad, I amble",
                '[...] here, [...] late, [...] sad, [...] sad, I amble'],
            'words for a contraction' => [["don't", "I'll"], 'I do not. I dont. I don’t. I will! I do.',
                'I [...]. I [...]. I [...]! I do.'],
            'not' => [['not'], "It isn't, I can't, I cannot, not me, nothing.", 'It [...], I [...], I [...] me, nothing.'],
            'an accent' => [['désolé'], "Je suis DÉSOLÉ, de\u{0301}sole\u{0301}.", 'Je suis [...].'],
            'Japanese' => [['ごめん', 'すみません'], 'ごめんなさい、すみませんでした。', '[...]なさい、[...]でした。'],
            'Japanese, half width and spaces' => [['ゴメン'], 'ｺﾞﾒﾝ ね、ゴ メ ン。ごめん', '[...] ね、[...]。ごめん'],
            'English beside Japanese' => [['sorry'], '本当にsorryです、ｓｏｒｒｙね', '本当に[...]です、[...]ね'],
            'none lost' => [[], 'I am sorry.', 'I am sorry.'],
        ];
    }

    /**
     * Nothing left is a silence; a sign or a number that is left is none.
     *
     * @return void
     */
    public function test_silence(): void {
        $lost = new lostwords(['sorry', 'so']);
        $this->assertTrue($lost->take('Sorry! So, so sorry...')['silent']);
        $this->assertFalse($lost->take('Sorry, no.')['silent']);
        $this->assertFalse($lost->take('?!')['silent'], 'nothing was lost there');
        $this->assertTrue(lostwords::is_silence('[...]!'));
        $this->assertFalse(lostwords::is_silence('...'));
    }

    /**
     * The words for help and for the ways out are never lost: refused when the card is saved, and kept when they come another way.
     *
     * @return void
     */
    public function test_help_is_always_heard(): void {
        $this->resetAfterTest();
        $errors = fn(array $entry) => character_settings::validate(self::ai_character(['lostwords' => [$entry]]));
        $this->assertSame([], $errors(['item' => 'n_sorry', 'words' => ['sorry', 'forgive me']]));
        foreach (['help', 'HELP!', 'helping', 'please help me', 'Stop', 'hints', 'Teacher', 'ｈｅｌｐ', 'leave'] as $word) {
            $this->assertStringContainsString(
                'cannot be lost: ' . s($word),
                implode(' ', $errors(['item' => 'n_sorry', 'words' => ['sorry', $word]])),
                $word
            );
        }
        $this->assertSame([], $errors(['item' => 'n_sorry', 'words' => ['たすけて']]));
        set_config('lostwordssafe', 'たすけて、 mum', 'vrroomcharacter_ai');
        $this->assertCount(1, $errors(['item' => 'n_sorry', 'words' => ['たすけて']]));
        $this->assertCount(1, $errors(['item' => 'n_sorry', 'words' => ['mum']]));
        // The editor's field is no way round it, and a card saved before stays an AI character.
        $character = self::ai_character(['lostwordlines' => 'n_sorry: sorry, stop']);
        $this->assertCount(1, character_settings::validate($character));
        $this->assertNotNull(character_settings::of($character));
    }

    /**
     * What a card may hold, and what is refused with a message.
     *
     * @return void
     */
    public function test_the_setting(): void {
        $this->resetAfterTest();
        $card = character_settings::of(self::ai_character(['lostwords' => [['item' => 'n_a', 'words' => ['sorry']]],
            'lostwordlines' => "n_b: forgive me, pardon\n\nn_c：ごめん、すみません"]));
        $this->assertSame([
            ['item' => 'n_a', 'words' => ['sorry']],
            ['item' => 'n_b', 'words' => ['forgive me', 'pardon']],
            ['item' => 'n_c', 'words' => ['ごめん', 'すみません']],
        ], $card['lostwords']);
        $this->assertSame([], character_settings::of(self::ai_character())['lostwords']);

        $good = ['item' => 'n_a', 'words' => ['sorry']];
        $wrong = [
            'no list' => 'sorry',
            'not in a list' => $good,
            'no words' => [['item' => 'n_a', 'words' => []]],
            'nothing to say in one' => [['item' => 'n_a', 'words' => ['...']]],
            'a word that is none' => [['item' => 'n_a', 'words' => [['x']]]],
            'an id with a capital' => [['item' => 'N a', 'words' => ['sorry']]],
            'no item' => [['words' => ['sorry']]],
            'something else' => [$good + ['when' => 'x']],
            'too long' => [['item' => 'n_a', 'words' => [str_repeat('a', lostwords::MAX_WORD + 1)]]],
            'too many words' => [['item' => 'n_a', 'words' => array_fill(0, lostwords::MOST_WORDS + 1, 'x')]],
            'too many things' => array_fill(0, lostwords::MOST + 1, $good),
        ];
        foreach ($wrong as $name => $list) {
            $this->assertCount(1, character_settings::validate(self::ai_character(['lostwords' => $list])), $name);
        }
        foreach (['sorry', 'n_a:', 'n a: sorry', ['x'], str_repeat('n: a,', lostwords::MAX_LINES)] as $lines) {
            $this->assertCount(1, character_settings::validate(self::ai_character(['lostwordlines' => $lines])));
        }
        $this->assertContains('lostwordlines', array_column((new brain())->editor_fields(), 'name'));
    }

    /**
     * What is kept with a line fits it, or is nothing.
     *
     * @return void
     */
    public function test_places_that_do_not_fit(): void {
        $this->assertSame([[0, 5]], lostwords::stored('[[0,5]]', 'Sorry!'));
        foreach (['', 'x', '{"a":1}', '[[0,7]]', '[[-1,2]]', '[[2,0]]', '[[3,2],[1,1]]', '[[0,"5"]]', '[1]'] as $stored) {
            $this->assertSame([], lostwords::stored($stored, 'Sorry!'), $stored);
        }
        $this->assertSame([], lostwords::stored(null, 'Sorry!'));
    }

    /**
     * The model is told of a gap only when there is one, and never of a word.
     *
     * @return void
     */
    public function test_the_prompt(): void {
        $this->resetAfterTest();
        $card = character_settings::of(self::ai_character(['lostwords' => [['item' => 'n_sorry', 'words' => ['zebra']]]]));
        $conv = (object)['progress' => 0, 'turns' => 2, 'attempts' => 0, 'steps' => 2];
        $prompt = fn(string ...$lines) => (new prompt_builder())->build(
            $card,
            array_map(fn($line) => (object)['speaker' => 'student', 'text' => $line], $lines),
            $conv,
            'English'
        );
        $this->assertStringNotContainsString('WORDS YOU DID NOT HEAR', $prompt('Hello.'));
        $this->assertStringNotContainsString('zebra', $prompt('Hello.'));

        $gap = $prompt('A [...] ate it.');
        $this->assertStringContainsString('A [...] ate it.', $gap);
        $this->assertStringContainsString('WORDS YOU DID NOT HEAR', $gap);
        $this->assertStringContainsString('It has just happened', $gap);
        $this->assertStringNotContainsString('heard nothing at all', $gap);
        $this->assertStringNotContainsString('zebra', $gap);

        $silence = $prompt('Hello.', '[...]!');
        $this->assertStringContainsString('THIS TURN: you saw the lips', $silence);
        $this->assertStringNotContainsString('It has just happened', $silence);
        $this->assertStringNotContainsString('It has just happened', $prompt('A [...] ate it.', 'It ate all.'));
    }

    /**
     * A gap in the latest line is asked for, in the rules and where the reply is written; a whole line after it is answered; and of
     * a line lost altogether neither is said.
     *
     * @return void
     */
    public function test_what_a_gap_asks_for(): void {
        $this->resetAfterTest();
        $prompt = function (array $ai, array $lines, int $progress = 0): string {
            return (new prompt_builder())->build(
                character_settings::of(self::ai_character($ai)),
                array_map(fn($line) => (object)['speaker' => 'student', 'text' => $line], $lines),
                (object)['progress' => $progress, 'turns' => 2, 'attempts' => 0, 'steps' => 2],
                'English'
            );
        };
        $rule = "\n- It has just happened, in the latest turn: a part of it did not reach you, and you do not know what was"
            . ' said there. "reply" asks for that part, in your role, as somebody does who missed a word: say back the words that'
            . ' stood just before it and ask what came then. One question and nothing else: no guess, no words to choose from, no'
            . ' going on with the talk. Do not act as if you knew the word, also when your role makes it easy to guess.'
            . "\n- Have you asked for a missing word before in this talk? Then do not ask for the word again: say what you did"
            . ' understand, and ask one thing that they can answer without that word.';
        $field = '"reply": "<first of all you ask, in your own way, for the part of "latest" that you did not hear, with the'
            . ' words that stood before it; what Security officer says, first person';
        $whole = "\n- Every word of their latest turn reached you: answer what it says. Say nothing of missing words now, and do"
            . ' not ask them to repeat.';
        // In every form of the reply: with points, with the last of them, and the first line with a gap or a later one.
        $gaps = [[['A [...] ate it.'], 0], [['A [...] ate it.'], 1], [['A [...].', 'My [...] is here.'], 0]];
        foreach ($gaps as [$lines, $progress]) {
            $gap = $prompt([], $lines, $progress);
            $this->assertStringContainsString($rule, $gap);
            $this->assertStringContainsString($field, $gap);
            $this->assertStringNotContainsString($whole, $gap);
            $this->assertStringNotContainsString('be puzzled for a moment', $gap);
        }
        $after = $prompt([], ['A [...] ate it.', 'The dog ate it.']);
        $this->assertStringContainsString($whole, $after);
        $silence = $prompt([], ['A [...] ate it.', '[...]!']);
        $none = $prompt([], ['The dog ate it.']);
        $this->assertStringNotContainsString($whole, $silence . $none);
        foreach ([$after, $silence, $none] as $other) {
            $this->assertStringNotContainsString($rule, $other);
            $this->assertStringContainsString('"reply": "<what Security officer says, first person', $other);
        }
    }

    /**
     * Beside the order to ask for what was lost there is none to end the talk: with both, gemma4:e4b left the reply empty.
     *
     * @return void
     */
    public function test_a_gap_and_the_last_step(): void {
        $this->resetAfterTest();
        $prompt = fn(string $line, ?array $plan) => (new prompt_builder())->build(
            character_settings::of(self::ai_character()),
            [(object)['speaker' => 'student', 'text' => $line]],
            (object)['progress' => 1, 'turns' => 2, 'attempts' => 0, 'steps' => 2],
            'English',
            plan: $plan
        );
        $plan = ['goals' => [['text' => 'Offers help', 'open' => true, 'optional' => false]], 'closing' => 'Off you go.',
            'last' => 1, 'hint' => 0, 'leads' => false, 'now' => 0];
        $plans = ['THE LAST STEP: ' => null, 'THE LAST STEP: only' => ['ends' => 'if'] + $plan,
            'THE LAST REPLY: ' => ['ends' => 'now'] + $plan];
        foreach ($plans as $words => $plan) {
            $this->assertStringContainsString($words, $prompt('I will help.', $plan));
            $gap = $prompt('I will [...].', $plan);
            $this->assertStringNotContainsString($words, $gap);
            $this->assertStringContainsString('It has just happened, in the latest turn', $gap);
        }
    }

    /**
     * With points no reply to a line with a gap is the last, so nothing is said of one: no closing words and no scene to close.
     *
     * @return void
     */
    public function test_no_last_words_for_points_beside_a_gap(): void {
        $this->resetAfterTest();
        $prompt = fn(string $line) => (new prompt_builder())->build(
            character_settings::of(self::ai_character(['effort' => 2])),
            [(object)['speaker' => 'student', 'text' => $line]],
            (object)['progress' => 1, 'turns' => 2, 'attempts' => 2, 'steps' => 2],
            'English'
        );
        $whole = $prompt('Here is my laptop.');
        $gap = $prompt('Here is my [...].');
        foreach (['"closing": "<', 'close the scene in your role', 'Only one progress is missing', 'close kindly'] as $words) {
            $this->assertStringContainsString($words, $whole);
            $this->assertStringNotContainsString($words, $gap);
        }
        $this->assertStringContainsString('"progress": <1|0|-1>', $gap);
    }
}
