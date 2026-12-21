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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/tablelib.php');

/**
 * The teacher's list of AI conversations in a VR room: one row per conversation, every data column sortable.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class conversations_table extends \table_sql {
    /** @var \cm_info The activity. */
    private \cm_info $cm;
    /** @var string[] Character names by id. */
    private array $names;

    /**
     * Sets up the table.
     *
     * @param \cm_info $cm The VR room
     * @param string[] $names Character names by id
     * @param int|null $groupid Only this group's members; null for everyone; 0 for nobody
     */
    public function __construct(\cm_info $cm, array $names, ?int $groupid) {
        parent::__construct('vrroomcharacter_ai-conversations-' . $cm->id);
        $this->cm = $cm;
        $this->names = $names;
        // The rows' id is the conversation's; the user is in userid.
        $this->useridfield = 'userid';

        $columns = ['fullname', 'characterid', 'status', 'progress', 'turns', 'attempts', 'timecreated', 'timemodified',
            'actions'];
        $headers = [get_string('fullname'), get_string('character', 'vrroomcharacter_ai'),
            get_string('status', 'vrroomcharacter_ai'), get_string('progress', 'vrroomcharacter_ai'),
            get_string('turns', 'vrroomcharacter_ai'), get_string('realattempts', 'vrroomcharacter_ai'),
            get_string('started', 'vrroomcharacter_ai'), get_string('lastturn', 'vrroomcharacter_ai'), ''];
        $this->define_columns($columns);
        $this->define_headers($headers);
        $this->sortable(true, 'timemodified', SORT_DESC);
        $this->no_sorting('actions');
        $this->collapsible(false);
        $this->define_baseurl(new \moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]));

        $userfields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $where = 'c.vrroomid = :vrroomid AND c.attemptid > 0';
        $params = ['vrroomid' => $cm->instance];
        if ($groupid !== null) {
            $where .= ' AND c.userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :groupid)';
            $params['groupid'] = $groupid;
        }
        $this->set_sql(
            "c.id, c.userid, c.characterid, c.status, c.progress, c.steps, c.turns, c.attempts,
                c.timecreated, c.timemodified, $userfields",
            '{vrroomcharacter_ai_conv} c JOIN {user} u ON u.id = c.userid',
            $where,
            $params
        );
        $this->set_count_sql("SELECT COUNT(1) FROM {vrroomcharacter_ai_conv} c WHERE $where", $params);
    }

    /**
     * The character's name.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_characterid($row): string {
        return s($this->names[$row->characterid] ?? $row->characterid);
    }

    /**
     * The status, in words.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_status($row): string {
        return get_string('status_' . $row->status, 'vrroomcharacter_ai');
    }

    /**
     * Progress of the goal's steps.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_progress($row): string {
        return get_string('progressof', 'vrroomcharacter_ai', (object)['progress' => (int)$row->progress,
            'steps' => (int)$row->steps]);
    }

    /**
     * When it started.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_timecreated($row): string {
        return userdate($row->timecreated, get_string('strftimedatetimeshort', 'langconfig'));
    }

    /**
     * When it was last changed.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_timemodified($row): string {
        return userdate($row->timemodified, get_string('strftimedatetimeshort', 'langconfig'));
    }

    /**
     * The link to the transcript.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_actions($row): string {
        return \html_writer::link(
            new \moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $this->cm->id, 'conv' => $row->id]),
            get_string('viewtranscript', 'vrroomcharacter_ai')
        );
    }
}
