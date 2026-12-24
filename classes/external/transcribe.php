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
use vrroomcharacter_ai\local\speech\server;

/**
 * Web service: turn a student's recorded words to an AI character into text with the site's speech server (adapted
 * from mod_talkwithai's transcribe service).
 *
 * The audio goes straight to the speech server and is never stored in Moodle. Only a caller with an open
 * conversation may transcribe, and each user's calls are rate limited.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class transcribe extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'conversationid' => new external_value(PARAM_INT, 'The conversation'),
            // Raw: "audio/webm;codecs=opus" has signs other types drop. Only a known type passes (server::UPLOAD_TYPES).
            'mimetype' => new external_value(PARAM_RAW, 'Audio MIME type, e.g. audio/webm'),
            // Raw: checked by base64_decode() in its strict mode, then as a recording. PARAM_BASE64 wants lines of 64 characters.
            'audio' => new external_value(PARAM_RAW, 'Base64-encoded audio'),
        ]);
    }

    /**
     * Transcribes a recording.
     *
     * @param int $conversationid
     * @param string $mimetype
     * @param string $audio
     * @return array
     */
    public static function execute(int $conversationid, string $mimetype, string $audio): array {
        global $USER;
        ['conversationid' => $conversationid, 'mimetype' => $mimetype, 'audio' => $audio] = self::validate_parameters(
            self::execute_parameters(),
            compact('conversationid', 'mimetype', 'audio')
        );
        [$conv, $cm, $context] = conversation_manager::own_conversation($conversationid);
        self::validate_context($context);
        [, , $card] = conversation_manager::require_can_continue($conv, $cm);
        if ($conv->status !== conversation_manager::OPEN) {
            throw new \moodle_exception('error:ended', 'vrroomcharacter_ai');
        }
        if (!server::can_listen()) {
            throw new \moodle_exception('error:speechnotconfigured', 'vrroomcharacter_ai');
        }
        // Browsers report e.g. "audio/webm;codecs=opus"; the parameters do not matter here.
        $mimetype = strtolower(trim((string)strtok($mimetype, ';')));
        $bytes = base64_decode($audio, true);
        if ($bytes === false || !isset(server::UPLOAD_TYPES[$mimetype])) {
            throw new \invalid_parameter_exception('audio');
        }
        rate_limiter::check('transcribe', (int)$USER->id);
        [$lang] = conversation_manager::language($card);
        // The speech server may be busy: nothing else this student's page asks waits for it.
        \core\session\manager::write_close();
        return ['text' => server::transcribe($bytes, $mimetype, $lang)];
    }

    /**
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'text' => new external_value(PARAM_TEXT, 'What the student said'),
        ]);
    }
}
