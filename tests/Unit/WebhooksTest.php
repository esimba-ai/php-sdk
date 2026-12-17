<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\EsimbaThrowable;
use Esimba\Sdk\Exception\WebhookVerificationException;
use Esimba\Sdk\Webhook\EventType;
use Esimba\Sdk\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhooksTest extends TestCase
{
    private const string SECRET = 'whk_5f0c2b0e1d1c4f6e9a57';

    private const string NOW = '2026-11-19T10:00:00.000000Z';

    /** A moment so many seconds before now (after it, when negative), written the way the server writes time. */
    private static function ago(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s', time() - $seconds) . '.000000Z';
    }

    /** The signature made the way the server makes it. */
    private static function sign(string $body, string $secret = self::SECRET): string
    {
        return base64_encode(hash_hmac('sha256', $body, $secret, true));
    }

    /**
     * A body the way the server builds it: id, event, timestamp, data, with Unicode and slashes left as they are.
     *
     * @param array<string, mixed> $data
     */
    private static function wrapped(string $event, array $data, string $timestamp = self::NOW, ?string $id = '9b2f0c2e-6f0d-4c4e-9a57-0d2f5a3f8b11'): string
    {
        $body = ($id === null ? [] : ['id' => $id]) + ['event' => $event, 'timestamp' => $timestamp, 'data' => $data];

        return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function testASignedEventIsReadIntoItsParts(): void
    {
        $body = self::wrapped(EventType::SIMCARD_USAGE_LOW_DATA, ['iccid' => '89852000000000000002', 'remaining_usage_kb' => 51200, 'notes' => 'Μασσαλία / ξενοδοχείο']);

        $event = Webhooks::verify($body, self::sign($body), self::SECRET, null);

        self::assertSame('9b2f0c2e-6f0d-4c4e-9a57-0d2f5a3f8b11', $event->id);
        self::assertSame(EventType::SIMCARD_USAGE_LOW_DATA, $event->type);
        self::assertSame('2026-11-19 10:00:00', $event->timestamp->format('Y-m-d H:i:s'));
        self::assertSame('89852000000000000002', $event->data['iccid']);
        self::assertSame('Μασσαλία / ξενοδοχείο', $event->data['notes']);
        self::assertSame(json_decode($body, true), $event->toArray());
    }

    public function testTheHeaderNameIsTheOneTheServerSends(): void
    {
        self::assertSame('X-Keepgo-Signature', Webhooks::SIGNATURE_HEADER);
        self::assertSame(3600, Webhooks::DEFAULT_TOLERANCE);
    }

    public function testSpacesAroundTheHeaderValueDoNotMatter(): void
    {
        $body = self::wrapped(EventType::BUNDLE_ADDED, ['bundle' => ['id' => 42]]);

        $event = Webhooks::verify($body, '  ' . self::sign($body) . "\r\n", self::SECRET, null);

        self::assertSame(EventType::BUNDLE_ADDED, $event->type);
    }

    /**
     * @return iterable<string, array{string, string|null, string, string}>
     */
    public static function untrusted(): iterable
    {
        $body = self::wrapped(EventType::SIMCARD_STATUS_CHANGED, ['iccid' => '1', 'status' => 'Activated']);
        $signature = self::sign($body);

        yield 'no signature header' => [$body, null, 'no signature', WebhookVerificationException::NO_SIGNATURE];
        yield 'empty signature' => [$body, '   ', 'no signature', WebhookVerificationException::NO_SIGNATURE];
        yield 'signature of another key' => [$body, self::sign($body, 'another-key'), 'does not fit', WebhookVerificationException::SIGNATURE_MISMATCH];
        yield 'body changed after signing' => [str_replace('Activated', 'Deactivated', $body), $signature, 'does not fit', WebhookVerificationException::SIGNATURE_MISMATCH];
        yield 'body encoded again' => [(string) json_encode(json_decode($body, true), JSON_PRETTY_PRINT), $signature, 'does not fit', WebhookVerificationException::SIGNATURE_MISMATCH];
        yield 'signature in hex instead of base64' => [$body, hash_hmac('sha256', $body, self::SECRET), 'does not fit', WebhookVerificationException::SIGNATURE_MISMATCH];
        yield 'signature cut short' => [$body, substr($signature, 0, 20), 'does not fit', WebhookVerificationException::SIGNATURE_MISMATCH];
        yield 'signed, but not JSON' => ['not json', self::sign('not json'), 'not a JSON object', WebhookVerificationException::UNREADABLE_BODY];
        yield 'signed, but a list' => ['[1,2]', self::sign('[1,2]'), 'not a JSON object', WebhookVerificationException::UNREADABLE_BODY];
        yield 'signed, but without a timestamp' => ['{"event":"bundle.added","data":{}}', self::sign('{"event":"bundle.added","data":{}}'), 'no timestamp', WebhookVerificationException::UNREADABLE_BODY];
        yield 'signed, but the timestamp is not a time' => ['{"event":"bundle.added","timestamp":"soon"}', self::sign('{"event":"bundle.added","timestamp":"soon"}'), 'cannot be read', WebhookVerificationException::UNREADABLE_BODY];
        yield 'signed, but no event is named' => ['{"timestamp":"' . self::NOW . '","data":{}}', self::sign('{"timestamp":"' . self::NOW . '","data":{}}'), 'which event', WebhookVerificationException::UNREADABLE_BODY];
        yield 'signed, but an empty object' => ['{}', self::sign('{}'), 'not a JSON object', WebhookVerificationException::UNREADABLE_BODY];
        yield 'signed, but the timestamp is a number' => ['{"event":"bundle.added","timestamp":1794650400}', self::sign('{"event":"bundle.added","timestamp":1794650400}'), 'no timestamp', WebhookVerificationException::UNREADABLE_BODY];
        yield 'signed, an event of the payment provider without its type' => [
            '{"object":"event","timestamp":"' . self::NOW . '"}', self::sign('{"object":"event","timestamp":"' . self::NOW . '"}'), 'which event', WebhookVerificationException::UNREADABLE_BODY,
        ];
    }

    #[DataProvider('untrusted')]
    public function testAWebhookThatMustNotBeTrustedIsRefused(string $body, ?string $signature, string $because, string $reason): void
    {
        try {
            Webhooks::verify($body, $signature, self::SECRET, null);
            self::fail('Expected a WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            self::assertStringContainsString($because, $e->getMessage());
            self::assertSame($reason, $e->reason());
            // Only a missing or a wrong signature says the request is not the server's.
            self::assertSame(! in_array($reason, [WebhookVerificationException::NO_SIGNATURE, WebhookVerificationException::SIGNATURE_MISMATCH], true), $e->cameFromTheServer());
            // Not a call to the API that failed, yet still the SDK's own.
            self::assertInstanceOf(EsimbaThrowable::class, $e);
            self::assertNotContains(EsimbaException::class, class_parents($e));
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    public function testAnEventOlderThanAllowedIsRefusedAndARetriedDeliveryIsNot(): void
    {
        // A delivery tried again a quarter of an hour later carries the body of the first try, its time included.
        $retried = self::wrapped(EventType::BUNDLE_REMOVED, [], self::ago(930));
        self::assertSame(EventType::BUNDLE_REMOVED, Webhooks::verify($retried, self::sign($retried), self::SECRET)->type);

        $nearTheLimit = self::wrapped(EventType::BUNDLE_REMOVED, [], self::ago(3590));
        Webhooks::verify($nearTheLimit, self::sign($nearTheLimit), self::SECRET);

        $old = self::wrapped(EventType::BUNDLE_REMOVED, [], self::ago(3610));
        try {
            Webhooks::verify($old, self::sign($old), self::SECRET);
            self::fail('Expected a WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            self::assertMatchesRegularExpression('/36\d\d seconds old, more than the 3600 allowed/', $e->getMessage());
            self::assertSame(WebhookVerificationException::TOO_OLD, $e->reason());
            self::assertTrue($e->cameFromTheServer());
        }
    }

    public function testTheLimitOfAgeCanBeChangedOrSwitchedOff(): void
    {
        $body = self::wrapped(EventType::BUNDLE_ADDED, [], self::ago(450));
        $signature = self::sign($body);

        Webhooks::verify($body, $signature, self::SECRET, 600);

        try {
            Webhooks::verify($body, $signature, self::SECRET, 300);
            self::fail('Expected a WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            self::assertStringContainsString('more than the 300 allowed', $e->getMessage());
        }

        $ancient = self::wrapped(EventType::BUNDLE_ADDED, [], '2020-01-01T00:00:00.000000Z');
        self::assertSame('2020', Webhooks::verify($ancient, self::sign($ancient), self::SECRET, null)->timestamp->format('Y'));
    }

    public function testAnEventDatedFarAheadIsRefusedAndASmallClockDifferenceIsNot(): void
    {
        $slightlyAhead = self::wrapped(EventType::BUNDLE_ADDED, [], self::ago(-20));
        Webhooks::verify($slightlyAhead, self::sign($slightlyAhead), self::SECRET, 300);

        $farAhead = self::wrapped(EventType::BUNDLE_ADDED, [], self::ago(-7200));
        try {
            Webhooks::verify($farAhead, self::sign($farAhead), self::SECRET, 300);
            self::fail('Expected a WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            self::assertStringContainsString('ahead', $e->getMessage());
            self::assertSame(WebhookVerificationException::DATED_AHEAD, $e->reason());
        }
    }

    public function testWhileTheKeyIsBeingChangedAWebhookSignedWithEitherKeyIsAccepted(): void
    {
        $body = self::wrapped(EventType::BUNDLE_ADDED, ['id' => 42]);
        $keys = ['whk_the_new_key', self::SECRET];

        foreach ($keys as $signedWith) {
            self::assertSame(EventType::BUNDLE_ADDED, Webhooks::verify($body, self::sign($body, $signedWith), $keys, null)->type);
        }

        try {
            Webhooks::verify($body, self::sign($body, 'whk_a_key_of_someone_else'), $keys, null);
            self::fail('Expected a WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            self::assertSame(WebhookVerificationException::SIGNATURE_MISMATCH, $e->reason());
        }
    }

    public function testThePaymentEventComesWithoutTheWrapper(): void
    {
        // The payment provider's own event passed on as is, with the server's timestamp added.
        $body = (string) json_encode([
            'id'        => 'evt_3RYMObfjeuFDa8hPbgP8tH3v',
            'object'    => 'event',
            'type'      => 'payment_intent.succeeded',
            'data'      => ['object' => ['id' => 'pi_3RYMObDa8hbgPf3kf7d827sF', 'amount' => 201]],
            'timestamp' => self::NOW,
        ]);

        $event = Webhooks::verify($body, self::sign($body), self::SECRET, null);

        self::assertSame(EventType::STRIPE_PAYMENT_INTENT_SUCCEEDED, $event->type);
        self::assertSame('evt_3RYMObfjeuFDa8hPbgP8tH3v', $event->id);
        self::assertIsArray($event->data['object']);
        self::assertSame(201, $event->data['object']['amount']);
        self::assertSame('payment_intent.succeeded', $event->toArray()['type']);
    }

    public function testBothSpellingsOfThePaymentEventAreOneType(): void
    {
        foreach (['stripe.paymentIntend.succeeded', 'stripe.paymentIntent.succeeded'] as $spelling) {
            $body = self::wrapped($spelling, ['id' => 'pi_1']);

            self::assertSame(EventType::STRIPE_PAYMENT_INTENT_SUCCEEDED, Webhooks::verify($body, self::sign($body), self::SECRET, null)->type);
        }
    }

    public function testAKindOfEventTheSdkDoesNotKnowComesAsItIsNamed(): void
    {
        $body = self::wrapped('simcard.roaming.started', ['iccid' => '1'], id: null);

        $event = Webhooks::verify($body, self::sign($body), self::SECRET, null);

        self::assertSame('simcard.roaming.started', $event->type);
        self::assertNotContains('simcard.roaming.started', EventType::all());
        self::assertNull($event->id);
    }

    public function testTheNamesOfTheKindsAreTheOnesTheServerUsedWhenThisWasWritten(): void
    {
        self::assertSame(
            [
                'simcard.usage.changed', 'simcard.usage.low_data', 'simcard.status.changed', 'bundle.added', 'bundle.removed',
                'stripe.paymentIntend.succeeded',
                'partner_payment.paid', 'partner_payment.failed', 'partner_payment.expired', 'partner_payment.refunded',
                'partner_payment.partially_refunded', 'partner_payment.disputed',
            ],
            EventType::all(),
        );
    }

    public function testANumberTooBigForAnIntegerStaysExact(): void
    {
        $body = '{"id":"e1","event":"simcard.usage.changed","timestamp":"' . self::NOW . '","data":{"iccid":89852000000000000002}}';

        self::assertSame('89852000000000000002', Webhooks::verify($body, self::sign($body), self::SECRET, null)->data['iccid']);
    }

    public function testSpacesAndLineBreaksAroundAKeyDoNotMatter(): void
    {
        $body = self::wrapped(EventType::BUNDLE_ADDED, []);
        $signature = self::sign($body);

        // A key read from a file ends with a line break; one copied into a setting may carry spaces.
        self::assertSame(EventType::BUNDLE_ADDED, Webhooks::verify($body, $signature, self::SECRET . "\n", null)->type);
        self::assertSame(EventType::BUNDLE_ADDED, Webhooks::verify($body, $signature, ['other-key', "  " . self::SECRET . "\r\n"], null)->type);
    }

    public function testAKeyIsNotChangedInsideItself(): void
    {
        $body = self::wrapped(EventType::BUNDLE_ADDED, []);

        // Only the edges are dropped: a space inside is a part of the key.
        self::assertSame(EventType::BUNDLE_ADDED, Webhooks::verify($body, self::sign($body, 'two words'), ' two words ', null)->type);

        // Signed with the key that has no space: a check that dropped the space inside would accept it.
        $this->expectException(WebhookVerificationException::class);
        Webhooks::verify($body, self::sign($body, 'twowords'), 'two words', null);
    }

    public function testARefusalOfAKeySaysWhichOfSeveralItIs(): void
    {
        foreach ([
            ['The webhook key ', ''],
            ['The webhook key ', ["key\xC2\xA0"]],
            ['Webhook key 2 of 2 ', [self::SECRET, ' ']],
            ['Webhook key 1 of 2 ', ["\xEF\xBB\xBFnew", self::SECRET]],
        ] as [$start, $keys]) {
            try {
                Webhooks::verify('{}', 'any', $keys);
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringStartsWith($start, $e->getMessage());
                self::assertStringNotContainsString(self::SECRET, $e->getMessage());
            }
        }
    }

    public function testAKeyThatCannotBeUsedOrAWrongToleranceIsTheCallersMistake(): void
    {
        $body = self::wrapped(EventType::BUNDLE_ADDED, []);

        foreach ([
            static fn (): mixed => Webhooks::verify($body, self::sign($body, ''), ''),
            static fn (): mixed => Webhooks::verify($body, self::sign($body), []),
            // One empty key among the good ones would accept a signature anyone can make.
            static fn (): mixed => Webhooks::verify($body, self::sign($body, ''), [self::SECRET, '']),
            // A key of spaces only is no better: a setting that was never filled in.
            static fn (): mixed => Webhooks::verify($body, self::sign($body, ' '), ' '),
            // A character that cannot be seen came with the key: no signature of the server's would fit.
            static fn (): mixed => Webhooks::verify($body, self::sign($body, "\xEF\xBB\xBF" . self::SECRET), "\xEF\xBB\xBF" . self::SECRET),
            static fn (): mixed => Webhooks::verify($body, self::sign($body), [self::SECRET, 'old-key' . "\xC2\xA0"]),
            static fn (): mixed => Webhooks::verify($body, self::sign($body, "key\0"), "key\0"),
            static fn (): mixed => Webhooks::verify($body, self::sign($body, " \t\n"), [self::SECRET, " \t\n"]),
            static fn (): mixed => Webhooks::verify($body, self::sign($body), [self::SECRET, 17]),
            static fn (): mixed => Webhooks::verify($body, self::sign($body), self::SECRET, 0),
            static fn (): mixed => Webhooks::verify($body, self::sign($body), self::SECRET, -5),
        ] as $call) {
            try {
                $call();
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString(self::SECRET, $e->getMessage());
            }
        }
    }

    public function testTheSecretStaysOutOfTheStackTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            Webhooks::verify('{}', 'wrong', self::SECRET);
            self::fail('Expected a WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            self::assertStringNotContainsString(self::SECRET, self::argumentsInTheTrace($e));
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testAGoodKeyStaysOutOfTheStackTraceWhenTheOneBesideItIsBlank(): void
    {
        // While a key is being changed both are given; an old one that is not set must not put the
        // new one into the trace of the refusal.
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            // An old key that is blank, and one with a character that cannot be seen.
            foreach ([' ', "old\xC2\xA0"] as $oldKey) {
                try {
                    Webhooks::verify('{}', 'any', [self::SECRET, $oldKey]);
                    self::fail('Expected an InvalidArgumentException');
                } catch (InvalidArgumentException $e) {
                    // The marker shows that arguments were kept in the trace at all.
                    self::assertStringContainsString('SensitiveParameterValue', self::argumentsInTheTrace($e));
                    self::assertStringNotContainsString(self::SECRET, self::argumentsInTheTrace($e));
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    /** Every argument of every frame of the trace, as text: objects by their class only. */
    private static function argumentsInTheTrace(\Throwable $e): string
    {
        return var_export(array_map(
            static fn (array $frame): array => array_map(static fn (mixed $a): mixed => is_object($a) ? $a::class : $a, $frame['args'] ?? []),
            $e->getTrace(),
        ), true);
    }

    public function testASignatureMadeByTheServersOwnSignerIsAccepted(): void
    {
        // Not made by this test's sign(): the value comes from the server's signer run on this body and
        // key, so a mistake shared by the SDK and the test's helper would show here.
        $body = '{"id":"9b2f0c2e-6f0d-4c4e-9a57-0d2f5a3f8b11","event":"bundle.added","timestamp":"2026-11-19T10:00:00.000000Z","data":{"id":42}}';

        $event = Webhooks::verify($body, 'tEA34TdfcI4vOzbDuhUIHb3os7n7J1UFg/kYZDZJ9Uc=', 'whk_5f0c2b0e1d1c4f6e9a57', null);

        self::assertSame(EventType::BUNDLE_ADDED, $event->type);
        self::assertSame(['id' => 42], $event->data);
    }

    public function testAnotherEventOfThePaymentProviderIsNotTakenForAPaymentThatWentThrough(): void
    {
        $body = (string) json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'payment_intent.payment_failed', 'data' => ['object' => ['id' => 'pi_1']], 'timestamp' => self::NOW]);

        $event = Webhooks::verify($body, self::sign($body), self::SECRET, null);

        self::assertNotSame(EventType::STRIPE_PAYMENT_INTENT_SUCCEEDED, $event->type);
        self::assertSame('stripe.payment_intent.payment_failed', $event->type);
    }

    public function testATimeWrittenWithoutAZoneIsReadAsUtcWhateverTheZoneOfThisMachine(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Bangkok');
        try {
            // A minute ago by UTC. Read as Bangkok's time it would be seven hours ahead and refused.
            $written = gmdate('Y-m-d H:i:s', time() - 60);
            $body = self::wrapped(EventType::BUNDLE_ADDED, [], $written);

            $event = Webhooks::verify($body, self::sign($body), self::SECRET, 300);

            self::assertSame(str_replace(' ', 'T', $written) . '+00:00', $event->timestamp->format('c'));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testFieldsOfAnUnexpectedShapeDoNotBreakTheEvent(): void
    {
        $body = '{"id":17,"event":"bundle.added","timestamp":"' . self::NOW . '","data":"none"}';

        $event = Webhooks::verify($body, self::sign($body), self::SECRET, null);

        self::assertNull($event->id);
        self::assertSame([], $event->data);
        self::assertSame('none', $event->toArray()['data']);
    }

    public function testTheBodyStaysOutOfTheStackTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            Webhooks::verify('{"data":{"user_email":"someone@example.com"}}', 'wrong', self::SECRET);
            self::fail('Expected a WebhookVerificationException');
        } catch (WebhookVerificationException $e) {
            self::assertStringNotContainsString('someone@example.com', var_export(array_map(
                static fn (array $frame): array => array_map(static fn (mixed $a): mixed => is_object($a) ? $a::class : $a, $frame['args'] ?? []),
                $e->getTrace(),
            ), true));
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }
}
