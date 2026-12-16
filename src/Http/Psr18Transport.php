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
 * request headers and must not follow a redirect to another host.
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
            $mark = strpos($request->url, '?');

            throw new TransportException(
                sprintf('%s %s failed: %s', $request->method, $mark === false ? $request->url : substr($request->url, 0, $mark), $e->getMessage()),
                $e instanceof NetworkExceptionInterface,
                $e,
            );
        }
    }
}
