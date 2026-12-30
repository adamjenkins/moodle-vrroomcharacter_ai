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

namespace vrroomcharacter_ai\external;

use core_external\external_api;
use vrroomcharacter_ai\fixtures_trait;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\lostwords;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of lost words in a talk: every way a line comes in, what the AI is sent, what is stored, counted and shown.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(lostwords::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(conversation_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(say::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(repair::class)]
final class lostwords_test extends \advanced_testcase {
    use fixtures_trait;

    /** The room gives the note at once. */
    const AT_ONCE = ['on' => 'start'];
    /** The room gives it when the officer's talk has come to its goal. */
    const AFTER_THE_GOAL = ['on' => 'objective_completed', 'objective' => 'talk'];

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * A room whose officer does not hear "sorry" and "forgive me" from who holds the note.
     *
     * @param array $ai More on the card
     * @param array $gives When the note is given
     * @param array $extra More on the character
     * @return \stdClass setup_room()
     */
    private function setup_note(array $ai = [], array $gives = self::AT_ONCE, array $extra = []): \stdClass {
        global $DB;
        $ai += ['steps' => 9, 'lostwords' => [['item' => 'n_sorry', 'words' => ['sorry', 'forgive me']]]];
        $fx = $this->setup_room([self::ai_character($ai, $extra)]);
        $row = $DB->get_record('vrroom_scenes', ['vrroomid' => $fx->vrroom->id], '*', IGNORE_MULTIPLE);
        $scene = json_decode($row->scenejson, true);
        $scene['items'] = [
            ['id' => 'n_sorry', 'name' => 'Lost word: sorry', 'text' => 'Nobody hears sorry from you.'],
            ['id' => 'n_other', 'name' => 'A pebble', 'text' => 'I am sorry, says the pebble.'],
        ];
        $DB->set_field('vrroom_scenes', 'scenejson', json_encode($scene), ['id' => $row->id]);
        $graph = \mod_vrroom\local\instance_manager::get_graph((int)$fx->vrroom->id);
        $graph['rules'] = [['id' => 'r-lose', 'on' => $gives, 'actions' => [['do' => 'give', 'item' => 'n_sorry'],
            ['do' => 'give', 'item' => 'n_other']]]];
        $DB->set_field('vrroom', 'graphjson', json_encode($graph), ['id' => $fx->vrroom->id]);
        $DB->set_field('vrroom_graphs', 'graphjson', json_encode($graph), ['vrroomid' => $fx->vrroom->id]);
        return $fx;
    }

    /**
     * Opens a talk as the student.
     *
     * @param \stdClass $fx
     * @param int $attemptid 0 for a preview
     * @return int The conversation
     */
    private function open(\stdClass $fx, int $attemptid): int {
        return external_api::clean_returnvalue(
            start::execute_returns(),
            start::execute((int)$fx->cm->id, $attemptid, 'c-officer')
        )['conversationid'];
    }

    /**
     * Says a line.
     *
     * @param int $convid
     * @param string $text
     * @param array $places
     * @return array The turn
     */
    private function say(int $convid, string $text, array $places = []): array {
        return external_api::clean_returnvalue(say::execute_returns(), say::execute($convid, $text, -1, $places));
    }

    /**
     * That a request to the AI does not hold the words. Every request says how a character may feel, "worried or sorry", or
     * "sorry at something bad": that is about the character, with or without lost words.
     *
     * @param string $request
     * @return void
     */
    private function assert_not_sent(string $request): void {
        $this->assertNotSame('', $request);
        $request = str_replace(['worried or sorry', 'sorry at something bad'], '', $request);
        $this->assertDoesNotMatchRegularExpression('/sorry|forgive/i', $request);
    }

    /**
     * The student's lines as stored.
     *
     * @param int $convid
     * @return \stdClass[]
     */
    private function lines(int $convid): array {
        global $DB;
        return array_values($DB->get_records('vrroomcharacter_ai_turn', ['convid' => $convid, 'speaker' => 'student'], 'id'));
    }

    /**
     * The request to the AI does not hold the word: not in the line, nor in what is told of the room and the story. What was said
     * is kept for the teacher; the page is told which words.
     *
     * @return void
     */
    public function test_the_request_does_not_hold_the_word(): void {
        $fx = $this->setup_note(['knowsstory' => true]);
        $this->fake_ai([self::reply(0, true, 'Pardon? I heard [...] nothing.')]);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $id = $this->open($fx, $attempt);
        $turn = $this->say($id, 'I am SORRY, please forgive me! I broke the scanner.', [
            ['id' => 't-1', 'name' => 'The sorry stone', 'words' => ''],
            ['id' => 't-2', 'name' => 'The scanner', 'words' => 'sorry scanner'],
        ]);
        $this->assertSame(['SORRY', 'forgive me'], $turn['lost']);
        $this->assertSame('Pardon? I heard ... nothing.', $turn['text']);
        $this->assertCount(1, $this->prompts, 'one call for a turn');
        $this->assertStringContainsString('I am [...], please [...]! I broke the scanner.', $this->prompts[0]);
        $this->assertStringContainsString('WORDS YOU DID NOT HEAR', $this->prompts[0]);
        $this->assertStringContainsString('A pebble', $this->prompts[0]);
        $this->assert_not_sent($this->prompts[0]);

        // What was said before is sent again with each turn, and is still without it.
        $this->assertArrayNotHasKey('lost', $this->say($id, 'I apologise for the scanner.'));
        $this->assert_not_sent($this->prompts[1]);
        $this->assertStringContainsString('I apologise for the scanner.', $this->prompts[1]);

        [$first, $second] = $this->lines($id);
        $this->assertSame('I am [...], please [...]! I broke the scanner.', $first->text);
        $this->assertSame('I am SORRY, please forgive me! I broke the scanner.', $first->said);
        $this->assertSame('[[5,5],[19,10]]', $first->lost);
        $this->assertSame([null, null], [$second->said, $second->lost]);
    }

    /**
     * The server's own record of this student's attempt decides: before the note is given all is heard, from then on it is not, in
     * the lines of before either; another student, who has no note, is heard.
     *
     * @return void
     */
    public function test_only_who_holds_the_note(): void {
        $fx = $this->setup_note(['steps' => 1], self::AFTER_THE_GOAL);
        $this->fake_ai([self::reply(1), self::reply(0), self::reply(0), self::reply(1)]);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $turn = $this->say($this->open($fx, $attempt), 'Sorry, here it is.');
        $this->assertSame('goal', $turn['done']);
        $this->assertArrayNotHasKey('lost', $turn);
        $this->assertStringContainsString('Sorry, here it is.', $this->prompts[0]);

        $this->assertSame(['Sorry'], $this->say($this->open($fx, $attempt), 'Sorry, again.')['lost']);
        $this->assert_not_sent($this->prompts[1]);

        $other = $this->getDataGenerator()->create_and_enrol($fx->course, 'student');
        \core_ai\manager::user_policy_accepted((int)$other->id, $fx->context->id);
        $this->setUser($other);
        $turn = $this->say($this->open($fx, (int)$this->attempt($fx, $other)->id), 'Sorry, here it is.');
        $this->assertArrayNotHasKey('lost', $turn);
        $this->assertStringContainsString('Sorry, here it is.', $this->prompts[2]);
    }

    /**
     * A word lost in the middle of a talk is gone from what was said before it, too.
     *
     * @return void
     */
    public function test_lines_said_before(): void {
        $lost = new lostwords(['sorry']);
        $lines = [(object)['id' => 1, 'speaker' => 'student', 'text' => 'Sorry.'],
            (object)['id' => 2, 'speaker' => 'character', 'text' => 'Sorry?']];
        $heard = $lost->lines($lines);
        $this->assertSame(['[...].', 'Sorry?'], array_column($heard, 'text'), 'the character says what it likes');
        $this->assertSame('Sorry.', $lines[0]->text, 'the record is not touched');
    }

    /**
     * Nothing left: the character is told that it heard nothing. It proves nothing, is no try, and no sign of being lost, whatever
     * the model says.
     *
     * @return void
     */
    public function test_nothing_left(): void {
        global $DB;
        $fx = $this->setup_note();
        $this->fake_ai([['askedway' => true] + self::reply(1, true, 'Your lips move, and I hear nothing.')]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $turn = $this->say($id, 'Sorry! Sorry?');
        $this->assertSame('Your lips move, and I hear nothing.', $turn['text']);
        $this->assertEqualsWithDelta(0, $turn['progress'], 0.001);
        $this->assertStringContainsString('THIS TURN: you saw the lips', $this->prompts[0]);
        $this->assert_not_sent($this->prompts[0]);
        [$line] = $this->lines($id);
        $this->assertSame(['[...]?', 'Sorry! Sorry?', null, 0], [$line->text, $line->said, $line->signs, (int)$line->attempt]);
        $conv = $DB->get_record('vrroomcharacter_ai_conv', ['id' => $id]);
        $this->assertEquals([0, 0, 0], [$conv->progress, $conv->turns, $conv->attempts]);
        // Asking the character to say it again with a lost word is no such strategy.
        $this->assertArrayNotHasKey('counted', $turn);
    }

    /**
     * A goal is met by what the character heard, not by what was said: also when the model claims the word. In other words it is.
     *
     * @return void
     */
    public function test_goals_go_by_what_was_heard(): void {
        global $DB;
        $goals = [['id' => 'g1', 'text' => 'Says they regret it'], ['id' => 'g2', 'text' => 'Offers to mend it']];
        $fx = $this->setup_note(['goals' => $goals]);
        $answer = fn(string $quote) => ['reply' => 'Hm.', 'mood' => 'sad', 'gesture' => '', 'check' => [1 => $quote, 2 => '']];
        $this->fake_ai([$answer('I am sorry'), $answer('sorry'), $answer('I apologise')]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->assertSame(0, $this->say($id, 'I am sorry about the scanner.')['goals']['met']);
        $this->assertSame(0, $this->say($id, 'Sorry!')['goals']['met']);
        $this->assertSame(1, $this->say($id, 'I apologise for the scanner.')['goals']['met']);
        $this->assertSame(['I apologise'], $DB->get_fieldset_select('vrroomcharacter_ai_goal', 'quote', 'quote IS NOT NULL'));
        $this->assert_not_sent(implode(' ', $this->prompts));
    }

    /**
     * The other ways to the AI: Hint and a silence send the talk so far; the author's line when the AI does not answer.
     *
     * @return void
     */
    public function test_hint_silence_and_no_ai(): void {
        $goals = [['id' => 'g1', 'text' => 'Says they regret it', 'leads' => ['What do you say to me?', 'And the scanner?']],
            ['id' => 'g2', 'text' => 'Offers to mend it', 'leads' => ['Who will mend it?']]];
        $fx = $this->setup_note(['goals' => $goals]);
        $this->fake_ai([['reply' => 'Hm.', 'check' => [1 => '', 2 => '']]]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->say($id, 'Sorry for the scanner.');
        foreach ([true, false] as $pressed) {
            external_api::clean_returnvalue(bring::execute_returns(), bring::execute($id, $pressed));
        }
        $this->assert_not_sent(implode(' ', $this->prompts));

        $this->failing_ai();
        $this->assertSame(['sorry'], $this->say($id, 'So sorry, officer.')['lost'], 'the author has a line for this');
        $this->resetDebugging();
        $lines = $this->lines($id);
        $line = end($lines);
        $this->assertSame(['So [...], officer.', 'So sorry, officer.'], [$line->text, $line->said]);
    }

    /**
     * A line sent again after an error goes the same way.
     *
     * @return void
     */
    public function test_a_retry(): void {
        $fx = $this->setup_note();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->failing_ai();
        try {
            $this->say($id, 'I am sorry.');
            $this->fail('no answer');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:aifailed', $e->errorcode);
        }
        $this->resetDebugging();
        $this->fake_ai([self::reply(0)]);
        $this->assertSame(['sorry'], $this->say($id, 'I am sorry.')['lost']);
        $this->assert_not_sent($this->prompts[0]);
    }

    /**
     * Asking for a repeat after a glitch: with a lost word alone nothing was asked; with other words it is, and the page is told.
     *
     * @return void
     */
    public function test_repair(): void {
        $fx = $this->setup_note(['glitches' => 'static: Kzzt...', 'glitchfirst' => 1, 'glitchevery' => 2]);
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->assertArrayHasKey('glitch', $this->say($id, 'Here is my laptop.'));
        $repair = fn(string $text) => external_api::clean_returnvalue(repair::execute_returns(), repair::execute($id, $text));
        $this->assertSame(['repair' => false, 'counted' => ''], $repair('Sorry?'));
        $answer = $repair('Sorry, what was that?');
        $this->assertTrue($answer['repair']);
        $this->assertSame(['Sorry'], $answer['lost']);
        $this->assertCount(1, $this->prompts);
    }

    /**
     * A teacher's preview has no attempt, so no note and nothing lost.
     *
     * @return void
     */
    public function test_a_preview(): void {
        $fx = $this->setup_note();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->teacher);
        $this->assertArrayNotHasKey('lost', $this->say($this->open($fx, 0), 'I am sorry.'));
    }

    /**
     * A card that came with a word for help, past the check: that word is heard all the same.
     *
     * @return void
     */
    public function test_help_is_heard_all_the_same(): void {
        $fx = $this->setup_note(['lostwords' => [['item' => 'n_sorry', 'words' => ['sorry', 'help', 'please stop']]]]);
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->assertSame(['Sorry'], $this->say($id, 'Sorry, help! Please stop.')['lost']);
        $this->assertStringContainsString('[...], help! Please stop.', $this->prompts[0]);
    }

    /**
     * The teacher's transcript has the whole line, the lost words marked, and says it in words.
     *
     * @return void
     */
    public function test_the_transcript(): void {
        global $DB, $PAGE;
        $fx = $this->setup_note();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->say($id, 'Is 3 < 4? Sorry & forgive me.');
        $PAGE->set_url('/');
        $transcript = new \vrroomcharacter_ai\output\transcript(
            $DB->get_record('vrroomcharacter_ai_conv', ['id' => $id]),
            $fx->student,
            'Officer'
        );
        $output = $PAGE->get_renderer('core');
        $html = $output->render_from_template('vrroomcharacter_ai/transcript', $transcript->export_for_template($output));
        $line = preg_replace('/\s+/', ' ', $html);
        $this->assertStringContainsString('Is 3 &lt; 4? <s>Sorry</s> &amp; <s>forgive me</s>.', $line);
        $this->assertStringContainsString('not heard: Sorry, forgive me', $line);
        $this->assertStringNotContainsString('[...]', $line);
    }

    /**
     * An officer with goals and lines of the author's that lead to them.
     *
     * @param array $answers What the AI answers: [reply, the goal it claims or 0, the words for it, other fields], or its raw text
     * @param array $ai More on the card
     * @return int The conversation
     */
    private function lead(array $answers, array $ai = []): int {
        $fx = $this->setup_note($ai + ['goals' => [
            ['id' => 'g1', 'text' => 'Says they broke the scanner', 'leads' => ['What happened here?', 'Who was at my scanner?']],
            ['id' => 'g2', 'text' => 'Offers to mend it', 'leads' => ['Who will mend it?', 'I need it by noon.']],
        ]]);
        $this->fake_ai(array_map(fn($answer) => is_string($answer) ? $answer : ($answer[3] ?? [])
            + ['reply' => $answer[0], 'mood' => 'sad', 'gesture' => '',
            'check' => ($answer[1] ? [$answer[1] => $answer[2]] : []) + [1 => '', 2 => '']], $answers));
        $this->setUser($fx->student);
        return $this->open($fx, (int)$this->attempt($fx)->id);
    }

    /**
     * How many of the author's lines count as said, for each goal.
     *
     * @return int[]
     */
    private function said_leads(): array {
        global $DB;
        return array_map('intval', array_values($DB->get_records_menu('vrroomcharacter_ai_goal', null, 'id', 'id, leads')));
    }

    /**
     * Who missed a word asks for it, and nothing else: the author's line waits, is not counted as said, and comes with the next
     * line that is heard whole. Nor is the line of before said again.
     *
     * @return void
     */
    public function test_a_gap_holds_the_authors_line_back(): void {
        $id = $this->lead([['Good day.', 0, ''], ['You are what? I missed that.', 0, ''], ['Then tell me.', 0, '']]);
        $this->assertSame('Good day. What happened here?', $this->say($id, 'Hello officer.')['text']);
        $this->assertSame([1, 0], $this->said_leads());

        $this->assertSame('You are what? I missed that.', $this->say($id, 'I am sorry about it.')['text']);
        $this->assertSame([1, 0], $this->said_leads());
        $this->assertStringNotContainsString('Who was at my scanner?', $this->prompts[1]);
        $this->assertStringNotContainsString('eight words at most', $this->prompts[1]);

        $this->assertSame('Then tell me. Who was at my scanner?', $this->say($id, 'I feel bad about it.')['text']);
        $this->assertSame([2, 0], $this->said_leads());
    }

    /**
     * The same when what was heard ticks a goal: the tick counts, and neither the next goal's line nor the old one's is added.
     *
     * @return void
     */
    public function test_a_gap_beside_a_goal_met(): void {
        $id = $this->lead([['Good day.', 0, ''], ['I missed the end.', 1, 'I broke the scanner'], ['I see.', 0, '']]);
        $this->say($id, 'Hello officer.');
        $turn = $this->say($id, 'I broke the scanner, sorry.');
        $this->assertSame(1, $turn['goals']['met']);
        $this->assertSame('I missed the end.', $turn['text']);
        $this->assertSame([1, 0], $this->said_leads());
        $this->assertSame('I see. Who will mend it?', $this->say($id, 'It was an accident.')['text']);
        $this->assertSame([1, 1], $this->said_leads());
    }

    /**
     * A line of the author's that was cut off comes again; held back for a gap it is still to come.
     *
     * @return void
     */
    public function test_a_gap_after_a_line_cut_off(): void {
        $id = $this->lead([['Good day.', 0, ''], ['You are what?', 0, ''], ['I see.', 0, '']]);
        $this->say($id, 'Hello officer.');
        $turn = external_api::clean_returnvalue(say::execute_returns(), say::execute($id, 'I am sorry about it.', 3, []));
        $this->assertSame('You are what?', $turn['text']);
        $this->assertSame([0, 0], $this->said_leads());
        $this->assertSame('I see. What happened here?', $this->say($id, 'I feel bad about it.')['text']);
    }

    /**
     * An answer without a reply: the author's line stands alone, never behind a "…"; in a turn with a gap the answer to a question
     * is said when there is one, else the author's next line, which then counts as said.
     *
     * @return void
     */
    public function test_an_empty_reply_is_never_all_there_is(): void {
        $id = $this->lead([['', 0, ''], ['', 0, '', ['answer' => 'It is a fine machine.']], ['...', 0, '']]);
        $this->assertSame('What happened here?', $this->say($id, 'Hello officer.')['text']);
        $this->assertSame([1, 0], $this->said_leads());
        $this->assertSame('It is a fine machine.', $this->say($id, 'I am sorry about it.')['text']);
        $this->assertSame([1, 0], $this->said_leads());
        $this->assertSame('Who was at my scanner?', $this->say($id, 'I am so sorry.')['text']);
        $this->assertSame([2, 0], $this->said_leads());
        $this->assertCount(3, $this->prompts, 'one call for a turn');
    }

    /**
     * What an empty reply comes with counts all the same: the goal it reports is ticked, and the next goal's line is said.
     *
     * @return void
     */
    public function test_an_empty_reply_beside_a_goal_met(): void {
        $id = $this->lead([['', 1, 'I broke the scanner']]);
        $turn = $this->say($id, 'I broke the scanner, sorry.');
        $this->assertSame('Who will mend it?', $turn['text']);
        $this->assertSame(1, $turn['goals']['met']);
        $this->assertSame([0, 1], $this->said_leads());
    }

    /**
     * An answer that breaks off is none: it is not read aloud, and the author's line is said as when the AI does not answer. Words
     * outside of any JSON are a reply, as before.
     *
     * @return void
     */
    public function test_an_answer_that_breaks_off(): void {
        $id = $this->lead(['{"latest": "I broke the scanner", "check": {"1": "I broke the sca', 'Well, well.']);
        $turn = $this->say($id, 'I broke the scanner, sorry.');
        $this->assertSame('What happened here?', $turn['text']);
        $this->assertSame(0, $turn['goals']['met']);
        $this->assertSame([1, 0], $this->said_leads());
        $this->assertSame('Well, well. Who was at my scanner?', $this->say($id, 'I feel bad.')['text']);
    }

    /**
     * Hint with an empty reply: the author's line alone.
     *
     * @return void
     */
    public function test_an_empty_reply_to_hint(): void {
        $id = $this->lead([['', 0, '']]);
        $turn = external_api::clean_returnvalue(bring::execute_returns(), bring::execute($id, true));
        $this->assertSame('What happened here?', $turn['text']);
    }

    /**
     * Without a line of the author's the script takes over from an empty reply, as when the AI does not answer; nothing is stored.
     *
     * @return void
     */
    public function test_an_empty_reply_and_no_authors_line(): void {
        global $DB;
        $fx = $this->setup_note();
        $this->fake_ai([self::reply(1, true, '')]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $id = $this->open($fx, (int)$attempt->id);
        try {
            $this->say($id, 'Here is my laptop.');
            $this->fail('nothing was answered');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:aifailed', $e->errorcode);
        }
        $this->assertTrue(conversation_manager::fell_back((int)$attempt->id, 'c-officer'));
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_turn', ['convid' => $id, 'speaker' => 'student']));
    }

    /**
     * When a line with a gap ends the talk, nobody can answer any more: the person says the closing words and does not ask.
     *
     * @return void
     */
    public function test_a_gap_in_the_line_that_ends_the_talk(): void {
        $asks = 'I missed that. What did you say you would mend?';
        $answers = [['Hm.', 1, 'I broke the scanner'], [$asks, 2, 'I will mend it', ['asked' => '', 'answer' => 'Yes.']]];
        foreach ([[[['text' => 'Off you go.']], $asks, 'Off you go.'], [[], 'You will mend what?', 'I see. Thank you.']] as $case) {
            [$closing, $answers[1][0], $says] = $case;
            $id = $this->lead($answers, ['closing' => $closing]);
            $this->say($id, 'I broke the scanner.');
            $turn = $this->say($id, 'I will mend it, sorry.');
            $this->assertSame(['goal', $says], [$turn['done'], $turn['text']]);
        }
    }

    /**
     * With points a line with a gap never ends the talk: it earns the points before the last one, and the next whole line the last.
     *
     * @return void
     */
    public function test_a_gap_never_earns_the_last_point(): void {
        $fx = $this->setup_note(['steps' => 2]);
        $this->fake_ai([self::reply(1, true, 'You are what?'), self::reply(1, true, 'With what?'), self::reply(1)]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $turn = $this->say($id, 'Here is my laptop, sorry.');
        $this->assertSame(['', 'You are what?', 0.5], [$turn['done'], $turn['text'], $turn['progress']]);
        $turn = $this->say($id, 'And the liquids, sorry.');
        $this->assertSame(['', 'With what?', 0.5], [$turn['done'], $turn['text'], $turn['progress']]);
        $turn = $this->say($id, 'And the liquids too.');
        $this->assertSame(['goal', 'Thank you.'], [$turn['done'], $turn['text']]);
    }

    /**
     * Nor does the talk end kindly after many tries on such a line: that waits for the next whole one as well.
     *
     * @return void
     */
    public function test_a_gap_does_not_end_the_talk_after_many_tries(): void {
        $fx = $this->setup_note(['steps' => 9, 'effort' => 2]);
        $this->fake_ai([self::reply(1), self::reply(1, true, 'You are what?'), self::reply(1)]);
        $this->setUser($fx->student);
        $id = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->assertSame('', $this->say($id, 'Here is my laptop.')['done']);
        $this->assertSame('', $this->say($id, 'And the liquids, sorry.')['done']);
        $this->assertSame('effort', $this->say($id, 'And the liquids too.')['done']);
    }
}
