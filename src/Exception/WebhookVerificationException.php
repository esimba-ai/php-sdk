<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * A received webhook was not accepted. Answer the sender with an error status and do not act on
 * the body.
 *
 * reason() tells the two kinds of refusal apart. NO_SIGNATURE and SIGNATURE_MISMATCH mean the
 * request did not come from the server, or its body was changed on the way: worth an alarm. The
 * others come after the signature was found right: the event is the server's own but too old, or
 * shaped in a way this SDK cannot read.
 */
final class WebhookVerificationException extends \RuntimeException implements EsimbaThrowable
{
    public const string NO_SIGNATURE = 'no_signature';
    public const string SIGNATURE_MISMATCH = 'signature_mismatch';
    public const string UNREADABLE_BODY = 'unreadable_body';
    public const string TOO_OLD = 'too_old';
    public const string DATED_AHEAD = 'dated_ahead';

    public function __construct(string $message, private readonly string $reason)
    {
        parent::__construct($message);
    }

    /** One of the constants of this class. */
    public function reason(): string
    {
        return $this->reason;
    }

    /** True when the signature was right and the refusal is about the event itself. */
    public function cameFromTheServer(): bool
    {
        return ! in_array($this->reason, [self::NO_SIGNATURE, self::SIGNATURE_MISMATCH], true);
    }
}
