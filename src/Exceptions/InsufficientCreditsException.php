<?php

declare(strict_types=1);

namespace TTSAi\Exceptions;

class InsufficientCreditsException extends TTSException
{
    public ?int $creditsNeeded;
    public ?int $creditsRemaining;

    public function __construct(string $message, int $statusCode = 402, ?array $body = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $statusCode, $body, $previous);
        $this->creditsNeeded = is_array($body) ? ($body['credits_needed'] ?? null) : null;
        $this->creditsRemaining = is_array($body) ? ($body['credits_remaining'] ?? null) : null;
    }
}
