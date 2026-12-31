# DataForStartups PHP SDK

Official PHP SDK for the [DataForStartups](https://dataforstartups.io) REST API (`https://api.dataforstartups.io`).

## Requirements

- PHP `>= 8.1`
- `ext-curl`
- `ext-json`

## Installation

The SDK is not on Packagist yet. Install it from GitHub:

```bash
composer config repositories.dataforstartups vcs https://github.com/dataforstartups/php-sdk
composer require dataforstartups/sdk:dev-main
```

## Quick Start

```php
<?php

declare(strict_types=1);

use DataForStartups\Client;

// Reads token from explicit argument or env vars:
// DATAFORSTARTUPS_API_KEY, DFS_TOKEN, DATAFORSTARTUPS_TOKEN
$client = new Client(token: getenv('DATAFORSTARTUPS_API_KEY') ?: null);

// List all available datasets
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

// Iterate across all pages automatically. Each row counts towards your month
foreach ($client->queryAll('startup-directories', ['filters' => ['cost' => 'free']]) as $row) {
    echo $row['name'] . PHP_EOL;
}

// Create and download an export (paid plans)
$export = $client->exportDataset('startup-directories', 'csv', ['status' => 'live']);
$exportId = basename((string) parse_url($export['url'], PHP_URL_PATH));
$csv = $client->downloadExport($exportId);
```

## Datasets and rows

There are 11 datasets: `startup-directories`, `mcp-directories`, `design-directories`, `mac-app-directories`, `startup-credits`, `oss-perks`, `angel-investors`, `ambassador-programs`, `founder-posts`, `ugc-posts` and `x-launches`. A new dataset works without a new version of this SDK.

| Plan | Rows a month |
| --- | --- |
| Free | 300 |
| Founder, Lifetime | 3,000 |
| Team | 10,000 |

- Every row you get counts, also one you got before. The rows of an export count too.
- The Free plan gets 25 rows each of `founder-posts` and `ugc-posts`. Keep `limit` at 25 or lower for these two. `preview_limited` is then true.
- Exports need a paid plan. A download link works for 15 minutes and 3 downloads.
- When fewer rows are left than you asked for, you get those. The next call fails with `row_limit_reached`.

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
- `402` -> `PaymentRequiredException` (exposes `$e->checkoutUrl` / `$e->getCheckoutUrl()` and `$e->resetsAt` / `$e->getResetsAt()`). `$e->errorCode` is `payment_required` when your plan does not include it, or `row_limit_reached` when you used the rows of this month or a file needs more than you have left.
- `429` -> `RateLimitException` (exposes `$e->retryAfterSeconds` / `$e->getRetryAfterSeconds()`)
- `404` -> `NotFoundException`
- `400` -> `InvalidRequestException`

`$e->errorCode` is always the code the API sent, also one this SDK does not know.

The API answers too many calls with `Retry-After: 60`. That is longer than the default `maxRetryDelay`, so you get `RateLimitException` right away. Set `maxRetryDelay` to `60.0` or more to wait instead.

`queryAll` fetches a page only when you need it. Use `foreach` and keep each row, as above. `iterator_to_array()` throws when a later page fails, and the rows it already got are lost.

Exceptions never expose the `Authorization` header or Bearer token in messages, properties, debug output, or JSON serialization.

## Development

```bash
composer install
vendor/bin/phpunit
(cd openapi && sha256sum -c contract.sha256)
```

## License

MIT — see [LICENSE](LICENSE).
