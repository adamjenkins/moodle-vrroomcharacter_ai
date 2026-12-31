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

/**
 * Web service: the student answers a glitch the room showed in front of the character's latest line. The room shows the
 * line itself at once; the server decides whether the student asked for a repeat, and counts the strategy.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class repair extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'conversationid' => new external_value(PARAM_INT, 'The conversation'),
            // Raw: a student may write "<" in a sentence. It is compared with phrases and never stored; the words of it that
            // are lost go back to the same student, and the page shows them as text.
            'text' => new external_value(
                PARAM_RAW,
                'What the student said, or empty for the room\'s own button',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Answers a glitch.
     *
     * @param int $conversationid
     * @param string $text
     * @return array
     */
    public static function execute(int $conversationid, string $text = ''): array {
        ['conversationid' => $conversationid, 'text' => $text] = self::validate_parameters(
            self::execute_parameters(),
            compact('conversationid', 'text')
        );
        [$conv, $cm, $context] = conversation_manager::own_conversation($conversationid);
        self::validate_context($context);
        [$attempt, , $card] = conversation_manager::require_can_continue($conv, $cm);
        return conversation_manager::repair($conv, $attempt, $text, $card);
    }

    /**
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'repair' => new external_value(PARAM_BOOL, 'Whether the student asked for a repeat; false: they said something else'),
            'counted' => new external_value(PARAM_ALPHANUMEXT, 'The communication strategy counted for it, or empty'),
            'lost' => start::lost_structure(),
        ]);
    }
}
