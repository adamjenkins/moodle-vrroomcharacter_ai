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
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\rate_limiter;
use vrroomcharacter_ai\local\speech\script;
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
        $parts = $rule !== ''
            ? script::call((int)$cm->instance, $attempt ? (int)$attempt->graphversion : null, $rule, $action)
            : script::line((int)$cm->instance, $context, $characterid, $line, $glitch);
        if (!isset($parts[$chunk])) {
            throw new \invalid_parameter_exception('chunk');
        }
        rate_limiter::check('speak', (int)$USER->id);
        // The speech server may be busy: nothing else this student's page asks waits for it. (The service's readonlysession does
        // nothing on a site that has not switched read-only sessions on.)
        \core\session\manager::write_close();
        ['text' => $text, 'pause' => $pause, 'voice' => $voice, 'lift' => $lift] = $parts[$chunk];
        $audio = store::speak($text, $voice, $lift);
        return [
            'text' => $text,
            'pause' => $pause,
            'lift' => $lift,
            'count' => count($parts),
            'mimetype' => $audio['mimetype'],
            'audio' => base64_encode($audio['audio']),
        ];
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
