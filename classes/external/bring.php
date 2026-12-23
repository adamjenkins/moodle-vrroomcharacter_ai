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
 * Web service: an AI character goes on by itself, because the student pressed Hint or has been silent for a while.
 *
 * The conversation must be the caller's own, as in say.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bring extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'conversationid' => new external_value(PARAM_INT, 'The conversation'),
            'pressed' => new external_value(PARAM_BOOL, 'Whether the student pressed Hint; false after a silence'),
        ]);
    }

    /**
     * What the character says.
     *
     * @param int $conversationid
     * @param bool $pressed
     * @return array
     */
    public static function execute(int $conversationid, bool $pressed): array {
        ['conversationid' => $conversationid, 'pressed' => $pressed] = self::validate_parameters(
            self::execute_parameters(),
            compact('conversationid', 'pressed')
        );
        [$conv, $cm, $context] = conversation_manager::own_conversation($conversationid);
        self::validate_context($context);
        [$attempt, , $card] = conversation_manager::require_can_continue($conv, $cm);
        return conversation_manager::bring($conv, $attempt, $card, $pressed);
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
