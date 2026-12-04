<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The request did not get an answer: no connection, timeout, broken transfer.
 *
 * It is made in one of two ways, by what is known about the request. A Transport of your own
 * makes it the same way: neverSent() only when nothing can have left this machine, noAnswer() for
 * everything else. An exception of another kind thrown by a Transport is taken for noAnswer().
 *
 * The cause given to either of them is kept as text (TransportCause): what an HTTP client throws
 * holds the request it failed on, with the API keys in its headers, and would be printed with the
 * failure. Only another TransportException stays as it is, since its own cause is text already.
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
    public static function neverSent(string $message, bool $retryable = true, #[\SensitiveParameter] ?\Throwable $previous = null): self
    {
        return new self($message, $retryable, true, self::kept($previous));
    }

    /**
     * The request was sent, or may have been, and no answer came (a timeout, a broken transfer, a
     * bad certificate). Whether the server acted on it is unknown: certainlyNotPerformed() is false.
     *
     * @param bool $retryable another try may pass (a timeout); false for the rest (a bad certificate)
     */
    public static function noAnswer(string $message, bool $retryable = false, #[\SensitiveParameter] ?\Throwable $previous = null): self
    {
        return new self($message, $retryable, false, self::kept($previous));
    }

    /**
     * What stays as the previous exception. Only the two classes whose own cause is text already
     * stay as they are; anything else becomes text, an exception of another class of the SDK
     * included: it may have what an HTTP client threw further down its chain.
     * The cause is a sensitive parameter here and in the two calls above because those calls are
     * in the stack trace of the exception they make.
     */
    private static function kept(#[\SensitiveParameter] ?\Throwable $previous): ?\Throwable
    {
        return $previous === null || $previous instanceof self || $previous instanceof TransportCause
            ? $previous
            : TransportCause::of($previous);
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
