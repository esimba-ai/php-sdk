<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

use Esimba\Sdk\Response\ApiResponse;

/**
 * An asynchronous order was not finished within the time given to waitUntilCompleted().
 *
 * It says nothing about the order itself: the server has no "failed" status, an order that will
 * never finish looks the same as one that needs another minute. Ask again later with
 * orders()->status($e->orderRequestId()); if it stays pending, quote that id to support.
 *
 * When the last question of the wait got no answer (a timeout, no connection), that failure is in
 * getPrevious(): the last answer known was "processing", and the network may be what failed.
 */
final class OrderPendingException extends EsimbaException
{
    public function __construct(
        private readonly string $orderRequestId,
        private readonly ApiResponse $lastResponse,
        float $waited,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(sprintf('The order %s was still being processed after %.0f seconds', $orderRequestId, $waited), 0, $previous);
    }

    /**
     * The id the asynchronous order answered with (`request_id`): what orders()->status() and
     * waitUntilCompleted() take. Not the id of an HTTP request, which a ResponseException has.
     */
    public function orderRequestId(): string
    {
        return $this->orderRequestId;
    }

    /** The last answer of `GET /request/{requestId}`, with status "processing". */
    public function lastResponse(): ApiResponse
    {
        return $this->lastResponse;
    }
}
