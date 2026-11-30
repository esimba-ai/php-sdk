<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The server answered, and the answer is not a result the call can return: a refusal
 * (ApiException) or a success that cannot be read (UnexpectedResponseException).
 */
abstract class ResponseException extends EsimbaException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus,
        private readonly ?string $requestId = null,
        private readonly string $rawBody = '',
    ) {
        parent::__construct($message);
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
     * The response body as received. For a list that came without its page of records it is the
     * answer encoded again, not byte for byte.
     */
    public function rawBody(): string
    {
        return $this->rawBody;
    }
}
