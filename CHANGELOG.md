# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2026-12-23

### Added
- Initial release of `dataforstartups/sdk` for PHP `>= 8.1`.
- `DataForStartups\Client` supporting `listDatasets`, `describeDataset`, `queryDataset`, `queryDirectories`, `queryAll`, `exportDataset`, `downloadExport`, and `getAuthProviders`.
- `TransportInterface`, `CurlTransport`, and `HttpResponse` abstractions.
- Typed exception hierarchy (`DataForStartupsException`, `AuthenticationException`, `PaymentRequiredException`, `RateLimitException`, `NotFoundException`, `InvalidRequestException`) with token and `Authorization` header redaction.
- Safe read retry logic with `Retry-After` (delta-seconds and HTTP-date) support, fail-fast on delays exceeding `maxRetryDelay`, and non-retried exports.
- Pinned OpenAPI contract (`openapi/openapi.json` and `openapi/contract.sha256`) and PHPUnit test suite.
