<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The request did not get an answer: no connection, timeout, broken transfer.
 *
 * It is made in one of two ways, by what is known about the request. A Transport of your own
 * makes it the same way: neverSent() only when nothing can have left this machine, noAnswer() for
 * everything else. An exception of another kind thrown by a Transport is taken for noAnswer().
 */
final class TransportException extends EsimbaException
{
    private function __construct(
        string $message,
        private readonly bool $retryable,
        private readonly bool $neverSent,
        ?\Throwable $previous,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The failure happened before anything was sent (the name did not resolve, the connection was
     * refused), so the server cannot have acted on the request: certainlyNotPerformed() is true.
     *
     * @param bool $retryable another try may pass; false for a failure that would repeat itself
     */
    public static function neverSent(string $message, bool $retryable = true, ?\Throwable $previous = null): self
    {
        return new self($message, $retryable, true, $previous);
    }

    /**
     * The request was sent, or may have been, and no answer came (a timeout, a broken transfer, a
     * bad certificate). Whether the server acted on it is unknown: certainlyNotPerformed() is false.
     *
     * @param bool $retryable another try may pass (a timeout); false for the rest (a bad certificate)
     */
    public static function noAnswer(string $message, bool $retryable = false, ?\Throwable $previous = null): self
    {
        return new self($message, $retryable, false, $previous);
    }

    public function certainlyNotPerformed(): bool
    {
        return $this->neverSent;
    }

    /**
     * True for failures that may pass on another try (timeout, no connection), false for the rest
     * (bad certificate). It says nothing about whether the server acted on the request: an order
     * or a refill may be sent again only when certainlyNotPerformed() is true as well.
     */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
