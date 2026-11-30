<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

/**
 * How far a failed request may be sent again.
 *
 * @internal
 */
enum Repeat
{
    /**
     * A write: a block, a note, and above all an order or a refill. Sent again only when the first
     * try is known not to have started: no connection, or the request limit turned it away (429).
     *
     * An Idempotency-Key does not widen this. The server remembers the answer under the key only
     * once the first run has finished well, and guards a running one for a limited time, so after
     * a timeout or a server failure a repeat may be carried out next to the first try. A conflict
     * over the key (409) is not waited out either: it goes to the caller.
     */
    case IfNotStarted;

    /** A read: sent again after any failure that may pass. */
    case Always;
}
