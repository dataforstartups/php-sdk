<?php

declare(strict_types=1);

namespace DataForStartups\Exceptions;

use Throwable;

class RateLimitException extends DataForStartupsException
{
    public function __construct(
        string $message = 'Rate limit exceeded.',
        ?int $statusCode = 429,
        ?string $errorCode = 'rate_limited',
        public readonly ?float $retryAfterSeconds = null,
        ?string $responseBody = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $errorCode, $responseBody, $previous);
    }

    public function getRetryAfterSeconds(): ?float
    {
        return $this->retryAfterSeconds;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_merge(parent::jsonSerialize(), [
            'retry_after_seconds' => $this->retryAfterSeconds,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return array_merge(parent::__debugInfo(), [
            'retryAfterSeconds' => $this->retryAfterSeconds,
        ]);
    }
}
