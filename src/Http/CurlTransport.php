<?php

declare(strict_types=1);

namespace DataForStartups\Http;

use DataForStartups\Exceptions\DataForStartupsException;

final class CurlTransport implements TransportInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        float $timeout = 30.0,
    ): HttpResponse {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new DataForStartupsException('Failed to initialize cURL session.');
        }

        $responseHeaders = [];
        $formattedHeaders = [];
        foreach ($headers as $name => $value) {
            $formattedHeaders[] = $name . ': ' . $value;
        }

        $timeoutMs = max(1, (int) round($timeout * 1000));
        $connectTimeoutMs = min(10000, $timeoutMs);

        $options = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $length = strlen($headerLine);
                $colonPos = strpos($headerLine, ':');
                if ($colonPos !== false) {
                    $name = strtolower(trim(substr($headerLine, 0, $colonPos)));
                    $value = trim(substr($headerLine, $colonPos + 1));
                    if ($name !== '') {
                        $responseHeaders[$name] = $value;
                    }
                }
                return $length;
            },
        ];

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $options);

        $result = curl_exec($ch);
        if ($result === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            curl_close($ch);

            throw new DataForStartupsException(
                sprintf('HTTP transport error (cURL %d): %s', $errno, $error),
                null,
                'transport_error',
            );
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return new HttpResponse($statusCode, $responseHeaders, is_string($result) ? $result : '');
    }
}
