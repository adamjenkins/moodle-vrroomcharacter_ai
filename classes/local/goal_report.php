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

namespace vrroomcharacter_ai\local;

use mod_vrroom\local\instance_manager;
use mod_vrroom\local\scene\room_characters;

/**
 * How the students of a VR room get on with each goal of its AI characters: how many meet it, how long that takes, how often
 * its hint is shown, and which goals look hard to reach.
 *
 * The numbers are counted by the database. A goal the teacher has reworded is counted afresh, as another goal, so that a
 * warning about the old wording does not stay with the new one.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class goal_report {
    /** Students a share must be counted over before it can mark a goal as a problem. */
    const MIN_STUDENTS = 5;
    /** A problem when the hint was shown in this percentage of the talks that reached the goal, or more. */
    const HINT_PERCENT = 40;
    /** A problem when less than this percentage of the students who talked enough met the goal. */
    const MET_PERCENT = 50;
    /** Lines a student must say in one talk to count as one who talked enough. */
    const MIN_LINES = 3;

    /** @var string Problem: the hint is shown too often. */
    const PROBLEM_HINT = 'hint';
    /** @var string Problem: few students meet it. */
    const PROBLEM_MET = 'met';

    /**
     * The group a teacher's report is limited to.
     *
     * @param \cm_info $cm The VR room
     * @param bool $update Whether to take a group chosen in the page's group menu
     * @return int|null Only this group's members; null for everyone; 0 for nobody
     */
    public static function group(\cm_info $cm, bool $update = false): ?int {
        $current = (int)groups_get_activity_group($cm, $update);
        if (
            groups_get_activity_groupmode($cm) == SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', $cm->context)
        ) {
            return $current;
        }
        return $current ?: null;
    }

    /**
     * The characters of an activity's scenes.
     *
     * @param int $vrroomid
     * @return array[] Character id => the scene's character
     */
    public static function characters(int $vrroomid): array {
        $characters = [];
        foreach (instance_manager::get_scenes($vrroomid) as $scene) {
            foreach (room_characters::of(is_array($scene) ? $scene : []) as $character) {
                $characters[(string)($character['id'] ?? '')] = $character;
            }
        }
        return $characters;
    }

    /**
     * The numbers: one record for each character, talk and goal that a student has begun, in the order of the cards; goals no
     * longer on a card come last and are never marked as a problem.
     *
     * A hint is one on the screen, or one the character says because the student pressed Hint.
     *
     * A talk has reached a goal when the student met it, had its hint, or the character went on without it; the hint's
     * share is of those talks.
     *
     * @param int $vrroomid
     * @param int|null $groupid Only this group's members; null for everyone; 0 for nobody
     * @return \stdClass[] characterid, talk, goalid, goaltext, optional, onlist, students (who began the talk), talks, met
     *      (students), averageturns (null when nobody met it), reached (talks), hinted (talks), hints, talkers (students with at
     *      least MIN_LINES lines in a talk), talkersmet, passed (talks that went on without it), problems (PROBLEM_ constants)
     */
    public static function get(int $vrroomid, ?int $groupid = null): array {
        global $DB;
        if (!$DB->record_exists(goals::TABLE, ['vrroomid' => $vrroomid])) {
            return [];
        }
        $characters = self::characters($vrroomid);
        [$said, $params] = self::said_sql($vrroomid, $characters);
        $where = 'g.vrroomid = :goalroom';
        $params['goalroom'] = $vrroomid;
        if ($groupid !== null) {
            $where .= ' AND g.userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :groupid)';
            $params['groupid'] = $groupid;
        }
        $minlines = self::MIN_LINES;
        // Inside: one row for each student and goal, over all their attempts. Outside: one for each goal.
        $sql = "SELECT MAX(u.lastid) AS id, u.characterid, u.talk, u.goalid, u.goaltext, MAX(u.optional) AS optional,
                       COUNT(1) AS students, SUM(u.talks) AS talks, SUM(u.met) AS met, SUM(u.mettalks) AS mettalks,
                       SUM(u.metturns) AS metturns, SUM(u.reached) AS reached,
                       SUM(CASE WHEN u.reached > 0 THEN 1 ELSE 0 END) AS reachedstudents,
                       SUM(u.hinted) AS hinted, SUM(u.hints) AS hints, SUM(u.passed) AS passed,
                       SUM(CASE WHEN u.said >= $minlines THEN 1 ELSE 0 END) AS talkers,
                       SUM(CASE WHEN u.said >= $minlines THEN u.met ELSE 0 END) AS talkersmet
                  FROM (SELECT g.characterid, g.talk, g.goalid, g.goaltext, g.userid, MAX(g.id) AS lastid,
                               MAX(g.optional) AS optional, COUNT(1) AS talks,
                               MAX(CASE WHEN g.timemet IS NULL THEN 0 ELSE 1 END) AS met,
                               SUM(CASE WHEN g.timemet IS NULL THEN 0 ELSE 1 END) AS mettalks,
                               SUM(CASE WHEN g.timemet IS NULL THEN 0 ELSE COALESCE(g.turns, 0) END) AS metturns,
                               SUM(CASE WHEN g.timeclaimed IS NOT NULL OR g.timemet IS NOT NULL OR g.hints > 0 OR g.asked > 0
                                             OR g.timepassed IS NOT NULL
                                        THEN 1 ELSE 0 END) AS reached,
                               SUM(CASE WHEN g.hints > 0 OR g.asked > 0 THEN 1 ELSE 0 END) AS hinted,
                               SUM(CASE WHEN g.timepassed IS NOT NULL AND g.timemet IS NULL THEN 1 ELSE 0 END) AS passed,
                               SUM(g.hints + g.asked) AS hints, MAX(COALESCE(s.said, 0)) AS said
                          FROM {" . goals::TABLE . "} g
                     LEFT JOIN ($said) s ON s.attemptid = g.attemptid AND s.characterid = g.characterid AND s.talk = g.talk
                         WHERE $where
                      GROUP BY g.characterid, g.talk, g.goalid, g.goaltext, g.userid) u
              GROUP BY u.characterid, u.talk, u.goalid, u.goaltext";
        $places = self::places($characters);
        $records = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $place = $places[self::key($row->characterid, $row->talk, $row->goalid, $row->goaltext)] ?? null;
            $record = (object)[
                'characterid' => $row->characterid,
                'talk' => $row->talk,
                'goalid' => $row->goalid,
                'goaltext' => $row->goaltext,
                'optional' => $place ? $place['optional'] : (bool)$row->optional,
                'onlist' => $place !== null,
                'students' => (int)$row->students,
                'talks' => (int)$row->talks,
                'met' => (int)$row->met,
                'averageturns' => $row->mettalks > 0 ? $row->metturns / $row->mettalks : null,
                'reached' => (int)$row->reached,
                'hinted' => (int)$row->hinted,
                'hints' => (int)$row->hints,
                'passed' => (int)$row->passed,
                'talkers' => (int)$row->talkers,
                'talkersmet' => (int)$row->talkersmet,
                'problems' => [],
            ];
            if ($record->onlist) {
                $hinted = self::percent($record->hinted, $record->reached, false);
                if ((int)$row->reachedstudents >= self::MIN_STUDENTS && $hinted >= self::HINT_PERCENT) {
                    $record->problems[] = self::PROBLEM_HINT;
                }
                $met = self::percent($record->talkersmet, $record->talkers, false);
                if ($record->talkers >= self::MIN_STUDENTS && $met < self::MET_PERCENT) {
                    $record->problems[] = self::PROBLEM_MET;
                }
            }
            $records[] = [$place['order'] ?? PHP_INT_MAX, (int)$row->id, $record];
        }
        usort($records, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_column($records, 2);
    }

    /**
     * How many goals look hard to reach. Kept for a few minutes: the activity page asks on each view by a teacher.
     *
     * @param int $vrroomid
     * @param int|null $groupid As in get()
     * @return int
     */
    public static function problem_count(int $vrroomid, ?int $groupid = null): int {
        $cache = \cache::make('vrroomcharacter_ai', 'goalproblems');
        $key = $vrroomid . '_' . ($groupid ?? 'all');
        $count = $cache->get($key);
        if ($count === false) {
            $count = count(array_filter(self::get($vrroomid, $groupid), fn($record) => (bool)$record->problems));
            $cache->set($key, $count);
        }
        return (int)$count;
    }

    /**
     * How often a person went on with the author's next line because the AI had not answered in time.
     *
     * @param int $vrroomid
     * @param int|null $groupid As in get()
     * @return int
     */
    public static function alone_count(int $vrroomid, ?int $groupid = null): int {
        global $DB;
        $params = ['vrroomid' => $vrroomid, 'speaker' => 'character', 'alone' => conversation_manager::ALONE];
        $members = '';
        if ($groupid !== null) {
            $members = 'AND c.userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :groupid)';
            $params['groupid'] = $groupid;
        }
        return $DB->count_records_sql(
            'SELECT COUNT(t.id) FROM {' . conversation_manager::TURNS . '} t JOIN {' . conversation_manager::CONVS . "} c
                 ON c.id = t.convid WHERE c.vrroomid = :vrroomid AND t.speaker = :speaker AND t.signs = :alone $members",
            $params
        );
    }

    /**
     * The goals of the talk a stored conversation belongs to, in the order of the list.
     *
     * @param \stdClass $conv
     * @return \stdClass[] Rows of the goal table; none for a talk without a list
     */
    public static function of_conversation(\stdClass $conv): array {
        global $DB;
        $talks = [];
        $where = ['attemptid' => (int)$conv->attemptid, 'characterid' => $conv->characterid];
        foreach ($DB->get_records(goals::TABLE, $where, 'id ASC') as $row) {
            $talks[$row->talk][] = $row;
        }
        if (!$talks) {
            return [];
        }
        $opening = $conv->opening ?? self::usual_line(self::characters((int)$conv->vrroomid)[$conv->characterid] ?? []);
        return $talks[$opening] ?? $talks[goals::EVERY] ?? [];
    }

    /**
     * A share as a percentage.
     *
     * @param int $part
     * @param int $whole
     * @param bool $round To a whole number, for showing
     * @return float 0 of nothing
     */
    public static function percent(int $part, int $whole, bool $round = true): float {
        $percent = $whole > 0 ? 100 * $part / $whole : 0.0;
        return $round ? round($percent) : $percent;
    }

    /**
     * Counts the student's lines in each talk, over all its conversations. A conversation belongs to the list for the line it
     * opened with when the student has one, else to the list of every other opening.
     *
     * @param int $vrroomid
     * @param array[] $characters characters()
     * @return array{0: string, 1: array} SQL giving attemptid, characterid, talk, said; and its parameters
     */
    private static function said_sql(int $vrroomid, array $characters): array {
        $params = ['convroom' => $vrroomid, 'talkroom' => $vrroomid];
        // A conversation with the usual opening does not name its line; a list may be written for that line all the same.
        $cases = '';
        foreach ($characters as $id => $character) {
            $line = self::usual_line($character);
            if ($line !== '' && in_array($line, array_column(self::card_goals($character), 'opening'), true)) {
                $n = count($params);
                $cases .= " WHEN c.characterid = :usualcharacter$n THEN :usualline$n";
                $params += ["usualcharacter$n" => (string)$id, "usualline$n" => $line];
            }
        }
        $opening = $cases ? "COALESCE(c.opening, CASE $cases ELSE NULL END)" : 'c.opening';
        $sql = "SELECT q.attemptid, q.characterid, COALESCE(k.talk, '" . goals::EVERY . "') AS talk, SUM(q.said) AS said
                  FROM (SELECT c.id, c.attemptid, c.characterid, $opening AS opening, COUNT(t.id) AS said
                          FROM {" . conversation_manager::CONVS . "} c
                          JOIN {" . conversation_manager::TURNS . "} t ON t.convid = c.id AND t.speaker = 'student'
                         WHERE c.vrroomid = :convroom
                      GROUP BY c.id, c.attemptid, c.characterid, c.opening) q
             LEFT JOIN (SELECT DISTINCT kg.attemptid, kg.characterid, kg.talk
                          FROM {" . goals::TABLE . "} kg
                         WHERE kg.vrroomid = :talkroom) k
                       ON k.attemptid = q.attemptid AND k.characterid = q.characterid AND k.talk = q.opening
              GROUP BY q.attemptid, q.characterid, COALESCE(k.talk, '" . goals::EVERY . "')";
        return [$sql, $params];
    }

    /**
     * The line of the script a character opens with when no condition holds.
     *
     * @param array $character
     * @return string Its id; '' for none
     */
    private static function usual_line(array $character): string {
        $start = $character['dialogue']['start'] ?? '';
        foreach (is_array($start) ? $start : [] as $entry) {
            if (is_array($entry) && empty($entry['when'])) {
                return is_string($entry['line'] ?? null) ? $entry['line'] : '';
            }
        }
        return is_string($start) ? $start : '';
    }

    /**
     * The goals on a character's card as the teacher has them now; none when the character is not an AI character.
     *
     * @param array $character
     * @return array[]
     */
    private static function card_goals(array $character): array {
        $card = $character['ai'] ?? null;
        if (!is_array($card) || empty($card['enabled']) || !is_array($card['goals'] ?? null)) {
            return [];
        }
        return array_filter($card['goals'], fn($goal) => is_array($goal) && is_string($goal['id'] ?? null)
            && is_string($goal['text'] ?? null));
    }

    /**
     * Where each goal stands on the cards.
     *
     * @param array[] $characters
     * @return array[] key() => ['order' => int, 'optional' => bool]
     */
    private static function places(array $characters): array {
        $places = [];
        foreach ($characters as $id => $character) {
            foreach (self::card_goals($character) as $goal) {
                $key = self::key((string)$id, (string)($goal['opening'] ?? goals::EVERY), $goal['id'], $goal['text']);
                $places[$key] = ['order' => count($places), 'optional' => !empty($goal['optional'])];
            }
        }
        return $places;
    }

    /**
     * One goal in its wording.
     *
     * @param string $characterid
     * @param string $talk
     * @param string $goalid
     * @param string $text
     * @return string
     */
    private static function key(string $characterid, string $talk, string $goalid, string $text): string {
        return json_encode([$characterid, $talk, $goalid, trim($text)]);
    }
}
