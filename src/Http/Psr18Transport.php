<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\Exception\TransportException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Sends requests through the HTTP client your application already has (Guzzle, Symfony, any PSR-18).
 *
 * PSR-18 has no per-request timeout, so the SDK's timeout is not applied here:
 * set it on the client you pass in. Turn redirects off in that client too: the keys travel in
 * request headers, and a client that follows a redirect carries them to whatever host it names.
 * Guzzle follows none through PSR-18; Symfony's client does, unless it is made with
 * `HttpClient::create(['max_redirects' => 0])`.
 *
 * Give the client at least 90 seconds: that is how long the SDK waits for an order or a refill.
 * PSR-18 does not tell a connection that was never made from one that broke half-way, so the SDK
 * itself never sends an order again after a network failure through this transport.
 *
 * Your client may, though. One built on libcurl sends a write again by itself when a connection
 * kept from an earlier request dies without an answer, and the order is placed twice while you
 * see one failure. Guzzle 7 does so; it stops with the client option
 * `'curl' => [CURLOPT_FRESH_CONNECT => true]`. Set the like in your client, or leave orders and
 * refills to the default CurlTransport, which gives every write a connection of its own.
 */
final class Psr18Transport implements Transport
{
    public function __construct(
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
    ) {
    }

    public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
    {
        try {
            $psrRequest = $this->requestFactory->createRequest($request->method, $request->url);
            foreach ($request->headers as $name => $value) {
                $psrRequest = $psrRequest->withHeader($name, $value);
            }
            if ($request->body !== null) {
                $psrRequest = $psrRequest->withBody($this->streamFactory->createStream($request->body));
            }

            $psrResponse = $this->client->sendRequest($psrRequest);

            $headers = [];
            foreach (array_keys($psrResponse->getHeaders()) as $name) {
                $headers[(string) $name] = $psrResponse->getHeaderLine((string) $name);
            }

            return new Response($psrResponse->getStatusCode(), $headers, (string) $psrResponse->getBody());
        } catch (\Throwable $e) {
            // Whatever the client throws, the caller gets an EsimbaException. Only a network failure
            // may pass on another try; anything else would fail the same way again.
            // The client's own words may quote the address in full: the query string is cut from them too.
            // A client says too little to tell a request never sent from one sent and unanswered.
            // TransportException keeps the cause as text, not as the client's exception: that one
            // holds the request with the keys in its headers, by PSR-18 and in its stack trace.
            throw TransportException::noAnswer(
                sprintf('%s %s failed: %s', $request->method, QueryStrings::cutFromUrl($request->url), QueryStrings::cutFromText($e->getMessage())),
                $e instanceof NetworkExceptionInterface,
                $e,
            );
        }
    }
}
