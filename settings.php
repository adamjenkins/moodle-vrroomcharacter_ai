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
 * Admin settings for VR Room Character AI (loaded under the VR room settings category by mod_vrroom's plugininfo).
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig && $settings) {
    $c = 'vrroomcharacter_ai';
    $settings->add(new admin_setting_heading(
        "$c/aiheading",
        get_string('settings_ai', $c),
        get_string('settings_ai_desc', $c)
    ));
    $settings->add(new admin_setting_configtext(
        "$c/defaultsteps",
        get_string('defaultsteps', $c),
        get_string('defaultsteps_desc', $c),
        3,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configtext(
        "$c/defaulteffort",
        get_string('defaulteffort', $c),
        get_string('defaulteffort_desc', $c),
        0,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configtext(
        "$c/maxturns",
        get_string('maxturns', $c),
        get_string('maxturns_desc', $c),
        40,
        PARAM_INT,
        4
    ));
    foreach (
        ['ticksperturn' => \vrroomcharacter_ai\local\goals::TICKS, 'goalturns' => \vrroomcharacter_ai\local\goals::TURNS,
            'hintafter' => \vrroomcharacter_ai\local\goals::HINT_AFTER] as $name => $default
    ) {
        $settings->add(new admin_setting_configtext(
            "$c/$name",
            get_string($name, $c),
            get_string("{$name}_desc", $c),
            $default,
            PARAM_INT,
            4
        ));
    }
    $settings->add(new admin_setting_configtext(
        "$c/aitimeout",
        get_string('aitimeout', $c),
        get_string('aitimeout_desc', $c),
        40,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configtext(
        "$c/ratetalk",
        get_string('ratetalk', $c),
        get_string('ratetalk_desc', $c),
        20,
        PARAM_INT,
        4
    ));
    foreach (['hour' => 300, 'day' => 1000] as $window => $most) {
        $settings->add(new admin_setting_configtext(
            "$c/ratetalk$window",
            get_string("ratetalk$window", $c),
            get_string("ratetalklong_desc", $c),
            $most,
            PARAM_INT,
            6
        ));
    }
    $settings->add(new admin_setting_configtext(
        "$c/answersatonce",
        get_string('answersatonce', $c),
        get_string('answersatonce_desc', $c),
        \vrroomcharacter_ai\local\ai\waiting_room::AT_ONCE,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configtext(
        "$c/lostwordssafe",
        get_string('lostwordssafe', $c),
        get_string('lostwordssafe_desc', $c, get_string('lostwords_safelist', $c)),
        '',
        PARAM_TEXT,
        60
    ));

    $settings->add(new admin_setting_heading(
        "$c/speechheading",
        get_string('settings_speech', $c),
        get_string('settings_speech_desc', $c)
    ));
    $settings->add(new admin_setting_configtext(
        "$c/speechurl",
        get_string('speechurl', $c),
        get_string('speechurl_desc', $c),
        '',
        PARAM_URL,
        60
    ));
    $settings->add(new admin_setting_configpasswordunmask(
        "$c/speechapikey",
        get_string('speechapikey', $c),
        get_string('speechapikey_desc', $c),
        ''
    ));
    $settings->add(new admin_setting_configtext(
        "$c/ttsmodel",
        get_string('ttsmodel', $c),
        get_string('ttsmodel_desc', $c),
        '',
        PARAM_TEXT
    ));
    $settings->add(new admin_setting_configtext(
        "$c/voice",
        get_string('voice', $c),
        get_string('voice_desc', $c),
        '',
        PARAM_TEXT
    ));
    foreach (\vrroomcharacter_ai\local\character_settings::VOICE_KINDS as $kind) {
        $settings->add(new admin_setting_configtext(
            "$c/voice$kind",
            get_string("voice$kind", $c),
            get_string("voice{$kind}_desc", $c),
            $kind,
            PARAM_TEXT
        ));
    }
    $settings->add(new admin_setting_configtext(
        "$c/speechpace",
        get_string('speechpace', $c),
        get_string('speechpace_desc', $c),
        \vrroomcharacter_ai\local\speech\server::PACE,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configcheckbox(
        "$c/readscript",
        get_string('readscript', $c),
        get_string('readscript_desc', $c),
        1
    ));
    $settings->add(new admin_setting_configtext(
        "$c/speechspace",
        get_string('speechspace', $c),
        get_string('speechspace_desc', $c),
        \vrroomcharacter_ai\local\speech\store::SPACE,
        PARAM_INT,
        6
    ));
    $formats = array_keys(\vrroomcharacter_ai\local\speech\server::OUTPUT_FORMATS);
    $settings->add(new admin_setting_configselect(
        "$c/speechformat",
        get_string('speechformat', $c),
        get_string('speechformat_desc', $c),
        'mp3',
        array_combine($formats, $formats)
    ));
    $settings->add(new \vrroomcharacter_ai\local\speech\listening_setting(
        "$c/sttmodel",
        get_string('sttmodel', $c),
        get_string('sttmodel_desc', $c),
        '',
        PARAM_TEXT
    ));
    $settings->add(new admin_setting_configcheckbox(
        "$c/browserspeech",
        get_string('browserspeech', $c),
        get_string('browserspeech_desc', $c),
        1
    ));
    $settings->add(new admin_setting_configtext(
        "$c/ratespeech",
        get_string('ratespeech', $c),
        get_string('ratespeech_desc', $c),
        60,
        PARAM_INT,
        4
    ));
    foreach (['hour' => 900, 'day' => 3000] as $window => $most) {
        $settings->add(new admin_setting_configtext(
            "$c/ratespeech$window",
            get_string("ratespeech$window", $c),
            get_string("ratespeechlong_desc", $c),
            $most,
            PARAM_INT,
            6
        ));
    }
    $settings->add(new admin_setting_confightmleditor(
        "$c/consent",
        get_string('consent', $c),
        get_string('consent_desc', $c),
        get_string('consent_default', $c)
    ));
}
