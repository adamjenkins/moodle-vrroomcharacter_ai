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
 * Web service: start a conversation with an AI character of a VR room.
 *
 * Every id is bound to the activity whose context is checked: the attempt is the caller's own, in progress and in this
 * activity (0: a teacher's preview, which records nothing), and the character is an AI character of its scenes.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class start extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'VR room course module id'),
            'attemptid' => new external_value(PARAM_INT, 'The caller\'s attempt in progress; 0 in a teacher\'s preview'),
            'characterid' => new external_value(PARAM_ALPHANUMEXT, 'The character\'s id in the scene'),
            'opening' => new external_value(
                PARAM_ALPHANUMEXT,
                'The id of the line its script opens with now, as the page sees it: the server\'s record of the attempt decides',
                VALUE_DEFAULT,
                ''
            ),
            'asksagain' => new external_value(
                PARAM_BOOL,
                'Whether the page asks again when that record is behind it (error:storybehind); else the server\'s talk begins',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Starts a conversation.
     *
     * @param int $cmid
     * @param int $attemptid
     * @param string $characterid
     * @param string $opening
     * @param bool $asksagain
     * @return array
     */
    public static function execute(
        int $cmid,
        int $attemptid,
        string $characterid,
        string $opening = '',
        bool $asksagain = false
    ): array {
        [
            'cmid' => $cmid,
            'attemptid' => $attemptid,
            'characterid' => $characterid,
            'opening' => $opening,
            'asksagain' => $asksagain,
        ] = self::validate_parameters(
            self::execute_parameters(),
            compact('cmid', 'attemptid', 'characterid', 'opening', 'asksagain')
        );
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'vrroom');
        self::validate_context(\context_module::instance($cm->id));

        [$attempt, $character, $card] = conversation_manager::require_can_start($cm, $attemptid, $characterid);
        [$conv, $turn] = conversation_manager::start($cm, $attempt, $character, $card, $opening, $asksagain);
        return ['conversationid' => (int)$conv->id, 'turn' => $turn];
    }

    /**
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'conversationid' => new external_value(PARAM_INT, 'The conversation (negative in a preview)'),
            'turn' => self::turn_structure(),
        ]);
    }

    /**
     * One turn of the character, also returned by say.
     *
     * @return external_single_structure
     */
    public static function turn_structure(): external_single_structure {
        return new external_single_structure([
            'text' => new external_value(PARAM_TEXT, 'What the character says, plain text'),
            'mood' => new external_value(PARAM_ALPHA, 'A hint for the face'),
            'gesture' => new external_value(PARAM_ALPHA, 'A gesture, or empty'),
            'point' => new external_value(
                PARAM_ALPHANUMEXT,
                'With the gesture "point": the id of the place it points at, one of those sent with the turn; else empty'
            ),
            'progress' => new external_value(PARAM_FLOAT, 'Progress towards the goal, 0..1'),
            'done' => new external_value(PARAM_ALPHA, 'goal or effort when the server closed the conversation, else empty'),
            'listen' => new external_value(PARAM_BOOL, 'Whether the character takes another line'),
            'glitch' => new external_single_structure([
                'kind' => new external_value(PARAM_ALPHA, 'garbled, fast, language or static'),
                // Raw: garbled on purpose, with signs PARAM_TEXT would take away; the page shows it as text, never as HTML.
                'text' => new external_value(PARAM_RAW, 'What to show first in place of the text; plain text, not HTML'),
                // Raw: PARAM_LANG gives nothing for a language that is not installed here; from the plugin or the room's author.
                'lang' => new external_value(PARAM_RAW, 'The language of the glitch text, a BCP 47 tag, or empty'),
            ], 'A glitch to show in front of the text until the student asks for a repeat', VALUE_OPTIONAL),
            'counted' => new external_value(
                PARAM_ALPHANUMEXT,
                'The communication strategy counted for the student\'s line, when one was',
                VALUE_OPTIONAL
            ),
            'goals' => new external_single_structure([
                'met' => new external_value(PARAM_INT, 'Goals ticked'),
                'total' => new external_value(PARAM_INT, 'All goals, the optional ones too'),
            ], 'How far the student is with the list of goals, for a character that has one', VALUE_OPTIONAL),
            // Raw: "<" and "&" are words of a hint too; the page shows it as text, never as HTML.
            'hint' => new external_value(PARAM_RAW, 'A hint outside the role play; plain text, not HTML', VALUE_OPTIONAL),
            'over' => new external_value(PARAM_BOOL, 'The talk ends here with goals still open', VALUE_OPTIONAL),
            'lost' => self::lost_structure(),
        ]);
    }

    /**
     * The words of the student's line that nobody heard, also returned by repair.
     *
     * @return external_multiple_structure
     */
    public static function lost_structure(): external_multiple_structure {
        return new external_multiple_structure(
            // Raw: the student's own words as they said them; the page shows them as text, never as HTML.
            new external_value(PARAM_RAW, 'A word or phrase, plain text, not HTML'),
            'The words of the student\'s line that nobody heard, for they have lost them, in the line\'s order',
            VALUE_OPTIONAL
        );
    }
}
