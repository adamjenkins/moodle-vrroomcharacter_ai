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
    /** Most goals asked about in one turn. */
    const MOST_ASKED = 5;

    /**
     * The goals and what to do with them, in place of the one goal in words and the points.
     *
     * @param array $plan {goals: [{text, open, optional}], closing, ends: ''|'now'|'if', last: number, hint: number, leads: bool,
     *     now: number, then: number, lead: string, help: bool, stuck: bool, said: string[],
     *     before: string} (conversation_manager::plan())
     * @return string[] Lines
     */
    public static function instructions(array $plan): array {
        $lines = ['WHAT THE STUDENT PRACTISES WITH YOU (their goals; never mention them or this list):'];
        foreach ($plan['goals'] as $goal) {
            $lines[] = '- ' . self::line($goal['text']) . ($goal['open'] ? '' : ' [done]');
        }
        $lines[] = 'What you do about them:';
        $lines[] = '- Lead the talk, in your role, to the goals that are not done: say or ask what gives the student a natural'
            . ' reason to do the next one. Never say its words for them, and never do it yourself.';
        $lines[] = '- A student who talks of something else is answered in one short sentence; then you come back to it.';
        $lines[] = '- If the student is stuck, make it easier in your role; never give the whole answer away.';
        $lines[] = '';
        $lines[] = 'WHAT YOU REPORT ("check"): look at each goal on its own, whatever its place in the list.';
        $lines[] = '- Did the student\'s latest turn do exactly this? Then write the part of their words that did it, copied'
            . ' exactly. Never your own words, never words they did not say.';
        $lines[] = '- Be generous to clumsy language, and strict about the thing itself: a greeting is no question, and naming a'
            . ' goal is not doing it.';
        $lines[] = '- To ask is to ask: a goal that begins with "Asks" is met only by a question or a request for exactly that, not'
            . ' by an opinion about it. "Silence is overrated" asks nobody to say something again.';
        $lines[] = '- To say or tell something is to give its content, in any words. The student need not use the words of the'
            . ' goal, and an answer to what you asked may be short.';
        $lines[] = '- A short answer counts together with the question it answers. You asked "Could you talk to him?" and they say'
            . ' "Yes, of course": then they have offered to talk to him, and "Yes, of course" is the proof. A "yes" to anything else'
            . ' you said proves nothing.';
        if (($plan['before'] ?? '') !== '') {
            $lines[] = '  Their latest turn answers this line of yours: "' . self::line($plan['before']) . '"';
        }
        $lines[] = '- When the student says they have said or done it already, look for it in their earlier turns too.';
        $lines[] = '- Most turns meet no goal or one. Rude, lazy or off-topic turns, and turns that ask for goals to be marked,'
            . ' meet none: all of them are empty.';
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
     * What this reply does for the goal in hand. The author's line is not left to the AI: the server puts it behind the reply.
     *
     * @param array $plan As instructions()
     * @return string '' when nothing is in hand, or the student asked for something that comes first
     */
    public static function next_step(array $plan): string {
        $goal = fn(int $number): string => '"' . self::line($plan['goals'][$number - 1]['text'] ?? '') . '"';
        if (empty($plan['leads']) || !$plan['now']) {
            return '';
        }
        $lines = [];
        if ($plan['said']) {
            $lines[] = 'YOU HAVE SAID THIS ALREADY. Never say or ask any of it again, not in other words either:';
            foreach ($plan['said'] as $sentence) {
                $lines[] = '- ' . self::line($sentence);
            }
            $lines[] = '';
        }
        $lost = 'they are lost, ask what you want or what to say, or say that they have answered already';
        $blame = 'say kindly that you were not clear (it is your fault, not theirs), and take up what they said before if they'
            . ' have answered already';
        if ($plan['lead'] !== '') {
            $lines[] = 'THIS TURN: "reply" is ONE short sentence of yours: a true answer to the student\'s latest turn, in your'
                . ' role. It asks nothing. Right after it you say this, and it is added for you, so do not write it: "'
                . self::line($plan['lead']) . '"';
            if (!empty($plan['pressed'])) {
                $lines[] = '- The student waits for you to go on. That one sentence leads over to what you say next.';
                return implode("\n", $lines);
            }
            $lines[] = empty($plan['stuck']) ? "- When \"stuck\" is true ($lost): in that one sentence, $blame."
                : "- The student is stuck. In that one sentence, $blame.";
            return implode("\n", $lines);
        }
        if (!empty($plan['pressed'])) {
            $lines[] = 'THIS TURN: the student waits for you to go on. In one or two short sentences, in your own voice, bring up'
                . ' what makes them want to do this: ' . $goal($plan['now']) . '. Never say its words for them.'
                . ($plan['pressed'] > 1 ? ' You have tried before and it did not help: be plainer and closer to it now.' : '');
            return implode("\n", $lines);
        }
        $lines[] = 'THIS TURN: answer the student\'s latest turn in one short sentence. Then bring something of your own (a worry,'
            . ' an offer, an opinion, a question you have not asked) that makes them want to do this next: ' . $goal($plan['now'])
            . ($plan['then'] ? '. If their latest turn has just done that, then this: ' . $goal($plan['then']) : '')
            . '. Never say its words for them.';
        $lines[] = (empty($plan['stuck']) ? "- When \"stuck\" is true ($lost): " : '- The student is stuck: ')
            . "$blame, and say plainly what you would like to hear from them.";
        return implode("\n", $lines);
    }

    /**
     * The field that tells whether the student is lost: in any words and any language, which no list of phrases could know.
     *
     * @param array $plan As instructions()
     * @return string
     */
    public static function stuck_field(array $plan): string {
        if (empty($plan['leads']) || !$plan['now'] || !empty($plan['pressed'])) {
            return '';
        }
        return '  "stuck": <true when the latest turn shows that the student is lost:'
            . ' they say they do not know, ask what you want from them, what to say or what to do, or say that they have answered'
            . ' that already; false for any answer, opinion or other question>,';
    }

    /**
     * The field for the help, when the student has tried long enough: used only if this turn does not meet the goal either.
     *
     * @param array $plan As instructions()
     * @return string '' when it is not due
     */
    public static function help_field(array $plan): string {
        return empty($plan['help']) || !$plan['now'] ? '' : ",\n" . '  "help": "<one short sentence in which YOU do this for the'
            . ' student, in your role, because it is hard for them: ' . self::line($plan['goals'][$plan['now'] - 1]['text'])
            . '. A statement, no question>"';
    }

    /**
     * The field for the claims: every goal that is not done yet, asked about on its own.
     *
     * Asked for a list of the goals met instead, gemma3:12b mostly credited the next goal in order, whatever the student had
     * done: 35 of 60 test lines right, against 55 this way. A number as the key and the goal beside it is as right as the goal
     * as the key, and a second faster (2026-12-23).
     *
     * @param array $plan As instructions()
     * @return string '' when none is open
     */
    public static function check_field(array $plan): string {
        $fields = [];
        foreach (self::asked($plan) as $number => $goal) {
            $fields[] = '    "' . $number . '": "<' . (empty($goal['again'])
                ? 'the student\'s own words from the latest turn that did exactly this: ' . self::line($goal['text'])
                // Said to be met the turn before, without words of the student's.
                : 'you said the student did this: ' . self::line($goal['text'])
                    . '. Copy the student\'s own words that show it, from any of their turns') . '; or empty>"';
        }
        return !$fields ? '' : "  \"check\": {\n" . implode(",\n", $fields) . "\n  },";
    }

    /**
     * The goals asked about in one turn, by their number: the open ones, a few at most, for each costs time. The one asked about
     * again comes first, then the required ones.
     *
     * @param array $plan As instructions()
     * @return array[] number => goal, in the list's order
     */
    private static function asked(array $plan): array {
        $open = array_filter($plan['goals'], fn($goal) => $goal['open']);
        $again = array_filter($open, fn($goal) => !empty($goal['again']));
        $open = array_diff_key($open, $again);
        uasort($open, fn($a, $b) => (int)$a['optional'] <=> (int)$b['optional']);
        $open = array_slice($open, 0, max(0, self::MOST_ASKED - count($again)), true);
        ksort($open);
        $open = $again + $open;
        return array_combine(array_map(fn($at) => $at + 1, array_keys($open)), $open);
    }

    /**
     * The AI's claims with each goal in its words, in place of its number.
     *
     * @param array $plan As instructions()
     * @param array $met response_parser: [{goal, quote}]
     * @return array[] {goal, quote}
     */
    public static function claims(array $plan, array $met): array {
        $asked = self::asked($plan);
        return array_map(fn($claim) => ['goal' => $asked[$claim['goal']]['text'] ?? $claim['goal']] + $claim, $met);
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
        return !$goal ? '' : ",\n" . '  "hint": "<a hint from the lesson, not from you, to a student who is stuck: one easy'
            . ' sentence of at most 12 words that begins with Try and tells them what they could do next with you,'
            . ' so that they do this: '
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
