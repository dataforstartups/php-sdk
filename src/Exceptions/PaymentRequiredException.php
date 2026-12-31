<?php

declare(strict_types=1);

namespace DataForStartups\Exceptions;

use Throwable;

/**
 * Thrown on HTTP 402. The error code says why: `payment_required` when the plan does not include it,
 * `row_limit_reached` when the rows of the month are used up or a file needs more than are left.
 */
class PaymentRequiredException extends DataForStartupsException
{
    /**
     * @param string|null $checkoutUrl Where to upgrade, if that helps.
     * @param string|null $resetsAt    When you get new rows, as an ISO 8601 date-time. Comes with `row_limit_reached`.
     */
    public function __construct(
        string $message = 'Payment required.',
        ?int $statusCode = 402,
        ?string $errorCode = 'payment_required',
        public readonly ?string $checkoutUrl = null,
        ?string $responseBody = null,
        ?Throwable $previous = null,
        public readonly ?string $resetsAt = null,
    ) {
        parent::__construct($message, $statusCode, $errorCode, $responseBody, $previous);
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function getResetsAt(): ?string
    {
        return $this->resetsAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_merge(parent::jsonSerialize(), [
            'checkout_url' => $this->checkoutUrl,
            'resets_at' => $this->resetsAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return array_merge(parent::__debugInfo(), [
            'checkoutUrl' => $this->checkoutUrl,
            'resetsAt' => $this->resetsAt,
        ]);
    }
}
