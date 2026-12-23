<?php

declare(strict_types=1);

namespace DataForStartups\Exceptions;

use Throwable;

class PaymentRequiredException extends DataForStartupsException
{
    public function __construct(
        string $message = 'Payment required.',
        ?int $statusCode = 402,
        ?string $errorCode = 'payment_required',
        public readonly ?string $checkoutUrl = null,
        ?string $responseBody = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $errorCode, $responseBody, $previous);
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_merge(parent::jsonSerialize(), [
            'checkout_url' => $this->checkoutUrl,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return array_merge(parent::__debugInfo(), [
            'checkoutUrl' => $this->checkoutUrl,
        ]);
    }
}
