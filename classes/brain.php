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

namespace vrroomcharacter_ai;

use vrroomcharacter_ai\local\ai\ai_client;
use vrroomcharacter_ai\local\character_settings;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\glitches;
use vrroomcharacter_ai\local\goal_report;
use vrroomcharacter_ai\local\goals;
use vrroomcharacter_ai\local\lostwords;
use vrroomcharacter_ai\local\speech\server;

/**
 * The AI character brain: a room character whose `ai` card is switched on talks freely in role through Moodle's core
 * AI, steering to its goal.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class brain extends \mod_vrroom\local\character\brain {
    /**
     * Problems with a character's AI card.
     *
     * @param array $character
     * @return string[]
     */
    public function validate(array $character): array {
        return character_settings::validate($character);
    }

    /**
     * The viewer's config for an AI character, or null when it stays scripted here: its card is off or incomplete, AI
     * characters are switched off, or no AI can answer in this course. Only what the student may see: ids, limits,
     * how speech works and whether the AI policy must still be accepted. Never the persona, goal, opening or a key.
     *
     * @param \cm_info $cm
     * @param array $character
     * @param \stdClass|null $attempt
     * @return array|null
     */
    public function launch_config(\cm_info $cm, array $character, ?\stdClass $attempt): ?array {
        global $USER;
        $card = character_settings::of($character);
        if (!$card || !conversation_manager::site_enabled()) {
            return null;
        }
        $context = \context_module::instance($cm->id);
        if (!ai_client::available($context)) {
            return null;
        }
        $browser = !empty(get_config('vrroomcharacter_ai', 'browserspeech'));
        [$lang] = conversation_manager::language($card);
        $consent = trim((string)get_config('vrroomcharacter_ai', 'consent'));
        return [
            'version' => 1,
            'contextid' => (int)$context->id,
            'userid' => (int)$USER->id,
            'policy' => ai_client::policy_accepted((int)$USER->id, $context),
            'maxlength' => conversation_manager::MAX_TEXT,
            'hint' => goals::for_talk($card, null) !== null && conversation_manager::has_hint((int)$cm->instance),
            'speech' => [
                'speak' => server::can_speak() ? 'server' : ($browser ? 'browser' : ''),
                'listen' => server::can_listen() ? 'server' : ($browser ? 'browser' : ''),
                'browserfallback' => $browser,
                'lang' => $lang,
                'pace' => server::pace(),
                'consent' => $consent === '' ? '' : format_text($consent, FORMAT_MOODLE, ['context' => $context]),
            ],
        ];
    }

    /**
     * How a room reads its script aloud, or null when it stays silent: without a speech server the browser's own voices are for
     * talks with the AI only, and an administrator can switch it off.
     *
     * @param \cm_info $cm
     * @return array|null {module, config}
     */
    public function reader(\cm_info $cm): ?array {
        if (!server::reads_script()) {
            return null;
        }
        return ['module' => 'vrroomcharacter_ai/reader-lazy', 'config' => ['pace' => server::pace()]];
    }

    /**
     * Whether the script stands in for the AI now (mod_vrroom then takes its goal from the browser, as for any scripted
     * character): the student has not accepted the site's AI policy, or the server itself saw the AI fail, the
     * conversation reach its turn limit or an upgrade of the site refuse what was said, and the AI has not answered the
     * student since.
     *
     * @param \cm_info $cm
     * @param array $character
     * @param \stdClass $attempt
     * @return bool
     */
    public function script_stands_in(\cm_info $cm, array $character, \stdClass $attempt): bool {
        return !ai_client::policy_accepted((int)$attempt->userid, \context_module::instance($cm->id))
            || conversation_manager::fell_back((int)$attempt->id, (string)($character['id'] ?? ''))
            || conversation_manager::upgraded_since($attempt, (string)($character['id'] ?? ''));
    }

    /**
     * The free-talk source module (lazy: loaded only in a room with an AI character).
     *
     * @return string
     */
    public function amd_module(): string {
        return 'vrroomcharacter_ai/source-lazy';
    }

    /**
     * The AI card's fields in the room editor's character panel (mod_vrroom draws them; persona and goal are its own).
     *
     * @return array[]
     */
    public function editor_fields(): array {
        $str = fn(string $id) => get_string($id, 'vrroomcharacter_ai');
        $config = get_config('vrroomcharacter_ai');
        // A list of goals is all a teacher sets; a room version that cannot draw one still gets the points.
        $aim = in_array('goals', \mod_vrroom\local\character\host::FIELD_TYPES, true) ? [
            ['name' => 'goals', 'type' => 'goals', 'label' => $str('field_goals'), 'help' => $str('field_goals_help'),
                'max' => goals::MOST, 'maxlength' => goals::MAX_TEXT, 'leads' => goals::MOST_LEADS,
                'leadlength' => goals::MAX_LEAD],
        ] : [
            ['name' => 'steps', 'type' => 'number', 'label' => $str('field_steps'), 'help' => $str('field_steps_help'),
                'default' => max(1, min(character_settings::MAX_STEPS, (int)($config->defaultsteps ?? 3))),
                'min' => 1, 'max' => character_settings::MAX_STEPS],
            ['name' => 'effort', 'type' => 'number', 'label' => $str('field_effort'), 'help' => $str('field_effort_help'),
                'default' => max(0, min(character_settings::MAX_EFFORT, (int)($config->defaulteffort ?? 0))),
                'min' => 0, 'max' => character_settings::MAX_EFFORT],
            ['name' => 'effortcounts', 'type' => 'checkbox', 'label' => $str('field_effortcounts'),
                'help' => $str('field_effortcounts_help'), 'default' => false],
        ];
        $wants = !in_array('wants', \mod_vrroom\local\character\host::FIELD_TYPES, true) ? [] : [
            ['name' => 'wants', 'type' => 'wants', 'label' => $str('field_wants'), 'help' => $str('field_wants_help'),
                'maxlength' => goals::MAX_WANTS],
        ];
        return [
            ['name' => 'enabled', 'type' => 'checkbox', 'label' => $str('field_enabled'), 'help' => $str('field_enabled_help'),
                'default' => false],
            ['name' => 'level', 'type' => 'text', 'label' => $str('field_level'), 'help' => $str('field_level_help'),
                'default' => '', 'maxlength' => character_settings::MAX_LEVEL],
            ['name' => 'language', 'type' => 'select', 'label' => $str('field_language'),
                'help' => $str('field_language_help'), 'default' => '',
                'options' => ['' => $str('field_language_student')] + get_string_manager()->get_list_of_languages()],
            ...$aim,
            ['name' => 'holds', 'type' => 'textarea', 'label' => $str('field_holds'), 'help' => $str('field_holds_help'),
                'default' => '', 'maxlength' => character_settings::MAX_HOLDS],
            ...$wants,
            ['name' => 'knowsstory', 'type' => 'checkbox', 'label' => $str('field_knowsstory'),
                'help' => $str('field_knowsstory_help'), 'default' => false],
            ['name' => 'voicekind', 'type' => 'select', 'label' => $str('field_voicekind'),
                'help' => $str('field_voicekind_help'), 'default' => '',
                'options' => ['' => $str('voicekind_default'), 'female' => $str('voicekind_female'),
                    'male' => $str('voicekind_male')]],
            ['name' => 'voice', 'type' => 'text', 'label' => $str('field_voice'), 'help' => $str('field_voice_help'),
                'default' => '', 'maxlength' => 60],
            ['name' => 'voiceage', 'type' => 'select', 'label' => $str('field_voiceage'), 'default' => '',
                'options' => ['' => $str('voiceage_adult'), 'child' => $str('voiceage_child'), 'youth' => $str('voiceage_youth'),
                    'old' => $str('voiceage_old')]],
            ['name' => 'opening', 'type' => 'textarea', 'label' => $str('field_opening'),
                'help' => $str('field_opening_help'), 'default' => '', 'maxlength' => character_settings::MAX_TEXT],
            ['name' => 'check', 'type' => 'checkbox', 'label' => $str('field_check'), 'help' => $str('field_check_help'),
                'default' => true],
            ['name' => 'glitches', 'type' => 'textarea', 'label' => $str('field_glitches'),
                'help' => $str('field_glitches_help'), 'default' => '',
                'maxlength' => glitches::MAX_LINES * (glitches::MAX_LENGTH + 20)],
            ['name' => 'glitchfirst', 'type' => 'number', 'label' => $str('field_glitchfirst'),
                'help' => $str('field_glitchfirst_help'), 'default' => glitches::DEFAULT_FIRST, 'min' => 1,
                'max' => glitches::MAX_NUMBER],
            ['name' => 'glitchevery', 'type' => 'number', 'label' => $str('field_glitchevery'),
                'help' => $str('field_glitchevery_help'), 'default' => glitches::DEFAULT_EVERY, 'min' => 2,
                'max' => glitches::MAX_NUMBER],
            // Text, with a key of its own: the editor has no field for a list, and would write over the one of a room's file.
            ['name' => 'lostwordlines', 'type' => 'textarea', 'label' => $str('field_lostwordlines'),
                'help' => $str('field_lostwordlines_help'), 'default' => '', 'maxlength' => lostwords::MAX_LINES],
        ];
    }

    /**
     * Links mod_vrroom adds under the activity's navigation : the "AI
     * conversations" and "Goals" pages, for those who see the activity's reports, while AI characters are on for the site.
     * Core never dispatches secondary_extend on module pages, so mod_vrroom asks each enabled brain for these in
     * vrroom_extend_settings_navigation().
     *
     * @param \cm_info $cm The VR room
     * @return array[] Each ['key' => string, 'text' => string, 'url' => \moodle_url, 'icon' => ?\pix_icon]
     */
    public function navigation_nodes(\cm_info $cm): array {
        if (!conversation_manager::site_enabled()) {
            return [];
        }
        $voices = server::reads_script() && has_capability('mod/vrroom:manage', $cm->context) ? [[
            'key' => 'vrroomcharacter_ai_voices',
            'text' => get_string('voices', 'vrroomcharacter_ai'),
            'url' => new \moodle_url('/mod/vrroom/character/ai/voices.php', ['id' => $cm->id]),
            'icon' => new \pix_icon('i/settings', ''),
        ]] : [];
        if (!has_capability('mod/vrroom:viewreports', $cm->context)) {
            return $voices;
        }
        return [[
            'key' => 'vrroomcharacter_ai_conversations',
            'text' => get_string('conversations', 'vrroomcharacter_ai'),
            'url' => new \moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]),
            'icon' => new \pix_icon('i/report', ''),
        ], [
            'key' => 'vrroomcharacter_ai_goals',
            'text' => get_string('goalreport', 'vrroomcharacter_ai'),
            'url' => new \moodle_url('/mod/vrroom/character/ai/goalreport.php', ['id' => $cm->id]),
            'icon' => new \pix_icon('i/report', ''),
        ], ...$voices];
    }

    /**
     * A short warning on the activity page when goals look hard to reach, with a link to the report: for those who see the
     * activity's reports, and about the students that report shows them. The count is a few minutes old at most.
     *
     * @param \cm_info $cm The VR room
     * @return string HTML; '' for nothing to say
     */
    public function activity_notice(\cm_info $cm): string {
        if (!conversation_manager::site_enabled() || !has_capability('mod/vrroom:viewreports', $cm->context)) {
            return '';
        }
        $count = goal_report::problem_count((int)$cm->instance, goal_report::group($cm));
        if (!$count) {
            return '';
        }
        $text = $count === 1 ? get_string('goalreport_noticeone', 'vrroomcharacter_ai')
            : get_string('goalreport_notice', 'vrroomcharacter_ai', $count);
        $link = \html_writer::link(
            new \moodle_url('/mod/vrroom/character/ai/goalreport.php', ['id' => $cm->id]),
            get_string('goalreport_noticelink', 'vrroomcharacter_ai')
        );
        // Mod_vrroom puts the box round it.
        return $text . ' ' . $link;
    }
}
