<?php

declare(strict_types=1);

namespace Esimba\Sdk\Webhook;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\WebhookVerificationException;

/**
 * Checks a webhook your server has received. Needs no Esimba object and no API keys, only the
 * webhook key of the account:
 *
 *     $event = Webhooks::verify(
 *         file_get_contents('php://input'),
 *         $_SERVER['HTTP_X_KEEPGO_SIGNATURE'] ?? null,
 *         $webhookKey,
 *     );
 *
 * Pass the body exactly as it came: the signature is made over its bytes, and a body that was
 * decoded and encoded again no longer fits it.
 *
 * While the webhook key is being changed, give both keys, `[$newKey, $oldKey]`: a webhook signed
 * with either is accepted, and none is lost between the server starting to sign with the new key
 * and your settings catching up.
 */
final class Webhooks
{
    /** The request header the signature comes in. */
    public const string SIGNATURE_HEADER = 'X-Keepgo-Signature';

    /**
     * How old an event may be, in seconds. A delivery that failed may be sent again with the body
     * of the first try, its time included, and the last try may come more than an hour after the
     * event: the limit leaves room for that.
     */
    public const int DEFAULT_TOLERANCE = 7200;

    /** What the server would call the payment event if it spelled it the usual way. */
    private const string STRIPE_PAYMENT_USUAL_SPELLING = 'stripe.paymentIntent.succeeded';

    /** The payment provider's own name of the one event that is passed on without a wrapper. */
    private const string STRIPE_PAYMENT_SUCCEEDED = 'payment_intent.succeeded';

    private function __construct()
    {
    }

    /**
     * @param string              $rawBody   the request body, byte for byte
     * @param string|null         $signature the value of the X-Keepgo-Signature header; null when there is none
     * @param string|array<array-key, mixed> $keys the webhook key of the account, or a list of keys any of which may have
     *                                       signed the webhook; every key a string of printable ASCII that is
     *                                       not empty or blank. Spaces and line breaks around a key are dropped
     * @param int|null            $tolerance seconds an event may be old (or ahead of your clock); null to accept
     *                                       an event of any age. A captured webhook can be sent to you again
     *                                       within this time, so drop the event ids you have already handled
     *
     * @throws WebhookVerificationException when the webhook must not be trusted; its reason() says why
     * @throws InvalidArgumentException     when a key is empty, blank or not printable ASCII, or the tolerance is not a positive number
     */
    public static function verify(
        #[\SensitiveParameter] string $rawBody,
        ?string $signature,
        #[\SensitiveParameter] string|array $keys,
        ?int $tolerance = self::DEFAULT_TOLERANCE,
    ): WebhookEvent {
        $keys = self::keys($keys);
        if ($tolerance !== null && $tolerance < 1) {
            throw new InvalidArgumentException('tolerance must be 1 second or more, or null for no limit');
        }

        $signature = $signature === null ? '' : trim($signature);
        if ($signature === '') {
            throw new WebhookVerificationException('The webhook has no signature', WebhookVerificationException::NO_SIGNATURE);
        }
        $fits = false;
        foreach ($keys as $key) {
            // Every key is tried, also after one has fitted: how long the check takes does not tell which.
            $fits = hash_equals(base64_encode(hash_hmac('sha256', $rawBody, $key, true)), $signature) || $fits;
        }
        if (! $fits) {
            throw new WebhookVerificationException('The webhook signature does not fit its body', WebhookVerificationException::SIGNATURE_MISMATCH);
        }

        // Signed, so it is the server's own; from here on a failure means a body this SDK cannot read.
        $body = json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING);
        if (! is_array($body) || $body === [] || array_is_list($body)) {
            throw self::unreadable('The webhook body is not a JSON object with fields');
        }

        $timestamp = self::timestamp($body);
        if ($tolerance !== null) {
            $age = time() - $timestamp->getTimestamp();
            if ($age > $tolerance) {
                throw new WebhookVerificationException(
                    sprintf('The webhook event is %d seconds old, more than the %d allowed', $age, $tolerance),
                    WebhookVerificationException::TOO_OLD,
                );
            }
            if ($age < -$tolerance) {
                throw new WebhookVerificationException(
                    sprintf('The webhook event is dated %d seconds ahead, more than the %d allowed', -$age, $tolerance),
                    WebhookVerificationException::DATED_AHEAD,
                );
            }
        }

        $id = $body['id'] ?? null;
        $data = $body['data'] ?? null;

        return new WebhookEvent(
            is_string($id) && $id !== '' ? $id : null,
            self::type($body),
            $timestamp,
            is_array($data) ? $data : [],
            $body,
        );
    }

    /**
     * The keys to try, each without the spaces and line breaks around it.
     *
     * @param string|array<array-key, mixed> $keys
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws InvalidArgumentException when there is no key, or one of them is empty, blank or not printable ASCII
     */
    private static function keys(#[\SensitiveParameter] string|array $keys): array
    {
        $keys = is_array($keys) ? $keys : [$keys];
        if ($keys === []) {
            throw new InvalidArgumentException('Give at least one webhook key');
        }

        $checked = [];
        $position = 0;
        foreach ($keys as $key) {
            // Which key of several is wrong is no secret, and saves looking through all of them.
            $which = count($keys) === 1 ? 'The webhook key' : sprintf('Webhook key %d of %d', ++$position, count($keys));
            // The server's key is letters and digits only. A space or a line break around it is what a
            // key read from a file or copied into a setting comes with, never a part of the key: left
            // in, it would make every webhook of the server's own look like someone else's.
            $key = is_string($key) ? trim($key, " \t\r\n") : '';
            if ($key === '') {
                // An empty key would "verify" a signature anyone can make: what a setting that was
                // never filled in often turns out to be.
                throw new InvalidArgumentException($which . ' must be a string that is not empty or blank');
            }
            if (preg_match('/[^\x20-\x7E]/', $key) === 1) {
                // A character that cannot be seen, come with the key from a file or a page: with it
                // no signature would ever fit, and that would look like someone else calling.
                throw new InvalidArgumentException($which . ' must consist of printable ASCII characters: look for a line break inside, or for a character that cannot be seen and came with the key from a file or a page');
            }
            $checked[] = $key;
        }

        return $checked;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function timestamp(array $body): \DateTimeImmutable
    {
        $value = $body['timestamp'] ?? null;
        if (! is_string($value) || $value === '') {
            throw self::unreadable('The webhook body has no timestamp');
        }

        try {
            // The server writes the time with its zone; one written without is read as UTC, not as this machine's zone.
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw self::unreadable('The webhook timestamp cannot be read');
        }
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function type(array $body): string
    {
        $event = $body['event'] ?? null;
        if (is_string($event) && $event !== '') {
            return $event === self::STRIPE_PAYMENT_USUAL_SPELLING ? EventType::STRIPE_PAYMENT_INTENT_SUCCEEDED : $event;
        }

        // The payment event is passed on as the payment provider made it, without the wrapper the
        // others have. Its own type is read too: should the server ever pass on another of the
        // provider's events this way, it must not be taken for a payment that went through.
        $providerType = $body['type'] ?? null;
        if (($body['object'] ?? null) === 'event' && is_string($providerType) && $providerType !== '') {
            return $providerType === self::STRIPE_PAYMENT_SUCCEEDED ? EventType::STRIPE_PAYMENT_INTENT_SUCCEEDED : 'stripe.' . $providerType;
        }

        throw self::unreadable('The webhook body does not say which event it is');
    }

    private static function unreadable(string $message): WebhookVerificationException
    {
        return new WebhookVerificationException($message, WebhookVerificationException::UNREADABLE_BODY);
    }
}
