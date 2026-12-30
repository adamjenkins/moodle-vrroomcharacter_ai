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
     *     before: string, marked: string} (conversation_manager::plan())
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
        if ($plan['ends'] === '') {
            $lines[] = '- The talk is not over while goals are open: no goodbye, no last words, and send the student nowhere yet.'
                . ' When they answered something else than you asked, ask for it again in other words.';
        }
        $lines[] = '';
        $lines[] = 'WHAT YOU REPORT ("check"): look at each goal on its own, whatever its place in the list.';
        $lines[] = '- Did the student\'s latest turn do exactly this? Then write the part of their words that did it, copied'
            . ' exactly. Never your own words, never words they did not say.';
        $lines[] = '- Be generous to clumsy language, and strict about the thing itself: a greeting is no question, and naming a'
            . ' goal is not doing it.';
        $lines[] = '- To ask is to ask: a goal that begins with "Asks" is met only by a question or a request for exactly that, not'
            . ' by an opinion about it. "Silence is overrated" asks nobody to say something again.';
        $lines[] = '- To say or tell something is to give its content, in any words. The student need not use the words of the'
            . ' goal, and an answer to what you asked may be short, a guess, a joke or half a question: when its content is right,'
            . ' it counts. "Some old coin, I suppose?" says that it was a coin.';
        $lines[] = '- A short answer counts together with the question it answers. You asked "Could you talk to him?" and they say'
            . ' "Yes, of course": then they have offered to talk to him, and "Yes, of course" is the proof. But "Yes" to'
            . ' "Is it cold in here?" only says that it is cold: it is not kind, offers nothing and asks nothing, so it meets no'
            . ' other goal. Look at "means" before you take a "yes" for a proof.';
        if (($plan['before'] ?? '') !== '') {
            $lines[] = '  Their latest turn answers this line of yours: "' . self::line($plan['before']) . '"';
        }
        if (!empty($plan['holds'])) {
            $lines[] = '- A goal is met by what the student said, also when you disagree, know better or do not like it.';
        }
        $lines[] = '- When the student says they have said or done it already, look for it in their earlier turns too.';
        // The words "Boy... silent... good?" had met the goal of letting him ask (2026-12-24).
        $lines[] = '- The opposite of a goal does not meet it: "Keep the door shut" does not say that it may be opened, and'
            . ' "Not me" offers no help. "I don\'t know" says nothing.';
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
        // Told to say the last words itself, gemma3:12b said them in words of its own, and the author's came behind (2026-12-24).
        $end = $plan['closing'] === ''
            ? 'answer the student in one short sentence, then say goodbye in your role. Ask nothing: they cannot answer any more.'
            : '"reply" is ONE short sentence that takes up what the student has just said. No question, no thanks, no goodbye.'
                . ' What they ask you is answered in "answer". Right after it you say your last words, and they are added for you,'
                . ' so do not write them: "'
                . self::line($plan['closing']) . '"';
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
        $lost = 'they do not know what to say or do, or say that they have answered already';
        $blame = 'say kindly that you were not clear (it is your fault, not theirs; they are never rude or'
            . ' slow), and take up what they said before if they have answered already; never say that you do not understand them';
        if ($plan['lead'] !== '') {
            // Longer, it was where nearly every mistake stood: wrong facts, a yes to a wrong guess (32 talks, 2026-12-24).
            $lines[] = 'THIS TURN: "reply" is ONE very short reaction to the student\'s latest turn, eight words at most, in your'
                . ' role, about the very thing they said: sorry at something bad (also when they only say yes to it), amused at a'
                . ' joke, glad only at something good. A name, a number or a choice is said back, not praised and not called right.'
                . ' It asks nothing, wants nothing from them and tells no fact: no number, time, place or name they have'
                . ' not just said. Those belong in "answer", when the student asks you something. When "check" shows that they have'
                . ' done a goal, they have answered, however unsure they sound: let them hear that you heard it;'
                . ' never "Oh dear" then.'
                . ' Right after it you say this, and it is added for you, so write it neither in "reply" nor in "answer": "'
                . self::line($plan['lead']) . '"';
            if (!empty($plan['pressed'])) {
                $lines[] = '- The student waits for you to go on. That one sentence leads over to what you say next.';
                return implode("\n", $lines);
            }
            $lines[] = empty($plan['stuck']) ? "- Only when \"stuck\" is true ($lost): in that one sentence, $blame. When they"
                . ' have answered you, you were clear: say nothing of that kind.'
                : "- The student is stuck. In that one sentence, $blame.";
            return implode("\n", $lines);
        }
        if (!empty($plan['pressed'])) {
            $lines[] = 'THIS TURN: the student waits for you to go on. In one or two short sentences, in your own voice, bring up'
                . ' what makes them want to do this: ' . $goal($plan['now']) . '. Never say its words for them.'
                . ($plan['pressed'] > 1 ? ' You have tried before and it did not help: be plainer and closer to it now.' : '');
            return implode("\n", $lines);
        }
        // With "help" the goal in hand is done: the reply goes on to the one after it.
        $next = !empty($plan['help']) && $plan['then'] ? $plan['then'] : $plan['now'];
        $lines[] = 'THIS TURN: answer the student\'s latest turn in one short sentence that takes up'
            . ' the very thing they said, also when it is funny or odd. When it is bad for somebody, also when they only say yes to'
            . ' it (look at "means"), that sentence is worried or sorry, never "Good". Then bring something of your own (a worry,'
            . ' an offer, an opinion, a question you have not asked) that makes them want to do this next: ' . $goal($next)
            . ($plan['then'] && $next !== $plan['then']
                ? '. If their latest turn has just done that, then this: ' . $goal($plan['then']) : '')
            . '. Never say its words for them.';
        $lines[] = (empty($plan['stuck']) ? "- When \"stuck\" is true ($lost): " : '- The student is stuck: ')
            . "$blame, and help with what you asked: say plainly what you would like to"
            . ' hear, and where they can find it, or give them two things to choose from. Never ask whether they understood.';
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
        // Called "lost" and no more, it took in "Who is he?" 22 times of 35 (gemma4:e4b, 2026-12-31).
        return '  "stuck": <true only when the student does not know what to say or do in this talk: they say so, ask what you want'
            . ' from them, what to say or what to do, ask for their goal or for the answer to what you asked, or say that they'
            . ' have answered that already; false for a question about a person, a thing, a word or what was just said, however'
            . ' short: that question belongs in "asked"; false too for any answer or opinion>,';
    }

    /**
     * The field with the words that only say that the student is lost. It comes after the goals: before them, gemma3:12b put
     * "Tile... boy... question? I don't know." there whole and saw no answer in it (2026-12-24).
     *
     * @param array $plan As instructions()
     * @return string
     */
    public static function lost_field(array $plan): string {
        return self::stuck_field($plan) === '' ? ''
            : '  "lost": "<only when stuck is true: the words of the latest turn that say so, copied, without any answer, guess'
                . ' or other question beside them; else empty>",';
    }

    /**
     * The field that says what the latest turn means after the line it answers, before the goals are judged. Without it gemma3:12b
     * took a "Yes" to anything for a goal, 8 times of 8, and called bad news good (2026-12-24).
     *
     * @param array $plan As instructions()
     * @return string '' when the student pressed Hint, or nothing was said before
     */
    public static function means_field(array $plan): string {
        return !empty($plan['pressed']) || ($plan['before'] ?? '') === '' ? ''
            : '  "means": "<what the student tells you with that, in one short full sentence, together with your line it answers:'
                . ' \'Yes\' after \'Is it cold in here?\' means \'It is cold in here.\'>",';
    }

    /**
     * The fields for a question of the student's and its answer, which stands before the author's line. Told in one field to
     * react and to tell no fact, gemma3:12b left the question open or put it off (2026-12-24).
     *
     * @param array $plan As instructions()
     * @return string '' when the student has said nothing, or something else comes first
     */
    public static function answer_field(array $plan): string {
        return self::stuck_field($plan) === '' && ($plan['ends'] === '' || !empty($plan['pressed'])) ? ''
            : '  "asked": "<' . (($plan['marked'] ?? '') === ''
                ? 'the question in the latest turn that waits for an answer from you, copied; empty when they ask you nothing,'
                    . ' or only what to say or do, for the goal or for the answer'
                // Asked to look for a question, gemma3:12b passed 11 of 54 over; shown it, none (2026-12-25). It takes a guess for
                // one too: spoken::is_proof().
                : 'they said "' . self::line($plan['marked']) . '": copy it here when they want to hear something from you with it;'
                    . ' empty only when it is their own answer or guess to what you asked, or when it asks what to say or do,'
                    . ' for the goal or for the answer')
                . '>",' . "\n"
                . (!empty($plan['word'])
                    // No role explains a word: told to answer from it, gemma3:12b left this empty 9 times of 10; so, never in 12.
                    ? '  "answer": "<what that word means, in one short and easy sentence>",'
                    // With "Do you like your job?" beside another question, 4 answers of 10 were about something else (2026-12-25).
                    : '  "answer": "<only when asked is not empty: your true answer to every question in it, one short sentence'
                        . ' each, from your role and what you are sure of. What you like, feel or think you always know: say it'
                        . ' plainly. When a fact is asked and these do not tell it, say in your own way that you do not know.'
                        . ' Never put it off, never ask back>",');
    }

    /**
     * How long the reply is. "One to three sentences" beside the order to react shortly had gemma3:12b write the author's line
     * there and no reaction (a name, 3 times of 3, 2026-12-24).
     *
     * @param array $plan As instructions()
     * @return string
     */
    public static function reply_size(array $plan): string {
        return !empty($plan['leads']) && $plan['lead'] !== ''
            ? 'only the one short sentence of THIS TURN and nothing of the line that is added behind it' : 'one to three sentences';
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
            . '. A statement, no question, with the facts of your role and no others>"';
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
            $text = self::line($goal['text']);
            // Strict the first time; generous once the student has tried, for a right answer not seen leaves them stuck.
            $fields[] = '    "' . $number . '": "<' . match (true) {
                !$goal['open'] => "done before: $text -> words copied out of \"latest\" that do it once more, or empty>\"",
                // Said to be met the turn before, without words of the student's.
                !empty($goal['again']) => "you said the student did this: $text -> the student's own words that show it,"
                    . ' copied from any of their turns, or empty>"',
                !empty($goal['tried']) => 'words copied out of "latest" above, not out of this goal, that did exactly this: '
                    . "$text; or empty>\"",
                // Of five wordings the one without a false tick; where it copies the goal's words, it is asked again (2026-12-24).
                default => "the student's own words from the latest turn that did exactly this: $text; or empty>\"",
            };
        }
        return !$fields ? '' : "  \"check\": {\n" . implode(",\n", $fields) . "\n  },";
    }

    /**
     * The goals asked about in one turn, by their number: the open ones, a few at most, for each costs time. The one asked about
     * again comes first, then the required ones, and those done before last.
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
        // What the student says about a goal done before belongs there: without that place it was put into the next open one
        // (gemma3:12b, 7 times of 8, 2026-12-24).
        $open = $open ? $open + array_filter($plan['goals'], fn($goal) => !$goal['open']) : [];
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
