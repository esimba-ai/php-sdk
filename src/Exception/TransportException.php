<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The request did not get an answer: no connection, timeout, broken transfer.
 * Whether the server acted on it is unknown.
 */
final class TransportException extends EsimbaException
{
    public function __construct(string $message, private readonly bool $retryable = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** True for failures that may pass on another try (timeout, no connection), false for the rest (bad certificate). */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
