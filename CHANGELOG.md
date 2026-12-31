# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-31

Works with version 1.1.0 of the API.

### Added
- The four new datasets, `ambassador-programs`, `founder-posts`, `ugc-posts` and `angel-investors`, are in the bundled API contract.
- `PaymentRequiredException` has `resetsAt` and `getResetsAt()`. They say when you get new rows after `row_limit_reached`.
- A daily check that the bundled API contract still matches the live API.

### Changed
- The version is 0.2.0, like our other SDKs. 1.0.0 was never published.
- The README explains the rows a month of each plan, the 15 minutes and 3 downloads of an export link, how to keep rows when a later page fails, and how to install from GitHub.

## [1.0.0] - 2026-12-23

### Added
- Initial release of `dataforstartups/sdk` for PHP `>= 8.1`.
- `DataForStartups\Client` supporting `listDatasets`, `describeDataset`, `queryDataset`, `queryDirectories`, `queryAll`, `exportDataset`, `downloadExport`, and `getAuthProviders`.
- `TransportInterface`, `CurlTransport`, and `HttpResponse` abstractions.
- Typed exception hierarchy (`DataForStartupsException`, `AuthenticationException`, `PaymentRequiredException`, `RateLimitException`, `NotFoundException`, `InvalidRequestException`) with token and `Authorization` header redaction.
- Safe read retry logic with `Retry-After` (delta-seconds and HTTP-date) support, fail-fast on delays exceeding `maxRetryDelay`, and non-retried exports.
- Pinned OpenAPI contract (`openapi/openapi.json` and `openapi/contract.sha256`) and PHPUnit test suite.
