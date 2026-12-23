<?php

declare(strict_types=1);

namespace DataForStartups\Exceptions;

use JsonSerializable;
use RuntimeException;
use Throwable;

class DataForStartupsException extends RuntimeException implements JsonSerializable
{
    public function __construct(
        string $message = '',
        public readonly ?int $statusCode = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $responseBody = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'error' => $this->errorCode,
            'message' => $this->getMessage(),
            'status_code' => $this->statusCode,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'message' => $this->getMessage(),
            'statusCode' => $this->statusCode,
            'errorCode' => $this->errorCode,
        ];
    }
}
