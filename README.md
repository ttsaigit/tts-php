# tts-php

Official **PHP SDK** for the [TTS.ai](https://tts.ai) REST API. Text-to-speech, voice cloning, transcription, voice listing — works with WordPress, Laravel, Drupal, Symfony, or plain PHP.

```php
use TTSAi\TTSClient;

$tts = new TTSClient('sk-tts-...');
$audio = $tts->generate('Hello world.', 'af_bella', 'kokoro');
file_put_contents('out.mp3', $audio);
```

## Install

```bash
composer require ttsai/ttsai
```

Requires PHP 7.4+ with the `curl` and `json` extensions (both ship with default PHP installs).

## Get an API key

Sign up at [tts.ai/account/#api-keys](https://tts.ai/account/#api-keys). Use:
- **`sk-tts-...`** secret keys server-side (this SDK)
- **`pk-tts-...`** publishable keys for browser embeds (use [`narrator.js`](https://github.com/ttsaigit/narrator-js) or the JS SDK)

## Methods

```php
// Synchronous generate (queues + polls until audio is ready)
$bytes = $tts->generate(string $text, string $voice = 'af_bella', string $model = 'kokoro',
                        string $format = 'mp3', ?string $language = null, ?float $speed = null,
                        array $extra = []): string;

// Async generate — returns the queued job
$job = $tts->generateAsync(...);            // ['uuid' => '...', 'status' => 'queued', ...]
$result = $tts->pollResult($job['uuid']);   // blocks until complete

// Transcription
$job = $tts->transcribe('/path/to/audio.mp3', 'faster-whisper');
$result = $tts->pollResult($job['uuid']);

// Voice cloning — returns a queued job; pollResult() to get audio URL
$job = $tts->cloneVoice('/path/to/reference.wav', 'Read this in their voice.', 'chatterbox');
$result = $tts->pollResult($job['uuid']);

// Catalog
$voices = $tts->listVoices('kokoro', 'en');     // filterable
$models = $tts->listModels();

// Subtitles for a completed job (SRT or VTT)
$srt = $tts->subtitles($job['uuid'], 'srt');    // ['format'=>'srt', 'content'=>'...', ...]
```

## Errors

All exceptions extend `TTSAi\Exceptions\TTSException` and carry the parsed response body so callers can read structured fields (`credits_needed`, `credits_remaining`, `max_length`, `upgrade.cta_url`, etc.).

```php
use TTSAi\Exceptions\InsufficientCreditsException;
use TTSAi\Exceptions\RateLimitException;
use TTSAi\Exceptions\AuthenticationException;
use TTSAi\Exceptions\ValidationException;
use TTSAi\Exceptions\ServerException;
use TTSAi\Exceptions\TimeoutException;

try {
    $audio = $tts->generate($text, $voice, $model);
} catch (InsufficientCreditsException $e) {
    // Show "Buy credits" CTA
    echo "Need {$e->creditsNeeded} chars; have {$e->creditsRemaining}.";
} catch (RateLimitException $e) {
    sleep($e->retryAfter ?? 30);
    // retry
} catch (AuthenticationException $e) {
    // Invalid API key
} catch (ValidationException $e) {
    // 400 — read $e->body for upgrade hints, max_length, etc.
}
```

## Laravel example

```php
// config/services.php
'ttsai' => ['api_key' => env('TTSAI_API_KEY')],

// app/Providers/AppServiceProvider.php
$this->app->singleton(\TTSAi\TTSClient::class, fn() =>
    new \TTSAi\TTSClient(config('services.ttsai.api_key')));

// In a controller
public function speak(Request $req, \TTSAi\TTSClient $tts) {
    $audio = $tts->generate($req->input('text'), 'af_bella');
    return response($audio)->header('Content-Type', 'audio/mpeg');
}
```

## WordPress example

```php
// In a plugin or functions.php
require_once __DIR__ . '/vendor/autoload.php';

function ttsai_render_listen_button($atts) {
    $tts = new \TTSAi\TTSClient(get_option('ttsai_api_key'));
    $audio = $tts->generate($atts['text'], $atts['voice'] ?? 'af_bella');
    $url = wp_upload_dir()['basedir'] . '/ttsai-' . md5($atts['text']) . '.mp3';
    file_put_contents($url, $audio);
    return '<audio controls src="' . esc_url($url) . '"></audio>';
}
add_shortcode('ttsai_listen', 'ttsai_render_listen_button');
```

(For most WordPress sites you probably want the [`narrator.js`](https://github.com/ttsaigit/narrator-js) embed instead — it runs in the browser and doesn't burn server-side capacity.)

## Configuration options

```php
$tts = new TTSClient(
    apiKey: 'sk-tts-...',
    baseUrl: 'https://api.tts.ai',     // override for self-hosted
    timeout: 180,                       // seconds
    maxRetries: 2,                      // retries on 5xx + connection errors
    userAgent: 'my-app/1.0'
);
```

## Sister SDKs

- Python: [`pip install ttsai`](https://pypi.org/project/ttsai/)
- JavaScript / Node: [`npm install @ttsainpm/ttsai`](https://www.npmjs.com/package/@ttsainpm/ttsai)
- Browser embeds: [`narrator.js`](https://github.com/ttsaigit/narrator-js), [`tts-widget`](https://github.com/ttsaigit/tts-widget)

All four expose the same methods + return shapes so porting between languages is mechanical.

## License

Apache-2.0. See `LICENSE`.
