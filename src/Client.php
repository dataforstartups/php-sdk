<?php

declare(strict_types=1);

namespace DataForStartups;

use DataForStartups\Exceptions\AuthenticationException;
use DataForStartups\Exceptions\DataForStartupsException;
use DataForStartups\Exceptions\InvalidRequestException;
use DataForStartups\Exceptions\NotFoundException;
use DataForStartups\Exceptions\PaymentRequiredException;
use DataForStartups\Exceptions\RateLimitException;
use DataForStartups\Http\CurlTransport;
use DataForStartups\Http\HttpResponse;
use DataForStartups\Http\TransportInterface;
use DateTimeImmutable;
use Generator;
use JsonException;

class Client
{
    public const DEFAULT_BASE_URL = 'https://api.dataforstartups.io';
    public const DEFAULT_TIMEOUT = 30.0;
    public const DEFAULT_MAX_RETRIES = 2;
    public const DEFAULT_MAX_RETRY_DELAY = 10.0;
    public const SDK_VERSION = '0.2.0';

    private const RETRYABLE_STATUS_CODES = [429, 502, 503, 504];
    private const TOKEN_ENV_VARS = [
        'DATAFORSTARTUPS_API_KEY',
        'DFS_TOKEN',
        'DATAFORSTARTUPS_TOKEN',
    ];

    private ?string $token;
    private string $baseUrl;
    private float $timeout;
    private int $maxRetries;
    private float $maxRetryDelay;
    private TransportInterface $transport;
    /** @var callable(float): void */
    private $sleepFn;
    /** @var callable(): float */
    private $clockFn;

    /**
     * @param string|array<string, mixed>|null $token   Bearer token string, or an associative options array.
     * @param callable(float): void|null       $sleepFn Custom sleep callback accepting seconds (for testing).
     * @param callable(): float|null           $clockFn Custom clock callback returning Unix timestamp in seconds.
     */
    public function __construct(
        string|array|null $token = null,
        ?string $baseUrl = null,
        float $timeout = self::DEFAULT_TIMEOUT,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
        float $maxRetryDelay = self::DEFAULT_MAX_RETRY_DELAY,
        ?TransportInterface $transport = null,
        ?callable $sleepFn = null,
        ?callable $clockFn = null,
        ?string $apiKey = null,
    ) {
        $resolvedToken = null;

        if (is_array($token)) {
            $options = $token;
            $resolvedToken = $this->nonEmptyString($options['token'] ?? null)
                ?? $this->nonEmptyString($options['apiKey'] ?? null)
                ?? $this->nonEmptyString($options['api_key'] ?? null);
            $baseUrl = $this->nonEmptyString($options['baseUrl'] ?? $options['base_url'] ?? null) ?? $baseUrl;
            if (isset($options['timeout'])) {
                $timeout = (float) $options['timeout'];
            }
            if (isset($options['maxRetries']) || isset($options['max_retries'])) {
                $maxRetries = (int) ($options['maxRetries'] ?? $options['max_retries']);
            }
            if (isset($options['maxRetryDelay']) || isset($options['max_retry_delay'])) {
                $maxRetryDelay = (float) ($options['maxRetryDelay'] ?? $options['max_retry_delay']);
            }
            if (isset($options['transport']) && $options['transport'] instanceof TransportInterface) {
                $transport = $options['transport'];
            }
            if (isset($options['sleepFn']) && is_callable($options['sleepFn'])) {
                $sleepFn = $options['sleepFn'];
            } elseif (isset($options['sleep_fn']) && is_callable($options['sleep_fn'])) {
                $sleepFn = $options['sleep_fn'];
            }
            if (isset($options['clockFn']) && is_callable($options['clockFn'])) {
                $clockFn = $options['clockFn'];
            } elseif (isset($options['clock_fn']) && is_callable($options['clock_fn'])) {
                $clockFn = $options['clock_fn'];
            }
        } else {
            $resolvedToken = $this->nonEmptyString($token) ?? $this->nonEmptyString($apiKey);
        }

        $this->token = $resolvedToken ?? $this->resolveEnvToken();
        $this->baseUrl = rtrim($baseUrl ?? self::DEFAULT_BASE_URL, '/');
        $this->timeout = max(0.001, $timeout);
        $this->maxRetries = max(0, $maxRetries);
        $this->maxRetryDelay = max(0.0, $maxRetryDelay);
        $this->transport = $transport ?? new CurlTransport();
        $this->sleepFn = $sleepFn ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };
        $this->clockFn = $clockFn ?? static fn (): float => microtime(true);
    }

    /**
     * List all available datasets.
     *
     * `access` is `free`, or `paid` when the Free plan gets only 25 rows of the dataset.
     *
     * @return list<array<string, mixed>>
     */
    public function listDatasets(): array
    {
        $payload = $this->requestJson('GET', '/v1/datasets', null, true);

        if (isset($payload['datasets']) && is_array($payload['datasets'])) {
            return array_values($payload['datasets']);
        }

        if (array_is_list($payload)) {
            return $payload;
        }

        return [];
    }

    /**
     * Describe a dataset's schema, field types, and allowed enum values.
     *
     * @return array<string, mixed>
     */
    public function describeDataset(string $dataset): array
    {
        return $this->requestJson('GET', '/v1/datasets/' . rawurlencode($dataset), null, true);
    }

    /**
     * Query a single page of rows from a dataset.
     *
     * @param array<string, mixed> $request Optional keys: filters, sort, limit, cursor.
     * @return array<string, mixed> Contains 'rows' and 'next_cursor', and 'preview_limited' when the
     *                              Free plan sees only 25 rows of the dataset.
     */
    public function queryDataset(string $dataset, array $request = []): array
    {
        return $this->requestJson('POST', '/v1/datasets/' . rawurlencode($dataset) . '/query', $request, true);
    }

    /**
     * Convenience alias for querying directory datasets.
     *
     * @param array<string, mixed> $request Optional keys: filters, sort, limit, cursor.
     * @return array<string, mixed> Contains 'rows' and 'next_cursor'.
     */
    public function queryDirectories(string $dataset, array $request = []): array
    {
        return $this->queryDataset($dataset, $request);
    }

    /**
     * Iterate through all matching rows across pages using cursor pagination.
     *
     * Continues paging whenever `next_cursor` is non-empty and differs from
     * the previous `cursor`, even if `rows` on a page is empty.
     *
     * Every row counts towards your month. Keep each row as it arrives: when a later page fails,
     * `iterator_to_array()` throws and drops the rows it had collected, while a `foreach` has already
     * handed them to you.
     *
     * @param array<string, mixed> $request Optional keys: filters, sort, limit, cursor.
     * @return Generator<int, array<string, mixed>>
     */
    public function queryAll(string $dataset, array $request = []): Generator
    {
        $cursor = $this->nonEmptyString($request['cursor'] ?? null);

        while (true) {
            $pageRequest = $request;
            if ($cursor !== null) {
                $pageRequest['cursor'] = $cursor;
            } else {
                unset($pageRequest['cursor']);
            }

            $response = $this->queryDataset($dataset, $pageRequest);
            $rows = isset($response['rows']) && is_array($response['rows']) ? $response['rows'] : [];

            foreach ($rows as $row) {
                yield $row;
            }

            $nextCursor = $this->nonEmptyString($response['next_cursor'] ?? null);
            if ($nextCursor === null || $nextCursor === $cursor) {
                break;
            }

            $cursor = $nextCursor;
        }
    }

    /**
     * Create a CSV or JSON export for a dataset.
     *
     * This endpoint is NEVER retried automatically to avoid creating duplicate exports.
     *
     * @param array<string, mixed> $filters Optional filters matching queryDataset().
     * @return array<string, mixed> Contains 'url' and 'expires_at'.
     */
    public function exportDataset(string $dataset, string $format, array $filters = []): array
    {
        $body = ['format' => $format];
        if ($filters !== []) {
            $body['filters'] = $filters;
        }

        return $this->requestJson('POST', '/v1/datasets/' . rawurlencode($dataset) . '/export', $body, false);
    }

    /**
     * Download a previously generated export by its export ID. The link works for 15 minutes and 3 downloads.
     */
    public function downloadExport(string $exportId): string
    {
        $response = $this->sendWithRetries(
            'GET',
            '/v1/exports/' . rawurlencode($exportId),
            null,
            true,
            'text/csv, application/json, */*',
        );

        return $response->body;
    }

    /**
     * List enabled authentication providers on the API instance.
     *
     * @return array<string, mixed> Contains 'email_otp', 'google', 'github'.
     */
    public function getAuthProviders(): array
    {
        return $this->requestJson('GET', '/v1/auth/providers', null, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'token' => $this->token !== null ? '[REDACTED]' : null,
            'timeout' => $this->timeout,
            'maxRetries' => $this->maxRetries,
            'maxRetryDelay' => $this->maxRetryDelay,
        ];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $path, ?array $payload, bool $retryable): array
    {
        $body = null;
        if ($payload !== null) {
            if (array_key_exists('filters', $payload) && $payload['filters'] === []) {
                $payload['filters'] = new \stdClass();
            }
            try {
                $body = $payload === []
                    ? '{}'
                    : json_encode($payload, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new InvalidRequestException(
                    $this->sanitize('Failed to encode request payload as JSON: ' . $e->getMessage()),
                    null,
                    'invalid_request',
                );
            }
        }

        $response = $this->sendWithRetries($method, $path, $body, $retryable, 'application/json');

        if ($response->body === '') {
            return [];
        }

        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DataForStartupsException(
                $this->sanitize('Failed to decode JSON response: ' . $e->getMessage()),
                $response->statusCode,
                'invalid_response',
                $this->sanitize($response->body),
            );
        }

        if (!is_array($decoded)) {
            throw new DataForStartupsException(
                'Expected JSON object or array in API response.',
                $response->statusCode,
                'invalid_response',
                $this->sanitize($response->body),
            );
        }

        return $decoded;
    }

    private function sendWithRetries(
        string $method,
        string $path,
        ?string $body,
        bool $retryable,
        string $acceptHeader,
    ): HttpResponse {
        $url = $this->baseUrl . $path;
        $headers = [
            'Accept' => $acceptHeader,
            'User-Agent' => 'dataforstartups-php-sdk/' . self::SDK_VERSION,
        ];

        if ($this->token !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        $maxAttempts = $retryable ? $this->maxRetries : 0;

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $this->transport->send($method, $url, $headers, $body, $this->timeout);
            } catch (DataForStartupsException $e) {
                throw new DataForStartupsException(
                    $this->sanitize($e->getMessage()),
                    $e->statusCode,
                    $e->errorCode,
                    $e->responseBody !== null ? $this->sanitize($e->responseBody) : null,
                );
            }

            if ($response->statusCode >= 200 && $response->statusCode < 300) {
                return $response;
            }

            $retryAfter = $this->parseRetryAfter($response->getHeader('retry-after'));

            if ($retryable && in_array($response->statusCode, self::RETRYABLE_STATUS_CODES, true)) {
                if ($retryAfter !== null && $retryAfter > $this->maxRetryDelay) {
                    throw $this->buildException($response, $retryAfter);
                }

                if ($attempt < $maxAttempts) {
                    $delay = $retryAfter ?? min($this->maxRetryDelay, 0.5 * (2 ** $attempt));
                    if ($delay > $this->maxRetryDelay) {
                        throw $this->buildException($response, $retryAfter);
                    }
                    ($this->sleepFn)($delay);
                    continue;
                }
            }

            throw $this->buildException($response, $retryAfter);
        }
    }

    private function buildException(HttpResponse $response, ?float $retryAfter): DataForStartupsException
    {
        $status = $response->statusCode;
        $sanitizedBody = $this->sanitize($response->body);

        $errorCode = null;
        $message = null;
        $checkoutUrl = null;
        $resetsAt = null;

        if ($response->body !== '') {
            $decoded = json_decode($response->body, true);
            if (is_array($decoded)) {
                $errorCode = $this->nonEmptyString($decoded['error'] ?? null);
                $message = $this->nonEmptyString($decoded['message'] ?? null);
                $checkoutUrl = $this->nonEmptyString($decoded['checkout_url'] ?? null);
                $resetsAt = $this->nonEmptyString($decoded['resets_at'] ?? null);
            }
        }

        $safeMessage = $this->sanitize(
            $message ?? sprintf('DataForStartups API request failed with HTTP %d.', $status),
        );

        return match ($status) {
            401, 403 => new AuthenticationException(
                $safeMessage,
                $status,
                $errorCode ?? ($status === 401 ? 'unauthorized' : 'insufficient_scope'),
                $sanitizedBody,
            ),
            402 => new PaymentRequiredException(
                $safeMessage,
                $status,
                $errorCode ?? 'payment_required',
                $checkoutUrl !== null ? $this->sanitize($checkoutUrl) : null,
                $sanitizedBody,
                resetsAt: $resetsAt !== null ? $this->sanitize($resetsAt) : null,
            ),
            429 => new RateLimitException(
                $safeMessage,
                $status,
                $errorCode ?? 'rate_limited',
                $retryAfter,
                $sanitizedBody,
            ),
            404 => new NotFoundException(
                $safeMessage,
                $status,
                $errorCode ?? 'not_found',
                $sanitizedBody,
            ),
            400 => new InvalidRequestException(
                $safeMessage,
                $status,
                $errorCode ?? 'invalid_request',
                $sanitizedBody,
            ),
            default => new DataForStartupsException(
                $safeMessage,
                $status,
                $errorCode,
                $sanitizedBody,
            ),
        };
    }

    private function parseRetryAfter(?string $headerValue): ?float
    {
        if ($headerValue === null) {
            return null;
        }

        $trimmed = trim($headerValue);
        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            $seconds = (float) $trimmed;
            return $seconds >= 0.0 ? $seconds : 0.0;
        }

        try {
            $date = new DateTimeImmutable($trimmed);
            $now = (float) ($this->clockFn)();
            $delta = (float) $date->getTimestamp() - $now;
            return max(0.0, $delta);
        } catch (\Throwable) {
            return null;
        }
    }

    private function sanitize(string $text): string
    {
        if ($this->token !== null && $this->token !== '') {
            $text = str_replace($this->token, '[REDACTED]', $text);
        }

        $sanitized = preg_replace('/Authorization\s*:\s*[^\r\n]+/i', '[REDACTED]', $text);
        if (is_string($sanitized)) {
            $text = $sanitized;
        }

        return $text;
    }

    private function resolveEnvToken(): ?string
    {
        foreach (self::TOKEN_ENV_VARS as $name) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : null;
    }
}
