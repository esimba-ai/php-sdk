<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\Exception\TransportException;

/**
 * The default transport: plain curl, no other dependencies.
 */
final class CurlTransport implements Transport
{
    /** Failures after which the same request may succeed on another try. */
    private const array RETRYABLE_ERRORS = [
        CURLE_COULDNT_RESOLVE_HOST,
        CURLE_COULDNT_CONNECT,
        CURLE_OPERATION_TIMEDOUT,
        CURLE_SEND_ERROR,
        CURLE_RECV_ERROR,
        CURLE_GOT_NOTHING,
        CURLE_PARTIAL_FILE,
    ];

    private const float CONNECT_TIMEOUT = 10.0;

    public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
    {
        if ($request->url === '' || $request->method === '') {
            throw new TransportException('A request needs a method and a URL');
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('Could not initialise curl');
        }

        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        /** @var array<string, string> $responseHeaders */
        $responseHeaders = [];

        curl_setopt_array($handle, [
            CURLOPT_URL               => $request->url,
            CURLOPT_CUSTOMREQUEST     => $request->method,
            CURLOPT_HTTPHEADER        => $headerLines,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_TIMEOUT_MS        => (int) ceil($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil(min($timeout, self::CONNECT_TIMEOUT) * 1000),
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION    => static function (\CurlHandle $handle, string $line) use (&$responseHeaders): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $responseHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }

                return strlen($line);
            },
        ]);
        if ($request->body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body);
        }

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if (! is_string($body) || $errno !== 0) {
            throw new TransportException(
                sprintf('%s %s failed: %s', $request->method, self::withoutQuery($request->url), $error !== '' ? $error : 'curl error ' . $errno),
                in_array($errno, self::RETRYABLE_ERRORS, true),
            );
        }

        return new Response($status, $responseHeaders, $body);
    }

    private static function withoutQuery(string $url): string
    {
        $mark = strpos($url, '?');

        return $mark === false ? $url : substr($url, 0, $mark);
    }
}
