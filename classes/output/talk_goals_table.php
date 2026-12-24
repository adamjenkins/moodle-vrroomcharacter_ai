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

/**
 * The goals of one talk, with the student's words that met them; in the list's own order until a column is chosen.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class talk_goals_table extends \core_table\flexible_table {
    /** @var \stdClass[] goal_report::of_conversation() */
    private array $goals;

    /**
     * Sets up the table.
     *
     * @param \moodle_url $url The page
     * @param \stdClass[] $goals goal_report::of_conversation()
     */
    public function __construct(\moodle_url $url, array $goals) {
        parent::__construct('vrroomcharacter_ai-talkgoals');
        $this->goals = $goals;
        $columns = [
            'goal' => get_string('goalreport_goal', 'vrroomcharacter_ai'),
            'state' => get_string('status', 'vrroomcharacter_ai'),
            'quote' => get_string('transcriptgoals_words', 'vrroomcharacter_ai'),
            'hints' => get_string('goalreport_hints', 'vrroomcharacter_ai'),
        ];
        $this->define_columns(array_keys($columns));
        $this->define_headers(array_values($columns));
        $this->define_header_column('goal');
        $this->sortable(true);
        $this->collapsible(false);
        $this->define_baseurl($url);
        $this->set_attribute('class', 'vrroomcharacter_ai-goals');
    }

    /**
     * The table as HTML.
     *
     * @return string
     */
    public function html(): string {
        ob_start();
        // All rows are on one page: without this, empty rows would fill it up.
        $this->pagesize = count($this->goals);
        $this->setup();
        foreach ($this->sorted($this->get_sort_columns()) as $goal) {
            $this->add_data_keyed($this->format_row($goal));
        }
        $this->finish_output();
        return (string)ob_get_clean();
    }

    /**
     * The goals in the order the teacher chose.
     *
     * @param int[] $sort Column => SORT_ASC or SORT_DESC, the first one first
     * @return \stdClass[]
     */
    public function sorted(array $sort): array {
        $goals = array_values($this->goals);
        foreach (array_reverse($sort, true) as $column => $direction) {
            $values = array_map(fn($goal) => match ($column) {
                'goal' => $goal->goaltext,
                'state' => self::state($goal),
                'quote' => (string)$goal->quote,
                default => self::hints($goal),
            }, $goals);
            \core_collator::asort($values, $column === 'hints' ? \core_collator::SORT_NUMERIC : \core_collator::SORT_STRING);
            $order = array_keys($values);
            $goals = array_map(fn($at) => $goals[$at], (int)$direction === SORT_DESC ? array_reverse($order) : $order);
        }
        return $goals;
    }

    /**
     * Whether it is met, in words.
     *
     * @param \stdClass $goal
     * @return string
     */
    private static function state(\stdClass $goal): string {
        // Words found good may wait for their tick: only so many goals are ticked in a turn.
        $state = match (true) {
            $goal->timemet !== null => 'met',
            // Before "waiting", as the goal report counts it: the talk had gone on without it when the words came.
            $goal->timepassed !== null => 'passed',
            $goal->timeclaimed !== null => 'waiting',
            default => 'open',
        };
        return get_string('transcriptgoals_' . $state, 'vrroomcharacter_ai');
    }

    /**
     * The goal, and whether it is optional.
     *
     * @param \stdClass $goal
     * @return string
     */
    public function col_goal($goal): string {
        return s($goal->goaltext) . ($goal->optional ? ' ' . \html_writer::span(
            get_string('goalreport_optional', 'vrroomcharacter_ai'),
            'badge bg-secondary text-dark'
        ) : '');
    }

    /**
     * Whether it is met.
     *
     * @param \stdClass $goal
     * @return string
     */
    public function col_state($goal): string {
        return s(self::state($goal));
    }

    /**
     * The student's words that met it.
     *
     * @param \stdClass $goal
     * @return string
     */
    public function col_quote($goal): string {
        return s((string)$goal->quote);
    }

    /**
     * How often the student had its hint.
     *
     * @param \stdClass $goal
     * @return string
     */
    public function col_hints($goal): string {
        return (string)self::hints($goal);
    }

    /**
     * The hints on the screen, and those the character said because the student pressed Hint.
     *
     * @param \stdClass $goal
     * @return int
     */
    private static function hints(\stdClass $goal): int {
        return (int)$goal->hints + (int)($goal->asked ?? 0);
    }
}
