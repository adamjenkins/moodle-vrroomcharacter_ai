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

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_vrroom\local\attempt\attempt_manager;
use mod_vrroom\local\instance_manager;
use mod_vrroom\local\launch\scene_formatter;
use vrroomcharacter_ai\local\character_settings;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\rate_limiter;
use vrroomcharacter_ai\local\speech\chunker;
use vrroomcharacter_ai\local\speech\server;
use vrroomcharacter_ai\local\speech\store;

/**
 * Web service: read one part of a line of a character's script, or of what a rule has a character call out, aloud with the
 * site's speech server.
 *
 * The browser names a line, or a rule and its action, never the words: only what is stored in the room can be read, so the
 * service is no open text-to-speech endpoint; each user's calls are rate limited, together with those of a talk with the AI.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class read extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'VR room course module id'),
            'attemptid' => new external_value(PARAM_INT, 'The caller\'s attempt in progress; 0 in a teacher\'s preview'),
            'characterid' => new external_value(PARAM_ALPHANUMEXT, 'The character\'s id in the scene', VALUE_DEFAULT, ''),
            'line' => new external_value(PARAM_ALPHANUMEXT, 'The id of the line in the character\'s dialogue', VALUE_DEFAULT, ''),
            'chunk' => new external_value(PARAM_INT, 'Which sentence chunk of the line', VALUE_DEFAULT, 0),
            'glitch' => new external_value(PARAM_BOOL, 'The line as it comes through wrong the first time', VALUE_DEFAULT, false),
            'rule' => new external_value(PARAM_ALPHANUMEXT, 'In place of a line: the id of a rule', VALUE_DEFAULT, ''),
            'action' => new external_value(PARAM_INT, 'The place of its say action among the rule\'s actions', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Reads a chunk.
     *
     * @param int $cmid
     * @param int $attemptid
     * @param string $characterid
     * @param string $line
     * @param int $chunk
     * @param bool $glitch
     * @param string $rule
     * @param int $action
     * @return array
     */
    public static function execute(
        int $cmid,
        int $attemptid,
        string $characterid = '',
        string $line = '',
        int $chunk = 0,
        bool $glitch = false,
        string $rule = '',
        int $action = 0
    ): array {
        global $USER;
        [
            'cmid' => $cmid, 'attemptid' => $attemptid, 'characterid' => $characterid, 'line' => $line, 'chunk' => $chunk,
            'glitch' => $glitch, 'rule' => $rule, 'action' => $action,
        ] = self::validate_parameters(
            self::execute_parameters(),
            compact('cmid', 'attemptid', 'characterid', 'line', 'chunk', 'glitch', 'rule', 'action')
        );
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'vrroom');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/vrroom:view', $context);
        if (!conversation_manager::site_enabled() || empty(get_config('vrroomcharacter_ai', 'readscript'))) {
            throw new \moodle_exception('error:disabled', 'vrroomcharacter_ai');
        }
        if (!server::can_speak()) {
            throw new \moodle_exception('error:speechnotconfigured', 'vrroomcharacter_ai');
        }
        $attempt = null;
        if ($attemptid === 0) {
            require_capability('mod/vrroom:manage', $context);
        } else {
            [$attempt, , $attemptcm] = attempt_manager::require_own_open_attempt($attemptid, (int)$USER->id);
            if ((int)$attemptcm->id !== (int)$cm->id) {
                throw new \moodle_exception('errornotyourattempt', 'mod_vrroom');
            }
        }
        [$character, $words, $wrong] = $rule !== '' ? self::called((int)$cm->instance, $attempt, $rule, $action)
            : self::line((int)$cm->instance, $context, $characterid, $line, $glitch);
        if (str_contains((string)$words, '{time:')) {
            // The room's clock runs in the browser only.
            throw new \invalid_parameter_exception('line');
        }
        $chunks = chunker::parts(html_entity_decode(strip_tags((string)$words), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($chunk < 0 || $chunk >= count($chunks)) {
            throw new \invalid_parameter_exception('chunk');
        }
        rate_limiter::check('speak', (int)$USER->id);
        $card = character_settings::voice_card($character, conversation_manager::characters((int)$cm->instance));
        $voice = server::voice_of($card);
        if (($wrong['kind'] ?? '') === 'language') {
            $voice = server::voice_for($voice, (string)($wrong['lang'] ?? ''));
        }
        $lift = server::lift_of($card);
        $audio = store::speak($chunks[$chunk]['text'], $voice, conversation_manager::language($card)[0], $lift);
        return [
            'text' => $chunks[$chunk]['text'],
            'pause' => $chunks[$chunk]['pause'],
            'lift' => $lift,
            'count' => count($chunks),
            'mimetype' => $audio['mimetype'],
            'audio' => base64_encode($audio['audio']),
        ];
    }

    /**
     * A line of a character's dialogue as the room shows it to this student.
     *
     * @param int $vrroomid
     * @param \context $context
     * @param string $characterid
     * @param string $line
     * @param bool $glitch As it comes through wrong
     * @return array [the character as stored, the words, the glitch or []]
     */
    private static function line(int $vrroomid, \context $context, string $characterid, string $line, bool $glitch): array {
        $character = conversation_manager::find_character($vrroomid, $characterid);
        if (!isset($character['dialogue']['lines'][$line])) {
            throw new \invalid_parameter_exception('line');
        }
        $shown = scene_formatter::prepare_characters([$character], $context)[0]['dialogue']['lines'][$line];
        $wrong = $glitch && is_array($shown['glitch'] ?? null) ? $shown['glitch'] : [];
        // Said too fast, the words run together on the screen only: the line itself is spoken, and the browser plays it fast.
        $words = $wrong && ($wrong['kind'] ?? '') !== 'fast' ? $wrong['text'] ?? '' : $shown['text'] ?? '';
        return [$character, $words, $wrong];
    }

    /**
     * What a rule of the attempt's story has a character call out.
     *
     * @param int $vrroomid
     * @param \stdClass|null $attempt Null in a preview: the story as it is now
     * @param string $rule
     * @param int $action
     * @return array As line()
     */
    private static function called(int $vrroomid, ?\stdClass $attempt, string $rule, int $action): array {
        $graph = instance_manager::get_graph($vrroomid, $attempt ? (int)$attempt->graphversion : null);
        $found = array_values(array_filter($graph['rules'] ?? [], fn($one) => (string)($one['id'] ?? '') === $rule));
        $say = $found[0]['actions'][$action] ?? [];
        $character = conversation_manager::find_character($vrroomid, (string)($say['character'] ?? ''));
        if (($say['do'] ?? '') !== 'say' || !$character) {
            throw new \invalid_parameter_exception('rule');
        }
        return [$character, $say['text'] ?? '', []];
    }

    /**
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return speak::execute_returns();
    }
}
