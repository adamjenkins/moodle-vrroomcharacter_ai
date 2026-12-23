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

/**
 * The teacher's view of a VR room's AI conversations: the list (sortable), and one conversation's transcript.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../../config.php');

use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\goal_report;

$id = required_param('id', PARAM_INT);
$convid = optional_param('conv', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'vrroom');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/vrroom:viewreports', $context);

$url = new moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]);
if ($convid) {
    $url->param('conv', $convid);
}
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
$title = get_string('conversations', 'vrroomcharacter_ai');
$PAGE->set_title(format_string($cm->name) . ': ' . $title);
$PAGE->set_heading(format_string($course->fullname));

// Which group the page is limited to (separate groups without access to all: the teacher's own group).
$groupid = goal_report::group($cm, true);

// Character names by id, from the activity's scenes.
$names = [];
foreach (goal_report::characters((int)$cm->instance) as $characterid => $character) {
    $names[$characterid] = format_string((string)($character['name'] ?? ''), true, ['context' => $context]);
}

if ($convid) {
    // One conversation, bound to this activity (and the group the teacher may see).
    $conv = $DB->get_record('vrroomcharacter_ai_conv', ['id' => $convid, 'vrroomid' => $cm->instance], '*', MUST_EXIST);
    if ($groupid !== null && !groups_is_member($groupid, $conv->userid)) {
        throw new moodle_exception('error:noconversation', 'vrroomcharacter_ai');
    }
    $user = core_user::get_user($conv->userid, '*', MUST_EXIST);
    $PAGE->navbar->add($title, new moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]));

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('transcriptof', 'vrroomcharacter_ai', (object)[
        'user' => fullname($user),
        'character' => $names[$conv->characterid] ?? s($conv->characterid),
    ]));
    echo html_writer::tag('p', get_string('transcriptsummary', 'vrroomcharacter_ai', (object)[
        'status' => get_string('status_' . $conv->status, 'vrroomcharacter_ai'),
        'progress' => (int)$conv->progress,
        'steps' => (int)$conv->steps,
        'turns' => (int)$conv->turns,
        'attempts' => (int)$conv->attempts,
    ]));

    // The goals of this talk, over all its conversations in the attempt; in the list's own order, so not sortable.
    $goals = goal_report::of_conversation($conv);
    if ($goals) {
        echo $OUTPUT->heading(get_string('transcriptgoals', 'vrroomcharacter_ai'), 3);
        $table = new html_table();
        $table->attributes['class'] = 'generaltable vrroomcharacter_ai-goals';
        $table->head = [get_string('goalreport_goal', 'vrroomcharacter_ai'), get_string('status', 'vrroomcharacter_ai'),
            get_string('transcriptgoals_words', 'vrroomcharacter_ai'), get_string('goalreport_hints', 'vrroomcharacter_ai')];
        foreach ($goals as $goal) {
            $text = s($goal->goaltext);
            if ($goal->optional) {
                $text .= ' ' . html_writer::span(
                    get_string('goalreport_optional', 'vrroomcharacter_ai'),
                    'badge bg-secondary text-dark'
                );
            }
            // Words found good may wait for their tick: one goal is ticked in a turn.
            $state = $goal->timemet !== null ? 'met' : ($goal->timeclaimed !== null ? 'waiting' : 'open');
            $table->data[] = [$text, get_string('transcriptgoals_' . $state, 'vrroomcharacter_ai'), s((string)$goal->quote),
                (int)$goal->hints];
        }
        echo html_writer::table($table);
        echo $OUTPUT->heading(get_string('transcriptlines', 'vrroomcharacter_ai'), 3);
    }

    // The lines in the order they were said: that order is the transcript, so this table is not sortable.
    $table = new html_table();
    $table->attributes['class'] = 'generaltable vrroomcharacter_ai-transcript';
    $table->head = [get_string('time'), get_string('speaker', 'vrroomcharacter_ai'), get_string('line', 'vrroomcharacter_ai'),
        get_string('progresschange', 'vrroomcharacter_ai'), get_string('realattempt', 'vrroomcharacter_ai')];
    $charactername = $names[$conv->characterid] ?? s($conv->characterid);
    foreach (conversation_manager::turns($conv) as $turn) {
        $isstudent = $turn->speaker === 'student';
        $text = s($turn->text);
        if (!$isstudent && $turn->spokenchars !== null) {
            $text .= ' ' . html_writer::span(
                get_string('interrupted', 'vrroomcharacter_ai', (int)$turn->spokenchars),
                'badge bg-secondary text-dark'
            );
        }
        $notes = [];
        if ($isstudent && \vrroomcharacter_ai\local\understanding::checked($turn)) {
            $signs = array_map(fn($sign) => get_string('sign_' . $sign, 'vrroomcharacter_ai'), explode(',', $turn->signs));
            $notes[] = get_string('checked', 'vrroomcharacter_ai', implode(', ', $signs));
        }
        if ((string)$turn->strategy !== '') {
            $notes[] = get_string('strategy_' . $turn->strategy, 'vrroomcharacter_ai');
        }
        foreach ($notes as $note) {
            $text .= ' ' . html_writer::span(s($note), 'badge bg-info text-white');
        }
        $table->data[] = [
            userdate($turn->timecreated, get_string('strftimetime', 'langconfig')),
            $isstudent ? fullname($user) : $charactername,
            $text,
            $isstudent ? sprintf('%+d', (int)$turn->progress) : '',
            $isstudent ? ($turn->attempt ? get_string('yes') : get_string('no')) : '',
        ];
    }
    echo html_writer::table($table);
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
groups_print_activity_menu($cm, new moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]));
$table = new \vrroomcharacter_ai\output\conversations_table($cm, $names, $groupid);
$table->out(50, true);
echo $OUTPUT->footer();
