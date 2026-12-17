<?php

declare(strict_types=1);

namespace Esimba\Sdk\Webhook;

/**
 * The kinds of events a webhook brings, as WebhookEvent::$type names them. Strings, not an enum:
 * a kind the server adds later arrives as its own string and breaks nothing.
 */
final class EventType
{
    public const string SIMCARD_USAGE_CHANGED = 'simcard.usage.changed';
    public const string SIMCARD_USAGE_LOW_DATA = 'simcard.usage.low_data';
    public const string SIMCARD_STATUS_CHANGED = 'simcard.status.changed';
    public const string BUNDLE_ADDED = 'bundle.added';
    public const string BUNDLE_REMOVED = 'bundle.removed';

    /** The spelling is the server's. */
    public const string STRIPE_PAYMENT_INTENT_SUCCEEDED = 'stripe.paymentIntend.succeeded';

    public const string PARTNER_PAYMENT_PAID = 'partner_payment.paid';
    public const string PARTNER_PAYMENT_FAILED = 'partner_payment.failed';
    public const string PARTNER_PAYMENT_EXPIRED = 'partner_payment.expired';
    public const string PARTNER_PAYMENT_REFUNDED = 'partner_payment.refunded';
    public const string PARTNER_PAYMENT_PARTIALLY_REFUNDED = 'partner_payment.partially_refunded';
    public const string PARTNER_PAYMENT_DISPUTED = 'partner_payment.disputed';

    private function __construct()
    {
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        /** @var list<string> $values */
        $values = array_values((new \ReflectionClass(self::class))->getConstants());

        return $values;
    }
}
