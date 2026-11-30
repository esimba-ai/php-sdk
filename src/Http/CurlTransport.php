<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\Exception\TransportException;

/**
 * The default transport: plain curl, no other dependencies. One object keeps one connection open
 * and reuses it for the next read, so a series of calls does not pay for a new TLS handshake
 * each time. A write always gets a connection of its own.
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

    /**
     * Failures that by their nature come before a byte of the request is sent. A timeout is not
     * among them even when it struck while connecting: curl reports it the same as a timeout of a
     * request already sent, and what it says about the bytes sent differs between its versions.
     * A proxy whose name does not resolve is here but not among the failures worth repeating: a
     * wrong setting does not pass by itself.
     */
    private const array ERRORS_BEFORE_SENDING = [
        CURLE_COULDNT_RESOLVE_PROXY,
        CURLE_COULDNT_RESOLVE_HOST,
        CURLE_COULDNT_CONNECT,
    ];

    private const float CONNECT_TIMEOUT = 10.0;

    private ?\CurlHandle $handle = null;

    public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
    {
        if ($request->url === '' || $request->method === '') {
            throw new TransportException('A request needs a method and a URL');
        }

        if ($this->handle === null) {
            $created = curl_init();
            if ($created === false) {
                throw new TransportException('Could not initialise curl');
            }
            $this->handle = $created;
        }
        $handle = $this->handle;
        // Settings of the previous request go, the open connection stays.
        curl_reset($handle);

        // Without this curl asks "Expect: 100-continue" for a larger body and may wait a second for the answer.
        $headerLines = ['Expect:'];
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
            // Every compression this curl build can undo: the bundle list is hundreds of kilobytes.
            CURLOPT_ENCODING          => '',
            // A timeout under a second is otherwise cut short by the system resolver on some builds.
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_HEADERFUNCTION    => static function (\CurlHandle $handle, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    // A new status line: headers of an interim answer (100 Continue, a proxy's 200) are not the response's.
                    $responseHeaders = [];
                }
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
        if ($request->method !== 'GET') {
            // When a kept connection dies without an answer, curl sends the request again on a new
            // one by itself, and nothing above the transport learns of it: an order placed twice.
            curl_setopt($handle, CURLOPT_FRESH_CONNECT, true);
        }

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if (! is_string($body) || $errno !== 0) {
            throw new TransportException(
                sprintf('%s %s failed: %s', $request->method, self::withoutQuery($request->url), $error !== '' ? $error : 'curl error ' . $errno),
                in_array($errno, self::RETRYABLE_ERRORS, true),
                null,
                in_array($errno, self::ERRORS_BEFORE_SENDING, true),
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
