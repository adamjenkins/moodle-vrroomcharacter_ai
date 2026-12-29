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
 * What a student's line says about how the talk goes: a phrase of a communication strategy (asking for a repeat, for
 * slower speech, saying they did not understand), and the signs that a student is lost.
 *
 * Read from the words alone, without the AI, so the same line always gives the same answer. A phrase must be the whole
 * line or its own part of it: "I don't know" in "I don't know him" is not a student who is lost.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class understanding {
    /** Strategy: asks to hear it again. */
    const ASK_AGAIN = 'ask-again';
    /** Strategy: asks for slower or simpler words. */
    const SLOWER = 'slower';
    /** Strategy: says they did not understand. */
    const NOT_UNDERSTOOD = 'not-understood';

    /** Sign: the student's last two lines made no progress. */
    const NO_PROGRESS = 'noprogress';
    /** Sign: a very short line, after one that made no progress. */
    const SHORT = 'short';
    /** Sign: "I don't know" and the like. */
    const DONT_KNOW = 'dontknow';
    /** Sign: words in the writing of another language. */
    const OTHER_LANGUAGE = 'language';

    /** Words in a line that is very short at most; characters in a line written without spaces. */
    const SHORT_WORDS = 2;
    /** As SHORT_WORDS, for writing without spaces between words. */
    const SHORT_CHARACTERS = 4;

    /** The phrases of each strategy, as regular expressions on a line in small letters without punctuation. */
    const STRATEGIES = [
        self::SLOWER => [
            '\b(?:speak|talk|say (?:it|that)|go) (?:a (?:little|bit) )?(?:more )?(?:slower|slowly|simply)\b',
            '\b(?:slower|more slowly|slow down)\b(?: please)?$',
            '(?:^|\b(?:please|sorry|wait|you) )slow down\b',
            '\b(?:use|with|in|speak|try) (?:some |an? )?(?:easier|simpler) (?:words?|english)\b',
            'もっとゆっくり|ゆっくり(?:話して|言って|お願い)',
        ],
        self::ASK_AGAIN => [
            '\bwhat was that$',
            '\bwhat did you (?:just )?say\b',
            '\b(?:say|repeat|tell me) (?:it|that|this)(?: to me)?(?: one more time| once more| again)?(?: please)?$',
            '\b(?:say|tell me) (?:it |that |this )?(?:one more time|once more|again)\b',
            '\b(?:can|could|would|will) you (?:please )?repeat\b',
            '^(?:sorry |please )*(?:repeat|once more|one more time|again|come again)(?: please)?$',
            '^(?:i beg your |beg your )?pardon(?: me)?$',
            '^(?:sorry|excuse me|what|huh|sorry what|excuse me what)$',
            '\b(?:didnt|did not|couldnt|could not|cant|cannot) (?:quite )?(?:hear|catch)\b',
            'もう一度|もういちど|もう一回|もういっかい',
        ],
        self::NOT_UNDERSTOOD => [
            '\bi (?:still |really )?(?:dont|do not|didnt|did not|cant|cannot|couldnt|could not) (?:really |quite )?'
                . '(?:understand|get it|get that|follow)\b',
            '\bwhat do(?:es)? (?:you|that|it|this) mean\b',
            '\bwhat does .{1,40} mean\b',
            '\bim (?:confused|not following)\b',
            // Not "I'm lost. I'm looking for the station".
            '\bim lost\b(?!.*\b(?:looking for|find|way|where)\b)',
            '^(?:sorry )?(?:i )?(?:dont|do not|didnt|not) understand\b',
            'わかりません|分かりません|わからない|分からない|わかんない|どういう意味',
        ],
    ];

    /** "I don't know" and the like: a sign, not a strategy. */
    const LOST = [
        '^(?:sorry |um+ |uh+ |well |no )*i (?:really )?(?:dont|do not) know'
            . '(?: sorry| yet| the answer.*| what to say.*| how to say.*)?$',
        '^(?:sorry )?(?:ive |i have )?no idea$',
        '^(?:sorry )?(?:im |i am )?not sure$',
        '\bwhat (?:should|do|can) i say\b',
        '知りません|知らない',
    ];

    /** Asks what to do in the room. */
    const NEXT = [
        '\bwhat (?:should|shall|do|can|must) (?:i|we) (?:have to |need to )?do'
            . '(?: now| next| first| here| then| after that)?(?: please)?$',
        '\bwhat (?:do|should) (?:i|we) (?:have|need) to do\b',
        '^(?:ok |okay |so |and |well )*what(?:s| is| comes| happens)? (?:now|next)$',
        '\bwhere (?:should|shall|do|can|must) (?:i|we) (?:have to |need to )?go(?: now| next| first| then)?(?: please)?$',
        '\b(?:who|whom) (?:should|shall|do|can|must) (?:i|we) (?:talk|speak) (?:to|with)(?: now| next| first)?$',
        '\b(?:dont|do not) know (?:what|where) (?:to|i should|i have to) (?:do|go)\b',
        '\bim (?:lost|stuck)$',
        '\b(?:help me|give me (?:a |some )?(?:hint|help))(?: please)?$',
        // Only their own need: "He needs help" tells of somebody else, and so does "He is sick and need help".
        '(?:^(?:and |but |so )?|\b(?:i|we|please|sorry|yes|ok|okay) |^(?:i|im|we|were)\b.* (?:and|but|so) )'
            . '(?:really |just |do )?(?:need|want) (?:a |some )?(?:hint|help)'
            . '(?: please)?$',
        'どうすれば|どうしたら|何をすれば|なにをすれば|何をしたら|どこ(?:に|へ)行けば|次は(?:何|なに|どこ)',
    ];

    /** The writing of the languages that do not use the Latin alphabet, as the inside of a regular expression class. */
    const SCRIPTS = [
        'ja' => '\p{Han}\p{Hiragana}\p{Katakana}', 'zh' => '\p{Han}', 'ko' => '\p{Hangul}\p{Han}', 'th' => '\p{Thai}',
        'ru' => '\p{Cyrillic}', 'uk' => '\p{Cyrillic}', 'bg' => '\p{Cyrillic}', 'sr' => '\p{Cyrillic}\p{Latin}',
        'be' => '\p{Cyrillic}', 'mk' => '\p{Cyrillic}', 'mn' => '\p{Cyrillic}\p{Mongolian}', 'kk' => '\p{Cyrillic}\p{Latin}',
        'el' => '\p{Greek}', 'he' => '\p{Hebrew}', 'yi' => '\p{Hebrew}', 'ar' => '\p{Arabic}', 'fa' => '\p{Arabic}',
        'ur' => '\p{Arabic}', 'hi' => '\p{Devanagari}', 'mr' => '\p{Devanagari}', 'ne' => '\p{Devanagari}',
        'bn' => '\p{Bengali}', 'ta' => '\p{Tamil}', 'te' => '\p{Telugu}', 'ka' => '\p{Georgian}', 'hy' => '\p{Armenian}',
        'km' => '\p{Khmer}', 'lo' => '\p{Lao}', 'my' => '\p{Myanmar}', 'am' => '\p{Ethiopic}', 'si' => '\p{Sinhala}',
    ];

    /**
     * The communication strategy a line uses.
     *
     * @param string $text What the student said
     * @return string ask-again, slower, not-understood, or '' for none
     */
    public static function strategy(string $text): string {
        $plain = self::plain($text);
        foreach (self::STRATEGIES as $strategy => $patterns) {
            if (self::matches($plain, $patterns)) {
                return $strategy;
            }
        }
        return '';
    }

    /**
     * The signs in a line, and in the lines before it, that the student is lost. None right after a turn in which the
     * character already checked: it would nag.
     *
     * @param string $text What the student says now
     * @param \stdClass[] $before The conversation's lines before it, oldest first {speaker, text, progress, signs}
     * @param string $language The conversation's language, a BCP 47 tag
     * @return string[] The signs; the character should check when there is one
     */
    public static function signs(string $text, array $before, string $language): array {
        $lines = array_values(array_filter($before, fn($line) => $line->speaker === 'student'));
        $last = end($lines) ?: null;
        if ($last && self::checked($last)) {
            return [];
        }
        $plain = self::plain($text);
        $signs = [];
        if (self::asks_word($text) || self::asks_meaning($text)) {
            // They know what they did not understand: that is explained, not checked.
            return [];
        }
        if (self::strategy($text) === self::NOT_UNDERSTOOD || self::matches($plain, self::LOST)) {
            $signs[] = self::DONT_KNOW;
        }
        if (self::in_other_writing($text, $language)) {
            $signs[] = self::OTHER_LANGUAGE;
        }
        if (self::is_question($text, $plain)) {
            // Who asks something is following the talk: no older line says otherwise (gemma3:12b, told to check, left "How
            // much is the ferry?" unanswered 3 times of 3, 2026-12-22).
            return $signs;
        }
        // Asking the way is no progress and no sign of being lost: those lines are passed over. So are those nobody heard.
        $tries = array_values(array_filter($lines, fn($line) => (string)($line->signs ?? '') !== 'way'
            && (string)($line->signs ?? '') !== conversation_manager::ALONE
            && !lostwords::is_silence((string)($line->text ?? ''))));
        $stuck = fn($line) => $line && (int)$line->progress <= 0 && !self::checked($line);
        $count = count($tries);
        if ($stuck($tries[$count - 1] ?? null)) {
            if ($stuck($tries[$count - 2] ?? null)) {
                $signs[] = self::NO_PROGRESS;
            }
            if (self::is_short($plain)) {
                $signs[] = self::SHORT;
            }
        }
        return $signs;
    }

    /**
     * Whether a line asks what a word means: "What does ferry mean?", or "I don't understand. What is a diagonal?".
     *
     * @param string $text
     * @return bool
     */
    public static function asks_word(string $text): bool {
        $plain = self::plain($text);
        return (bool)preg_match('/\bwhat (?:do|does) (?!you\b|that\b|it\b|this\b).{1,40} mean\b|とは(?:何|なん)|って(?:何|なに|なん)/u', $plain)
            || (self::strategy($text) === self::NOT_UNDERSTOOD
                && preg_match(
                    '/\bwhat(?: is|s| are) (?:an? |the )?(?!that\b|it\b|this\b|you\b|your\b)\p{L}+(?: \p{L}+)?$/u',
                    $plain
                ));
    }

    /**
     * Whether a line asks what to do: "What should I do now?", "What next?", "I'm lost."
     *
     * @param string $text
     * @return bool
     */
    public static function asks_next(string $text): bool {
        return self::matches(self::plain($text), self::NEXT);
    }

    /**
     * Whether a line asks what the character meant: "What do you mean?", "Draw alone? What does that mean?".
     *
     * @param string $text
     * @return bool
     */
    public static function asks_meaning(string $text): bool {
        return (bool)preg_match('/\bwhat (?:do|does|did) (?:you|that|it|this|he|she|they) mean\b|どういう意味/u', self::plain($text));
    }

    /**
     * Whether the signs are in the student's latest line itself. The others come from earlier lines, and the latest may be
     * a good answer.
     *
     * @param string[] $signs
     * @return bool
     */
    public static function is_sure(array $signs): bool {
        return (bool)array_intersect([self::DONT_KNOW, self::OTHER_LANGUAGE], $signs);
    }

    /**
     * Whether a character's goal is itself about asking again, asking for easier words or saying what is not understood.
     *
     * @param string $goal
     * @return bool
     */
    public static function is_goal(string $goal): bool {
        return (bool)preg_match('/\b(?:repeat|again|clarif\w*|slow(?:er|ly)|understand\w*|easier|simpler)\b|もう一度|聞き返/iu', $goal);
    }

    /**
     * Whether the character was told to check understanding in the turn of a student's line.
     *
     * @param \stdClass $line
     * @return bool
     */
    public static function checked(\stdClass $line): bool {
        return !in_array((string)($line->signs ?? ''), ['', 'way', conversation_manager::ALONE], true);
    }

    /**
     * A line in small letters, without punctuation and apostrophes, on one line.
     *
     * @param string $text
     * @return string
     */
    private static function plain(string $text): string {
        $text = preg_replace('/[\'’‘\x60]/u', '', \core_text::strtolower($text)) ?? '';
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text) ?? '');
    }

    /**
     * Whether one of the patterns is in a line.
     *
     * @param string $plain
     * @param string[] $patterns
     * @return bool
     */
    private static function matches(string $plain, array $patterns): bool {
        foreach ($patterns as $pattern) {
            if (preg_match('/' . $pattern . '/u', $plain)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a line is very short.
     *
     * @param string $plain
     * @return bool
     */
    private static function is_short(string $plain): bool {
        if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u', $plain)) {
            return \core_text::strlen(str_replace(' ', '', $plain)) <= self::SHORT_CHARACTERS;
        }
        return count(preg_split('/ /', $plain, -1, PREG_SPLIT_NO_EMPTY)) <= self::SHORT_WORDS;
    }

    /**
     * Whether a line asks something. A microphone gives no question marks, so its first word counts too.
     *
     * @param string $text
     * @param string $plain The same line, plain()
     * @return bool
     */
    private static function is_question(string $text, string $plain): bool {
        return (bool)preg_match('/[?？]|か[。.]?\s*$/u', trim($text)) || (bool)preg_match(
            '/^(?:and |so |but |ok |okay |well |um+ |excuse me |sorry )*(?:what|when|where|who|whose|why|how|which|can|could|may|'
                . 'do|does|did|is|are|was|were|will|would|should)\b\s\S/u',
            $plain
        );
    }

    /**
     * Whether most of a line's letters are of another writing than the language's. Two languages with the same alphabet
     * are not told apart.
     *
     * @param string $text
     * @param string $language
     * @return bool
     */
    private static function in_other_writing(string $text, string $language): bool {
        $own = self::SCRIPTS[strtolower(explode('-', $language)[0])] ?? '\p{Latin}';
        $letters = preg_match_all('/\p{L}/u', $text);
        $owned = preg_match_all('/(?=\p{L})[' . $own . ']/u', $text);
        return $letters >= 2 && 2 * ($letters - $owned) > $letters;
    }
}
