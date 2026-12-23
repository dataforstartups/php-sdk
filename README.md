# DataForStartups PHP SDK

Official PHP SDK for the [DataForStartups](https://dataforstartups.io) REST API (`https://api.dataforstartups.io`).

## Requirements

- PHP `>= 8.1`
- `ext-curl`
- `ext-json`

## Installation

```bash
composer require dataforstartups/sdk
```

## Quick Start

```php
<?php

declare(strict_types=1);

use DataForStartups\Client;

// Reads token from explicit argument or env vars:
// DATAFORSTARTUPS_API_KEY, DFS_TOKEN, DATAFORSTARTUPS_TOKEN
$client = new Client(token: getenv('DATAFORSTARTUPS_API_KEY') ?: null);

// List all 7 available datasets
$datasets = $client->listDatasets();

// Inspect a dataset's schema and allowed enum values
$schema = $client->describeDataset('startup-directories');

// Query a single page
$page = $client->queryDataset('startup-directories', [
    'filters' => [
        'cost' => 'free',
        'status' => 'live',
        'requires_backlink' => false,
    ],
    'sort' => 'last_verified',
    'limit' => 25,
]);

// Iterate across all pages automatically via cursor pagination
foreach ($client->queryAll('startup-directories', ['filters' => ['cost' => 'free']]) as $row) {
    echo $row['name'] . PHP_EOL;
}

// Create and download an export (paid plans)
$export = $client->exportDataset('startup-directories', 'csv', ['status' => 'live']);
$exportId = basename((string) parse_url($export['url'], PHP_URL_PATH));
$csv = $client->downloadExport($exportId);
```

## Configuration

You can pass named arguments or an associative options array to `new Client(...)`:

| Option | Default | Description |
| --- | --- | --- |
| `token` / `apiKey` | Env fallback | Bearer token. Falls back to `DATAFORSTARTUPS_API_KEY`, `DFS_TOKEN`, `DATAFORSTARTUPS_TOKEN`. |
| `baseUrl` | `https://api.dataforstartups.io` | API base URL. |
| `timeout` | `30.0` | Request timeout in seconds. |
| `maxRetries` | `2` | Maximum retries for safe reads (`GET` and `/query`) on `429`, `502`, `503`, `504`. |
| `maxRetryDelay` | `10.0` | Maximum `Retry-After` wait in seconds; longer `Retry-After` delays fail fast. |
| `transport` | `CurlTransport` | Custom `DataForStartups\Http\TransportInterface` implementation. |

## Methods

- `listDatasets(): array` — `GET /v1/datasets`
- `describeDataset(string $dataset): array` — `GET /v1/datasets/{dataset}`
- `queryDataset(string $dataset, array $request = []): array` — `POST /v1/datasets/{dataset}/query`
- `queryDirectories(string $dataset, array $request = []): array` — alias for `queryDataset()`
- `queryAll(string $dataset, array $request = []): \Generator` — multi-page cursor iteration
- `exportDataset(string $dataset, string $format, array $filters = []): array` — `POST /v1/datasets/{dataset}/export` (never retried automatically)
- `downloadExport(string $exportId): string` — `GET /v1/exports/{exportId}`
- `getAuthProviders(): array` — `GET /v1/auth/providers`

## Error Handling

All API errors throw subclasses of `DataForStartups\Exceptions\DataForStartupsException`:

- `401` / `403` -> `AuthenticationException`
- `402` -> `PaymentRequiredException` (exposes `$e->checkoutUrl` / `$e->getCheckoutUrl()`)
- `429` -> `RateLimitException` (exposes `$e->retryAfterSeconds` / `$e->getRetryAfterSeconds()`)
- `404` -> `NotFoundException`
- `400` -> `InvalidRequestException`

Exceptions never expose the `Authorization` header or Bearer token in messages, properties, debug output, or JSON serialization.

## Development

```bash
composer install
vendor/bin/phpunit
(cd openapi && sha256sum -c contract.sha256)
```

## License

MIT — see [LICENSE](LICENSE).
