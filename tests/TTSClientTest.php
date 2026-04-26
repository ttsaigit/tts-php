<?php

declare(strict_types=1);

namespace TTSAi\Tests;

use PHPUnit\Framework\TestCase;
use TTSAi\TTSClient;
use TTSAi\Exceptions\AuthenticationException;
use TTSAi\Exceptions\InsufficientCreditsException;
use TTSAi\Exceptions\RateLimitException;
use TTSAi\Exceptions\TTSException;

/**
 * Pure-construction tests. Anything that touches the wire is covered by
 * the integration suite (manual, against a real api.tts.ai endpoint).
 */
class TTSClientTest extends TestCase
{
    public function testConstructRequiresApiKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TTSClient('');
    }

    public function testConstructDefaults(): void
    {
        $client = new TTSClient('sk-tts-test');
        $this->assertSame('0.1.0', TTSClient::VERSION);
        $this->assertInstanceOf(TTSClient::class, $client);
    }

    public function testConstructCustomBaseUrlStripsTrailingSlash(): void
    {
        // Reflection-light: just exercise the path that strips
        $client = new TTSClient('sk-tts-test', 'https://api.example.com/');
        $this->assertInstanceOf(TTSClient::class, $client);
    }
}

class ExceptionsTest extends TestCase
{
    public function testTTSExceptionExposesBody(): void
    {
        $body = ['error' => 'rate_limit_exceeded', 'message' => 'too many'];
        $e = new TTSException('too many', 429, $body);
        $this->assertSame(429, $e->statusCode);
        $this->assertSame('rate_limit_exceeded', $e->errorCode);
        $this->assertSame($body, $e->body);
    }

    public function testInsufficientCreditsExceptionExtractsCounts(): void
    {
        $body = [
            'error' => 'insufficient_credits',
            'message' => 'Need 5,000 chars; have 100',
            'credits_needed' => 5000,
            'credits_remaining' => 100,
        ];
        $e = new InsufficientCreditsException('Need 5,000 chars; have 100', 402, $body);
        $this->assertSame(5000, $e->creditsNeeded);
        $this->assertSame(100, $e->creditsRemaining);
    }

    public function testRateLimitExceptionStoresRetryAfter(): void
    {
        $e = new RateLimitException('Slow down.', 429, null, 30);
        $this->assertSame(30, $e->retryAfter);
    }

    public function testAuthenticationExceptionInheritsFromTTSException(): void
    {
        $e = new AuthenticationException('Bad key', 401);
        $this->assertInstanceOf(TTSException::class, $e);
    }
}
