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

use core_external\external_api;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use vrroomcharacter_ai\external\say;
use vrroomcharacter_ai\external\start;
use vrroomcharacter_ai\external\transcribe;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\rate_limiter;
use vrroomcharacter_ai\local\speech\server;
use vrroomcharacter_ai\local\speech\wav;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');
require_once($CFG->libdir . '/tablelib.php');

/**
 * What one person may use, what a teacher has switched off, and what is shown and stored: found in the audits before 0.1.0.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(rate_limiter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(conversation_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(server::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(wav::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\local\ai\ai_client::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\output\conversations_table::class)]
final class safety_test extends \advanced_testcase {
    use fixtures_trait;

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * Opens a talk with the officer.
     *
     * @param \stdClass $fx
     * @param int $attemptid 0 for a teacher's preview
     * @return array
     */
    private function open(\stdClass $fx, int $attemptid): array {
        return external_api::clean_returnvalue(
            start::execute_returns(),
            start::execute((int)$fx->cm->id, $attemptid, 'c-officer')
        );
    }

    /**
     * Says a line.
     *
     * @param array $talk open()
     * @param string $text
     * @return string The error, or '' when the character answered
     */
    private function error_of(array $talk, string $text): string {
        try {
            external_api::clean_returnvalue(say::execute_returns(), say::execute($talk['conversationid'], $text));
            return '';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * Whoever keeps under the limit of the minute reaches that of the hour, and of the day: then the script takes over and its
     * goal counts. The same for a teacher who tries the room out. 0 is no limit.
     *
     * @return void
     */
    public function test_the_hour_and_the_day_have_a_limit(): void {
        $fx = $this->setup_room([self::ai_character(['steps' => 20])]);
        set_config('ratetalkhour', 2, 'vrroomcharacter_ai');
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $talk = $this->open($fx, $attempt);
        $this->assertSame('', $this->error_of($talk, 'One'));
        $this->assertSame('', $this->error_of($talk, 'Two'));
        $this->assertFalse(conversation_manager::fell_back($attempt, 'c-officer'));
        $this->assertSame('error:ratelimit', $this->error_of($talk, 'Three'));
        $this->assertCount(2, $this->prompts, 'the AI is not asked');
        $this->assertTrue(conversation_manager::fell_back($attempt, 'c-officer'), 'the script takes over, its goal counts');
        try {
            $this->open($fx, $attempt);
            $this->fail('Expected error:ratelimit');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:ratelimit', $e->errorcode);
        }

        // The day's, for the teacher.
        set_config('ratetalkhour', 0, 'vrroomcharacter_ai');
        set_config('ratetalkday', 1, 'vrroomcharacter_ai');
        $this->setUser($fx->teacher);
        $talk = $this->open($fx, 0);
        $this->assertSame('', $this->error_of($talk, 'One'));
        $this->assertSame('error:ratelimit', $this->error_of($talk, 'Two'));
        set_config('ratetalkday', 0, 'vrroomcharacter_ai');
        $this->assertSame('', $this->error_of($talk, 'Three'));
    }

    /**
     * The limits as the site is delivered: a pace the minute allows ends at the hour's limit, then at the day's.
     *
     * @return void
     */
    public function test_the_limits_as_delivered(): void {
        $this->resetAfterTest();
        $count = function (string $service, int $from, int $seconds): int {
            $allowed = 0;
            for ($at = $from; $at < $from + $seconds; $at += 4) {
                try {
                    rate_limiter::check($service, 7, $at);
                    $allowed++;
                } catch (\moodle_exception $e) {
                    $this->assertSame('error:ratelimit', $e->errorcode);
                }
            }
            return $allowed;
        };
        $this->assertSame(300, $count('talk', 1000000, HOURSECS));
        $this->assertSame(700, $count('talk', 1000000 + HOURSECS, 5 * HOURSECS));
        $this->assertSame(1, $count('talk', 1000000 + 2 * DAYSECS, 4));
        $this->assertSame(900, $count('speak', 1000000, HOURSECS));
    }

    /**
     * Bug: a call was given back while another one was being counted, and that one was lost from the count.
     *
     * @return void
     */
    public function test_giving_back_waits_for_its_turn(): void {
        global $CFG;
        $this->resetAfterTest();
        // Locks that hold within one process too.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        set_config('ratetalk', 2, 'vrroomcharacter_ai');
        rate_limiter::check('talk', 7);
        rate_limiter::check('talk', 7);
        $lock = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai_rate')->get_lock('talk_7', 1);
        rate_limiter::give_back('talk', 7);
        $lock->release();
        $this->assertFalse(rate_limiter::allows('talk', 7), 'the list was not touched meanwhile');
        rate_limiter::give_back('talk', 7);
        $this->assertTrue(rate_limiter::allows('talk', 7));
    }

    /**
     * Bug: a line that was told "still thinking", and an opening for which the AI had no place, counted as calls to the AI.
     *
     * @return void
     */
    public function test_what_the_ai_was_not_asked_does_not_count(): void {
        global $CFG;
        $character = self::ai_character();
        $character['dialogue']['lines']['hello']['text'] = '';
        $fx = $this->setup_room([$character]);
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        set_config('answersatonce', 1, 'vrroomcharacter_ai');
        set_config('ratetalk', 1, 'vrroomcharacter_ai');
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;

        $place = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai_answer')->get_lock('answer0', 1);
        $talk = $this->open($fx, $attempt);
        $place->release();
        $this->assertSame(get_string('onemomentopening', 'vrroomcharacter_ai'), $talk['turn']['text']);

        $lock = (new \core\lock\db_record_lock_factory('vrroomcharacter_ai'))->get_lock('conv_' . $talk['conversationid'], 0, 60);
        $this->assertSame('', $this->error_of($talk, 'Hello'));
        $lock->release();
        $this->assertSame([], $this->prompts);
        $this->assertTrue(rate_limiter::allows('talk', (int)$fx->student->id), 'the one call of this minute is still there');
    }

    /**
     * What a teacher can switch off while a student talks.
     *
     * @return array[]
     */
    public static function switched_off(): array {
        return [
            'AI tools in the course' => ['course', ['enableaitools' => 0]],
            'AI tools in this activity' => ['course_modules', ['enableaitools' => 0]],
            'generating text in this activity' => ['course_modules',
                ['enabledaiactions' => '{"generate_text":0,"summarise_text":1}']],
        ];
    }

    /**
     * Bug: a talk that was open went on after the teacher had switched the AI off, and the switch of the activity was not asked at
     * all. No word of the student's goes to the AI then: the script takes over.
     *
     * @dataProvider switched_off
     * @param string $table
     * @param array $fields
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('switched_off')]
    public function test_the_ai_is_switched_off(string $table, array $fields): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $talk = $this->open($fx, $attempt);
        $this->assertSame('', $this->error_of($talk, 'Hello'));
        $id = $table === 'course' ? $fx->course->id : $fx->cm->id;
        $DB->update_record($table, (object)($fields + ['id' => $id]));
        $this->assertSame('error:aiunavailable', $this->error_of($talk, 'My name is Sam.'));
        $this->assertCount(1, $this->prompts, 'nothing goes to the AI');
        $this->assertTrue(conversation_manager::fell_back($attempt, 'c-officer'));
        $this->assertFalse(\vrroomcharacter_ai\local\ai\ai_client::available($fx->context), 'nor does a new talk begin');
    }

    /**
     * The AI policy is asked for with every line too.
     *
     * @return void
     */
    public function test_without_the_policy_nothing_is_sent(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $talk = $this->open($fx, (int)$this->attempt($fx)->id);
        $DB->delete_records('ai_policy_register', ['userid' => $fx->student->id]);
        \cache::make('core', 'ai_policy')->delete((int)$fx->student->id);
        $this->assertSame('error:aiunavailable', $this->error_of($talk, 'Hello'));
        $this->assertSame([], $this->prompts);
    }

    /**
     * Bug: a recording was limited by its size only: hours of thin sound went to the speech server. Its length is counted in its
     * frames, whatever its head says.
     *
     * @return void
     */
    public function test_a_long_recording_is_refused(): void {
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $talk = $this->open($fx, (int)$this->attempt($fx)->id);
        $heard = array_fill(0, 20, new Response(200, ['Content-Type' => 'application/json'], '{"text":"Hello."}'));
        \core\di::set(
            \core\http_client::class,
            new \core\http_client(['handler' => HandlerStack::create(new MockHandler($heard))])
        );
        set_config('speechurl', 'http://speech.example.org/v1/', 'vrroomcharacter_ai');
        set_config('sttmodel', 'whisper-1', 'vrroomcharacter_ai');
        $send = function (string $type, string $sound) use ($talk): string {
            try {
                return transcribe::execute($talk['conversationid'], $type, base64_encode($sound))['text'];
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };
        $wav = fn(int $seconds) => 'RIFF' . pack('V', 0) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data'
            . pack('V', 0) . str_repeat("\0", 16000 * $seconds);
        // 15 seconds is what the page records.
        $this->assertSame('Hello.', $send('audio/webm;codecs=opus', self::sound('webm', 250)));
        $this->assertSame('Hello.', $send('audio/ogg', self::sound('ogg', 250)));
        $this->assertSame('Hello.', $send('audio/mp4', self::sound('mp4', 703)));
        $this->assertSame('Hello.', $send('audio/wav', $wav(15)));
        $this->assertSame('error:speechfailed', $send('audio/webm', self::sound('webm', 2000)));
        $this->assertSame('error:speechfailed', $send('audio/ogg', self::sound('ogg', 2000)));
        $this->assertSame('error:speechfailed', $send('audio/mp4', self::sound('mp4', 5000)));
        $this->assertSame('error:speechfailed', $send('audio/wav', $wav(60)));
        // 300 frames of 1024 samples: 6 seconds at 48000 samples a second, 38 at 8000.
        $this->assertSame('Hello.', $send('audio/mp4', self::sound('mp4', 300)));
        $this->assertSame('error:speechfailed', $send('audio/mp4', self::sound('mp4', 300, 8000)));
        // Thinner than any browser's was taken for 48000; and of two rates the last one counted, not the longer recording's.
        $this->assertSame('error:speechfailed', $send('audio/mp4', self::sound('mp4', 300, 7350)));
        $this->assertSame(
            'error:speechfailed',
            $send('audio/mp4', self::sound('mp4', 300, 8000) . substr(self::sound('mp4', 1), 12))
        );
        // Something else under a known name, and one kind under the name of another.
        $this->assertSame('error:speechfailed', $send('audio/webm', 'no recording at all'));
        $this->assertSame('error:speechfailed', $send('audio/webm', self::sound('ogg', 10)));
    }

    /**
     * Bug: a broken WAV from the speech server ended in an error of PHP's instead of being passed on as it came.
     *
     * @return void
     */
    public function test_a_broken_wav_is_left_alone(): void {
        $wav = fn(int $size, int $channels) => ['mimetype' => 'audio/wav', 'audio' => 'RIFF' . pack('V', 0) . 'WAVEfmt '
            . pack('VvvVVvv', $size, 1, $channels, 8000, 16000, 2, 16) . 'data' . pack('V', 8) . 'abcdefgh'];
        $this->assertSame($wav(100000, 1), wav::pack($wav(100000, 1)));
        $this->assertSame($wav(16, 0), wav::pack($wav(16, 0)));
        $this->assertNotSame($wav(16, 1), wav::pack($wav(16, 1)));
    }

    /**
     * Opens a page of the plugin as a teacher does, without the line that loads Moodle, which has been loaded.
     *
     * @param string $page
     * @param array $params
     * @return string What it prints
     */
    private function page(string $page, array $params): string {
        global $CFG, $COURSE, $DB, $OUTPUT, $PAGE, $SITE, $USER;
        $code = file_get_contents($CFG->dirroot . '/mod/vrroom/character/ai/' . $page);
        $code = str_replace(["require(__DIR__ . '/../../../../config.php');", 'exit;'], ['', 'return;'], $code);
        $file = make_request_directory() . '/page.php';
        file_put_contents($file, $code);
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        $_GET = $params;
        ob_start();
        try {
            include($file);
        } finally {
            $printed = ob_get_clean();
            $_GET = [];
        }
        return $printed;
    }

    /**
     * A talk of a student's whose name has signs of HTML in it, for a teacher to read.
     *
     * @return array{0: \stdClass, 1: int} setup_room(), as the teacher; the conversation
     */
    private function a_talk_to_read(): array {
        global $DB;
        $fx = $this->setup_room([self::ai_character(['steps' => 2], ['name' => 'Tom & Jerry'])]);
        $this->fake_ai([self::reply(1)]);
        $this->setUser($fx->student);
        $talk = $this->open($fx, (int)$this->attempt($fx)->id);
        $this->error_of($talk, 'Is 3 < 4?');
        $DB->set_field('user', 'lastname', 'O&amp;K <i>S', ['id' => $fx->student->id]);
        $this->setUser($fx->teacher);
        return [$fx, $talk['conversationid']];
    }

    /**
     * Bug: a student's name was printed as HTML in the transcript.
     *
     * @return void
     */
    public function test_names_in_a_transcript(): void {
        [$fx, $conv] = $this->a_talk_to_read();
        $transcript = $this->page('transcripts.php', ['id' => $fx->cm->id, 'conv' => $conv]);
        $this->assertStringContainsString('Is 3 &lt; 4?', $transcript);
        $this->assertStringContainsString('Tom &amp; Jerry', $transcript);
        $this->assertStringNotContainsString('<i>S', $transcript);
    }

    /**
     * Bugs: an initial above the list of talks was an error of the database, and a character's name was escaped twice.
     *
     * @return void
     */
    public function test_the_list_of_talks(): void {
        [$fx, $conv] = $this->a_talk_to_read();
        $id = ['id' => $fx->cm->id];
        $this->assertStringContainsString("conv=$conv", $this->page('transcripts.php', $id + ['tilast' => 'O']));
        $this->assertStringNotContainsString("conv=$conv", $this->page('transcripts.php', $id + ['tilast' => 'B']));
        $list = $this->page('transcripts.php', $id + ['tilast' => '']);
        $this->assertStringContainsString('Tom &amp; Jerry', $list);
        $this->assertStringNotContainsString('Tom &amp;amp; Jerry', $list);
    }

    /**
     * Bug: the pages for teachers opened while the plugin was switched off.
     *
     * @return void
     */
    public function test_no_pages_while_switched_off(): void {
        [$fx] = $this->a_talk_to_read();
        set_config('disabled', 1, 'vrroomcharacter_ai');
        foreach (['transcripts.php', 'goalreport.php'] as $page) {
            try {
                $this->page($page, ['id' => $fx->cm->id]);
                $this->fail("$page opens while the plugin is switched off");
            } catch (\moodle_exception $e) {
                $this->assertSame('error:disabled', $e->errorcode);
            }
        }
    }

    /**
     * Bug: the attempt was deleted while the AI thought, and the line was stored without a conversation, where nothing finds it to
     * delete it.
     *
     * @return void
     */
    public function test_a_line_of_a_deleted_attempt_is_not_stored(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $this->fake_ai([self::reply(0)]);
        $talk = $this->open($fx, (int)$attempt->id);
        \core\di::set(\core_ai\manager::class, new class ((int)$attempt->id) extends \core_ai\manager {
            /**
             * Constructor (none of the parent's dependencies).
             *
             * @param int $attemptid
             */
            public function __construct(
                /** @var int The attempt that goes. */
                private int $attemptid
            ) {
            }

            #[\Override]
            public function is_action_available(string $actionclass): bool {
                return true;
            }

            #[\Override]
            public function process_action(\core_ai\aiactions\base $action): \core_ai\aiactions\responses\response_base {
                \vrroomcharacter_ai\privacy\provider::delete_attempts_data([$this->attemptid]);
                $response = new \core_ai\aiactions\responses\response_generate_text(success: true);
                $response->set_response_data(['generatedcontent' => '{"reply": "Too late."}']);
                return $response;
            }
        });
        $this->assertSame('error:noconversation', $this->error_of($talk, 'Hello'));
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_turn'));
    }

    /**
     * Opening a talk again and again, with nothing said, keeps one conversation.
     *
     * @return void
     */
    public function test_opening_again_stores_nothing_new(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $first = $this->open($fx, $attempt);
        $this->assertSame($first, $this->open($fx, $attempt));
        $this->assertSame(1, $DB->count_records('vrroomcharacter_ai_conv'));
        $this->assertSame(1, $DB->count_records('vrroomcharacter_ai_turn'));
    }
}
