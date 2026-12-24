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
use mod_vrroom\local\attempt\attempt_manager;
use mod_vrroom\local\instance_manager;
use vrroomcharacter_ai\local\character_settings;
use vrroomcharacter_ai\local\speech\server;
use vrroomcharacter_ai\local\speech\store;
use vrroomcharacter_ai\local\speech\turnstile;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of the speak and transcribe services against a mocked OpenAI-style speech server.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\external\speak::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\external\read::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\external\transcribe::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\local\speech\store::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\local\speech\server::class)]
final class speech_test extends \advanced_testcase {
    use \vrroomcharacter_ai\fixtures_trait;

    /** @var array Requests the mock server received. */
    private array $requests = [];

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * A speech server that answers with these responses.
     *
     * @param Response[] $responses
     * @return void
     */
    private function mock_server(array $responses): void {
        $this->requests = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
        set_config('speechurl', 'http://speech.example.org/v1/', 'vrroomcharacter_ai');
        set_config('ttsmodel', 'kokoro', 'vrroomcharacter_ai');
        set_config('sttmodel', 'whisper-1', 'vrroomcharacter_ai');
        set_config('voice', 'af_heart', 'vrroomcharacter_ai');
    }

    /**
     * Speak reads only the character's own latest line, with the card's voice; transcribe sends the recording and
     * returns the text; neither works for another user's conversation.
     *
     * @return void
     */
    public function test_speak_and_transcribe(): void {
        $fx = $this->setup_room([self::ai_character(['voice' => 'bm_george'])]);
        $this->fake_ai([self::reply(0)]);
        $this->mock_server([
            new Response(200, ['Content-Type' => 'audio/mpeg'], 'MP3BYTES'),
            new Response(200, ['Content-Type' => 'application/json'], '{"text":"Here is my laptop."}'),
        ]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');

        $audio = external_api::clean_returnvalue(speak::execute_returns(), speak::execute($started['conversationid'], 0));
        $this->assertSame('Laptops out, please.', $audio['text']);
        $this->assertSame('audio/mpeg', $audio['mimetype']);
        $this->assertSame('MP3BYTES', base64_decode($audio['audio']));
        $sent = json_decode((string)$this->requests[0]['request']->getBody(), true);
        $this->assertSame('http://speech.example.org/v1/audio/speech', (string)$this->requests[0]['request']->getUri());
        $this->assertSame(['model' => 'kokoro', 'input' => 'Laptops out, please.', 'voice' => 'bm_george',
            'response_format' => 'mp3'], $sent);

        $text = external_api::clean_returnvalue(
            transcribe::execute_returns(),
            transcribe::execute($started['conversationid'], 'audio/webm;codecs=opus', base64_encode(self::sound('webm', 20)))
        );
        $this->assertSame('Here is my laptop.', $text['text']);
        $this->assertSame(
            'http://speech.example.org/v1/audio/transcriptions',
            (string)$this->requests[1]['request']->getUri()
        );

        $other = $this->getDataGenerator()->create_and_enrol($fx->course, 'student');
        $this->setUser($other);
        $this->expectException(\moodle_exception::class);
        speak::execute($started['conversationid'], 0);
    }

    /**
     * What the page sends: 15 seconds of its WAV reach the speech server as they are, named as WAV. When the server refuses, the
     * reason is there for who looks for it, without the key.
     *
     * @return void
     */
    public function test_a_refused_recording_gives_its_reason(): void {
        $fx = $this->setup_room([self::ai_character([])]);
        $this->fake_ai([self::reply(0)]);
        set_config('speechapikey', 'sk-secret', 'vrroomcharacter_ai');
        $this->mock_server([
            new Response(200, ['Content-Type' => 'application/json'], '{"text":"Here is my laptop."}'),
            new Response(400, ['Content-Type' => 'application/json'], '{"error":"Failed to load audio file, key sk-secret"}'),
        ]);
        $this->setUser($fx->student);
        $talk = start::execute((int)$fx->cm->id, (int)$this->attempt($fx)->id, 'c-officer')['conversationid'];
        $wav = 'RIFF' . pack('V', 480036) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            . 'data' . pack('V', 480000) . str_repeat("\1\0", 240000);
        $this->assertSame('Here is my laptop.', transcribe::execute($talk, 'audio/wav', base64_encode($wav))['text']);
        $body = (string)$this->requests[0]['request']->getBody();
        $this->assertStringContainsString('filename="speech.wav"', $body);
        $this->assertStringContainsString($wav, $body);
        try {
            transcribe::execute($talk, 'audio/wav', base64_encode($wav));
            $this->fail('A refused recording has no text.');
        } catch (\moodle_exception $e) {
            $reason = 'vrroomcharacter_ai speech: HTTP 400 {"error":"Failed to load audio file, key ***"}';
            $this->assertDebuggingCalled($reason, DEBUG_DEVELOPER);
            $this->assertSame(['error:speechfailed', $reason], [$e->errorcode, $e->debuginfo]);
        }
    }

    /**
     * Ollama as the speech server, entered as its bare address and with the default format: the request goes under /v1, the
     * refused MP3 is asked for again as WAV, a bare "female" speaks the character's language, and the sizes in the WAV's
     * header, written for streaming, are put right.
     *
     * @return void
     */
    public function test_ollama_speaks(): void {
        $fx = $this->setup_room([self::ai_character(['language' => 'ja'])]);
        $this->fake_ai([self::reply(0)]);
        $sound = str_repeat('ab', 100);
        $head = fn(int $riff, int $data) => 'RIFF' . pack('V', $riff) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', $data);
        $this->mock_server([
            new Response(400, ['Content-Type' => 'application/json'], '{"error":{"message":"use wav or pcm"}}'),
            new Response(200, ['Content-Type' => 'audio/wav'], $head(0xFFFFFFFF, 0xFFFFFFFF) . $sound),
        ]);
        set_config('speechurl', 'http://ollama.example.org:11434', 'vrroomcharacter_ai');
        set_config('ttsmodel', 'lfm3-audio:latest', 'vrroomcharacter_ai');
        set_config('voice', 'female', 'vrroomcharacter_ai');
        $this->setUser($fx->student);
        $started = start::execute((int)$fx->cm->id, (int)$this->attempt($fx)->id, 'c-officer');

        $audio = speak::execute($started['conversationid'], 0);
        $this->assertSame('audio/wav', $audio['mimetype']);
        $this->assertSame($head(236, 200) . $sound, base64_decode($audio['audio']));
        $this->assertSame(
            'http://ollama.example.org:11434/v1/audio/speech',
            (string)$this->requests[1]['request']->getUri()
        );
        $sent = json_decode((string)$this->requests[1]['request']->getBody(), true);
        $this->assertSame(['model' => 'lfm3-audio:latest', 'input' => 'Laptops out, please.', 'voice' => 'female-japanese',
            'response_format' => 'wav'], $sent);
    }

    /**
     * A line of the script is read by its id, with the card's voice though the person is no AI character, made once for
     * everybody; what is not a stored line, another's attempt and another activity are refused.
     *
     * @return void
     */
    public function test_read_script(): void {
        global $DB;
        $plain = self::ai_character([]);
        $plain['id'] = 'c-kuba';
        unset($plain['persona'], $plain['goal']);
        $plain['ai'] = ['enabled' => false, 'voice' => 'male-polish'];
        $plain['dialogue'] = ['start' => 'a', 'lines' => [
            'a' => ['text' => 'We are here &amp; safe.', 'replies' => []],
            'b' => ['text' => 'Who are you two?', 'glitch' => ['kind' => 'fast', 'text' => 'Who-are-you-two?'], 'replies' => []],
            'c' => ['text' => 'Come in.', 'replies' => [],
                'glitch' => ['kind' => 'language', 'text' => 'Komm rein.', 'lang' => 'de']],
        ]];
        $fx = $this->setup_room([self::ai_character(['language' => 'en']), $plain]);
        $this->mock_server([
            new Response(200, ['Content-Type' => 'audio/wav'], "RIFF\nWAV"),
            new Response(200, ['Content-Type' => 'audio/wav'], 'FAST'),
            new Response(200, ['Content-Type' => 'audio/wav'], 'GERMAN'),
            new Response(200, ['Content-Type' => 'audio/wav'], 'CALL'),
        ]);
        set_config('readscript', 1, 'vrroomcharacter_ai');
        $cmid = (int)$fx->cm->id;
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $read = fn(int $cmid, int $attempt, string $who, string $line, ...$more) => external_api::clean_returnvalue(
            read::execute_returns(),
            read::execute($cmid, $attempt, $who, $line, ...$more)
        );
        $first = $read($cmid, $attempt, 'c-kuba', 'a');
        $this->assertSame(['We are here & safe.', 1, 'audio/wav'], [$first['text'], $first['count'], $first['mimetype']]);
        $this->assertSame("RIFF\nWAV", base64_decode($first['audio']));
        $sent = json_decode((string)$this->requests[0]['request']->getBody(), true);
        $this->assertSame(['We are here & safe.', 'male-polish'], [$sent['input'], $sent['voice']]);

        // For another student too: kept, not made again.
        $other = $this->getDataGenerator()->create_and_enrol($fx->course, 'student');
        $this->setUser($other);
        $theirs = (int)attempt_manager::start_or_resume($fx->cm, $fx->vrroom, (int)$other->id)[0]->id;
        $this->assertSame($first, $read($cmid, $theirs, 'c-kuba', 'a'));
        $this->assertCount(1, $this->requests);

        $second = $this->getDataGenerator()->create_module('vrroom', ['course' => $fx->course->id]);
        $refused = [
            'another\'s attempt' => [$cmid, $attempt, 'c-kuba', 'a'],
            'another activity' => [(int)$second->cmid, $theirs, 'c-kuba', 'a'],
            'no such line' => [$cmid, $theirs, 'c-kuba', 'zz'],
            'nobody' => [$cmid, $theirs, 'c-nobody', 'a'],
            'no such part' => [$cmid, $theirs, 'c-kuba', 'a', 1],
            'a preview by a student' => [$cmid, 0, 'c-kuba', 'a'],
        ];
        foreach ($refused as $name => $call) {
            try {
                $read(...$call);
                $this->fail($name);
            } catch (\moodle_exception $e) {
                $this->assertNotSame('', $e->errorcode, $name);
            }
        }
        $this->assertCount(1, $this->requests);
        // As they come through wrong: the words of a line said too fast, and another language by a voice that has it.
        $asked = function (string $line) use ($read, $cmid, $theirs): array {
            $read($cmid, $theirs, 'c-kuba', $line, 0, true);
            $sent = json_decode((string)end($this->requests)['request']->getBody(), true);
            return [$sent['input'], $sent['voice']];
        };
        $this->assertSame(['Who are you two?', 'male-polish'], $asked('b'));
        $this->assertSame(['Komm rein.', 'male-german'], $asked('c'));
        // What a rule has somebody call out: by the rule and its action, in the attempt's own version of the story.
        $graph = instance_manager::get_graph((int)$fx->vrroom->id);
        $graph['rules'][] = ['id' => 'r-call', 'on' => ['on' => 'start'], 'actions' => [
            ['do' => 'say', 'text' => 'Rain.'], ['do' => 'say', 'character' => 'c-kuba', 'text' => 'Hey! You.']]];
        $DB->insert_record('vrroom_graphs', ['vrroomid' => $fx->vrroom->id, 'version' => 99, 'graphjson' => json_encode($graph),
            'timecreated' => time()]);
        $call = fn(int $action) => $read($cmid, $theirs, '', '', 0, false, 'r-call', $action);
        try {
            $call(1);
            $this->fail('a rule of another version');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('rule', $e->debuginfo);
        }
        $DB->set_field('vrroom_attempts', 'graphversion', 99, ['id' => $theirs]);
        $this->assertSame('Hey! You.', $call(1)['text']);
        $this->assertSame('male-polish', json_decode((string)end($this->requests)['request']->getBody(), true)['voice']);
        foreach ([0, 7] as $nobody) {
            try {
                $call($nobody);
                $this->fail('nobody says it');
            } catch (\invalid_parameter_exception $e) {
                $this->assertStringContainsString('rule', $e->debuginfo);
            }
        }
        // Switched off by the administrator: the page is told of no reader, and the service refuses.
        $brain = new \vrroomcharacter_ai\brain();
        $this->assertSame(['pace' => 145], $brain->reader($fx->cm)['config']);
        set_config('readscript', 0, 'vrroomcharacter_ai');
        $this->assertNull($brain->reader($fx->cm));
        $this->expectExceptionMessage(get_string('error:disabled', 'vrroomcharacter_ai'));
        $read($cmid, $theirs, 'c-kuba', 'a');
    }

    /**
     * Bug (2026-12-23): while the speech server was busy, a request for a voice held the student's session, and everything else
     * the page asked waited behind it for minutes. The session is given back before the speech server is asked.
     *
     * @return void
     */
    public function test_the_session_is_free_while_waiting(): void {
        $fx = $this->setup_room([self::ai_character()]);
        $this->fake_ai([self::reply(0)]);
        $order = [];
        $answer = function (string $type, string $body) use (&$order): \Closure {
            return function () use (&$order, $type, $body) {
                $order[] = 'asked';
                return new Response(200, ['Content-Type' => $type], $body);
            };
        };
        $words = $answer('application/json', '{"text":"Hi"}');
        $this->mock_server([$answer('audio/wav', 'ONE'), $answer('audio/wav', 'TWO'), $words]);
        set_config('readscript', 1, 'vrroomcharacter_ai');
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $conv = start::execute((int)$fx->cm->id, $attempt, 'c-officer')['conversationid'];
        // The session's own store, which is told when it is let go.
        $session = new class ($order) extends \core\session\handler {
            /** @var array What happened, in order. */
            private $order;
            /**
             * Remembers where to write.
             *
             * @param array $order
             */
            public function __construct(array &$order) {
                $this->order = &$order;
            }
            #[\Override]
            public function init() {
            }
            #[\Override]
            public function session_exists($sid) {
                return true;
            }
            #[\Override]
            public function abort() {
                $this->order[] = 'free';
            }
        };
        $handler = new \ReflectionProperty(\core\session\manager::class, 'handler');
        $before = $handler->isInitialized() ? $handler->getValue() : null;
        $handler->setValue(null, $session);
        try {
            read::execute((int)$fx->cm->id, $attempt, 'c-officer', 'hello');
            speak::execute($conv, 0);
            transcribe::execute($conv, 'audio/webm', base64_encode(self::sound('webm', 20)));
        } finally {
            $handler->setValue(null, $before);
        }
        $this->assertSame(['free', 'asked', 'free', 'asked', 'free', 'asked'], $order);
    }

    /**
     * No more than a few voices of the whole site wait at the speech server: who comes then is told so at once, without it
     * costing them one of their calls, and served when there is room. A line another page has just asked for is not made twice.
     *
     * @return void
     */
    public function test_busy_is_told_at_once(): void {
        global $CFG;
        $fx = $this->setup_room([self::ai_character()]);
        $this->fake_ai([self::reply(0)]);
        // Locks that hold within one connection, too.
        $CFG->lock_factory = \core\lock\db_record_lock_factory::class;
        set_config('ratespeech', 1, 'vrroomcharacter_ai');
        set_config('readscript', 1, 'vrroomcharacter_ai');
        $this->mock_server(array_fill(0, 2, new Response(200, ['Content-Type' => 'audio/wav'], 'SOUND')));
        $this->setUser($fx->student);
        $attempt = (int)$this->attempt($fx)->id;
        $conv = start::execute((int)$fx->cm->id, $attempt, 'c-officer')['conversationid'];
        $factory = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai_voice');
        $others = array_map(fn($i) => $factory->get_lock('voice' . $i, 0), range(0, turnstile::AT_ONCE - 1));
        $asks = [
            fn() => speak::execute($conv, 0),
            fn() => read::execute((int)$fx->cm->id, $attempt, 'c-officer', 'hello'),
        ];
        foreach ([...$asks, ...$asks] as $ask) {
            try {
                $ask();
                $this->fail('It should have been told that the server is busy');
            } catch (\moodle_exception $e) {
                $this->assertSame('error:speechbusy', $e->errorcode);
            }
        }
        $this->assertSame([], $this->requests);
        $others[2]->release();
        $this->assertSame('SOUND', base64_decode(speak::execute($conv, 0)['audio']));
        $this->assertCount(1, $this->requests);
        array_map(fn($i) => $others[$i]->release(), [0, 1, 3]);

        // The same line, made for somebody else at this moment.
        \cache::make('vrroomcharacter_ai', 'rate')->purge();
        $making = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai')
            ->get_lock(store::key('Come in!', 'male-french', 1.0), 0);
        try {
            store::speak('Come in!', 'male-french');
            $this->fail('It should have been told that it is being made');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:speechbusy', $e->errorcode);
        }
        $making->release();
        $this->assertSame('SOUND', store::speak('Come in!', 'male-french')['audio']);
    }

    /**
     * A boy speaks with the server's voice set higher: the same samples, more of them a second; the kept sound is his, and an
     * adult's with the same words another. What is no WAV stays as it is.
     *
     * @return void
     */
    public function test_voice_age(): void {
        $this->resetAfterTest();
        $wav = fn(int $rate) => 'RIFF' . pack('V', 136) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, 2 * $rate, 2, 16)
            . 'data' . pack('V', 100) . str_repeat('ab', 50);
        $lift = fn(array $card) => server::lift_of($card);
        $this->assertSame([1.32, 1.18, 0.94, 1.0, 1.0], array_map(
            $lift,
            [['voiceage' => 'child'], ['voiceage' => 'youth'], ['voiceage' => 'old'], ['voiceage' => ''], []]
        ));
        $sound = ['mimetype' => 'audio/wav', 'audio' => $wav(24000)];
        $this->assertSame(['audio' => $wav(31680), 'mimetype' => 'audio/wav'], server::aged($sound, 1.32));
        $this->assertSame($sound, server::aged($sound, 1.0));
        $this->assertSame(['audio' => 'MP3BYTES'], server::aged(['audio' => 'MP3BYTES'], 1.32));

        $this->mock_server(array_fill(0, 2, new Response(200, ['Content-Type' => 'audio/wav'], $wav(24000))));
        $rate = fn(array $sound) => unpack('V', substr($sound['audio'], 24, 4))[1];
        $this->assertSame(31680, $rate(store::speak('Hello.', 'male-greek', 1.32)));
        $this->assertSame(24000, $rate(store::speak('Hello.', 'male-greek')));
        $this->assertSame(31680, $rate(store::speak('Hello.', 'male-greek', 1.32)));
        $this->assertCount(2, $this->requests);

        $character = self::ai_character(['voiceage' => 'youth']);
        $this->assertSame('youth', character_settings::voice_card($character)['voiceage']);
        $this->assertSame([], character_settings::validate($character));
        $this->assertCount(1, character_settings::validate(self::ai_character(['voiceage' => 'baby'])));
    }

    /**
     * What is spoken of a line with noises in it, as the story writes them; "|" stands before a part that follows a silence.
     *
     * @param string $line
     * @param string $spoken
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noises')]
    public function test_noise_is_silence(string $line, string $spoken): void {
        $parts = \vrroomcharacter_ai\local\speech\chunker::parts($line);
        $this->assertSame($spoken, implode(' ', array_map(fn($part) => ($part['pause'] ? '|' : '') . $part['text'], $parts)));
    }

    /**
     * Lines and what is spoken of them.
     *
     * @return array[]
     */
    public static function noises(): array {
        return [
            'none' => ['Mr. Peck — a well-known man — is 5 minutes late.', 'Mr. Peck — a well-known man — is 5 minutes late.'],
            'an abbreviation' => ['A DVD, HTML and 1.5 metres.', 'A DVD, HTML and 1.5 metres.'],
            'a press' => ['I say two words to them: — THUD — and good luck.', 'I say two words to them: |and good luck.'],
            'the clip breaks up' => ['Out by— [kssshhh] —I\'m sorry.', 'Out by |I\'m sorry.'],
            'without brackets' => ['Not now— kssshhh —cancelled.', 'Not now |cancelled.'],
            'letters only' => ['Then help me with these. KXRTM PWQZA [kssshhh] LMNVB.', 'Then help me with these. |PWQZA'],
            'at both ends' => ['[krrsh] Great minds [krrsh]', '|Great minds'],
            'words broken off' => ['Th-- you a--! I n--d help', 'Th |you a |I n |d help'],
            'without a breath' => ["I'm-on-the-phone-with-the-studio. A well-to-do man.",
                "I'm on the phone with the studio. A well-to-do man."],
            'only noise' => ['[krrsh]', ''],
            'another language' => ['Dziękuję. Wszyscy są tutaj.', 'Dziękuję. Wszyscy są tutaj.'],
            'Japanese' => ['うちの人、もう台所に来えへんねん。', 'うちの人、もう台所に来えへんねん。'],
        ];
    }

    /**
     * On Ollama a bare "female" or "male" speaks the talk's language, and English without a country is British.
     *
     * @param string $language The card's language
     * @param string $voice The voice asked for
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('accents')]
    public function test_accent(string $language, string $voice): void {
        $this->resetAfterTest();
        $this->mock_server([new Response(200, ['Content-Type' => 'audio/wav'], 'sound')]);
        set_config('speechurl', 'http://ollama.example.org:11434', 'vrroomcharacter_ai');
        set_config('ttsmodel', 'lfm3-audio:latest', 'vrroomcharacter_ai');
        \vrroomcharacter_ai\local\speech\server::synthesise('Hello.', 'male', $language);
        $this->assertSame($voice, json_decode((string)$this->requests[0]['request']->getBody(), true)['voice']);
    }

    /**
     * Languages of a talk, and the voice each has.
     *
     * @return array[]
     */
    public static function accents(): array {
        return [
            'English' => ['en', 'male-british-english'],
            'British' => ['en-GB', 'male-british-english'],
            'American' => ['en_us', 'male-american-english'],
            'Australian, which the server lacks' => ['en-AU', 'male-british-english'],
            'French' => ['fr', 'male-french'],
        ];
    }

    /**
     * Whose voice speaks: the one a card names, else the site's female or male voice, else the site's default.
     *
     * @return void
     */
    public function test_voice_of(): void {
        $this->resetAfterTest();
        set_config('voice', 'alloy', 'vrroomcharacter_ai');
        set_config('voicefemale', 'nova', 'vrroomcharacter_ai');
        set_config('voicemale', 'onyx', 'vrroomcharacter_ai');
        $voice = fn(array $ai) => \vrroomcharacter_ai\local\speech\server::voice_of(
            \vrroomcharacter_ai\local\character_settings::of(self::ai_character($ai))
        );
        $this->assertSame('alloy', $voice([]));
        $this->assertSame('nova', $voice(['voicekind' => 'female']));
        $this->assertSame('onyx', $voice(['voicekind' => 'male']));
        $this->assertSame('fable', $voice(['voicekind' => 'male', 'voice' => 'fable']));
        set_config('voicemale', '', 'vrroomcharacter_ai');
        $this->assertSame('alloy', $voice(['voicekind' => 'male']));
    }

    /**
     * Without a speech server the services refuse.
     *
     * @return void
     */
    public function test_no_server(): void {
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:speechnotconfigured', 'vrroomcharacter_ai'));
        speak::execute($started['conversationid'], 0);
    }
}
