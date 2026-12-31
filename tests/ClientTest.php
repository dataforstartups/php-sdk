<?php

declare(strict_types=1);

namespace DataForStartups\Tests;

use DataForStartups\Client;
use DataForStartups\Exceptions\AuthenticationException;
use DataForStartups\Exceptions\DataForStartupsException;
use DataForStartups\Exceptions\InvalidRequestException;
use DataForStartups\Exceptions\NotFoundException;
use DataForStartups\Exceptions\PaymentRequiredException;
use DataForStartups\Exceptions\RateLimitException;
use DataForStartups\Http\HttpResponse;
use DataForStartups\Http\TransportInterface;
use PHPUnit\Framework\TestCase;

final class MockTransport implements TransportInterface
{
    /** @var list<HttpResponse|DataForStartupsException> */
    private array $queue;

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string, timeout: float}> */
    public array $requests = [];

    /**
     * @param list<HttpResponse|DataForStartupsException> $queue
     */
    public function __construct(array $queue = [])
    {
        $this->queue = array_values($queue);
    }

    public function send(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        float $timeout = 30.0,
    ): HttpResponse {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
        ];

        if ($this->queue === []) {
            throw new \RuntimeException('MockTransport queue is empty.');
        }

        $next = array_shift($this->queue);
        if ($next instanceof DataForStartupsException) {
            throw $next;
        }

        return $next;
    }
}

final class ClientTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['DATAFORSTARTUPS_API_KEY', 'DFS_TOKEN', 'DATAFORSTARTUPS_TOKEN'] as $key) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testListDatasetsSendsBearerTokenAndUnwrapsDatasets(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, ['Content-Type' => 'application/json'], json_encode([
                'datasets' => [
                    [
                        'id' => 'startup-directories',
                        'title' => 'Startup Directories',
                        'description' => 'Verified startup directories',
                        'schema_family' => 'directory',
                        'fields' => ['id', 'name', 'url'],
                        'updated_at' => '2026-12-21',
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $client = new Client(token: 'dfs_test_token_123', transport: $transport);
        $datasets = $client->listDatasets();

        $this->assertCount(1, $datasets);
        $this->assertSame('startup-directories', $datasets[0]['id']);
        $this->assertCount(1, $transport->requests);
        $this->assertSame('GET', $transport->requests[0]['method']);
        $this->assertSame('https://api.dataforstartups.io/v1/datasets', $transport->requests[0]['url']);
        $this->assertSame('Bearer dfs_test_token_123', $transport->requests[0]['headers']['Authorization']);
    }

    public function testTokenResolutionFromOptionsAndEnvironment(): void
    {
        putenv('DATAFORSTARTUPS_TOKEN=env_token_3');
        $transport1 = new MockTransport([
            new HttpResponse(200, [], '{"datasets":[]}'),
        ]);
        $client1 = new Client(transport: $transport1);
        $client1->listDatasets();
        $this->assertSame('Bearer env_token_3', $transport1->requests[0]['headers']['Authorization']);

        putenv('DFS_TOKEN=env_token_2');
        $transport2 = new MockTransport([
            new HttpResponse(200, [], '{"datasets":[]}'),
        ]);
        $client2 = new Client(transport: $transport2);
        $client2->listDatasets();
        $this->assertSame('Bearer env_token_2', $transport2->requests[0]['headers']['Authorization']);

        putenv('DATAFORSTARTUPS_API_KEY=env_token_1');
        $transport3 = new MockTransport([
            new HttpResponse(200, [], '{"datasets":[]}'),
        ]);
        $client3 = new Client(transport: $transport3);
        $client3->listDatasets();
        $this->assertSame('Bearer env_token_1', $transport3->requests[0]['headers']['Authorization']);

        $transport4 = new MockTransport([
            new HttpResponse(200, [], '{"datasets":[]}'),
        ]);
        $client4 = new Client([
            'apiKey' => 'explicit_api_key',
            'baseUrl' => 'https://sandbox.dataforstartups.io/',
            'transport' => $transport4,
        ]);
        $client4->listDatasets();
        $this->assertSame('Bearer explicit_api_key', $transport4->requests[0]['headers']['Authorization']);
        $this->assertSame('https://sandbox.dataforstartups.io/v1/datasets', $transport4->requests[0]['url']);
    }

    public function testDescribeDatasetAndAuthProvidersAndDownloadExport(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, [], json_encode([
                'dataset' => 'mcp-directories',
                'title' => 'MCP Directories',
                'description' => 'MCP server directories',
                'schema_family' => 'directory',
                'updated_at' => '2026-12-21',
                'fields' => [
                    ['name' => 'cost', 'type' => 'enum', 'values' => ['free', 'paid'], 'description' => 'Cost tier'],
                ],
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(200, [], '{"email_otp":true,"google":true,"github":false}'),
            new HttpResponse(200, ['Content-Type' => 'text/csv'], "id,name\n1,Awesome MCP\n"),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);

        $desc = $client->describeDataset('mcp-directories');
        $this->assertSame('mcp-directories', $desc['dataset']);
        $this->assertSame('https://api.dataforstartups.io/v1/datasets/mcp-directories', $transport->requests[0]['url']);

        $providers = $client->getAuthProviders();
        $this->assertTrue($providers['email_otp']);
        $this->assertFalse($providers['github']);
        $this->assertSame('https://api.dataforstartups.io/v1/auth/providers', $transport->requests[1]['url']);

        $csv = $client->downloadExport('export-uuid-123');
        $this->assertSame("id,name\n1,Awesome MCP\n", $csv);
        $this->assertSame('https://api.dataforstartups.io/v1/exports/export-uuid-123', $transport->requests[2]['url']);
    }

    public function testQueryDatasetAndQueryDirectoriesAlias(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, [], '{"rows":[{"id":"r1"}],"next_cursor":"c2"}'),
            new HttpResponse(200, [], '{"rows":[],"next_cursor":null}'),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);

        $page = $client->queryDataset('mac-app-directories', [
            'filters' => ['cost' => 'free'],
            'sort' => 'last_verified',
            'limit' => 10,
        ]);
        $this->assertCount(1, $page['rows']);
        $this->assertSame('c2', $page['next_cursor']);
        $this->assertSame('POST', $transport->requests[0]['method']);
        $this->assertSame(
            'https://api.dataforstartups.io/v1/datasets/mac-app-directories/query',
            $transport->requests[0]['url'],
        );
        $this->assertSame(
            '{"filters":{"cost":"free"},"sort":"last_verified","limit":10}',
            $transport->requests[0]['body'],
        );

        $emptyPage = $client->queryDirectories('design-directories');
        $this->assertSame([], $emptyPage['rows']);
        $this->assertNull($emptyPage['next_cursor']);
        $this->assertSame('{}', $transport->requests[1]['body']);
    }

    public function testQueryAllHandlesEmptyPage(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, [], '{"rows":[],"next_cursor":null}'),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);
        $rows = iterator_to_array($client->queryAll('startup-credits'), false);

        $this->assertSame([], $rows);
        $this->assertCount(1, $transport->requests);
    }

    public function testQueryAllContinuesWhenIntermediatePageIsEmptyWithNextCursor(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, [], '{"rows":[{"id":"1"}],"next_cursor":"cursor_2"}'),
            new HttpResponse(200, [], '{"rows":[],"next_cursor":"cursor_3"}'),
            new HttpResponse(200, [], '{"rows":[{"id":"2"},{"id":"3"}],"next_cursor":null}'),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);
        $rows = iterator_to_array($client->queryAll('x-launches', ['limit' => 2]), false);

        $this->assertSame([['id' => '1'], ['id' => '2'], ['id' => '3']], $rows);
        $this->assertCount(3, $transport->requests);
        $this->assertSame('{"limit":2}', $transport->requests[0]['body']);
        $this->assertSame('{"limit":2,"cursor":"cursor_2"}', $transport->requests[1]['body']);
        $this->assertSame('{"limit":2,"cursor":"cursor_3"}', $transport->requests[2]['body']);
    }

    public function testQueryAllStopsWhenCursorRepeats(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, [], '{"rows":[{"id":"1"}],"next_cursor":"same_cursor"}'),
            new HttpResponse(200, [], '{"rows":[{"id":"2"}],"next_cursor":"same_cursor"}'),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);
        $rows = iterator_to_array($client->queryAll('oss-perks'), false);

        $this->assertSame([['id' => '1'], ['id' => '2']], $rows);
        $this->assertCount(2, $transport->requests);
    }

    public function testAuthenticationErrors401And403NeverLeakTokenOrAuthorizationHeader(): void
    {
        $secretToken = 'dfs_super_secret_token_xyz987';
        $transport = new MockTransport([
            new HttpResponse(401, [], json_encode([
                'error' => 'unauthorized',
                'message' => 'Invalid Authorization: Bearer ' . $secretToken,
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(403, [], json_encode([
                'error' => 'insufficient_scope',
                'message' => 'Token ' . $secretToken . ' lacks datasets:export scope.',
            ], JSON_THROW_ON_ERROR)),
        ]);

        $client = new Client(token: $secretToken, transport: $transport);

        foreach ([401 => 'unauthorized', 403 => 'insufficient_scope'] as $expectedStatus => $expectedCode) {
            try {
                $client->listDatasets();
                $this->fail('Expected AuthenticationException for HTTP ' . $expectedStatus);
            } catch (AuthenticationException $e) {
                $this->assertSame($expectedStatus, $e->getStatusCode());
                $this->assertSame($expectedCode, $e->getErrorCode());

                $serialized = json_encode($e, JSON_THROW_ON_ERROR);
                $stringified = (string) $e;
                $debugDump = var_export($e->__debugInfo(), true);
                $body = (string) $e->getResponseBody();

                foreach ([$e->getMessage(), $serialized, $stringified, $debugDump, $body] as $surface) {
                    $this->assertStringNotContainsString($secretToken, $surface);
                    $this->assertStringNotContainsString('Authorization:', $surface);
                }
            }
        }

        $clientDebug = var_export($client->__debugInfo(), true);
        $this->assertStringNotContainsString($secretToken, $clientDebug);
    }

    public function testPaymentRequiredExceptionExposesCheckoutUrl(): void
    {
        $transport = new MockTransport([
            new HttpResponse(402, [], json_encode([
                'error' => 'payment_required',
                'message' => 'Free plan 25-row limit reached.',
                'checkout_url' => 'https://checkout.dodopayments.com/session/abc123',
            ], JSON_THROW_ON_ERROR)),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);

        try {
            $client->queryDataset('startup-directories');
            $this->fail('Expected PaymentRequiredException');
        } catch (PaymentRequiredException $e) {
            $this->assertSame(402, $e->getStatusCode());
            $this->assertSame('payment_required', $e->getErrorCode());
            $this->assertSame('https://checkout.dodopayments.com/session/abc123', $e->checkoutUrl);
            $this->assertSame('https://checkout.dodopayments.com/session/abc123', $e->getCheckoutUrl());
            $json = json_decode(json_encode($e, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('https://checkout.dodopayments.com/session/abc123', $json['checkout_url']);
        }
    }

    public function testUnknownDatasetFamilyAccessAndErrorCodeAreKept(): void
    {
        $summary = [
            'id' => 'moon-landings',
            'title' => 'Moon Landings',
            'description' => 'Not a real dataset',
            'schema_family' => 'lunar',
            'access' => 'invite_only',
            'fields' => ['id'],
            'updated_at' => '2026-12-31',
        ];
        $transport = new MockTransport([
            new HttpResponse(200, [], json_encode(['datasets' => [$summary]], JSON_THROW_ON_ERROR)),
            new HttpResponse(200, [], '{"rows":[{"id":"m1"}],"next_cursor":null,"preview_limited":true}'),
            new HttpResponse(409, [], '{"error":"moon_closed","message":"Come back later."}'),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);

        $this->assertSame([$summary], $client->listDatasets());

        $page = $client->queryDataset('moon-landings');
        $this->assertSame([['id' => 'm1']], $page['rows']);
        $this->assertTrue($page['preview_limited']);

        try {
            $client->exportDataset('moon-landings', 'csv');
            $this->fail('Expected DataForStartupsException');
        } catch (DataForStartupsException $e) {
            $this->assertSame('moon_closed', $e->getErrorCode());
            $this->assertSame('Come back later.', $e->getMessage());
        }
    }

    public function testQueryAllHandsOverEarlierRowsBeforeRowLimitReachedWithResetsAt(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, [], '{"rows":[{"id":"a1"},{"id":"a2"}],"next_cursor":"cursor_2"}'),
            new HttpResponse(402, [], json_encode([
                'error' => 'row_limit_reached',
                'message' => 'You used the 10,000 rows of this month.',
                'resets_at' => '2027-01-01T00:00:00.000Z',
            ], JSON_THROW_ON_ERROR)),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);
        $ids = [];

        try {
            foreach ($client->queryAll('angel-investors') as $row) {
                $ids[] = $row['id'];
            }
            $this->fail('Expected PaymentRequiredException');
        } catch (PaymentRequiredException $e) {
            $this->assertSame(['a1', 'a2'], $ids);
            $this->assertSame('row_limit_reached', $e->getErrorCode());
            $this->assertSame('You used the 10,000 rows of this month.', $e->getMessage());
            $this->assertSame('2027-01-01T00:00:00.000Z', $e->resetsAt);
            $this->assertSame('2027-01-01T00:00:00.000Z', $e->getResetsAt());
            $this->assertNull($e->getCheckoutUrl());
            $json = json_decode(json_encode($e, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('2027-01-01T00:00:00.000Z', $json['resets_at']);
        }
    }

    public function testInvalidRequest400AndNotFound404(): void
    {
        $transport = new MockTransport([
            new HttpResponse(400, [], '{"error":"invalid_filter","message":"Unknown filter field foo."}'),
            new HttpResponse(404, [], '{"error":"not_found","message":"Dataset does not exist."}'),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);

        try {
            $client->queryDataset('startup-directories', ['filters' => ['foo' => 'bar']]);
            $this->fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertSame('invalid_filter', $e->getErrorCode());
        }

        try {
            $client->describeDataset('nonexistent');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException $e) {
            $this->assertSame(404, $e->getStatusCode());
            $this->assertSame('not_found', $e->getErrorCode());
        }
    }

    public function testSafeReadsRetryOn429And503HonoringRetryAfter(): void
    {
        $sleeps = [];
        $now = 1_700_000_000.0;
        $httpDate = gmdate('D, d M Y H:i:s \G\M\T', (int) $now + 3);

        $transport = new MockTransport([
            new HttpResponse(429, ['Retry-After' => '2'], '{"error":"rate_limited","message":"Slow down."}'),
            new HttpResponse(503, ['Retry-After' => $httpDate], '{"error":"unavailable","message":"Try again."}'),
            new HttpResponse(200, [], '{"rows":[{"id":"ok"}],"next_cursor":null}'),
        ]);

        $client = new Client(
            token: 'dfs_token',
            maxRetries: 2,
            maxRetryDelay: 10.0,
            transport: $transport,
            sleepFn: static function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            },
            clockFn: static fn (): float => $now,
        );

        $result = $client->queryDataset('startup-directories');

        $this->assertSame([['id' => 'ok']], $result['rows']);
        $this->assertCount(3, $transport->requests);
        $this->assertSame([2.0, 3.0], $sleeps);
    }

    public function testFailFastWhenRetryAfterExceedsMaxRetryDelay(): void
    {
        $sleeps = [];
        $transport = new MockTransport([
            new HttpResponse(429, ['Retry-After' => '30'], '{"error":"rate_limited","message":"Retry in 30s."}'),
            new HttpResponse(200, [], '{"datasets":[]}'),
        ]);

        $client = new Client(
            token: 'dfs_token',
            maxRetries: 2,
            maxRetryDelay: 10.0,
            transport: $transport,
            sleepFn: static function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            },
        );

        try {
            $client->listDatasets();
            $this->fail('Expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertSame(30.0, $e->retryAfterSeconds);
            $this->assertSame(30.0, $e->getRetryAfterSeconds());
            $this->assertSame([], $sleeps, 'Must fail fast without sleeping when Retry-After > maxRetryDelay');
            $this->assertCount(1, $transport->requests, 'Must not retry when Retry-After > maxRetryDelay');
        }
    }

    public function testFailFastWhenHttpDateRetryAfterExceedsMaxRetryDelay(): void
    {
        $sleeps = [];
        $now = 1_700_000_000.0;
        $httpDate = gmdate('D, d M Y H:i:s \G\M\T', (int) $now + 60);

        $transport = new MockTransport([
            new HttpResponse(429, ['Retry-After' => $httpDate], '{"error":"rate_limited","message":"Too many requests."}'),
        ]);

        $client = new Client(
            token: 'dfs_token',
            maxRetries: 2,
            maxRetryDelay: 10.0,
            transport: $transport,
            sleepFn: static function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            },
            clockFn: static fn (): float => $now,
        );

        try {
            $client->listDatasets();
            $this->fail('Expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertSame(60.0, $e->getRetryAfterSeconds());
            $this->assertSame([], $sleeps);
            $this->assertCount(1, $transport->requests);
        }
    }

    public function testExportDatasetNeverRetriesAutomatically(): void
    {
        foreach ([429, 502, 503, 504] as $statusCode) {
            $sleeps = [];
            $transport = new MockTransport([
                new HttpResponse($statusCode, ['Retry-After' => '1'], '{"error":"rate_limited","message":"Busy."}'),
                new HttpResponse(200, [], '{"url":"https://api.dataforstartups.io/v1/exports/x","expires_at":"2026-12-23T02:00:00Z"}'),
            ]);

            $client = new Client(
                token: 'dfs_token',
                maxRetries: 3,
                maxRetryDelay: 10.0,
                transport: $transport,
                sleepFn: static function (float $seconds) use (&$sleeps): void {
                    $sleeps[] = $seconds;
                },
            );

            try {
                $client->exportDataset('startup-directories', 'csv', ['cost' => 'free']);
                $this->fail('Expected exception for exportDataset HTTP ' . $statusCode);
            } catch (DataForStartupsException $e) {
                $this->assertSame($statusCode, $e->getStatusCode());
                if ($statusCode === 429) {
                    $this->assertInstanceOf(RateLimitException::class, $e);
                }
                $this->assertCount(1, $transport->requests, 'exportDataset must never retry on HTTP ' . $statusCode);
                $this->assertSame([], $sleeps, 'exportDataset must never sleep on HTTP ' . $statusCode);
            }
        }
    }

    public function testExportDatasetSuccessPayload(): void
    {
        $transport = new MockTransport([
            new HttpResponse(200, [], json_encode([
                'url' => 'https://api.dataforstartups.io/v1/exports/9e5f1a20',
                'expires_at' => '2026-12-23T02:00:00.000Z',
            ], JSON_THROW_ON_ERROR)),
        ]);

        $client = new Client(token: 'dfs_token', transport: $transport);
        $export = $client->exportDataset('startup-directories', 'json', ['status' => 'live']);

        $this->assertSame('https://api.dataforstartups.io/v1/exports/9e5f1a20', $export['url']);
        $this->assertSame('POST', $transport->requests[0]['method']);
        $this->assertSame(
            'https://api.dataforstartups.io/v1/datasets/startup-directories/export',
            $transport->requests[0]['url'],
        );
        $this->assertSame('{"format":"json","filters":{"status":"live"}}', $transport->requests[0]['body']);
    }
}
