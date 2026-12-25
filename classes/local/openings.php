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

use mod_vrroom\local\attempt\attempt_manager;
use mod_vrroom\local\attempt\event_store;
use mod_vrroom\local\graph\evaluator;
use mod_vrroom\local\instance_manager;

/**
 * Which of a character's talks begins now. A script may open differently as the story goes on (a list of starts, each but the
 * last with a condition), and each opening may have goals of its own for the same ending: so the browser does not choose it.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class openings {
    /** What is asked of mod_vrroom's evaluator: an ending that only the start in question leads to. No character has this id. */
    const PROBE = 'vrroomcharacter_ai-opening';

    /**
     * The line the script opens with now: the first start whose condition holds by the server's own record of the attempt.
     *
     * @param \stdClass $attempt The attempt (vrroom_attempts row)
     * @param array $character The scene character
     * @return string A line's id; '' for the usual opening, the one without a condition
     */
    public static function now(\stdClass $attempt, array $character): string {
        $starts = $character['dialogue']['start'] ?? null;
        $holds = null;
        foreach (is_array($starts) ? $starts : [] as $start) {
            if (!is_array($start)) {
                continue;
            }
            if (!array_key_exists('when', $start)) {
                return '';
            }
            $holds = $holds ?? self::judge($attempt);
            if ($holds($start['when'])) {
                return is_string($start['line'] ?? null) ? $start['line'] : '';
            }
        }
        return '';
    }

    /**
     * Whether a line is the one the script opens with now.
     *
     * @param array $character The scene character
     * @param string $line The line the browser names
     * @param string $now What now() gives
     * @return bool
     */
    public static function is_now(array $character, string $line, string $now): bool {
        // The usual opening goes by its line's id, or by none.
        return $line === $now || $now === '' && ($line === '' || $line === character_settings::usual_line($character));
    }

    /**
     * Says of a condition whether it holds in an attempt now. As mod_vrroom's evaluator refuses an ending that no start whose
     * condition holds leads to, it is asked for one that this condition alone leads to. Nothing is stored.
     *
     * @param \stdClass $attempt
     * @return callable function (mixed $condition): bool
     */
    private static function judge(\stdClass $attempt): callable {
        $graph = instance_manager::get_graph((int)$attempt->vrroomid, (int)$attempt->graphversion);
        $options = attempt_manager::evaluator_options($attempt, $graph);
        $events = event_store::get_events((int)$attempt->id);
        $probe = ['verb' => 'interacted', 'type' => 'object', 'id' => self::PROBE, 'scene' => null, 'fraction' => null,
            't' => $options['now']];
        return function ($condition) use ($graph, $options, $events, $probe): bool {
            // Without a condition the evaluator takes a way as open.
            $options['room']['starts'] = [self::PROBE => [is_array($condition) ? $condition : []]];
            return (new evaluator($graph, $options))->classify($events, $probe) !== evaluator::STATUS_REFUSED;
        };
    }
}
