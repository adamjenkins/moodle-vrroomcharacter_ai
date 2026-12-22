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
    /**
     * Parses the AI's text.
     *
     * @param string $text Raw text returned by the AI
     * @param string[] $placeids The ids of the places listed in this turn's prompt, in its order (their codes are p1,
     *     p2...): the only ones it may point at
     * @return array {reply: string, mood: string, gesture: string, point: string, wayto: string, askedway: bool,
     *     toldway: bool, progress: int, attempt: bool}. The gesture is "point" when there is a point, and only then.
     *     wayto: what the student's turn asked where to find, else ''; askedway: whether it asked that; toldway: whether
     *     the character told it, from the list or from its role (an empty or odd "found" says nothing).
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
            if (preg_match('/"reply"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s', $text, $m)) {
                return $this->fallback(stripcslashes($m[1]));
            }
            return $this->fallback($text);
        }

        $progress = is_numeric($data['progress'] ?? null) ? (int)round((float)$data['progress']) : 0;
        $attempt = $data['attempt'] ?? false;
        $code = is_string($data['point'] ?? null) ? strtolower(trim($data['point'])) : '';
        $point = preg_match('/^p([1-9][0-9]?)$/', $code, $m) ? (string)(array_values($placeids)[$m[1] - 1] ?? '') : '';
        $wayto = is_string($data['wayto'] ?? null) ? trim($data['wayto']) : '';
        $found = is_scalar($data['found'] ?? null) ? strtolower(trim((string)$data['found'])) : '';
        // The model is not strict about its own fields: a "role" or "unknown" also says the student asked where something is.
        $asked = $wayto !== '' || in_array($found, ['role', 'unknown'], true);
        return [
            'reply' => $this->clean_for_speech(is_scalar($data['reply'] ?? null) ? (string)$data['reply'] : ''),
            'mood' => $this->pick($data['mood'] ?? '', prompt_builder::MOODS, 'neutral'),
            'gesture' => $point !== '' ? 'point' : $this->pick($data['gesture'] ?? '', prompt_builder::GESTURES, ''),
            'point' => $point,
            'wayto' => $wayto,
            'askedway' => $asked,
            'toldway' => $point !== '' || $found === 'role',
            'progress' => max(-1, min(1, $progress)),
            'attempt' => $attempt === true || $attempt === 1 || $attempt === 'true',
        ];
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
        return ['reply' => $this->clean_for_speech($text), 'mood' => 'neutral', 'gesture' => '', 'point' => '',
            'wayto' => '',
            'askedway' => false, 'toldway' => false, 'progress' => 0, 'attempt' => false];
    }
}
