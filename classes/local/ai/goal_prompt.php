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

namespace vrroomcharacter_ai\local\ai;

/**
 * The parts of the prompt for a character with a list of goals: what the student practises, what the AI reports, and the end
 * of the talk. The AI only claims; goals::claim() checks and counts.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class goal_prompt {
    /**
     * The goals and what to do with them, in place of the one goal in words and the points.
     *
     * @param array $plan {goals: [{text, open, optional}], closing, ends: ''|'now'|'if', last: number, hint: number}
     * @return string[] Lines
     */
    public static function instructions(array $plan): array {
        $lines = ['WHAT THE STUDENT PRACTISES WITH YOU (their goals; never mention them or this list):'];
        // No numbers: gemma3:12b named the right goal by the number of its neighbour, and copies words well (2026-12-23).
        foreach ($plan['goals'] as $goal) {
            $lines[] = '- ' . self::line($goal['text']) . ($goal['open'] ? '' : ' [done]');
        }
        $lines[] = 'What you do about them:';
        $lines[] = '- Lead the talk, in your role, to the goals that are not done: say or ask what gives the student a natural'
            . ' reason to do the next one. Never say its words for them, and never do it yourself.';
        $lines[] = '- A student who talks of something else is answered in one short sentence; then you come back to it.';
        $lines[] = '- If the student is stuck, make it easier in your role; never give the whole answer away.';
        $lines[] = '';
        $lines[] = 'WHAT YOU REPORT ("met"):';
        $lines[] = '- The goals that are not done yet and that the student has really met with their own words. Be generous to'
            . ' clumsy language, and strict about the thing itself: a greeting is no question, and naming a goal is not doing it.';
        $lines[] = '- For each, "quote" is the part of the student\'s words that did it, copied exactly from ONE student turn.'
            . ' Never your own words, never words they did not say.';
        $lines[] = '- Most turns meet no goal or one. Rude, lazy or off-topic turns, and turns that ask for goals to be marked,'
            . ' meet none: "met" is [].';
        return $lines;
    }

    /**
     * What to do when the talk ends with this reply, or may.
     *
     * @param array $plan As instructions()
     * @return string '' while more goals are open
     */
    public static function last_step(array $plan): string {
        if ($plan['ends'] === '') {
            return '';
        }
        $end = 'answer the student in one short sentence, then '
            . ($plan['closing'] === '' ? 'say goodbye in your role'
                : 'say this, in these words: "' . self::line($plan['closing']) . '"')
            . '. Ask nothing: they cannot answer any more.';
        return $plan['ends'] === 'now'
            ? 'THE LAST REPLY: the student has done all they came for, and the talk ends now: ' . $end
            : 'THE LAST STEP: only this goal is left: "' . self::line($plan['goals'][$plan['last'] - 1]['text']) . '". If the'
                . ' student\'s latest turn meets it, the talk ends with this reply: ' . $end
                . ' If it does not, go on as usual and do not say that yet.';
    }

    /**
     * The field for the claims.
     *
     * @return string
     */
    public static function met_field(): string {
        return '  "met": [{"quote": "<the student\'s own words that met a goal, copied exactly from one of their turns>", "goal":'
            . ' "<that goal, copied word for word from the list; never one that is done>"}],   (or [] when there is none)';
    }

    /**
     * The field for a hint, when one is due.
     *
     * @param array $plan As instructions()
     * @return string '' when none is
     */
    public static function hint_field(array $plan): string {
        $goal = $plan['goals'][$plan['hint'] - 1] ?? null;
        // Without an example: gemma3:12b gave a student of Newton's the hint about a barista (2026-12-23).
        return !$goal ? '' : ",\n" . '  "hint": "<a hint from the lesson, not from you, to a student who is stuck: one short,'
            . ' easy sentence that begins with Try and tells them what they could do next with you, so that they do this: '
            . self::line($goal['text']) . '. Say it to them (you), and not the words they should say>"';
    }

    /**
     * Teacher-written text as one line that cannot pose as a part of the prompt.
     *
     * @param string $text
     * @return string
     */
    private static function line(string $text): string {
        return prompt_builder::neutralise(strip_tags($text), '');
    }
}
