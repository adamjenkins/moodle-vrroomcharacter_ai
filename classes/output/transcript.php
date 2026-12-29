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

namespace vrroomcharacter_ai\output;

use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\lostwords;
use vrroomcharacter_ai\local\understanding;

/**
 * One conversation as a teacher reads it: who, how it went, the goals of the talk and every line.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class transcript implements \core\output\renderable, \core\output\templatable {
    /**
     * A conversation that the page has checked the teacher may see.
     *
     * @param \stdClass $conv
     * @param \stdClass $user The student
     * @param string $character The character's name, escaped
     * @param string $goals The table of the talk's goals, as HTML; '' for none
     */
    public function __construct(
        /** @var \stdClass The conversation. */
        private \stdClass $conv,
        /** @var \stdClass The student. */
        private \stdClass $user,
        /** @var string The character's name, escaped. */
        private string $character,
        /** @var string The table of the talk's goals, as HTML. */
        private string $goals = ''
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $student = fullname($this->user);
        return [
            'heading' => get_string('transcriptof', 'vrroomcharacter_ai', (object)[
                'user' => s($student),
                'character' => $this->character,
            ]),
            'summary' => get_string('transcriptsummary', 'vrroomcharacter_ai', (object)[
                'status' => get_string('status_' . $this->conv->status, 'vrroomcharacter_ai'),
                'progress' => (int)$this->conv->progress,
                'steps' => (int)$this->conv->steps,
                'turns' => (int)$this->conv->turns,
                'attempts' => (int)$this->conv->attempts,
            ]),
            'goals' => $this->goals,
            'student' => $student,
            'character' => $this->character,
            'lines' => array_values(array_map(fn($turn) => self::line($turn), conversation_manager::turns($this->conv))),
        ];
    }

    /**
     * One line.
     *
     * @param \stdClass $turn
     * @return array
     */
    private static function line(\stdClass $turn): array {
        $isstudent = $turn->speaker === 'student';
        $notes = [];
        if ($isstudent && understanding::checked($turn)) {
            $signs = array_map(fn($sign) => get_string('sign_' . $sign, 'vrroomcharacter_ai'), explode(',', $turn->signs));
            $notes[] = get_string('checked', 'vrroomcharacter_ai', implode(', ', $signs));
        }
        if ((string)$turn->strategy !== '') {
            $notes[] = get_string('strategy_' . $turn->strategy, 'vrroomcharacter_ai');
        }
        // The whole line as it was said, with the words marked that the character did not hear.
        $places = $isstudent ? lostwords::stored($turn->lost ?? null, (string)($turn->said ?? '')) : [];
        $parts = lostwords::parts((string)($places ? $turn->said : $turn->text), $places);
        if ($places) {
            $words = array_column(array_filter($parts, fn($part) => $part['lost']), 'text');
            $notes[] = get_string('lostwords_notheard', 'vrroomcharacter_ai', implode(', ', array_unique($words)));
        }
        return [
            'time' => userdate($turn->timecreated, get_string('strftimetime', 'langconfig')),
            'isstudent' => $isstudent,
            'parts' => $parts,
            'interrupted' => !$isstudent && $turn->spokenchars !== null
                ? get_string('interrupted', 'vrroomcharacter_ai', (int)$turn->spokenchars) : '',
            'notes' => $notes,
            'progress' => $isstudent ? sprintf('%+d', (int)$turn->progress) : '',
            'attempt' => $isstudent ? get_string($turn->attempt ? 'yes' : 'no') : '',
        ];
    }
}
