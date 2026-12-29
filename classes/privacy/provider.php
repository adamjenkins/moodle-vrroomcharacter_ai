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

namespace vrroomcharacter_ai\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\transform;
use core_privacy\local\request\writer;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\goals;

/**
 * Privacy provider: students' conversations with AI characters, kept per VR room attempt. mod_vrroom finds the users
 * and contexts through its attempts and asks this sub-plugin to export and delete its rows of them
 * (\mod_vrroom\privacy\vrroomcharacter_provider, as mod_assign's sub-plugins). What a student says also goes to the
 * site's AI provider (core_ai keeps its own records) and, when speech is on, their voice to the speech server.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \mod_vrroom\privacy\vrroomcharacter_provider {
    /**
     * What is stored and sent.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('vrroomcharacter_ai_conv', [
            'vrroomid' => 'privacy:metadata:conv:vrroomid',
            'attemptid' => 'privacy:metadata:conv:attemptid',
            'userid' => 'privacy:metadata:conv:userid',
            'characterid' => 'privacy:metadata:conv:characterid',
            'status' => 'privacy:metadata:conv:status',
            'opening' => 'privacy:metadata:conv:opening',
            'progress' => 'privacy:metadata:conv:progress',
            'steps' => 'privacy:metadata:conv:steps',
            'turns' => 'privacy:metadata:conv:turns',
            'attempts' => 'privacy:metadata:conv:attempts',
            'idle' => 'privacy:metadata:conv:idle',
            'fallback' => 'privacy:metadata:conv:fallback',
            'waitsince' => 'privacy:metadata:conv:waitsince',
            'waitasked' => 'privacy:metadata:conv:waitasked',
            'timecreated' => 'privacy:metadata:conv:timecreated',
            'timemodified' => 'privacy:metadata:conv:timemodified',
        ], 'privacy:metadata:conv');
        $collection->add_database_table('vrroomcharacter_ai_turn', [
            'speaker' => 'privacy:metadata:turn:speaker',
            'text' => 'privacy:metadata:turn:text',
            'said' => 'privacy:metadata:turn:said',
            'lost' => 'privacy:metadata:turn:lost',
            'progress' => 'privacy:metadata:turn:progress',
            'attempt' => 'privacy:metadata:turn:attempt',
            'mood' => 'privacy:metadata:turn:mood',
            'spokenchars' => 'privacy:metadata:turn:spokenchars',
            'signs' => 'privacy:metadata:turn:signs',
            'strategy' => 'privacy:metadata:turn:strategy',
            'glitch' => 'privacy:metadata:turn:glitch',
            'timecreated' => 'privacy:metadata:turn:timecreated',
        ], 'privacy:metadata:turn');
        $collection->add_database_table('vrroomcharacter_ai_goal', [
            'vrroomid' => 'privacy:metadata:goal:vrroomid',
            'attemptid' => 'privacy:metadata:goal:attemptid',
            'userid' => 'privacy:metadata:goal:userid',
            'characterid' => 'privacy:metadata:goal:characterid',
            'talk' => 'privacy:metadata:goal:talk',
            'goalid' => 'privacy:metadata:goal:goalid',
            'goaltext' => 'privacy:metadata:goal:goaltext',
            'optional' => 'privacy:metadata:goal:optional',
            'quote' => 'privacy:metadata:goal:quote',
            'turnid' => 'privacy:metadata:goal:turnid',
            'timeclaimed' => 'privacy:metadata:goal:timeclaimed',
            'timemet' => 'privacy:metadata:goal:timemet',
            'turns' => 'privacy:metadata:goal:turns',
            'hints' => 'privacy:metadata:goal:hints',
            'again' => 'privacy:metadata:goal:again',
            'tries' => 'privacy:metadata:goal:tries',
            'leads' => 'privacy:metadata:goal:leads',
            'asked' => 'privacy:metadata:goal:asked',
            'timepassed' => 'privacy:metadata:goal:timepassed',
            'timecreated' => 'privacy:metadata:goal:timecreated',
        ], 'privacy:metadata:goal');
        $collection->add_subsystem_link('core_ai', [], 'privacy:metadata:core_ai');
        $collection->add_external_location_link('speechserver', [
            'text' => 'privacy:metadata:speechserver:text',
            'audio' => 'privacy:metadata:speechserver:audio',
        ], 'privacy:metadata:speechserver');
        return $collection;
    }

    /**
     * Exports an attempt's conversations, one folder each below the attempt's subcontext, and the goals of its talks.
     *
     * @param \context_module $context
     * @param \stdClass $attempt
     * @param array $subcontext
     * @return void
     */
    public static function export_attempt_data(\context_module $context, \stdClass $attempt, array $subcontext): void {
        global $DB;
        $convs = $DB->get_records(
            conversation_manager::CONVS,
            ['attemptid' => $attempt->id, 'userid' => $attempt->userid],
            'id ASC'
        );
        foreach ($convs as $conv) {
            $lines = [];
            foreach (conversation_manager::turns($conv) as $turn) {
                $lines[] = [
                    'speaker' => $turn->speaker,
                    'text' => $turn->text,
                    'said' => $turn->said,
                    'lost' => $turn->lost,
                    'progress' => $turn->progress,
                    'attempt' => $turn->attempt === null ? null : transform::yesno($turn->attempt),
                    'mood' => $turn->mood,
                    'spokenchars' => $turn->spokenchars,
                    'signs' => $turn->signs,
                    'strategy' => $turn->strategy,
                    'glitch' => $turn->glitch,
                    'time' => transform::datetime($turn->timecreated),
                ];
            }
            writer::with_context($context)->export_data(
                array_merge($subcontext, [get_string('privacy:conversations', 'vrroomcharacter_ai'), $conv->id]),
                (object)[
                    'character' => $conv->characterid,
                    'status' => $conv->status,
                    'opening' => $conv->opening,
                    'progress' => $conv->progress,
                    'steps' => $conv->steps,
                    'turns' => $conv->turns,
                    'attempts' => $conv->attempts,
                    'idle' => $conv->idle,
                    'fallback' => $conv->fallback,
                    'waitsince' => $conv->waitsince ? transform::datetime($conv->waitsince) : null,
                    'waitasked' => $conv->waitasked ? transform::datetime($conv->waitasked) : null,
                    'timecreated' => transform::datetime($conv->timecreated),
                    'timemodified' => transform::datetime($conv->timemodified),
                    'lines' => $lines,
                ]
            );
        }

        $time = fn($value) => $value === null ? null : transform::datetime($value);
        $met = [];
        $where = ['attemptid' => $attempt->id, 'userid' => $attempt->userid];
        foreach ($DB->get_records(goals::TABLE, $where, 'id ASC') as $goal) {
            $met[] = [
                'character' => $goal->characterid,
                'talk' => $goal->talk,
                'goalid' => $goal->goalid,
                'goal' => $goal->goaltext,
                'optional' => transform::yesno($goal->optional),
                'quote' => $goal->quote,
                'line' => $goal->turnid,
                'timeclaimed' => $time($goal->timeclaimed),
                'timemet' => $time($goal->timemet),
                'turns' => $goal->turns,
                'hints' => $goal->hints,
                'again' => transform::yesno($goal->again),
                'tries' => $goal->tries,
                'leads' => $goal->leads,
                'asked' => $goal->asked,
                'timepassed' => $time($goal->timepassed),
                'timecreated' => $time($goal->timecreated),
            ];
        }
        if ($met) {
            writer::with_context($context)->export_data(
                array_merge($subcontext, [get_string('privacy:goals', 'vrroomcharacter_ai')]),
                (object)['goals' => $met]
            );
        }
    }

    /**
     * Deletes the conversations and the goals of these attempts (also called whenever mod_vrroom deletes attempts).
     *
     * @param int[] $attemptids
     * @return void
     */
    public static function delete_attempts_data(array $attemptids): void {
        global $DB;
        $attemptids = array_values(array_filter(array_map('intval', $attemptids)));
        foreach (array_chunk($attemptids, 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            conversation_manager::delete_where("attemptid $in", $params);
            $DB->delete_records_select(goals::TABLE, "attemptid $in", $params);
        }
    }
}
