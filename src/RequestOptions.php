<?php

declare(strict_types=1);

namespace Esimba\Sdk;

use Esimba\Sdk\Exception\InvalidArgumentException;

/**
 * Per-call settings, accepted by every SDK method as the last argument.
 */
final readonly class RequestOptions
{
    private const int CLIENT_REQUEST_ID_MAX_LENGTH = 128;

    /** Seconds: the same limit as the timeout of Config. */
    private const int LONGEST_TIMEOUT = 3600;

    /**
     * @param string|null $idempotencyKey  your own key (a UUID) for an order or a refill; by default the SDK makes one
     * @param string|null $clientRequestId your id of this call, up to 128 printable ASCII characters; the server writes
     *                                     it to its log next to its own request id
     * @param float|null  $timeout         seconds for each try of this call instead of the configured timeout, up to 3600; 90 or
     *                                     more for an order, a refill and addPlan(), which the server may take that
     *                                     long to answer. Not applied by Psr18Transport, whose client has its own timeout
     * @param bool        $fresh           for catalogue calls: read from the server even when the answer is in the
     *                                     cache, and put the new answer there; other calls are never cached
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public ?string $idempotencyKey = null,
        public ?string $clientRequestId = null,
        public ?float $timeout = null,
        public bool $fresh = false,
    ) {
        if ($idempotencyKey !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('idempotencyKey must be a UUID');
        }
        if ($clientRequestId !== null && preg_match('/\A[\x20-\x7E]{1,' . self::CLIENT_REQUEST_ID_MAX_LENGTH . '}\z/', $clientRequestId) !== 1) {
            throw new InvalidArgumentException('clientRequestId must be 1 to ' . self::CLIENT_REQUEST_ID_MAX_LENGTH . ' printable ASCII characters');
        }
        if ($timeout !== null && (! is_finite($timeout) || $timeout <= 0 || $timeout > self::LONGEST_TIMEOUT)) {
            throw new InvalidArgumentException(sprintf('timeout must be a number of seconds greater than zero and not more than %d', self::LONGEST_TIMEOUT));
        }
    }
}
