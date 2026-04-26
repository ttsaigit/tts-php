<?php

declare(strict_types=1);

namespace TTSAi;

use TTSAi\Exceptions\AuthenticationException;
use TTSAi\Exceptions\InsufficientCreditsException;
use TTSAi\Exceptions\ModelNotFoundException;
use TTSAi\Exceptions\RateLimitException;
use TTSAi\Exceptions\ServerException;
use TTSAi\Exceptions\TimeoutException;
use TTSAi\Exceptions\TTSException;
use TTSAi\Exceptions\ValidationException;

/**
 * Synchronous PHP client for the TTS.ai REST API.
 *
 *     $tts = new TTSClient('sk-tts-...');
 *     $audio = $tts->generate('Hello world.', 'af_bella', 'kokoro');
 *     file_put_contents('out.mp3', $audio);
 *
 * Mirrors the Python (`ttsai`) and JS (`@ttsainpm/ttsai`) SDKs so callers
 * porting between languages get the same method names + return shapes.
 */
class TTSClient
{
    public const VERSION = '0.1.0';

    private string $apiKey;
    private string $baseUrl;
    private int $timeout;
    private int $maxRetries;
    private string $userAgent;

    public function __construct(
        string $apiKey,
        string $baseUrl = 'https://api.tts.ai',
        int $timeout = 180,
        int $maxRetries = 2,
        ?string $userAgent = null
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('apiKey is required (use sk-tts-... or pk-tts-...).');
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->maxRetries = $maxRetries;
        $this->userAgent = $userAgent ?? ('tts-php/' . self::VERSION . ' (+https://tts.ai)');
    }

    /**
     * Submit a TTS request and poll for the audio file. Returns the audio bytes.
     *
     * For long inputs (>~30s of audio) prefer `generateAsync()` + `pollResult()`
     * so the caller can present a progress UI.
     *
     * @return string  Audio file bytes (mp3/wav/ogg/flac per $format).
     */
    public function generate(
        string $text,
        string $voice = 'af_bella',
        string $model = 'kokoro',
        string $format = 'mp3',
        ?string $language = null,
        ?float $speed = null,
        array $extra = []
    ): string {
        $job = $this->generateAsync($text, $voice, $model, $format, $language, $speed, $extra);
        $result = $this->pollResult($job['uuid']);
        return $this->fetchUrl($result['result_url']);
    }

    /**
     * Submit a TTS request and return the queued job (with uuid for polling).
     */
    public function generateAsync(
        string $text,
        string $voice = 'af_bella',
        string $model = 'kokoro',
        string $format = 'mp3',
        ?string $language = null,
        ?float $speed = null,
        array $extra = []
    ): array {
        $body = array_merge([
            'text' => $text,
            'voice' => $voice,
            'model' => $model,
            'format' => $format,
        ], $extra);
        if ($language !== null) {
            $body['language'] = $language;
        }
        if ($speed !== null) {
            $body['speed'] = $speed;
        }
        return $this->jsonRequest('POST', '/v1/tts/', $body);
    }

    /**
     * Poll a job UUID until it reaches a terminal state (completed/failed)
     * or the deadline elapses.
     *
     * @param string $uuid           Job UUID from generateAsync().
     * @param int    $intervalMs     Poll interval. Default 1000ms.
     * @param int    $timeoutSec     Total deadline. Default 600s.
     * @return array  Final result dict with keys: status, result_url, etc.
     * @throws TimeoutException when the job doesn't complete before the deadline.
     */
    public function pollResult(string $uuid, int $intervalMs = 1000, int $timeoutSec = 600): array
    {
        $deadline = microtime(true) + $timeoutSec;
        while (microtime(true) < $deadline) {
            $data = $this->jsonRequest('GET', '/v1/speech/results/?uuid=' . urlencode($uuid));
            $status = $data['status'] ?? '';
            if ($status === 'completed') {
                return $data;
            }
            if ($status === 'failed') {
                throw new ServerException(
                    $data['message'] ?? $data['error'] ?? 'TTS job failed.',
                    500,
                    $data
                );
            }
            usleep($intervalMs * 1000);
        }
        throw new TimeoutException("Job $uuid did not complete within {$timeoutSec}s.");
    }

    /**
     * Transcribe an audio file. Returns the queued job; poll with pollResult().
     */
    public function transcribe(string $audioPath, string $model = 'faster-whisper', array $extra = []): array
    {
        if (!file_exists($audioPath)) {
            throw new \InvalidArgumentException("Audio file not found: $audioPath");
        }
        $fields = array_merge(['model' => $model], $extra);
        return $this->multipartRequest('POST', '/v1/transcribe/', $fields, ['file' => $audioPath]);
    }

    /**
     * Clone a voice from a reference audio sample. Returns the queued job;
     * poll with pollResult() to get the synthesised audio URL.
     */
    public function cloneVoice(
        string $audioPath,
        string $text,
        string $model = 'chatterbox',
        ?string $language = null,
        array $extra = []
    ): array {
        if (!file_exists($audioPath)) {
            throw new \InvalidArgumentException("Reference audio not found: $audioPath");
        }
        $fields = array_merge([
            'text' => $text,
            'model' => $model,
        ], $extra);
        if ($language !== null) {
            $fields['language'] = $language;
        }
        return $this->multipartRequest('POST', '/v1/voice-clone/', $fields, ['reference_audio' => $audioPath]);
    }

    /**
     * Fetch the voice catalog. Optionally filter by model and/or language.
     */
    public function listVoices(?string $model = null, ?string $language = null): array
    {
        $qs = [];
        if ($model !== null) {
            $qs['model'] = $model;
        }
        if ($language !== null) {
            $qs['language'] = $language;
        }
        $path = '/v1/voices/' . ($qs ? '?' . http_build_query($qs) : '');
        $data = $this->jsonRequest('GET', $path);
        return $data['voices'] ?? [];
    }

    /**
     * Fetch the available TTS / clone / enhance model list.
     */
    public function listModels(): array
    {
        return $this->jsonRequest('GET', '/v1/speech/models/');
    }

    /**
     * Fetch SRT or VTT subtitles for a completed TTS job.
     *
     * @return array Keys: format, content, language, duration.
     */
    public function subtitles(string $uuid, string $format = 'srt'): array
    {
        $path = '/v1/speech/subtitles/?' . http_build_query(['uuid' => $uuid, 'format' => $format]);
        return $this->jsonRequest('GET', $path);
    }

    // ------------------------------------------------------------------------

    private function jsonRequest(string $method, string $path, ?array $body = null): array
    {
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'User-Agent: ' . $this->userAgent,
            'Accept: application/json',
        ];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body);
        }
        $response = $this->execCurl($method, $this->baseUrl . $path, $headers, $payload);
        if ($response['body'] === '') {
            return [];
        }
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new ServerException('Invalid JSON response from server.', $response['status'], null);
        }
        return $decoded;
    }

    private function multipartRequest(string $method, string $path, array $fields, array $files): array
    {
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'User-Agent: ' . $this->userAgent,
            'Accept: application/json',
        ];
        $postFields = $fields;
        foreach ($files as $name => $filePath) {
            $postFields[$name] = new \CURLFile($filePath);
        }
        $response = $this->execCurl($method, $this->baseUrl . $path, $headers, $postFields, true);
        if ($response['body'] === '') {
            return [];
        }
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new ServerException('Invalid JSON response from server.', $response['status'], null);
        }
        return $decoded;
    }

    private function fetchUrl(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => $this->userAgent,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new TTSException("Failed to download audio: $err");
        }
        if ($status >= 400) {
            throw new ServerException("Audio download failed (HTTP $status).", (int) $status);
        }
        return $body;
    }

    /**
     * @return array{status:int,body:string,headers:array}
     */
    private function execCurl(string $method, string $url, array $headers, $payload, bool $multipart = false): array
    {
        $attempt = 0;
        $lastException = null;
        while ($attempt <= $this->maxRetries) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADER => true,
            ];
            if ($payload !== null) {
                $opts[CURLOPT_POSTFIELDS] = $multipart ? $payload : (string) $payload;
            }
            curl_setopt_array($ch, $opts);
            $rawResponse = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);

            if ($rawResponse === false) {
                $lastException = ($errno === CURLE_OPERATION_TIMEDOUT)
                    ? new TimeoutException("Request timed out after {$this->timeout}s.")
                    : new TTSException("Network error: $err");
                $attempt++;
                if ($attempt > $this->maxRetries) {
                    throw $lastException;
                }
                $this->backoff($attempt);
                continue;
            }

            $headerStr = substr($rawResponse, 0, $headerSize);
            $body = substr($rawResponse, $headerSize);
            $parsedHeaders = $this->parseHeaders($headerStr);

            if ($status >= 200 && $status < 300) {
                return ['status' => $status, 'body' => $body, 'headers' => $parsedHeaders];
            }

            $bodyJson = json_decode($body, true);
            $bodyArr = is_array($bodyJson) ? $bodyJson : null;
            $message = $bodyArr['message'] ?? ($bodyArr['error'] ?? "HTTP $status");

            if ($status === 401) {
                throw new AuthenticationException($message, $status, $bodyArr);
            }
            if ($status === 402) {
                throw new InsufficientCreditsException($message, $status, $bodyArr);
            }
            if ($status === 429) {
                $retryAfter = isset($parsedHeaders['retry-after']) ? (int) $parsedHeaders['retry-after'] : null;
                throw new RateLimitException($message, $status, $bodyArr, $retryAfter);
            }
            if ($status === 400) {
                $code = $bodyArr['error'] ?? '';
                if ($code === 'invalid_model') {
                    throw new ModelNotFoundException($message, $status, $bodyArr);
                }
                throw new ValidationException($message, $status, $bodyArr);
            }
            if ($status >= 500 && $attempt < $this->maxRetries) {
                $attempt++;
                $this->backoff($attempt);
                continue;
            }
            throw new ServerException($message, $status, $bodyArr);
        }
        throw $lastException ?? new TTSException('Request failed.');
    }

    private function backoff(int $attempt): void
    {
        usleep((int) (pow(2, $attempt) * 1_000_000)); // 2s, 4s
    }

    private function parseHeaders(string $headerStr): array
    {
        $headers = [];
        foreach (explode("\r\n", trim($headerStr)) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
        return $headers;
    }
}
