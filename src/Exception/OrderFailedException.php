<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

use Esimba\Sdk\Response\ApiResponse;

/**
 * An asynchronous order failed: the server answered a question about it with the status "failed".
 *
 * The order was charged when it was placed and the server does not return the money by itself.
 * So do not place the same order again from code: quote orderRequestId() to support, who refund
 * it. reason() is the server's own text for people and says the same.
 *
 * In a rare case a failed order is picked up again: the operator's answer came at the very moment
 * the order was given up. orders()->status($e->orderRequestId()) then reads "processing" or
 * "completed" again; once it is completed, the lines are on the account and no refund is due.
 *
 * Thrown by waitUntilCompleted() only. orders()->status() gives the answer as it came, with
 * "failed" in ['status'] and the error in ['result'].
 */
final class OrderFailedException extends EsimbaException
{
    private const string NO_REASON = 'The server gave no reason. Do not place the order again from code: quote its id to support.';

    public function __construct(
        private readonly string $orderRequestId,
        private readonly ApiResponse $lastResponse,
    ) {
        parent::__construct(sprintf('The order %s failed. %s', $orderRequestId, $this->reason()));
    }

    /**
     * The id the asynchronous order answered with (`request_id`): what support asks for, and what
     * orders()->status() takes. Not the id of an HTTP request, which a ResponseException has.
     */
    public function orderRequestId(): string
    {
        return $this->orderRequestId;
    }

    /** The answer of `GET /request/{requestId}` with the status "failed". */
    public function lastResponse(): ApiResponse
    {
        return $this->lastResponse;
    }

    /**
     * Why the order failed and what to do, in the server's own words for people. The text may
     * change: tell failures apart by errorCode(), not by it.
     */
    public function reason(): string
    {
        $reason = $this->fromResult('reason');

        return $reason ?? self::NO_REASON;
    }

    /** Machine-readable reason, ErrorCode::ORDER_FAILED today; null when the server gave none. */
    public function errorCode(): ?string
    {
        return $this->fromResult('code');
    }

    private function fromResult(string $field): ?string
    {
        $result = $this->lastResponse['result'] ?? null;
        $value = is_array($result) ? ($result[$field] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
