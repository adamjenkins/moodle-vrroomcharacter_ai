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

namespace vrroomcharacter_ai\task;

use vrroomcharacter_ai\local\ai\waiting_room;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\speech\script;
use vrroomcharacter_ai\local\speech\server;
use vrroomcharacter_ai\local\speech\store;

/**
 * Has what the characters of one activity say made in advance, so that no student waits for the speech server. After the room or
 * its story was saved, or when a teacher asks; only what is not there yet. It gives way to people who talk with an AI character:
 * the speech server often is the AI's too, and does one thing at a time; and to a page that waits for a line.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class make_voices extends \core\task\adhoc_task {
    /** Seconds since the last word said to an AI character in which it holds back. */
    const TALK = 120;
    /** Seconds until it tries again. */
    const LATER = 60;
    /** Seconds one run takes at most; the rest is for the next. */
    const LONGEST = 600;

    /**
     * Has the voices of an activity made soon; once, however often it is saved meanwhile.
     *
     * @param int $vrroomid
     * @return void
     */
    public static function queue(int $vrroomid): void {
        \core\task\manager::queue_adhoc_task(self::for_activity($vrroomid), true);
    }

    /**
     * The task of an activity.
     *
     * @param int $vrroomid
     * @return self
     */
    private static function for_activity(int $vrroomid): self {
        $task = new self();
        $task->set_component('vrroomcharacter_ai');
        $task->set_custom_data(['vrroomid' => $vrroomid]);
        return $task;
    }

    #[\Override]
    public function get_name() {
        return get_string('task_makevoices', 'vrroomcharacter_ai');
    }

    #[\Override]
    protected function get_default_concurrency_limit(): int {
        // The speech server does one thing at a time.
        return 1;
    }

    #[\Override]
    public function execute() {
        $vrroomid = (int)$this->get_custom_data()->vrroomid;
        $cm = get_coursemodule_from_instance('vrroom', $vrroomid);
        if (!$cm || !server::reads_script()) {
            return;
        }
        $sounds = script::sounds($vrroomid, \context_module::instance($cm->id));
        $missing = array_diff_key($sounds, array_flip(store::ready(array_keys($sounds))));
        $until = time() + self::LONGEST;
        $made = 0;
        foreach ($missing as $sound) {
            if (!store::has_space()) {
                mtrace("  no space for more: $made made, " . (count($missing) - $made) . ' are made when they are said');
                return;
            }
            if (time() >= $until || self::somebody_talks() || store::somebody_waits()) {
                // Not by checking for the same task: that would find this one.
                $rest = self::for_activity($vrroomid);
                $rest->set_next_run_time(time() + self::LATER);
                \core\task\manager::queue_adhoc_task($rest);
                mtrace("  $made made, the others later");
                return;
            }
            store::speak($sound['text'], $sound['voice'], $sound['lift'], true);
            $made++;
        }
        mtrace("  $made made, " . (count($sounds) - $made) . ' were there');
    }

    /**
     * Whether somebody on this site talks with an AI character now.
     *
     * @return bool
     */
    private static function somebody_talks(): bool {
        global $DB;
        $now = time();
        return $DB->record_exists_select(
            conversation_manager::CONVS,
            'timemodified > ? AND timemodified <= ?',
            [$now - self::TALK, $now + waiting_room::APART]
        );
    }
}
