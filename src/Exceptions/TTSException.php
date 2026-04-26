<?php

declare(strict_types=1);

namespace TTSAi\Exceptions;

/**
 * Base exception for all TTS.ai SDK errors.
 *
 * Subclasses cover specific error categories so callers can catch them
 * individually:
 *   - AuthenticationException     (401)
 *   - RateLimitException          (429)
 *   - InsufficientCreditsException (402)
 *   - ModelNotFoundException      (400 invalid_model)
 *   - ValidationException         (400 other)
 *   - ServerException             (5xx)
 *   - TimeoutException            (network timeout)
 *
 * The `body` property carries the parsed JSON response so callers can read
 * structured fields (credits_needed, credits_remaining, max_length,
 * upgrade hints, etc.).
 */
class TTSException extends \RuntimeException
{
    public int $statusCode;
    public ?array $body;
    public ?string $errorCode;

    public function __construct(string $message, int $statusCode = 0, ?array $body = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $statusCode, $previous);
        $this->statusCode = $statusCode;
        $this->body = $body;
        $this->errorCode = is_array($body) && isset($body['error']) ? $body['error'] : null;
    }
}
