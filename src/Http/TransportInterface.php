<?php

declare(strict_types=1);

namespace DataForStartups\Http;

interface TransportInterface
{
    /**
     * Send an HTTP request and return the response.
     *
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        float $timeout = 30.0,
    ): HttpResponse;
}
