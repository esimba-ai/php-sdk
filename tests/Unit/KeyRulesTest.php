<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ConfigException;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Webhook\EventType;
use Esimba\Sdk\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One rule for the three keys of an account: the API key, the access token and a webhook key. It is
 * written in Config and in Webhooks, and the README promises it is the same in both, so the same
 * keys are given to both here.
 */
final class KeyRulesTest extends TestCase
{
    private const string BODY = '{"id":"9b2f0c2e-6f0d-4c4e-9a57-0d2f5a3f8b11","event":"bundle.added","timestamp":"2026-11-19T10:00:00.000000Z","data":{"id":42}}';

    /** @return iterable<string, array{string}> */
    public static function keysThatCannotBeUsed(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'line breaks only' => ["\r\n"];
        yield 'line break inside' => ["ab\ncd"];
        yield 'tab inside' => ["ab\tcd"];
        yield 'null byte at the end' => ["key\0"];
        yield 'vertical tab at the end' => ["key\x0B"];
        yield 'delete character' => ["key\x7F"];
        yield 'byte order mark in front' => ["\xEF\xBB\xBFkey"];
        yield 'no-break space at the end' => ["key\xC2\xA0"];
        yield 'no-break space only' => ["\xC2\xA0"];
        yield 'zero-width space inside' => ["ke\xE2\x80\x8By"];
        yield 'letters that are not latin' => ['κλειδί'];
    }

    #[DataProvider('keysThatCannotBeUsed')]
    public function testAKeyThatCannotBeUsedIsRefusedEverywhere(string $key): void
    {
        foreach ([
            static fn (): Config => new Config('https://a.test/api/v2', $key, 'token'),
            static fn (): Config => new Config('https://a.test/api/v2', 'key', $key),
        ] as $make) {
            try {
                $make();
                self::fail('Expected a ConfigException');
            } catch (ConfigException) {
                $this->addToAssertionCount(1);
            }
        }

        // Signed with the very key that is given: only the check of the key can refuse it.
        $this->expectException(InvalidArgumentException::class);
        Webhooks::verify(self::BODY, self::sign($key), $key, null);
    }

    /** @return iterable<string, array{string, string}> */
    public static function keysWithEdges(): iterable
    {
        $everyCharacter = implode('', array_map(chr(...), range(0x21, 0x7E)));

        yield 'as the server makes it' => ['0f8e7d6c5b4a39281706f5e4d3c2b1a0', '0f8e7d6c5b4a39281706f5e4d3c2b1a0'];
        yield 'line break at the end' => ["key\n", 'key'];
        yield 'windows line break at the end' => ["key\r\n", 'key'];
        yield 'spaces and a tab around' => [" \tkey \t", 'key'];
        yield 'space inside stays' => [' two words ', 'two words'];
        yield 'signs of base64' => ["a+b/c==\n", 'a+b/c=='];
        yield 'every printable character' => [$everyCharacter, $everyCharacter];
    }

    #[DataProvider('keysWithEdges')]
    public function testAKeyIsTakenWithoutItsEdgesEverywhere(string $given, string $key): void
    {
        $config = new Config('https://a.test/api/v2', $given, $given);

        self::assertSame([$key, $key], [$config->apiKey(), $config->accessToken()]);
        // Signed with the key without its edges, as the server would sign.
        self::assertSame(EventType::BUNDLE_ADDED, Webhooks::verify(self::BODY, self::sign($key), $given, null)->type);
        // One of two keys, as while a key is being changed: its edges are dropped there as well.
        self::assertSame(EventType::BUNDLE_ADDED, Webhooks::verify(self::BODY, self::sign($key), ['another-key', $given], null)->type);
    }

    private static function sign(string $key): string
    {
        return base64_encode(hash_hmac('sha256', self::BODY, $key, true));
    }
}
