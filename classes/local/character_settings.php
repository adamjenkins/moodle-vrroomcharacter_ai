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
 * A room character's AI card: the `ai` object on a scene character, checked and read with its defaults.
 *
 * The character's own `persona` and `goal` (mod_vrroom's fields) say who it is and where to take the conversation;
 * the `ai` object switches it to AI and holds the rest: `enabled`, `level`, `steps`, `effort`, `effortcounts`,
 * `voice` and `opening`.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class character_settings {
    /** The key this plugin owns on a scene character. */
    const KEY = 'ai';
    /** Longest opening line, persona or goal, in characters (mod_vrroom's MAX_LINE_TEXT). */
    const MAX_TEXT = 1000;
    /** Longest text of what a character holds to. */
    const MAX_HOLDS = 500;
    /** Longest language level or audience note. */
    const MAX_LEVEL = 200;
    /** Most progress a goal may need. */
    const MAX_STEPS = 20;
    /** Most turns the "that's enough" close may wait for. */
    const MAX_EFFORT = 50;
    /** The kinds of voice a card may ask for; the site's settings name the voice of each. */
    const VOICE_KINDS = ['female', 'male'];
    /** Ages a voice may be given: how much smaller (over 1) or larger the speaker sounds than the server's voice (server::aged()). */
    const VOICE_AGES = ['child' => 1.32, 'youth' => 1.18, 'old' => 0.94];
    /** What a voice name may look like. */
    const VOICE_PATTERN = '/^[A-Za-z0-9_.:-]{1,60}$/';
    /** What a language code may look like (ISO 639, as core lists them). */
    const LANGUAGE_PATTERN = '/^[a-z]{2,3}$/';
    /** The keys of the ai object. */
    const KEYS = ['enabled', 'level', 'language', 'steps', 'effort', 'effortcounts', 'voicekind', 'voice',
        'opening', 'check',
        'glitches', 'glitchfirst', 'glitchevery', 'goals', 'closing', 'holds', 'wants', 'knowsstory', 'voiceage',
        'lostwords', 'lostwordlines'];

    /**
     * Problems with a character's AI card, for the scene validator and the room editor.
     *
     * A character without an `ai` object has none. A card that is switched on needs the character's persona and goal.
     *
     * @param array $character The scene character
     * @param bool $saving Whether it is about to be saved: then no word may be lost that a student needs for help or to stop. A
     *     card that is there already stays an AI character, and keeps those words (lostwords::of_attempt())
     * @return string[] Error messages
     */
    public static function validate(array $character, bool $saving = true): array {
        if (!array_key_exists(self::KEY, $character)) {
            return [];
        }
        $ai = $character[self::KEY];
        if (!is_array($ai) || ($ai && array_is_list($ai))) {
            return [get_string('error:cardobject', 'vrroomcharacter_ai')];
        }
        $errors = [];
        $bad = function (string $key) use (&$errors): void {
            $errors[] = get_string('error:cardkey', 'vrroomcharacter_ai', s($key));
        };
        foreach (array_diff(array_keys($ai), self::KEYS) as $unknown) {
            $bad((string)$unknown);
        }
        foreach (['enabled', 'effortcounts', 'check', 'knowsstory'] as $key) {
            if (array_key_exists($key, $ai) && !is_bool($ai[$key])) {
                $bad($key);
            }
        }
        if (array_key_exists('level', $ai) && !self::text_up_to($ai['level'], self::MAX_LEVEL)) {
            $bad('level');
        }
        if (array_key_exists('holds', $ai) && !self::text_up_to($ai['holds'], self::MAX_HOLDS)) {
            $bad('holds');
        }
        if (array_key_exists('wants', $ai) && !goals::good_wants($ai['wants'])) {
            $bad('wants');
        }
        $language = $ai['language'] ?? '';
        if ($language !== '' && (!is_string($language) || !preg_match(self::LANGUAGE_PATTERN, $language))) {
            $bad('language');
        }
        if (array_key_exists('opening', $ai) && !self::text_up_to($ai['opening'], self::MAX_TEXT)) {
            $bad('opening');
        }
        if (array_key_exists('steps', $ai) && !self::int_between($ai['steps'], 1, self::MAX_STEPS)) {
            $bad('steps');
        }
        if (array_key_exists('effort', $ai) && !self::int_between($ai['effort'], 0, self::MAX_EFFORT)) {
            $bad('effort');
        }
        if (!in_array($ai['voicekind'] ?? '', ['', ...self::VOICE_KINDS], true)) {
            $bad('voicekind');
        }
        if (!in_array($ai['voiceage'] ?? '', ['', ...array_keys(self::VOICE_AGES)], true)) {
            $bad('voiceage');
        }
        if (array_key_exists('voice', $ai) && $ai['voice'] !== '' && !preg_match(self::VOICE_PATTERN, (string)$ai['voice'])) {
            $bad('voice');
        }
        if (array_key_exists('glitches', $ai) && !glitches::valid($ai['glitches'])) {
            $bad('glitches');
        }
        foreach (['glitchfirst' => 1, 'glitchevery' => 2] as $key => $min) {
            if (array_key_exists($key, $ai) && !self::int_between($ai[$key], $min, glitches::MAX_NUMBER)) {
                $bad($key);
            }
        }
        if (array_key_exists('lostwords', $ai) || array_key_exists('lostwordlines', $ai)) {
            $tag = is_string($language) ? conversation_manager::language(['language' => $language])[0] : '';
            $errors = array_merge(
                $errors,
                lostwords::problems($ai['lostwords'] ?? [], $ai['lostwordlines'] ?? '', $saving ? $tag : null)
            );
        }
        $listed = array_key_exists('goals', $ai) && $ai['goals'] !== [];
        if ($listed || ($ai['closing'] ?? []) !== []) {
            $errors = array_merge($errors, goals::problems($ai['goals'] ?? [], $ai['closing'] ?? []));
        }
        if (!empty($ai['enabled'])) {
            // A list of goals stands in place of the one goal in words.
            foreach ($listed ? ['persona'] : ['persona', 'goal'] as $key) {
                if (!is_string($character[$key] ?? null) || trim($character[$key]) === '') {
                    $errors[] = get_string('error:needs' . $key, 'vrroomcharacter_ai');
                }
            }
        }
        return $errors;
    }

    /**
     * What a character's card says of its voice, also when the character is no AI character: its script is read aloud too.
     *
     * @param array $character The scene character
     * @param array[] $others The activity's characters: without a language of its own it speaks theirs
     * @return array {voicekind, voice, voiceage, language}
     */
    public static function voice_card(array $character, array $others = []): array {
        $of = fn(array $one, string $key): string => is_array($one[self::KEY] ?? null) && is_string($one[self::KEY][$key] ?? null)
            ? trim($one[self::KEY][$key]) : '';
        $languages = array_filter(array_map(fn($one) => $of($one, 'language'), [$character, ...$others]));
        return ['voicekind' => $of($character, 'voicekind'), 'voice' => $of($character, 'voice'),
            'voiceage' => $of($character, 'voiceage'),
            'language' => reset($languages) ?: ''];
    }

    /**
     * A character's AI card with every default filled in, or null when the character is not an AI character.
     *
     * @param array $character The scene character
     * @return array|null {enabled: true, persona, goal, name, level, language, steps, effort, effortcounts, voicekind, voice,
     *     voiceage, opening,
     *     check, glitches, glitchfirst, glitchevery, goals, closing, usualline, holds, wants,
     *     lostwords: [{item, words}], those of the editor's field too}
     */
    public static function of(array $character): ?array {
        $ai = $character[self::KEY] ?? null;
        if (!is_array($ai) || empty($ai['enabled']) || self::validate($character, false)) {
            return null;
        }
        $config = get_config('vrroomcharacter_ai');
        $steps = self::int_between($ai['steps'] ?? null, 1, self::MAX_STEPS)
            ? (int)$ai['steps'] : max(1, min(self::MAX_STEPS, (int)($config->defaultsteps ?? 3)));
        $effort = self::int_between($ai['effort'] ?? null, 0, self::MAX_EFFORT)
            ? (int)$ai['effort'] : max(0, min(self::MAX_EFFORT, (int)($config->defaulteffort ?? 0)));
        return [
            'enabled' => true,
            'id' => (string)($character['id'] ?? ''),
            'name' => (string)($character['name'] ?? ''),
            'persona' => trim((string)$character['persona']),
            'goal' => trim((string)($character['goal'] ?? '')),
            'level' => trim((string)($ai['level'] ?? '')),
            'language' => (string)($ai['language'] ?? ''),
            'steps' => $steps,
            'effort' => $effort,
            'effortcounts' => !empty($ai['effortcounts']),
            'voicekind' => (string)($ai['voicekind'] ?? ''),
            'voice' => trim((string)($ai['voice'] ?? '')),
            'voiceage' => (string)($ai['voiceage'] ?? ''),
            'opening' => trim((string)($ai['opening'] ?? '')),
            'check' => $ai['check'] ?? true,
            'glitches' => trim((string)($ai['glitches'] ?? '')),
            'glitchfirst' => (int)($ai['glitchfirst'] ?? glitches::DEFAULT_FIRST),
            'glitchevery' => (int)($ai['glitchevery'] ?? glitches::DEFAULT_EVERY),
            'goals' => $ai['goals'] ?? [],
            'closing' => $ai['closing'] ?? [],
            'usualline' => self::usual_line($character),
            'holds' => trim((string)($ai['holds'] ?? '')),
            'wants' => $ai['wants'] ?? [],
            'lostwords' => array_merge($ai['lostwords'] ?? [], lostwords::parse($ai['lostwordlines'] ?? '') ?? []),
        ];
    }

    /**
     * The text of the script's opening for the story as it stands: a start by condition, named by its line. Which one holds
     * is for the server to say (openings::now()); in a preview the browser does, so only a line this character opens with counts.
     *
     * @param array $character The scene character
     * @param string $lineid
     * @return string '' for the usual opening, the one without a condition, and for anything else
     */
    public static function opening_by_condition(array $character, string $lineid): string {
        $dialogue = is_array($character['dialogue'] ?? null) ? $character['dialogue'] : [];
        foreach (is_array($dialogue['start'] ?? null) ? $dialogue['start'] : [] as $entry) {
            if (is_array($entry) && !empty($entry['when']) && ($entry['line'] ?? null) === $lineid) {
                return trim((string)($dialogue['lines'][$lineid]['text'] ?? ''));
            }
        }
        return '';
    }

    /**
     * The scripted dialogue's opening line text: the start line, or for a start by condition the entry without a
     * condition (else the first entry). Empty when there is none.
     *
     * @param array $character The scene character
     * @return string
     */
    public static function scripted_opening(array $character): string {
        return trim((string)($character['dialogue']['lines'][self::usual_line($character)]['text'] ?? ''));
    }

    /**
     * The id of the line the scripted dialogue usually opens with, as scripted_opening().
     *
     * @param array $character The scene character
     * @return string '' when there is none
     */
    public static function usual_line(array $character): string {
        $dialogue = $character['dialogue'] ?? null;
        $lines = is_array($dialogue) ? ($dialogue['lines'] ?? null) : null;
        if (!is_array($lines)) {
            return '';
        }
        $start = $dialogue['start'] ?? null;
        if (is_array($start)) {
            $pick = null;
            foreach ($start as $entry) {
                if (is_array($entry) && !isset($entry['when']) && is_string($entry['line'] ?? null)) {
                    $pick = $entry['line'];
                    break;
                }
            }
            $first = reset($start);
            $start = $pick ?? (is_array($first) ? ($first['line'] ?? null) : null);
        }
        return is_string($start) && is_array($lines[$start] ?? null) ? $start : '';
    }

    /**
     * Whether a value is a string of at most $max characters.
     *
     * @param mixed $value
     * @param int $max
     * @return bool
     */
    private static function text_up_to($value, int $max): bool {
        return is_string($value) && \core_text::strlen($value) <= $max;
    }

    /**
     * Whether a value is a whole number from $min to $max.
     *
     * @param mixed $value
     * @param int $min
     * @param int $max
     * @return bool
     */
    private static function int_between($value, int $min, int $max): bool {
        return is_int($value) && $value >= $min && $value <= $max;
    }
}
