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
 * Upgrade steps of vrroomcharacter_ai.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades the plugin.
 *
 * @param int $oldversion The version installed
 * @return bool
 */
function xmldb_vrroomcharacter_ai_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026122200) {
        // Why the character's script took over from the AI.
        $table = new xmldb_table('vrroomcharacter_ai_conv');
        $field = new xmldb_field('fallback', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'attempts');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122200, 'vrroomcharacter', 'ai');
    }

    if ($oldversion < 2026122201) {
        // Signs that a student is lost, communication strategies and glitches, on the lines they belong to.
        $table = new xmldb_table('vrroomcharacter_ai_turn');
        foreach (
            [
                new xmldb_field('signs', XMLDB_TYPE_CHAR, '60', null, null, null, null, 'spokenchars'),
                new xmldb_field('strategy', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'signs'),
                new xmldb_field('glitch', XMLDB_TYPE_CHAR, '10', null, null, null, null, 'strategy'),
            ] as $field
        ) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122201, 'vrroomcharacter', 'ai');
    }

    if ($oldversion < 2026122300) {
        // The opening a conversation belongs to, so that a closed one goes on only at the same point of the story.
        $table = new xmldb_table('vrroomcharacter_ai_conv');
        $field = new xmldb_field('opening', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'fallback');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122300, 'vrroomcharacter', 'ai');
    }

    if ($oldversion < 2026122302) {
        // Lists of goals: what each student has met, and how long since the last one.
        $table = new xmldb_table('vrroomcharacter_ai_conv');
        $field = new xmldb_field('idle', XMLDB_TYPE_INTEGER, '6', null, XMLDB_NOTNULL, null, '0', 'opening');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $table = new xmldb_table('vrroomcharacter_ai_goal');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        foreach (['vrroomid', 'attemptid', 'userid'] as $name) {
            $table->add_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        }
        $table->add_field('characterid', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('talk', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, '*');
        $table->add_field('goalid', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('goaltext', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('optional', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('quote', XMLDB_TYPE_TEXT, null, null, null, null, null);
        foreach (['turnid' => '10', 'timeclaimed' => '10', 'timemet' => '10', 'turns' => '6'] as $name => $length) {
            $table->add_field($name, XMLDB_TYPE_INTEGER, $length, null, null, null, null);
        }
        $table->add_field('hints', XMLDB_TYPE_INTEGER, '6', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('vrroomid', XMLDB_KEY_FOREIGN, ['vrroomid'], 'vrroom', ['id']);
        $table->add_key('attemptid', XMLDB_KEY_FOREIGN, ['attemptid'], 'vrroom_attempts', ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('turnid', XMLDB_KEY_FOREIGN, ['turnid'], 'vrroomcharacter_ai_turn', ['id']);
        $table->add_index(
            'attemptid-characterid-talk-goalid',
            XMLDB_INDEX_UNIQUE,
            ['attemptid', 'characterid', 'talk', 'goalid']
        );
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122302, 'vrroomcharacter', 'ai');
    }

    if ($oldversion < 2026122303) {
        // A goal the AI is asked about again.
        $table = new xmldb_table('vrroomcharacter_ai_goal');
        $field = new xmldb_field('again', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'hints');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122303, 'vrroomcharacter', 'ai');
    }

    if ($oldversion < 2026122306) {
        // A line that waits for a place at the AI: since when, and when its page last asked.
        $table = new xmldb_table('vrroomcharacter_ai_conv');
        foreach (['waitsince' => 'idle', 'waitasked' => 'waitsince'] as $name => $after) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, '10', null, null, null, null, $after);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $index = new xmldb_index('waitasked', XMLDB_INDEX_NOTUNIQUE, ['waitasked']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026122306, 'vrroomcharacter', 'ai');
    }

    if ($oldversion < 2026122401) {
        // Talks that lead: what the character has said to bring the student to a goal, and a goal passed over.
        $table = new xmldb_table('vrroomcharacter_ai_goal');
        foreach (['tries' => 'again', 'leads' => 'tries', 'asked' => 'leads'] as $name => $after) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, '6', null, XMLDB_NOTNULL, null, '0', $after);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $field = new xmldb_field('timepassed', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'asked');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        if ((int)get_config('vrroomcharacter_ai', 'hintafter') === 3) {
            // The old default, which the settings page had stored.
            set_config('hintafter', 2, 'vrroomcharacter_ai');
        }
        upgrade_plugin_savepoint(true, 2026122401, 'vrroomcharacter', 'ai');
    }

    if ($oldversion < 2026123000) {
        // Lost words: the student's whole line beside what the character heard of it, and where the lost words stand in it.
        $table = new xmldb_table('vrroomcharacter_ai_turn');
        foreach (['said' => 'text', 'lost' => 'said'] as $name => $after) {
            $field = new xmldb_field($name, XMLDB_TYPE_TEXT, null, null, null, null, null, $after);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026123000, 'vrroomcharacter', 'ai');
    }

    return true;
}
