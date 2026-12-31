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
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\rate_limiter;
use vrroomcharacter_ai\local\speech\chunker;
use vrroomcharacter_ai\local\speech\server;
use vrroomcharacter_ai\local\speech\turnstile;

/**
 * Web service: speak one part of an AI character's latest line with the site's speech server (adapted from
 * mod_talkwithai's speak service).
 *
 * Only a line the character actually said in the caller's own conversation can be spoken, so the service is not an
 * open text-to-speech endpoint; each user's calls are rate limited.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class speak extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'conversationid' => new external_value(PARAM_INT, 'The conversation'),
            'chunk' => new external_value(PARAM_INT, 'Which sentence chunk of the latest line', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Speaks a chunk.
     *
     * @param int $conversationid
     * @param int $chunk
     * @return array
     */
    public static function execute(int $conversationid, int $chunk = 0): array {
        global $USER;
        ['conversationid' => $conversationid, 'chunk' => $chunk] = self::validate_parameters(
            self::execute_parameters(),
            compact('conversationid', 'chunk')
        );
        [$conv, $cm, $context] = conversation_manager::own_conversation($conversationid);
        self::validate_context($context);
        [, , $card] = conversation_manager::require_can_continue($conv, $cm);
        if (!server::can_speak()) {
            throw new \moodle_exception('error:speechnotconfigured', 'vrroomcharacter_ai');
        }
        $line = conversation_manager::latest_line($conv);
        if (!$line) {
            throw new \moodle_exception('error:noconversation', 'vrroomcharacter_ai');
        }
        $chunks = chunker::parts((string)$line->text);
        if ($chunk < 0 || $chunk >= count($chunks)) {
            throw new \invalid_parameter_exception('chunk');
        }
        rate_limiter::check('speak', (int)$USER->id);
        // The speech server may be busy: nothing else this student's page asks waits for it.
        \core\session\manager::write_close();
        $lift = server::lift_of($card);
        $audio = server::aged(
            turnstile::pass(fn() => server::synthesise(
                $chunks[$chunk]['text'],
                server::voice_saying(
                    server::voice_in(server::voice_of($card), conversation_manager::language($card)[0]),
                    $chunks[$chunk]['text'],
                    (string)$line->text
                ),
                '',
                server::NOW
            )),
            $lift
        );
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
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'text' => new external_value(PARAM_TEXT, 'The text of this chunk'),
            'pause' => new external_value(PARAM_BOOL, 'Whether a short silence comes before it: a noise hid a word there'),
            'lift' => new external_value(PARAM_FLOAT, 'How much higher than made, and so quicker, the voice was set (voice age)'),
            'count' => new external_value(PARAM_INT, 'How many chunks the line has'),
            // Raw: "audio/..." as the speech server names it; the types for short words drop its signs. Never from the browser.
            'mimetype' => new external_value(PARAM_RAW, 'Audio MIME type'),
            // Raw: made by base64_encode() just before. PARAM_BASE64 wants lines of 64 characters.
            'audio' => new external_value(PARAM_RAW, 'Base64-encoded audio'),
        ]);
    }
}
