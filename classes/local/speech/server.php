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

use core\http_client;
use Psr\Http\Message\ResponseInterface;

/**
 * The site's speech server, in the OpenAI style (adapted from mod_talkwithai's speech engines): many servers offer
 * the same two endpoints, hosted and self-hosted (an Ollama box with a speech front end, Speaches, Kokoro-FastAPI,
 * LocalAI, vLLM):
 *
 * - POST {url}/audio/speech         JSON {model, input, voice, response_format} → audio bytes
 * - POST {url}/audio/transcriptions multipart {file, model, language} → JSON {text}
 *
 * Without a server, or when it fails, the browser's own speech is the fallback (when the site allows it).
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class server {
    /** Longest recording accepted for transcription, in bytes (4 MB, about two minutes of 16 kHz WAV). */
    const MAX_UPLOAD_BYTES = 4194304;

    /** Recording types the browser may send, with the file extension used in the upload. */
    const UPLOAD_TYPES = [
        'audio/wav' => 'wav',
        'audio/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'audio/mp4' => 'mp4',
        'audio/mpeg' => 'mp3',
    ];

    /** Audio formats the server may be asked to produce, with their MIME types. */
    const OUTPUT_FORMATS = [
        'mp3' => 'audio/mpeg',
        'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        'aac' => 'audio/aac',
        'flac' => 'audio/flac',
    ];

    /** Seconds a request may take. */
    const TIMEOUT = 30;

    /**
     * The base URL without a trailing slash, e.g. "http://tardis:8000/v1".
     *
     * @return string
     */
    public static function base_url(): string {
        return rtrim(self::config('speechurl'), '/');
    }

    /**
     * Whether the server is set up to speak.
     *
     * @return bool
     */
    public static function can_speak(): bool {
        return self::base_url() !== '' && self::config('ttsmodel') !== '';
    }

    /**
     * Whether the server is set up to listen.
     *
     * @return bool
     */
    public static function can_listen(): bool {
        return self::base_url() !== '' && self::config('sttmodel') !== '';
    }

    /**
     * Turns text into audio.
     *
     * @param string $text
     * @param string $voice The character's voice; empty for the site's default
     * @return array {mimetype: string, audio: string (binary)}
     * @throws \moodle_exception error:speechnotconfigured or error:speechfailed
     */
    public static function synthesise(string $text, string $voice = ''): array {
        if (!self::can_speak()) {
            throw new \moodle_exception('error:speechnotconfigured', 'vrroomcharacter_ai');
        }
        $format = self::config('speechformat');
        $format = isset(self::OUTPUT_FORMATS[$format]) ? $format : 'mp3';
        $voice = trim($voice) !== '' ? trim($voice) : self::config('voice');
        $response = self::post(self::base_url() . '/audio/speech', [
            'headers' => self::headers() + ['Content-Type' => 'application/json'],
            'body' => json_encode([
                'model' => self::config('ttsmodel'),
                'input' => $text,
                'voice' => $voice,
                'response_format' => $format,
            ]),
        ]);
        self::expect($response);
        $audio = (string)$response->getBody();
        if ($audio === '') {
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
        $type = strtolower(trim((string)strtok($response->getHeaderLine('Content-Type'), ';')));
        return ['mimetype' => str_starts_with($type, 'audio/') ? $type : self::OUTPUT_FORMATS[$format], 'audio' => $audio];
    }

    /**
     * Turns a recording into text.
     *
     * @param string $audio The audio bytes
     * @param string $mimetype A key of UPLOAD_TYPES
     * @param string $language BCP 47 tag of the conversation
     * @return string
     * @throws \moodle_exception error:speechnotconfigured or error:speechfailed
     */
    public static function transcribe(string $audio, string $mimetype, string $language = ''): string {
        if (!self::can_listen()) {
            throw new \moodle_exception('error:speechnotconfigured', 'vrroomcharacter_ai');
        }
        if ($audio === '' || strlen($audio) > self::MAX_UPLOAD_BYTES || !isset(self::UPLOAD_TYPES[$mimetype])) {
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
        $multipart = [
            ['name' => 'file', 'contents' => $audio, 'filename' => 'speech.' . self::UPLOAD_TYPES[$mimetype],
                'headers' => ['Content-Type' => $mimetype]],
            ['name' => 'model', 'contents' => self::config('sttmodel')],
            ['name' => 'response_format', 'contents' => 'json'],
        ];
        $primary = strtolower((string)strtok($language, '-_'));
        if (preg_match('/^[a-z]{2,3}$/', $primary)) {
            $multipart[] = ['name' => 'language', 'contents' => $primary];
        }
        $response = self::post(self::base_url() . '/audio/transcriptions', ['headers' => self::headers(),
            'multipart' => $multipart]);
        self::expect($response);
        $data = json_decode((string)$response->getBody(), true);
        if (!is_array($data) || !isset($data['text'])) {
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
        return trim((string)$data['text']);
    }

    /**
     * One of the plugin's settings, trimmed.
     *
     * @param string $name
     * @return string
     */
    private static function config(string $name): string {
        return trim((string)get_config('vrroomcharacter_ai', $name));
    }

    /**
     * The request headers, with the API key when one is set.
     *
     * @return array
     */
    private static function headers(): array {
        $key = self::config('speechapikey');
        return $key !== '' ? ['Authorization' => 'Bearer ' . $key] : [];
    }

    /**
     * Sends a POST request through core's HTTP client (from the DI container, so tests can mock it; it applies the
     * site's cURL block list and proxy settings).
     *
     * @param string $url
     * @param array $options Guzzle request options
     * @return ResponseInterface
     * @throws \moodle_exception error:speechfailed on a network error
     */
    private static function post(string $url, array $options): ResponseInterface {
        $client = \core\di::get(http_client::class);
        try {
            return $client->post($url, $options + ['timeout' => self::TIMEOUT, 'http_errors' => false]);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            debugging('vrroomcharacter_ai speech: ' . $e->getMessage(), DEBUG_DEVELOPER);
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
    }

    /**
     * Throws error:speechfailed unless the response is 200.
     *
     * @param ResponseInterface $response
     * @throws \moodle_exception
     */
    private static function expect(ResponseInterface $response): void {
        if ($response->getStatusCode() !== 200) {
            debugging('vrroomcharacter_ai speech: HTTP ' . $response->getStatusCode() . ' '
                . \core_text::substr((string)$response->getBody(), 0, 300), DEBUG_DEVELOPER);
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
    }
}
