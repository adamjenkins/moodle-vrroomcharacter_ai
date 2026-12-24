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

use vrroomcharacter_ai\local\goal_report;
use vrroomcharacter_ai\local\goals;

/**
 * The teacher's report on the goals of a VR room's AI characters: one row for each goal, every column sortable. Until a column
 * is chosen the goals stand in the order of the characters' cards.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class goals_table extends \core_table\flexible_table {
    /** @var \stdClass[] goal_report::get() */
    private array $records;
    /** @var array[] Characters by id. */
    private array $characters;

    /**
     * Sets up the table.
     *
     * @param \cm_info $cm The VR room
     * @param \stdClass[] $records goal_report::get()
     * @param array[] $characters goal_report::characters()
     */
    public function __construct(\cm_info $cm, array $records, array $characters) {
        parent::__construct('vrroomcharacter_ai-goals-' . $cm->id);
        $this->records = $records;
        $this->characters = $characters;
        $str = fn(string $id) => get_string($id, 'vrroomcharacter_ai');
        $columns = ['goal' => $str('goalreport_goal'), 'charactername' => $str('character')];
        // Most characters have one list; only those with a list for an opening of its own need this.
        if (array_filter($records, fn($record) => $record->talk !== goals::EVERY)) {
            $columns['talk'] = $str('goalreport_talk');
        }
        $columns += [
            'problem' => $str('goalreport_problem'),
            'students' => $str('goalreport_students'),
            'talks' => $str('goalreport_talks'),
            'met' => $str('goalreport_met'),
            'passed' => $str('goalreport_passed'),
            'averageturns' => $str('goalreport_averageturns'),
            'hinted' => $str('goalreport_hinted'),
            'hints' => $str('goalreport_hints'),
        ];
        $this->define_columns(array_keys($columns));
        $this->define_headers(array_values($columns));
        $this->define_header_column('goal');
        $this->sortable(true);
        $this->collapsible(false);
        $this->define_baseurl(new \moodle_url('/mod/vrroom/character/ai/goalreport.php', ['id' => $cm->id]));
    }

    /**
     * Prints the table.
     *
     * @return void
     */
    public function out(): void {
        // All rows are on one page: without this, empty rows would fill it up.
        $this->pagesize = count($this->records);
        $this->setup();
        foreach ($this->sorted($this->get_sort_columns()) as $record) {
            $this->add_data_keyed($this->format_row($record));
        }
        $this->finish_output();
    }

    /**
     * The records in the order the teacher chose.
     *
     * @param int[] $sort Column => SORT_ASC or SORT_DESC, the first one first
     * @return \stdClass[]
     */
    public function sorted(array $sort): array {
        $values = [];
        foreach (array_keys($sort) as $column) {
            $values[$column] = array_map(fn($record) => $this->sort_value($record, $column), $this->records);
            if (in_array($column, ['goal', 'charactername', 'talk'])) {
                // Texts by their place in the language's own order.
                $texts = array_unique($values[$column]);
                \core_collator::asort($texts);
                $places = array_flip(array_values($texts));
                $values[$column] = array_map(fn($text) => $places[$text], $values[$column]);
            }
        }
        $order = array_keys($this->records);
        usort($order, function ($a, $b) use ($sort, $values) {
            foreach ($sort as $column => $direction) {
                $compared = $values[$column][$a] <=> $values[$column][$b];
                if ($compared) {
                    return (int)$direction === SORT_DESC ? -$compared : $compared;
                }
            }
            return $a <=> $b;
        });
        return array_map(fn($index) => $this->records[$index], $order);
    }

    /**
     * What a column is sorted by.
     *
     * @param \stdClass $record
     * @param string $column
     * @return string|int|float
     */
    private function sort_value(\stdClass $record, string $column): string|int|float {
        return match ($column) {
            'goal' => $record->goaltext,
            'charactername' => $this->character_name($record),
            'talk' => $this->opening($record),
            'problem' => count($record->problems),
            'met' => goal_report::percent($record->met, $record->students, false),
            'passed' => goal_report::percent($record->passed, $record->talks, false),
            'hinted' => goal_report::percent($record->hinted, $record->reached, false),
            'averageturns' => $record->averageturns ?? -1,
            default => $record->$column,
        };
    }

    /**
     * The character's name as the teacher wrote it.
     *
     * @param \stdClass $record
     * @return string Not escaped
     */
    private function character_name(\stdClass $record): string {
        return (string)($this->characters[$record->characterid]['name'] ?? $record->characterid);
    }

    /**
     * The line the talk opens with.
     *
     * @param \stdClass $record
     * @return string Not escaped
     */
    private function opening(\stdClass $record): string {
        if ($record->talk === goals::EVERY) {
            return get_string('goalreport_everyopening', 'vrroomcharacter_ai');
        }
        $text = $this->characters[$record->characterid]['dialogue']['lines'][$record->talk]['text'] ?? '';
        return is_string($text) && $text !== '' ? shorten_text($text, 80) : $record->talk;
    }

    /**
     * The goal, and whether it is optional or gone from the card.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_goal($record): string {
        $out = s($record->goaltext);
        foreach (['optional' => $record->optional, 'gone' => !$record->onlist] as $badge => $shown) {
            if ($shown) {
                $words = get_string('goalreport_' . $badge, 'vrroomcharacter_ai');
                $out .= ' ' . \html_writer::span($words, 'badge bg-secondary text-dark');
            }
        }
        return $out;
    }

    /**
     * The character's name.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_charactername($record): string {
        return format_string($this->character_name($record), true, ['context' => $this->get_context()]);
    }

    /**
     * The opening the list is for.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_talk($record): string {
        return s($this->opening($record));
    }

    /**
     * Whether it looks hard to reach, why, and what helps.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_problem($record): string {
        if (!$record->problems) {
            return '';
        }
        $why = [];
        foreach ($record->problems as $problem) {
            $why[] = get_string('goalreport_why_' . $problem, 'vrroomcharacter_ai');
        }
        $why[] = get_string('goalreport_advice', 'vrroomcharacter_ai');
        return \html_writer::span(get_string('goalreport_hard', 'vrroomcharacter_ai'), 'badge bg-warning text-dark')
            . \html_writer::div(implode(' ', $why), 'small');
    }

    /**
     * How many of the students met it.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_met($record): string {
        return self::share($record->met, $record->students);
    }

    /**
     * How many of the talks the character went on in without it, after helping.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_passed($record): string {
        return self::share($record->passed, $record->talks);
    }

    /**
     * The average number of the student's lines until it was met.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_averageturns($record): string {
        return $record->averageturns === null ? get_string('goalreport_none', 'vrroomcharacter_ai')
            : format_float($record->averageturns, 1);
    }

    /**
     * In how many of the talks that reached it the hint was shown.
     *
     * @param \stdClass $record
     * @return string
     */
    public function col_hinted($record): string {
        return self::share($record->hinted, $record->reached);
    }

    /**
     * "3 of 5 (60%)".
     *
     * @param int $part
     * @param int $whole
     * @return string
     */
    private static function share(int $part, int $whole): string {
        return $whole === 0 ? get_string('goalreport_none', 'vrroomcharacter_ai')
            : get_string('goalreport_share', 'vrroomcharacter_ai', (object)['part' => $part, 'whole' => $whole,
                'percent' => (int)goal_report::percent($part, $whole)]);
    }
}
