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

use mod_vrroom\local\attempt\attempt_manager;
use mod_vrroom\local\scene\conditions;
use vrroomcharacter_ai\local\ai\prompt_builder;

/**
 * Words a student has lost: while they hold a thing the author names, nobody hears those words from them.
 *
 * They are taken out here, on the server, before the line reaches the model, the goals or the record of what was heard. Which
 * things the student holds is for mod_vrroom's own record of the attempt to say, never for the browser. The words come from the
 * character's card; those a student needs to ask for help or to stop are never taken (safe()).
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lostwords {
    /** What stands in a line where a word was lost. */
    const MARK = '[...]';
    /** Most things on a card that take words. */
    const MOST = 20;
    /** Most words one thing takes. */
    const MOST_WORDS = 20;
    /** Longest word or phrase, in characters. */
    const MAX_WORD = 60;
    /** Longest text of the editor's field. */
    const MAX_LINES = 4000;
    /** Shortest word that is looked for in its other forms: "be" is not in "bed". */
    const INFLECTED = 3;
    /** What the ends of a contraction stand for; "'s" also ends a possessive (IS_AFTER). */
    const ENDS = ['ll' => ['will'], 're' => ['are'], 've' => ['have'], 'm' => ['am'], 'd' => ['would', 'had'], 's' => ["'s"]];
    /** After these "'s" is "is" or "has". */
    const IS_AFTER = ['he', 'she', 'it', 'that', 'this', 'there', 'here', 'what', 'who', 'where', 'how'];
    /** Verbs that take "n't", as they stand before it. */
    const NOT_AFTER = 'do|does|did|is|are|was|were|have|has|had|would|could|should|must|might|need|ca|wo|sha';
    /** Those that change before it. */
    const BEFORE_NOT = ['ca' => 'can', 'wo' => 'will', 'sha' => 'shall'];

    /**
     * The words nobody hears from the student now.
     *
     * @param string[] $words
     * @param string[] $items The ids of the things that took them
     */
    public function __construct(
        /** @var string[] The words. */
        private array $words = [],
        /** @var string[] The things that took them. */
        private array $items = []
    ) {
    }

    /**
     * The words lost to one character in an attempt, by the things the server says the student holds now.
     *
     * @param array $card character_settings::of()
     * @param \stdClass|null $attempt The caller's own attempt; null in a teacher's preview: nothing is lost there
     * @return self
     */
    public static function of_attempt(array $card, ?\stdClass $attempt): self {
        $entries = $card['lostwords'] ?? [];
        if (!$entries || !$attempt) {
            return new self();
        }
        $held = attempt_manager::evaluate($attempt)->items;
        $entries = array_filter($entries, fn($entry) => in_array($entry['item'], $held, true));
        $words = array_values(array_unique(array_merge([], ...array_column($entries, 'words'))));
        // Refused when the card is saved; a card that came another way loses only those.
        $unsafe = self::unsafe($words, conversation_manager::language($card)[0]);
        return new self(array_values(array_diff($words, $unsafe)), array_column($entries, 'item'));
    }

    /**
     * What is wrong with a card's lost words.
     *
     * @param mixed $list [{item, words: [...]}], as a room's file has them
     * @param mixed $lines The same as text, as the editor's field has them (parse())
     * @param string|null $language The character's, for the words that are never lost; null to leave those out
     * @return string[] Error messages
     */
    public static function problems($list, $lines, ?string $language): array {
        $wrong = [get_string('error:lostwords', 'vrroomcharacter_ai', (object)['most' => self::MOST_WORDS,
            'length' => self::MAX_WORD])];
        $written = is_string($lines) && \core_text::strlen($lines) <= self::MAX_LINES ? self::parse($lines) : null;
        if (!is_array($list) || !array_is_list($list) || $written === null) {
            return $wrong;
        }
        foreach ([$list, $written] as $entries) {
            if (count($entries) > self::MOST || array_filter($entries, fn($entry) => !self::is_entry($entry))) {
                return $wrong;
            }
        }
        $words = array_merge([], ...array_column([...$list, ...$written], 'words'));
        $unsafe = $language === null ? [] : self::unsafe($words, $language);
        return !$unsafe ? [] : [get_string('error:lostwordssafe', 'vrroomcharacter_ai', s(implode(', ', $unsafe)))];
    }

    /**
     * Whether an entry of a card is right.
     *
     * @param mixed $entry
     * @return bool
     */
    private static function is_entry($entry): bool {
        return is_array($entry) && !array_diff(array_keys($entry), ['item', 'words']) && is_string($entry['item'] ?? null)
            && preg_match(conditions::ITEM_PATTERN . 'D', $entry['item'])
            && is_array($entry['words'] ?? null) && array_is_list($entry['words']) && $entry['words']
            && count($entry['words']) <= self::MOST_WORDS && !array_filter($entry['words'], fn($word) => !is_string($word)
                || \core_text::strlen($word) > self::MAX_WORD || !self::is_heard($word));
    }

    /**
     * The entries in the text of the editor's field: "n_sorry: sorry, forgive me", one thing to a line.
     *
     * @param string $text
     * @return array[]|null null when a line is no entry
     */
    public static function parse(string $text): ?array {
        $entries = [];
        foreach (preg_split('/\R/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = preg_split('/[:：]/u', $line, 2);
            if (count($parts) < 2) {
                return null;
            }
            $entries[] = ['item' => trim($parts[0]), 'words' => self::split($parts[1])];
        }
        return $entries;
    }

    /**
     * The words in a text with commas between them.
     *
     * @param string $text
     * @return string[]
     */
    private static function split(string $text): array {
        return array_values(array_filter(array_map('trim', preg_split('/[,，、\r\n]/u', $text) ?: []), fn($word) => $word !== ''));
    }

    /**
     * The words that are never lost: those for help and for the ways out, in English, in the character's language and in the
     * user's as far as the site has them, and those the administrator adds.
     *
     * @param string $language As conversation_manager::language() gives it
     * @return string[]
     */
    public static function safe(string $language): array {
        $strings = get_string_manager();
        $code = strtolower(explode('-', $language)[0]);
        $lists = [(string)get_config('vrroomcharacter_ai', 'lostwordssafe')];
        foreach (array_unique(['en', $code, current_language()]) as $lang) {
            if ($lang === 'en' || $strings->translation_exists($lang, false)) {
                $lists[] = $strings->get_string('lostwords_safelist', 'vrroomcharacter_ai', null, $lang);
            }
        }
        return array_values(array_unique(array_merge([], ...array_map(fn($list) => self::split($list), $lists))));
    }

    /**
     * Which of some words would take one that is never lost, or a part of it.
     *
     * @param string[] $words
     * @param string $language
     * @return string[]
     */
    public static function unsafe(array $words, string $language): array {
        $safe = $words ? self::safe($language) : [];
        return array_values(array_filter($words, fn($word) => (bool)array_filter(
            $safe,
            fn($kept) => self::places([$word], $kept) || self::places([$kept], $word)
        )));
    }

    /**
     * What the character hears of a line.
     *
     * @param string $text What the student said
     * @return array {heard: the line with a mark for each word lost, said: the line itself, places: [[from, length]] of the words
     *     lost in it, in characters, words: these words as they were said, silent: whether nothing else is left}
     */
    public function take(string $text): array {
        $places = $this->words ? self::places($this->words, $text) : [];
        $heard = '';
        $words = [];
        foreach (self::parts($text, $places) as $part) {
            $heard .= $part['lost'] ? self::MARK : $part['text'];
            if ($part['lost']) {
                $words[] = $part['text'];
            }
        }
        if ($places) {
            // How many words in a row were lost is nothing the character could hear.
            $mark = preg_quote(self::MARK, '/');
            $heard = preg_replace('/' . $mark . '(?:[^\p{L}\p{N}]*' . $mark . ')+/u', self::MARK, $heard);
        }
        return ['heard' => $heard, 'said' => $text, 'places' => $places, 'words' => $words,
            'silent' => $places && !self::is_heard($heard)];
    }

    /**
     * A text without the words lost.
     *
     * @param string $text
     * @return string
     */
    public function hear(string $text): string {
        return $this->take($text)['heard'];
    }

    /**
     * The lines of a talk without the words lost since the student said them: the model could give one of those back to them.
     *
     * @param \stdClass[] $lines
     * @return \stdClass[] The student's lines with a word lost are copies
     */
    public function lines(array $lines): array {
        return !$this->words ? $lines : array_map(fn($line) => $line->speaker === 'student'
            ? (object)(['text' => $this->hear((string)$line->text)] + (array)$line) : $line, $lines);
    }

    /**
     * What a character knows of the student's story, without the things that took the words and without the words.
     *
     * @param array|null $story story::of()
     * @return array|null
     */
    public function story(?array $story): ?array {
        if (!$story || !$this->words) {
            return $story;
        }
        $story['carries'] = array_values(array_filter(
            $story['carries'],
            fn($thing) => !in_array($thing['id'] ?? '', $this->items, true)
        ));
        $story['carries'] = array_map(fn($thing) => ['name' => $this->hear($thing['name']), 'text' => $this->hear($thing['text'])]
            + $thing, $story['carries']);
        $story['done'] = array_map(fn($title) => $this->hear($title), $story['done']);
        $story['onward'] = $this->hear($story['onward'] ?? '');
        $story['said'] = $this->hear($story['said'] ?? '');
        if ($story['next']) {
            $story['next']['title'] = $this->hear($story['next']['title']);
        }
        return $story;
    }

    /**
     * The places of a turn, which the browser named: none that has a lost word for its name, and no such word beside the others.
     *
     * @param array[] $places places::for_prompt()
     * @return array[]
     */
    public function map(array $places): array {
        $places = array_filter($places, fn($place) => $this->hear($place['name']) === $place['name']);
        return array_values(array_map(fn($place) => ['words' => $this->hear($place['words'])] + $place, $places));
    }

    /**
     * What the prompt says of words that were not heard. It never names one.
     *
     * @param \stdClass[] $turns The lines of the prompt, the student's latest one last
     * @return string '' when nothing is missing in them
     */
    public static function prompt(array $turns): string {
        $gaps = fn($line) => $line->speaker === 'student' && str_contains((string)$line->text, self::MARK);
        if (!array_filter($turns, $gaps)) {
            return '';
        }
        $latest = end($turns);
        // No example of how to ask: gemma3:12b said the one it was given word for word, also where it made no sense (2026-12-30).
        $now = match (true) {
            !$gaps($latest) => "\n- Every word of their latest turn reached you: answer what it says. Say nothing of missing"
                . ' words now, and do not ask them to repeat.',
            self::is_gap((string)$latest->text) => "\n- It has just happened, in the latest turn: a part of it did not reach"
                . ' you, and you do not know what was said there. "reply" asks for that part, in your role, as somebody does who'
                . ' missed a word: say back the words that stood just before it and ask what came then. One question and nothing'
                . ' else: no guess, no words to choose from, no going on with the talk. Do not act as if you knew the word, also'
                . ' when your role makes it easy to guess.'
                . "\n- Have you asked for a missing word before in this talk? Then do not ask for the word again: say what you did"
                . ' understand, and ask one thing that they can answer without that word.',
            // Nothing was heard: silence() says what to do.
            default => '',
        };
        return 'WORDS YOU DID NOT HEAR: where a turn of the student has ' . self::MARK . ', their lips moved without a sound.'
            . "\n- You do not know which word it was. Never say it, never guess it, never offer words it may have been, not in a"
            . ' question either. This comes before what is said above about guessing. Never speak of brackets, dots or a rule.'
            . "\n- Judge only the words you did hear: what is missing counts for nothing, however clear it seems."
            . "\n- When the student says the same thing in other words, that is as good as the word itself." . $now;
    }

    /**
     * What the character does when nothing of the student's latest line was to be heard.
     *
     * @param string $latest
     * @return string '' when there was
     */
    public static function silence(string $latest): string {
        return !self::is_silence($latest) ? ''
            : 'THIS TURN: you saw the lips of the student move and heard nothing at all. Say so in one or two short sentences,'
                . ' puzzled, in your own way as your role would, and ask them to say it again. Do not guess what it was, do not'
                . ' answer it and do not go on to anything else.';
    }

    /**
     * Whether a line is one of which nothing was heard.
     *
     * @param string $line As heard
     * @return bool
     */
    public static function is_silence(string $line): bool {
        return str_contains($line, self::MARK) && !self::is_heard($line);
    }

    /**
     * Whether something is missing in a line of which the rest was heard.
     *
     * @param string $line As heard
     * @return bool
     */
    public static function is_gap(string $line): bool {
        return str_contains($line, self::MARK) && self::is_heard($line);
    }

    /**
     * A line in parts, for those who may read what was lost.
     *
     * @param string $text The line as it was said
     * @param array $places [[from, length]]
     * @return array[] {text, lost}
     */
    public static function parts(string $text, array $places): array {
        $parts = [];
        $at = 0;
        foreach ($places as [$from, $length]) {
            $parts[] = ['text' => \core_text::substr($text, $at, $from - $at), 'lost' => false];
            $parts[] = ['text' => \core_text::substr($text, $from, $length), 'lost' => true];
            $at = $from + $length;
        }
        $parts[] = ['text' => \core_text::substr($text, $at), 'lost' => false];
        return array_values(array_filter($parts, fn($part) => $part['text'] !== ''));
    }

    /**
     * The places stored with a line.
     *
     * @param string|null $stored JSON
     * @param string $text The line as it was said
     * @return array [[from, length]], none when they do not fit the line
     */
    public static function stored(?string $stored, string $text): array {
        $places = json_decode((string)$stored, true);
        $at = 0;
        foreach (is_array($places) ? $places : [] as $place) {
            if (
                !is_array($place) || count($place) !== 2 || !is_int($place[0] ?? null) || !is_int($place[1] ?? null)
                    || $place[0] < $at || $place[1] < 1
            ) {
                return [];
            }
            $at = $place[0] + $place[1];
        }
        return is_array($places) && $at <= \core_text::strlen($text) ? array_values($places) : [];
    }

    /**
     * Whether there is anything to hear in a text.
     *
     * @param string $text
     * @return bool
     */
    private static function is_heard(string $text): bool {
        return (bool)preg_match('/[\p{L}\p{N}]/u', $text);
    }

    /**
     * Where words stand in a text, in all their forms: whole words, whatever their case, width, apostrophes or the signs around
     * them. In writing without spaces between words the letters alone count.
     *
     * @param string[] $words
     * @param string $text
     * @return array [[from, length]] in characters of the text, in order; those that touch each other are one
     */
    private static function places(array $words, string $text): array {
        [$plain, $from, $to] = self::plain($text);
        $said = self::tokens($plain);
        $runs = [];
        foreach ($words as $word) {
            $looked = self::plain($word)[0];
            if (preg_match('/[' . goals::SPACELESS . ']/u', $looked)) {
                $runs = array_merge($runs, self::letters($looked, $plain));
                continue;
            }
            $sought = array_map(
                fn($token) => array_merge([], ...array_map(fn($form) => self::forms($form), $token['is'])),
                self::tokens($looked)
            );
            for ($at = 0; $sought && $at + count($sought) <= count($said); $at++) {
                foreach ($sought as $i => $forms) {
                    if (!array_intersect($forms, $said[$at + $i]['is'])) {
                        continue 2;
                    }
                }
                $runs[] = [$said[$at]['from'], $said[$at + count($sought) - 1]['to']];
            }
        }
        sort($runs);
        $places = [];
        foreach ($runs as [$first, $end]) {
            $start = $from[$first];
            $stop = $to[$end - 1];
            $last = end($places);
            if ($last && $start <= $last[0] + $last[1]) {
                $places[count($places) - 1][1] = max($last[1], $stop - $last[0]);
            } else {
                $places[] = [$start, $stop - $start];
            }
        }
        return $places;
    }

    /**
     * A text for looking words up, and where each of its characters comes from: small letters, full-width letters as plain ones,
     * half-width kana as full ones, one kind of apostrophe, and none of the signs that are not seen.
     *
     * @param string $text
     * @return array{0: string, 1: int[], 2: int[]} [text, for each character where it begins, and where it ends, in $text]
     */
    private static function plain(string $text): array {
        // What belongs together, as a letter and its accent.
        preg_match_all('/\X/u', $text, $signs);
        $plain = '';
        $from = [];
        $to = [];
        $at = 0;
        foreach ($signs[0] as $sign) {
            $end = $at + \core_text::strlen($sign);
            $sign = str_replace(['’', '‘', 'ʼ', "\u{60}", '´', '′'], "'", preg_replace('/\p{Cf}+/u', '', $sign) ?? $sign);
            $sign = mb_strtolower(\Normalizer::normalize($sign, \Normalizer::FORM_KC) ?: $sign, 'UTF-8');
            $plain .= $sign;
            for ($i = \core_text::strlen($sign); $i > 0; $i--) {
                $from[] = $at;
                $to[] = $end;
            }
            $at = $end;
        }
        return [$plain, $from, $to];
    }

    /**
     * The words of a text, a contraction as the words it stands for.
     *
     * @param string $plain plain()
     * @return array[] {is: what it may stand for, from, to: where the written word begins and ends}
     */
    private static function tokens(string $plain): array {
        $letter = '(?![' . goals::SPACELESS . '])[\p{L}\p{M}\p{N}]';
        preg_match_all("/(?:$letter)+(?:'(?:$letter)+)*/u", $plain, $found, PREG_OFFSET_CAPTURE);
        $tokens = [];
        foreach ($found[0] as [$word, $byte]) {
            $from = \core_text::strlen(substr($plain, 0, $byte));
            $to = $from + \core_text::strlen($word);
            foreach (self::read($word) as $is) {
                $tokens[] = ['is' => $is, 'from' => $from, 'to' => $to];
            }
        }
        return $tokens;
    }

    /**
     * What one written word stands for: "don't" and "dont" for "do" and "not", "I'll" for "I" and "will".
     *
     * @param string $word
     * @return array[] For each word in it, what it may be
     */
    private static function read(string $word): array {
        if ($word === 'cannot') {
            return [['can'], ['not']];
        }
        if (preg_match('/^(' . self::NOT_AFTER . ")n'?t$/u", $word, $parts)) {
            return [[self::BEFORE_NOT[$parts[1]] ?? $parts[1]], ['not']];
        }
        // Without its apostrophe only where that is no other word ("well", "ill", "were").
        if (
            preg_match("/^(.+)'(" . implode('|', array_keys(self::ENDS)) . ')$/u', $word, $parts)
                || preg_match('/^(i)(m)$|^(?:i|you|we|they)(?=ve$)|^(?:you|they)(?=re$)/u', $word, $parts)
        ) {
            $base = $parts[1] ?? $parts[0];
            $end = $parts[2] ?? substr($word, strlen($base));
            $is = self::ENDS[$end];
            return [[str_replace("'", '', $base)], $end === 's' && in_array($base, self::IS_AFTER, true)
                ? [...$is, 'is', 'has'] : $is];
        }
        return [[str_replace("'", '', $word)]];
    }

    /**
     * A word with its simple endings: more than one, he does it, did it, is doing it; and "sorrier" of "sorry". English only.
     *
     * @param string $word
     * @return string[]
     */
    private static function forms(string $word): array {
        if (!preg_match('/^[a-z]{' . self::INFLECTED . ',}$/', $word)) {
            return [$word];
        }
        $stem = substr($word, 0, -1);
        if (preg_match('/[^aeiou]y$/', $word)) {
            return [$word, "{$stem}ies", "{$stem}ied", "{$word}ing", "{$stem}ier", "{$stem}iest"];
        }
        $forms = [$word, $word . (preg_match('/(?:s|x|z|ch|sh)$/', $word) ? 'es' : 's')];
        if (str_ends_with($word, 'o')) {
            $forms[] = "{$word}es";
        }
        if (preg_match('/[^f]fe?$/', $word)) {
            $forms[] = preg_replace('/fe?$/', 'ves', $word);
        }
        if (str_ends_with($word, 'ee')) {
            // Not "seed" of "see".
            return [...$forms, "{$word}ing", ...(strlen($word) > self::INFLECTED ? ["{$word}d"] : [])];
        }
        if (str_ends_with($word, 'ie')) {
            return [...$forms, "{$word}d", substr($word, 0, -2) . 'ying'];
        }
        if (str_ends_with($word, 'e')) {
            return [...$forms, "{$word}d", "{$stem}ing"];
        }
        $twice = $word . substr($word, -1);
        $doubles = preg_match('/[^aeiou][aeiou][^aeiouwxy]$/', $word);
        if ($doubles) {
            array_push($forms, "{$twice}ed", "{$twice}ing");
        }
        // A short word always doubles its last letter: "stared" is not of "star".
        return $doubles && preg_match_all('/[aeiouy]+/', $word) === 1 ? $forms : [...$forms, "{$word}ed", "{$word}ing"];
    }

    /**
     * Where a word of a writing without spaces stands in a text, whatever spaces were typed.
     *
     * @param string $word plain()
     * @param string $plain plain()
     * @return array[] [from, to] in characters
     */
    private static function letters(string $word, string $plain): array {
        $letters = preg_split('//u', preg_replace('/[^\p{L}\p{M}\p{N}ー]+/u', '', $word), -1, PREG_SPLIT_NO_EMPTY);
        $spaceless = '/[' . goals::SPACELESS . ']/u';
        $pattern = implode('\s*', array_map(fn($letter) => preg_quote($letter, '/'), $letters));
        // A plain letter at either end still needs the end of a word there.
        $other = '(?![' . goals::SPACELESS . '])[\p{L}\p{N}]';
        $pattern = (preg_match($spaceless, $letters[0]) ? '' : '(?<![a-z0-9])') . $pattern
            . (preg_match($spaceless, end($letters)) ? '' : "(?!$other)");
        preg_match_all("/$pattern/u", $plain, $found, PREG_OFFSET_CAPTURE);
        return array_map(function ($match) use ($plain) {
            $from = \core_text::strlen(substr($plain, 0, $match[1]));
            return [$from, $from + \core_text::strlen($match[0])];
        }, $found[0]);
    }
}
