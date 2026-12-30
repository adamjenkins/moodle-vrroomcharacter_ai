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

namespace vrroomcharacter_ai\local;

/**
 * What a character says in the end: the AI's sentences, without those said before, and the author's own line behind them.
 *
 * The AI is asked to say things once, to ask nothing at the end and to leave the author's line alone; a small model does not
 * keep to it (test talks, 2026-12-24: "It is the way of things" in seven of eight answers). So the code does.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class spoken {
    /** Most of the AI's sentences in front of a line of the author's, the first a very short one. */
    const MOST_BEFORE = 2;
    /** Words of a question that only echoes what the student said ("The square?"), or of an exclamation. */
    const ECHO = 3;
    /** Words up to which only the very same sentence counts as said before: short ones differ in one word that matters. */
    const SHORT = 6;
    /** Words from which most of them in common tell that two sentences say the same. */
    const TELLING = 5;
    /** Most words of the AI's own sentence in front of the author's line; letters in writing without spaces. */
    const SMALL = 12;
    /** The same in letters, for writing without spaces. */
    const SMALL_LETTERS = 36;
    /** Numbers up to this one are known in words. */
    const SPELLED = 100;

    /**
     * The sentences of a text.
     *
     * @param string $text
     * @return string[]
     */
    public static function sentences(string $text): array {
        $end = '(?<=[.!?。！？…])(?<!\bDr\.|\bMr\.|\bMrs\.|\bMs\.|\bSt\.|\bProf\.)';
        return preg_split('/' . $end . '(?:(?<=[。！？])|\s+)/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The sentences not said before, each once. A single word ("Yes.", "Oh!") may come again.
     *
     * @param string $reply
     * @param string[] $said What was said before
     * @return string[]
     */
    public static function anew(string $reply, array $said): array {
        $had = array_merge([], ...array_map(fn($text) => self::sentences($text), array_values($said)));
        $new = [];
        foreach (self::sentences($reply) as $sentence) {
            if (count(self::words($sentence)) < 2 || !array_filter($had, fn($other) => self::same($sentence, $other))) {
                $new[] = $sentence;
                $had[] = $sentence;
            }
        }
        return $new;
    }

    /**
     * A reply without what was said before. When it was all said before, it is left as it is: better that than silence.
     *
     * @param string $reply
     * @param string[] $said
     * @return string
     */
    public static function once(string $reply, array $said): string {
        return implode(' ', self::anew($reply, $said)) ?: $reply;
    }

    /**
     * An answer to the student's question and the rest of the reply, without what says the same.
     *
     * @param string $answer
     * @param string $reply
     * @return string
     */
    public static function answered(string $answer, string $reply): string {
        return trim($answer . ' ' . self::without($reply, $answer));
    }

    /**
     * An answer without what answers nothing: the sentences copied from the author's next line, and questions.
     *
     * @param string $answer
     * @param string $line '' for none
     * @return string
     */
    public static function uncopied(string $answer, string $line): string {
        $lines = self::sentences($line);
        return implode(' ', array_filter(self::sentences($answer), fn($sentence) => !array_filter($lines, fn($other) =>
            self::same($sentence, $other)) && (!self::asks($sentence) || count(self::words($sentence)) <= self::ECHO)));
    }

    /**
     * A text that begins with a capital letter, where the writing has them: what stood before it may have been taken out. A word
     * with a capital inside ("iPhone") stays.
     *
     * @param string $text
     * @return string
     */
    public static function capital(string $text): string {
        return preg_replace_callback('/^\p{Ll}(?!\p{Lu})/u', fn($first) => mb_strtoupper($first[0], 'UTF-8'), $text) ?? $text;
    }

    /**
     * A sentence without the word of address at its end when the author's line has the same: "Oh dear, love." before "What do you
     * need, love?" says it twice.
     *
     * @param string $sentence
     * @param string $line
     * @return string
     */
    private static function unaddressed(string $sentence, string $line): string {
        return preg_match('/^(.+), (\p{L}+)([.!?…]+)$/u', $sentence, $parts)
            && preg_match('/, ' . $parts[2] . '[,.:;!?…]/ui', $line) ? $parts[1] . $parts[3] : $sentence;
    }

    /**
     * A reply without the sentences that say what a line says.
     *
     * @param string $reply
     * @param string $line '' for none
     * @return string '' when nothing else is in it
     */
    public static function without(string $reply, string $line): string {
        return $line === '' ? $reply
            : implode(' ', array_filter(self::sentences($reply), fn($sentence) => !self::part_of($sentence, $line)));
    }

    /**
     * A reply without the person's last line, while the talk is not over. A last line of short cries only ("Biscuit for Biscuit!")
     * is how that person speaks, and stays.
     *
     * @param string $reply
     * @param string $closing
     * @return string
     */
    public static function unfinished(string $reply, string $closing): string {
        foreach (self::sentences($closing) as $line) {
            if (count(self::words($line)) >= self::TELLING && self::without($reply, $line) !== $reply) {
                return self::without($reply, $closing);
            }
        }
        return $reply;
    }

    /**
     * The AI's answer to the student and then a line of the author's: that one whole, once and last. What the AI asks goes, for
     * two questions at once lead nowhere.
     *
     * @param string $reply
     * @param string $line
     * @param string[] $said What was said before
     * @param bool $answers Whether the reply answers a question: that may be said again, and is not cut to its first sentence
     * @return string
     */
    public static function leading(string $reply, string $line, array $said, bool $answers = false): string {
        $own = array_filter(self::anew($reply, $answers ? [] : $said), fn($sentence) => !self::part_of($sentence, $line)
            && (!self::asks($sentence) || count(self::words($sentence)) <= self::ECHO));
        $before = [];
        foreach ($own as $sentence) {
            $before[] = self::unaddressed($sentence, $line);
            // An "Oh dear." may stand before the one sentence.
            if (count($before) === self::MOST_BEFORE || (!$answers && count(self::words($sentence)) > self::ECHO)) {
                break;
            }
        }
        return implode(' ', [...$before, $line]);
    }

    /**
     * A reply with the person's last line: nothing is asked any more, and nothing said twice.
     *
     * @param string $reply The AI's reply
     * @param string $closing The last line, '' for none
     * @param string[] $said What was said before; without the line before this one when the student asked to hear that again
     * @param bool $answers As leading()
     * @return string
     */
    public static function closing(string $reply, string $closing, array $said, bool $answers = false): string {
        $own = array_values(array_filter(self::anew($reply, $answers ? [] : $said), fn($sentence) => !self::asks($sentence)));
        if ($closing === '') {
            return implode(' ', $own) ?: $reply;
        }
        $rest = array_values(array_filter($own, fn($sentence) => !self::part_of($sentence, $closing)));
        $rest = array_map(fn($sentence) => self::unaddressed($sentence, $closing), $rest);
        // The author's last line is whole or not there at all; the talk never ends on nothing.
        $before = $said && goals::says((string)end($said), $closing);
        return implode(' ', $rest && $before ? $rest : [...$rest, $closing]);
    }

    /**
     * The AI's own words in front of the author's line, as far as they can do no harm: short, and without a number or a name that
     * nobody gave the person. The author's line alone is better than a wrong sentence (the pharmacist's "Lunchtime is good",
     * 2026-12-24).
     *
     * @param string $reply
     * @param string $facts What the person knows: their card, and what they said themselves
     * @param string $told The student's words, for names
     * @param string $language The language they speak, as in "en" or "en-US"
     * @param bool $answers Whether the reply answers a question, which may take more words
     * @return string
     */
    public static function small(string $reply, string $facts, string $told, string $language, bool $answers = false): string {
        $kept = [];
        $known = self::amounts($facts, $language);
        foreach (self::sentences($reply) as $sentence) {
            $long = preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u', $sentence)
                ? \core_text::strlen($sentence) > self::SMALL_LETTERS : count(self::words($sentence)) > self::SMALL;
            preg_match_all('/(?<=[\p{Ll},;] )\p{Lu}\p{Ll}{2,}/u', $sentence, $names);
            $new = array_diff(self::amounts($sentence, $language), $known)
                || array_filter($names[0], fn($word) => !self::has($facts . ' ' . $told, $word));
            if (($answers || !$long) && !$new) {
                $kept[] = $sentence;
            }
        }
        return implode(' ', $kept);
    }

    /**
     * The numbers in a text from two on, in figures or in words of the language: "one" is said of anything.
     *
     * @param string $text
     * @param string $language As in "en" or "en-US"
     * @return int[]
     */
    public static function amounts(string $text, string $language): array {
        static $known = [];
        if (!isset($known[$language])) {
            $known[$language] = [];
            $speller = class_exists('\NumberFormatter')
                ? \NumberFormatter::create(str_replace('-', '_', $language), \NumberFormatter::SPELLOUT) : null;
            for ($number = 2; $speller && $number <= self::SPELLED; $number++) {
                $known[$language][goals::normalise((string)$speller->format($number))] = $number;
            }
            // The longest first: "twenty five" is not twenty and five.
            uksort($known[$language], fn($a, $b) => strlen($b) <=> strlen($a));
        }
        $words = array_map(fn($word) => preg_quote((string)$word, '/'), array_keys($known[$language]));
        $number = implode('|', ['\d+', ...$words]);
        preg_match_all('/(?<![\p{L}\p{N}])(?:' . $number . ')(?![\p{L}\p{N}])/u', goals::normalise($text), $found);
        $numbers = array_map(fn($word) => $known[$language][$word] ?? (int)$word, $found[0]);
        return array_values(array_filter($numbers, fn($number) => $number > 1));
    }

    /**
     * Whether a question can be answered whatever stands before it. A short one, or one with a number, may be a guess at what the
     * person asked ("After lunch?", "Two at once, right?"), and a yes to a wrong guess teaches it.
     *
     * @param string $asked
     * @param string $language As in "en" or "en-US"
     * @return bool
     */
    public static function is_open(string $asked, string $language): bool {
        $words = self::words($asked);
        $spaceless = (bool)preg_match('/[' . goals::SPACELESS . ']/u', $asked);
        return count($words) > ($spaceless ? 2 : 1) * goals::BARE && !self::amounts($asked, $language);
    }

    /**
     * Whether a question the AI did not report may be a guess at an amount: it has a number in it or beside it, or its words are
     * themselves what met a goal ("After food, twice a day?"). Without such a goal only a longer one is taken for a question of
     * its own, as in is_open().
     *
     * @param string $text The student's turn
     * @param array $rows goals::rows() after the claims
     * @param bool $ticked Whether the turn met a goal
     * @param string $language As in "en" or "en-US"
     * @return bool
     */
    public static function may_guess(string $text, array $rows, bool $ticked, string $language): bool {
        if (self::amounts($text, $language)) {
            return true;
        }
        foreach (array_filter(self::sentences($text), fn($sentence) => self::asks($sentence)) as $question) {
            if ($ticked ? self::is_proof($question, $rows) : !self::is_open($question, $language)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an answer tells an amount that a goal still waits to hear from the student.
     *
     * @param string $answer
     * @param array $rows goals::rows() after the claims
     * @param string $language As in "en" or "en-US"
     * @return bool
     */
    public static function gives_away(string $answer, array $rows, string $language): bool {
        $waits = array_filter($rows, fn($row) => $row->timeclaimed === null && !goals::is_question($row->goaltext));
        $wanted = array_map(fn($row) => self::amounts($row->goaltext, $language), array_values($waits));
        return (bool)array_intersect(self::amounts($answer, $language), array_merge([], ...$wanted));
    }

    /**
     * Whether a question holds the very words that met a goal to tell something now: it is the student's own answer.
     *
     * @param string $question
     * @param array $rows goals::rows() after the claims
     * @return bool
     */
    public static function is_proof(string $question, array $rows): bool {
        return (bool)array_filter($rows, fn($row) => $row->timeclaimed !== null && $row->turnid === 0
            && !goals::is_question($row->goaltext) && goals::find((string)$row->quote, $question));
    }

    /**
     * Whether a word stands in a text as a word of its own.
     *
     * @param string $text
     * @param string $word
     * @return bool
     */
    private static function has(string $text, string $word): bool {
        return (bool)preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $text);
    }

    /**
     * Whether a question of the student's is itself what met a goal, or a part of it.
     *
     * @param string $question
     * @param \stdClass $row A row of goals::rows()
     * @return bool
     */
    public static function is_met_by(string $question, \stdClass $row): bool {
        $quote = (string)$row->quote;
        return self::asks($question) && $quote !== '' && (goals::find($quote, $question) || goals::find($question, $quote));
    }

    /**
     * Whether a sentence asks something.
     *
     * @param string $sentence
     * @return bool
     */
    public static function asks(string $sentence): bool {
        return (bool)preg_match('/[?？]["”’\')\s]*$/u', $sentence);
    }

    /**
     * Whether a sentence says what one of a line's sentences says, or a piece of it.
     *
     * @param string $sentence
     * @param string $line
     * @return bool
     */
    private static function part_of(string $sentence, string $line): bool {
        $words = array_unique(self::words($sentence));
        foreach (self::sentences($line) as $other) {
            $have = array_unique(self::words($other));
            $shorter = min(count($words), count($have));
            if (self::same($sentence, $other) || goals::find($sentence, $other) && count($words) > 1) {
                return true;
            }
            if ($shorter >= self::TELLING && 4 * count(array_intersect($words, $have)) >= 3 * $shorter) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether two sentences are the same, or a long one but for a word: a train to Paris is none to London.
     *
     * @param string $one
     * @param string $other
     * @return bool
     */
    private static function same(string $one, string $other): bool {
        [$one, $other] = [self::words($one), self::words($other)];
        if ($one === $other) {
            return true;
        }
        $longer = max(count($one), count($other));
        return min(count($one), count($other)) > self::SHORT
            && 10 * count(array_intersect(array_unique($one), array_unique($other))) >= 9 * $longer;
    }

    /**
     * The words of a sentence, for comparing.
     *
     * @param string $sentence
     * @return string[]
     */
    private static function words(string $sentence): array {
        $plain = goals::normalise($sentence);
        return $plain === '' ? [] : (preg_match('/[' . goals::SPACELESS . ']/u', $plain)
            ? mb_str_split(str_replace(' ', '', $plain), 1, 'UTF-8') : explode(' ', $plain));
    }
}
