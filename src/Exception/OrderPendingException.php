<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

use Esimba\Sdk\Response\ApiResponse;

/**
 * An asynchronous order was not finished within the time given to waitUntilCompleted().
 *
 * It does not say that the order failed: an order the server has given up is an
 * OrderFailedException. Most orders are done within minutes, a few take hours, so ask again
 * later with orders()->status($e->orderRequestId()). The server itself gives up an order that
 * never started or that has waited for the operator too long; the API documentation names the
 * limits.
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
