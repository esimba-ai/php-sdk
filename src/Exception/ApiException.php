<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

use Esimba\Sdk\ErrorCode;

/**
 * The server answered with a refusal. Subclasses group refusals by what the caller can do about
 * them; a code this SDK version does not know yet arrives as this base class with the code intact.
 * A success that cannot be read is not one of these: see UnexpectedResponseException.
 */
class ApiException extends ResponseException
{
    /**
     * Refusals the server gives before it takes money or touches a line: by the checks in front of
     * every call (keys, the request limit, the Idempotency-Key) and by the first checks of an order
     * or a refill. A code is added here only when the server is known to give it nowhere later.
     * Left out on purpose, among others: bundle_out_of_stock, refill_not_available, line_blocked and
     * sync_order_required, which the server can answer after the account was charged,
     * invalid_parameter, payment_failed and internal_error. idempotency_key_mismatch is left out
     * too, though this call did nothing: it says an earlier call with the same key went through.
     *
     * @var list<string>
     */
    private const array REFUSED_BEFORE_ANYTHING_WAS_DONE = [
        ErrorCode::UNAUTHENTICATED,
        ErrorCode::FORBIDDEN,
        ErrorCode::ACCOUNT_SUSPENDED,
        ErrorCode::RATE_LIMITED,
        ErrorCode::IDEMPOTENCY_KEY_INVALID,
        ErrorCode::NOT_FOUND,
        ErrorCode::METHOD_NOT_ALLOWED,
        ErrorCode::VALIDATION_FAILED,
        ErrorCode::INVALID_COUNTRY_CODE,
        ErrorCode::ASYNC_ORDER_REQUIRED,
        ErrorCode::ORDER_LIMIT_EXCEEDED,
        ErrorCode::BUNDLE_TYPE_NOT_AVAILABLE,
        ErrorCode::BILLING_PROTECTION_EXCEEDED,
        ErrorCode::FIRST_TOP_UP_REQUIRED,
    ];

    /**
     * @param array<array-key, mixed> $details
     */
    final public function __construct(
        string $message,
        private readonly ?string $errorCode,
        int $httpStatus,
        ?string $requestId = null,
        private readonly array $details = [],
        string $rawBody = '',
        private readonly ?float $retryAfter = null,
    ) {
        parent::__construct($message, $httpStatus, $requestId, $rawBody);
    }

    public function certainlyNotPerformed(): bool
    {
        // The list holds for a plain 4xx refusal. A server failure is never certain, whatever code it
        // carries, and neither is a code that comes with a success status.
        $status = $this->httpStatus();
        if ($status < 400 || $status >= 500) {
            return false;
        }
        if ($this->errorCode !== null) {
            return in_array($this->errorCode, self::REFUSED_BEFORE_ANYTHING_WAS_DONE, true);
        }

        // A server that sends no code: only wrong keys and the request limit are told by the status alone.
        return $status === 401 || $status === 429;
    }

    /** Machine-readable reason, one of ErrorCode::*; null when the server gave none. */
    public function errorCode(): ?string
    {
        return $this->errorCode;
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

    /** Seconds the server asked to wait before the next try (Retry-After), if it said so. */
    public function retryAfter(): ?float
    {
        return $this->retryAfter;
    }
}
