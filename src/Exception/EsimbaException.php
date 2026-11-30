<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * Root of everything the SDK throws: catching it catches every failure of a call.
 */
class EsimbaException extends \RuntimeException
{
    private ?string $idempotencyKey = null;

    /**
     * The Idempotency-Key the failed call was sent with, whether you gave it or the SDK made it;
     * null for calls that carry none. Keep it to repeat the same order later (see OrdersService)
     * or to quote to support. It is not a secret.
     */
    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    /**
     * @internal set by the SDK when the call fails
     */
    public function withIdempotencyKey(?string $idempotencyKey): static
    {
        $this->idempotencyKey = $idempotencyKey;

        return $this;
    }
}
