<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The server answered with a refusal. Subclasses group refusals by what the caller can do about
 * them; a code this SDK version does not know yet arrives as this base class with the code intact.
 */
class ApiException extends EsimbaException
{
    /**
     * @param array<array-key, mixed> $details
     */
    final public function __construct(
        string $message,
        private readonly ?string $errorCode,
        private readonly int $httpStatus,
        private readonly ?string $requestId = null,
        private readonly array $details = [],
        private readonly string $rawBody = '',
        private readonly ?float $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** Machine-readable reason, one of ErrorCode::*; null when the server gave none. */
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /** The server's id of this request: quote it to support. */
    public function requestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * Field-level validation messages when the server sent them, otherwise empty.
     *
     * @return array<array-key, mixed>
     */
    public function details(): array
    {
        return $this->details;
    }

    /** The response body exactly as received. */
    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /** Seconds the server asked to wait before the next try (Retry-After), if it said so. */
    public function retryAfter(): ?float
    {
        return $this->retryAfter;
    }
}
