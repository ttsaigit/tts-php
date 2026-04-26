<?php

declare(strict_types=1);

namespace TTSAi\Exceptions;

class RateLimitException extends TTSException
{
    public ?int $retryAfter;

    public function __construct(string $message, int $statusCode = 429, ?array $body = null, ?int $retryAfter = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $statusCode, $body, $previous);
        $this->retryAfter = $retryAfter;
    }
}
