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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use vrroomcharacter_ai\local\conversation_manager;

/**
 * Web service: say something to an AI character and get its answer.
 *
 * The conversation must be the caller's own; its activity's context is checked, and its attempt must still be the
 * caller's, in progress, in that activity.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class say extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'conversationid' => new external_value(PARAM_INT, 'The conversation'),
            'text' => new external_value(PARAM_TEXT, 'What the student says, at most 1000 characters'),
            'interrupted' => new external_value(
                PARAM_INT,
                'How many characters of the character\'s last line had been spoken when the student cut in; -1 if not',
                VALUE_DEFAULT,
                -1
            ),
            // Raw, then cleaned and cut by local\places: a room name with an odd character must not refuse the turn.
            'places' => new external_multiple_structure(
                new external_single_structure([
                    'id' => new external_value(PARAM_RAW, 'The id of a zone, a thing or a character of the scene'),
                    'name' => new external_value(PARAM_RAW, 'Its name, at most 60 characters used'),
                    'words' => new external_value(
                        PARAM_RAW,
                        'Where it is from where the student stands, at most 120 characters used',
                        VALUE_DEFAULT,
                        ''
                    ),
                ]),
                'The places the character may give directions to in this turn, most useful first; the first 40 are read',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * One turn.
     *
     * @param int $conversationid
     * @param string $text
     * @param int $interrupted
     * @param array $places
     * @return array
     */
    public static function execute(int $conversationid, string $text, int $interrupted = -1, array $places = []): array {
        [
            'conversationid' => $conversationid,
            'text' => $text,
            'interrupted' => $interrupted,
            'places' => $places,
        ] = self::validate_parameters(
            self::execute_parameters(),
            compact('conversationid', 'text', 'interrupted', 'places')
        );
        if (\core_text::strlen($text) > conversation_manager::MAX_TEXT) {
            throw new \invalid_parameter_exception('text');
        }
        [$conv, $cm, $context] = conversation_manager::own_conversation($conversationid);
        self::validate_context($context);
        [$attempt, , $card] = conversation_manager::require_can_continue($conv, $cm);
        return conversation_manager::say($conv, $attempt, $card, $text, $interrupted, $places);
    }

    /**
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return start::turn_structure();
    }
}
