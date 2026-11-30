<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

use Esimba\Sdk\Response\ApiResponse;

/**
 * An asynchronous order was not finished within the time given to waitForRequest().
 *
 * It says nothing about the order itself: the server has no "failed" status, an order that will
 * never finish looks the same as one that needs another minute. Ask again later with
 * orders()->request($e->requestId()); if it stays pending, quote the request id to support.
 */
final class RequestPendingException extends EsimbaException
{
    public function __construct(
        private readonly string $requestId,
        private readonly ApiResponse $lastResponse,
        float $waited,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(sprintf('The request %s was still being processed after %.0f seconds', $requestId, $waited), 0, $previous);
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    /** The last answer of `GET /request/{requestId}`, with status "processing". */
    public function lastResponse(): ApiResponse
    {
        return $this->lastResponse;
    }
}
