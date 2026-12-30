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

namespace vrroomcharacter_ai\local\ai;

/**
 * Reads the AI's JSON reply {latest, wayto, found, reply, point, mood, gesture, progress, attempt} (adapted from mod_talkwithai's
 * response_parser).
 *
 * Copes with code fences, a sentence around the JSON and broken JSON, clamps progress to -1..1 and cleans the reply of
 * anything a speech synthesiser would read out badly. A `completed` or any other key the model adds is ignored.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class response_parser {
    /** Shortest hint worth showing, in characters. */
    const MIN_HINT = 5;
    /** Longest hint shown, in characters. */
    const MAX_HINT = 120;

    /**
     * Parses the AI's text.
     *
     * @param string $text Raw text returned by the AI
     * @param string[] $placeids The ids of the places listed in this turn's prompt, in its order (their codes are p1,
     *     p2...): the only ones it may point at
     * @return array {reply: string, mood: string, gesture: string, point: string, wayto: string, askedway: bool,
     *     roleway: bool, progress: int, attempt: bool, met: array[], hint: string, closing: string, read: bool}. The gesture is
     *     "point" when there is a point, and only then.
     *     reply: '' when the AI said nothing; its answer or its closing words stand for it when there are any. read: whether the
     *     text was JSON.
     *     wayto: what the student's turn asked where to find, else ''; askedway: whether it asked that; roleway: whether
     *     the character's role told it (an empty or odd "found" says nothing). met: the goals it claims, {goal: its words,
     *     quote}, as it said them, unchecked; hint: its hint for the student, one line of plain text.
     */
    public function parse(string $text, array $placeids = []): array {
        $text = trim($text);
        // phpcs:disable moodle.Strings.ForbiddenStrings.Found
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*```$/', '', $text);
        // phpcs:enable moodle.Strings.ForbiddenStrings.Found

        $data = json_decode($text, true);
        if (!is_array($data) && preg_match('/\{.*\}/s', $text, $m)) {
            // Some models add a sentence before or after the JSON object.
            $data = json_decode($m[0], true);
        }
        if (!is_array($data)) {
            foreach (['reply', 'answer'] as $field) {
                if (preg_match('/"' . $field . '"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s', $text, $m)) {
                    $said = $this->say(stripcslashes($m[1]));
                    if ($said !== '') {
                        return $this->fallback($said);
                    }
                }
            }
            // JSON that breaks off is nothing to read aloud; words without any are the reply.
            return $this->fallback(preg_match('/\{\s*"/', $text) ? '' : $text);
        }

        $progress = is_numeric($data['progress'] ?? null) ? (int)round((float)$data['progress']) : 0;
        $attempt = $data['attempt'] ?? false;
        $code = is_string($data['point'] ?? null) ? strtolower(trim($data['point'])) : '';
        $point = preg_match('/^p([1-9][0-9]?)$/', $code, $m) ? (string)(array_values($placeids)[$m[1] - 1] ?? '') : '';
        $wayto = is_string($data['wayto'] ?? null) ? trim($data['wayto']) : '';
        $found = is_scalar($data['found'] ?? null) ? strtolower(trim((string)$data['found'])) : '';
        // The model is not strict about its own fields: a "role" or "unknown" also says the student asked where something is.
        $asked = $wayto !== '' || in_array($found, ['role', 'unknown'], true);
        $answer = $this->is_empty($data['answer'] ?? null) ? '' : $this->say($data['answer']);
        $closing = $this->is_empty($data['closing'] ?? null) || $progress < 1 ? '' : $this->say($data['closing']);
        return [
            'reply' => $this->say(is_scalar($data['reply'] ?? null) ? (string)$data['reply'] : '') ?: ($answer ?: $closing),
            'mood' => $this->pick($data['mood'] ?? '', prompt_builder::MOODS, 'neutral'),
            'gesture' => $point !== '' ? 'point' : $this->pick($data['gesture'] ?? '', prompt_builder::GESTURES, ''),
            'point' => $point,
            'wayto' => $wayto,
            'askedway' => $asked,
            'roleway' => $found === 'role',
            'progress' => max(-1, min(1, $progress)),
            'attempt' => $attempt === true || $attempt === 1 || $attempt === 'true',
            'met' => $this->claims($data['check'] ?? null),
            'hint' => $this->hint($data['hint'] ?? null),
            'help' => $this->is_empty($data['help'] ?? null) ? '' : $this->say($data['help']),
            'lost' => is_string($data['lost'] ?? null) ? trim($data['lost']) : '',
            'asked' => $this->is_empty($data['asked'] ?? null) ? '' : trim($data['asked']),
            'answer' => $answer,
            'stuck' => in_array($data['stuck'] ?? false, [true, 1, 'true'], true),
            'closing' => $closing,
            'read' => true,
        ];
    }

    /**
     * The goals the model claims: those it wrote words of the student for. Whether they hold is for goals::claim().
     *
     * @param mixed $check goal in its words => quote, '' for a goal not met
     * @return array[] {goal: string, quote: string}
     */
    private function claims($check): array {
        $claims = [];
        foreach (is_array($check) && !array_is_list($check) ? $check : [] as $goal => $quote) {
            if (is_string($quote) && trim($quote) !== '') {
                $claims[] = ['goal' => trim((string)$goal), 'quote' => $quote];
            }
        }
        return $claims;
    }

    /**
     * Whether a field of the model's says nothing: also when it writes that it is empty in place of leaving it so.
     *
     * @param mixed $value
     * @return bool
     */
    private function is_empty($value): bool {
        return !is_string($value) || preg_match('/^[^\p{L}\p{N}]*(?:(?:empty|none|null|n\/a)[^\p{L}\p{N}]*)?$/iu', $value);
    }

    /**
     * The model's hint, or '' when it can not be shown.
     *
     * @param mixed $hint
     * @return string
     */
    private function hint($hint): string {
        $hint = !$this->is_empty($hint) ? $this->clean_for_speech(clean_param($hint, PARAM_TEXT)) : '';
        return \core_text::strlen($hint) < self::MIN_HINT || \core_text::strlen($hint) > self::MAX_HINT ? '' : $hint;
    }

    /**
     * A value from a list, else the fallback.
     *
     * @param mixed $value
     * @param string[] $allowed
     * @param string $fallback
     * @return string
     */
    private function pick($value, array $allowed, string $fallback): string {
        $value = is_scalar($value) ? strtolower(trim((string)$value)) : '';
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    /**
     * A line for speech, or '' when there is nothing to say in it: signs alone ("...") are no line.
     *
     * @param string $text
     * @return string
     */
    private function say(string $text): string {
        $text = $this->clean_for_speech($text);
        return preg_match('/[\p{L}\p{N}]/u', $text) ? $text : '';
    }

    /**
     * Removes markup that would be read aloud literally: markdown emphasis, bracketed stage directions, list bullets
     * and emoji.
     *
     * @param string $text
     * @return string Never empty
     */
    public function clean_for_speech(string $text): string {
        $text = strip_tags($text);
        $text = preg_replace('/(\*\*|__)(.+?)\1/u', '$2', $text);
        $text = preg_replace('/(?<![\w*])\*[^*\n]{1,40}\*(?![\w*])/u', ' ', $text);
        $text = preg_replace(
            '/[\(\[](?:[a-z]+ )?(?:laughs|smiles|sighs|pauses|chuckles|nods|grins|frowns|winks|whispers|shrugs|gasps)'
                . '[a-z ,]{0,30}[\)\]]/iu',
            ' ',
            $text
        );
        $text = str_replace(['**', '__', '#', chr(96)], '', $text);
        $text = preg_replace('/^\s*[-*•]\s+/mu', '', $text);
        $text = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        return $text !== '' ? $text : '…';
    }

    /**
     * A safe result when the reply is not JSON at all: the text as the line, no progress, not an attempt.
     *
     * @param string $text
     * @return array
     */
    private function fallback(string $text): array {
        return ['reply' => $this->say($text), 'mood' => 'neutral', 'gesture' => '', 'point' => '',
            'wayto' => '',
            'askedway' => false, 'roleway' => false, 'progress' => 0, 'attempt' => false, 'met' => [], 'hint' => '',
            'help' => '',
            'lost' => '', 'asked' => '', 'answer' => '', 'stuck' => false, 'closing' => '', 'read' => false];
    }
}
