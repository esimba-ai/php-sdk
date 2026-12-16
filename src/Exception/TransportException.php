<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The request did not get an answer: no connection, timeout, broken transfer.
 * Whether the server acted on it is unknown.
 */
final class TransportException extends EsimbaException
{
    /**
     * @param bool $beforeSending the failure happened before anything was sent (no connection), so the server
     *                            cannot have acted on the request
     */
    public function __construct(
        string $message,
        private readonly bool $retryable = false,
        ?\Throwable $previous = null,
        private readonly bool $beforeSending = false,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * True when the request certainly did not reach the server: an order that failed this way was
     * not placed. False means unknown, not "it was sent".
     */
    public function failedBeforeSending(): bool
    {
        return $this->beforeSending;
    }

    /**
     * True for failures that may pass on another try (timeout, no connection), false for the rest
     * (bad certificate). It says nothing about whether the server acted on the request: an order
     * or a refill may be sent again only when failedBeforeSending() is true as well.
     */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
