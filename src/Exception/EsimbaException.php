<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * A call to the API failed: no answer, a refusal, an order still being processed or given up by
 * the server. A wrong argument or config is not one of these: it is a mistake in the calling
 * code, thrown before anything is sent, and has classes of its own (InvalidArgumentException,
 * ConfigException).
 */
class EsimbaException extends \RuntimeException implements EsimbaThrowable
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
     * True when the server certainly did nothing on this call: no line was ordered or refilled and
     * nothing was charged, so the same call may be made again. False means unknown, not "it was
     * done": look at the account's lines and transactions before making the call again.
     *
     * It is true only for a request that was never sent and for a refusal the server gives before
     * it takes money or touches a line (wrong keys, the request limit). A refusal given later in
     * the order is unknown on purpose: the server can refuse after the account was charged. The
     * code invalid_parameter is among the unknown ones, and so is a key used again with another
     * body: that refusal says an earlier call with the key went through. True says the call may
     * be made again, not that it will then pass.
     *
     * It speaks of this call only. When an earlier try of the same order ended unknown (a
     * timeout, a server failure), true on the repeat does not say that the earlier try did
     * nothing: once a try has ended unknown, look at the lines and transactions whatever the
     * repeats say.
     */
    public function certainlyNotPerformed(): bool
    {
        return false;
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
