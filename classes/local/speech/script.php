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

namespace vrroomcharacter_ai\local\speech;

use mod_vrroom\local\instance_manager;
use mod_vrroom\local\launch\scene_formatter;
use vrroomcharacter_ai\local\character_settings;
use vrroomcharacter_ai\local\conversation_manager;

/**
 * What a room's script gives its characters to say aloud: the lines of their dialogues, those lines as they come through
 * wrong, and what rules have them call out.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class script {
    /**
     * The parts of a line of a character's dialogue, as the room shows it to the current user.
     *
     * @param int $vrroomid
     * @param \context $context
     * @param string $characterid
     * @param string $line
     * @param bool $glitch As it comes through wrong
     * @return array[] sounds(), in the line's order
     * @throws \invalid_parameter_exception When there is no such line
     */
    public static function line(int $vrroomid, \context $context, string $characterid, string $line, bool $glitch): array {
        $characters = conversation_manager::characters($vrroomid);
        $character = conversation_manager::find_character($vrroomid, $characterid);
        if (!isset($character['dialogue']['lines'][$line])) {
            throw new \invalid_parameter_exception('line');
        }
        $shown = scene_formatter::prepare_characters([$character], $context)[0]['dialogue']['lines'][$line];
        return self::parts(
            $character,
            $characters,
            $glitch && is_array($shown['glitch'] ?? null) ? $shown['glitch'] + ['line' => $shown['text'] ?? '']
                : ['text' => $shown['text'] ?? '']
        );
    }

    /**
     * The parts of what a rule has a character call out.
     *
     * @param int $vrroomid
     * @param int|null $graphversion The attempt's; null for the story as it is now
     * @param string $rule
     * @param int $action
     * @return array[] sounds(), in the line's order
     * @throws \invalid_parameter_exception When no character says it
     */
    public static function call(int $vrroomid, ?int $graphversion, string $rule, int $action): array {
        $graph = instance_manager::get_graph($vrroomid, $graphversion);
        $found = array_values(array_filter($graph['rules'] ?? [], fn($one) => (string)($one['id'] ?? '') === $rule));
        $say = $found[0]['actions'][$action] ?? [];
        $character = conversation_manager::find_character($vrroomid, (string)($say['character'] ?? ''));
        if (($say['do'] ?? '') !== 'say' || !$character) {
            throw new \invalid_parameter_exception('rule');
        }
        return self::parts($character, conversation_manager::characters($vrroomid), ['text' => $say['text'] ?? '']);
    }

    /**
     * Everything an activity has its characters say, each sound once.
     *
     * @param int $vrroomid
     * @param \context $context
     * @return array[] store::key() => {text, pause, voice, lift}
     */
    public static function sounds(int $vrroomid, \context $context): array {
        $characters = conversation_manager::characters($vrroomid);
        $people = array_column($characters, null, 'id');
        $all = [];
        foreach (scene_formatter::prepare_characters($characters, $context) as $at => $shown) {
            foreach (array_filter((array)($shown['dialogue']['lines'] ?? []), 'is_array') as $line) {
                $all[] = self::parts($characters[$at], $characters, ['text' => $line['text'] ?? '']);
                if (is_array($line['glitch'] ?? null)) {
                    $all[] = self::parts($characters[$at], $characters, $line['glitch'] + ['line' => $line['text'] ?? '']);
                }
            }
        }
        foreach (instance_manager::get_graph($vrroomid)['rules'] ?? [] as $rule) {
            foreach ($rule['actions'] ?? [] as $action) {
                $character = $people[$action['character'] ?? ''] ?? null;
                if (($action['do'] ?? '') === 'say' && $character) {
                    $all[] = self::parts($character, $characters, ['text' => $action['text'] ?? '']);
                }
            }
        }
        $sounds = [];
        foreach (array_merge(...$all) as $part) {
            $sounds[store::key($part['text'], $part['voice'], $part['lift'])] = $part;
        }
        return $sounds;
    }

    /**
     * Words as they are spoken, part by part, and by which voice.
     *
     * @param array $character The scene character
     * @param array[] $characters All of the activity's
     * @param array $said {text, kind and lang of a glitch, line: the words it stands for}
     * @return array[] {text, pause, voice, lift}; none for words with the room's clock in them, which runs in the browser only
     */
    private static function parts(array $character, array $characters, array $said): array {
        $kind = $said['kind'] ?? '';
        // Said too fast, the words run together on the screen only: the line itself is spoken, and the browser plays it fast.
        $words = (string)($kind === 'fast' ? $said['line'] : $said['text'] ?? '');
        if (str_contains($words, '{time:')) {
            return [];
        }
        $card = character_settings::voice_card($character, $characters);
        $voice = server::voice_in(server::voice_of($card), conversation_manager::language($card)[0]);
        if ($kind === 'language') {
            $voice = server::voice_for($voice, (string)($said['lang'] ?? ''));
        }
        $lines = array_column((array)($character['dialogue']['lines'] ?? []), 'text');
        $around = implode(' ', array_filter($lines, 'is_string'));
        return array_map(
            fn($part) => $part + [
                'voice' => $kind === 'language' ? $voice : server::voice_saying($voice, $part['text'], $around),
                'lift' => server::lift_of($card),
            ],
            chunker::parts(html_entity_decode(strip_tags($words), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
        );
    }
}
