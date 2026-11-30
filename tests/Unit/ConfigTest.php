<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ConfigException;
use Esimba\Sdk\Exception\EsimbaThrowable;
use Esimba\Sdk\Exception\NotSerializableException;
use Esimba\Sdk\Esimba;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testDefaultsAndTrailingSlash(): void
    {
        $config = new Config(' https://myaccount.example.com/api/v2/ ', 'k', 't');

        self::assertSame('https://myaccount.example.com/api/v2', $config->baseUrl);
        self::assertSame(30.0, $config->timeout);
        self::assertSame(3, $config->retries);
        self::assertNull($config->userAgent);
        self::assertTrue($config->autoIdempotency);
        self::assertSame(3600, $config->cacheTtl);
    }

    public function testFromArray(): void
    {
        $config = Config::fromArray([
            'base_url'     => 'https://myaccount.example.com/api/v2',
            'api_key'      => 'k',
            'access_token' => 't',
            'timeout'      => 5,
            'retries'      => 0,
            'user_agent'   => 'shop/1.0',
            'idempotency'  => 'off',
        ]);

        self::assertSame(5.0, $config->timeout);
        self::assertSame(0, $config->retries);
        self::assertSame('shop/1.0', $config->userAgent);
        self::assertFalse($config->autoIdempotency);
        self::assertSame('k', $config->apiKey());
        self::assertSame('t', $config->accessToken());
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('wrongOptions')]
    public function testWrongOptionsAreRefused(array $options): void
    {
        $this->expectException(ConfigException::class);

        Config::fromArray($options + ['base_url' => 'https://a.test/api/v2', 'api_key' => 'k', 'access_token' => 't']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function wrongOptions(): iterable
    {
        yield 'relative url' => [['base_url' => 'myaccount.example.com/api/v2']];
        yield 'http on a host that is not local' => [['base_url' => 'http://myaccount.example.com/api/v2']];
        yield 'http on a look-alike of a local host' => [['base_url' => 'http://localhost.example.com/api/v2']];
        yield 'allow_insecure_http not a boolean' => [['base_url' => 'http://myaccount.example.com/api/v2', 'allow_insecure_http' => 'maybe']];
        yield 'other scheme' => [['base_url' => 'ftp://a.test/api']];
        yield 'url with query' => [['base_url' => 'https://a.test/api/v2?x=1']];
        yield 'url not a string' => [['base_url' => null]];
        yield 'no-break space after the url' => [['base_url' => "https://a.test/api/v2\xC2\xA0"]];
        yield 'byte order mark in front of the url' => [['base_url' => "\xEF\xBB\xBFhttps://a.test/api/v2"]];
        yield 'zero-width space inside the url' => [['base_url' => "https://a.test/\xE2\x80\x8Bapi/v2"]];
        yield 'empty key' => [['api_key' => '  ']];
        yield 'empty token' => [['access_token' => '']];
        yield 'line break in key' => [['api_key' => "k\r\nX-Evil: 1"]];
        yield 'key of line breaks only' => [['api_key' => "\r\n"]];
        yield 'null byte at the end of a token' => [['access_token' => "t\0"]];
        yield 'byte order mark in front of a key' => [['api_key' => "\xEF\xBB\xBFk"]];
        yield 'no-break space after a token' => [['access_token' => "t\xC2\xA0"]];
        yield 'letters that are not latin in a key' => [['api_key' => 'κλειδί']];
        yield 'line break in user agent' => [['user_agent' => "a\nb"]];
        yield 'non-ascii user agent' => [['user_agent' => 'κατάστημα/1.0']];
        yield 'zero timeout' => [['timeout' => 0]];
        yield 'timeout not a number' => [['timeout' => 'half a minute']];
        yield 'retries as a fraction in a string' => [['retries' => '1.5']];
        yield 'credentials in the url' => [['base_url' => 'https://user:pass@a.test/api/v2']];
        yield 'space in the url' => [['base_url' => 'https://a.test/api /v2']];
        yield 'null byte in key' => [['api_key' => "k\0"]];
        yield 'tab in token' => [['access_token' => "t\tx"]];
        yield 'timeout not finite' => [['timeout' => NAN]];
        yield 'timeout infinite' => [['timeout' => INF]];
        yield 'negative retries' => [['retries' => -1]];
        yield 'too many retries' => [['retries' => 11]];
        yield 'retries not an integer' => [['retries' => 1.5]];
        yield 'unknown idempotency mode' => [['idempotency' => 'sometimes']];
        yield 'unknown key' => [['api_kye' => 'k']];
    }

    public function testARefusalNamesTheSettingThatIsWrong(): void
    {
        foreach ([
            ['api_key', static fn (): Config => new Config('https://a.test/api/v2', "k\xC2\xA0", 't')],
            ['access_token', static fn (): Config => new Config('https://a.test/api/v2', 'k', "\xEF\xBB\xBFt")],
            ['api_key', static fn (): Config => new Config('https://a.test/api/v2', ' ', 't')],
            ['access_token', static fn (): Config => new Config('https://a.test/api/v2', 'k', '')],
            ['base_url', static fn (): Config => new Config("https://a.test/api/v2\xC2\xA0", 'k', 't')],
        ] as [$name, $make]) {
            try {
                $make();
                self::fail('Expected a ConfigException');
            } catch (ConfigException $e) {
                self::assertStringStartsWith($name . ' ', $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function addressesWithWhatCannotBeSeen(): iterable
    {
        yield 'byte order mark in front' => ["\xEF\xBB\xBFhttps://a.test/api/v2"];
        yield 'no-break space in front' => ["\xC2\xA0https://a.test/api/v2"];
        yield 'zero-width space after the scheme' => ["https\xE2\x80\x8B://a.test/api/v2"];
        yield 'zero-width space inside the path' => ["https://a.test/\xE2\x80\x8Bapi/v2"];
        yield 'no-break space at the end' => ["https://a.test/api/v2\xC2\xA0"];
    }

    #[DataProvider('addressesWithWhatCannotBeSeen')]
    public function testAnAddressWithACharacterThatCannotBeSeenSaysSo(string $baseUrl): void
    {
        // Wherever the character is, the message names it: "not an absolute URL" would send the
        // reader to look at an address that is right as far as the eye can tell.
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('base_url has a character that cannot be seen');

        new Config($baseUrl, 'k', 't');
    }

    public function testAHostMayBeWrittenInLettersOfItsOwn(): void
    {
        // Only what cannot be seen is refused in the address: these letters can.
        self::assertSame('https://παράδειγμα.test/api/v2', (new Config('https://παράδειγμα.test/api/v2', 'k', 't'))->baseUrl);
    }

    public function testTheKeysAreTakenWithoutTheirEdgesAndUnchangedInside(): void
    {
        // A key read from a file ends with a line break; one copied into a setting may carry spaces.
        $config = new Config('https://a.test/api/v2', "secret-key\n", "  secret-token\r\n");

        self::assertSame(['secret-key', 'secret-token'], [$config->apiKey(), $config->accessToken()]);

        // Only the edges are dropped, a tab among them; what is inside the key stays as it is.
        $config = new Config('https://a.test/api/v2', "\tsecret key\t", 'a+b/c==');

        self::assertSame(['secret key', 'a+b/c=='], [$config->apiKey(), $config->accessToken()]);
    }

    public function testAGoodKeyStaysOutOfTheStackTraceWhenTheSettingsAreRefused(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach ([
                static fn (): Config => new Config('https://a.test/api/v2', 'secret-key', " \n"),
                static fn (): Config => Config::fromArray(['base_url' => 'https://a.test/api/v2', 'api_key' => 'secret-key', 'access_token' => "t\0"]),
            ] as $make) {
                try {
                    $make();
                    self::fail('Expected a ConfigException');
                } catch (ConfigException $e) {
                    $arguments = var_export(array_map(
                        static fn (array $frame): array => array_map(static fn (mixed $a): mixed => is_object($a) ? $a::class : $a, $frame['args'] ?? []),
                        $e->getTrace(),
                    ), true);

                    // The marker shows that arguments were kept in the trace at all, and that the keys were hidden.
                    self::assertStringContainsString('SensitiveParameterValue', $arguments);
                    self::assertStringNotContainsString('secret-key', $arguments);
                    self::assertStringNotContainsString('secret-key', $e->getMessage());
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testHttpIsAcceptedForALocalHostOrWithTheFlag(): void
    {
        foreach (['http://localhost/api/v2', 'http://127.0.0.1:8080/api/v2', 'http://[::1]/api/v2', 'http://shop.test/api/v2', 'HTTP://api.LOCALHOST/api/v2'] as $url) {
            self::assertFalse((new Config($url, 'k', 't'))->allowInsecureHttp, $url);
        }

        $flagged = Config::fromArray(['base_url' => 'http://myaccount.example.com.local/api/v2', 'api_key' => 'k', 'access_token' => 't', 'allow_insecure_http' => '1']);
        self::assertTrue($flagged->allowInsecureHttp);
        self::assertSame('http://myaccount.example.com.local/api/v2', $flagged->baseUrl);

        self::assertTrue((new Config('http://myaccount.example.com/api/v2', 'k', 't', allowInsecureHttp: true))->allowInsecureHttp);
    }

    public function testNumbersMayComeAsStringsAsTheyDoFromTheEnvironment(): void
    {
        $config = Config::fromArray(['base_url' => 'https://a.test/api/v2', 'api_key' => 'k', 'access_token' => 't', 'timeout' => '12.5', 'retries' => '2']);

        self::assertSame(12.5, $config->timeout);
        self::assertSame(2, $config->retries);
    }

    public function testKeysAreHiddenFromDumps(): void
    {
        $config = new Config('https://a.test/api/v2', 'secret-key', 'secret-token');

        foreach ([print_r($config, true), json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), json_encode(['config' => $config], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)] as $dump) {
            self::assertStringNotContainsString('secret-key', $dump);
            self::assertStringNotContainsString('secret-token', $dump);
            self::assertStringContainsString('https://a.test/api/v2', $dump);
            self::assertStringContainsString('cacheTtl', $dump);
        }
    }

    public function testNothingThatPrintsAnObjectShowsTheKeys(): void
    {
        $config = new Config('https://a.test/api/v2', 'secret-key', 'secret-token');
        $esimba = new Esimba($config);

        ob_start();
        var_dump($config, $esimba);
        $dumps = [
            'var_dump'   => (string) ob_get_clean(),
            'print_r'    => print_r($config, true) . print_r($esimba, true),
            'var_export' => var_export($config, true),
            // What dd() and dump() of Laravel are built on.
            'array cast' => print_r((array) $config, true),
            'json'       => (string) json_encode(['config' => $config], JSON_UNESCAPED_SLASHES),
        ];

        foreach ($dumps as $how => $dump) {
            self::assertStringNotContainsString('secret-key', $dump, $how);
            self::assertStringNotContainsString('secret-token', $dump, $how);
            self::assertStringContainsString('https://a.test/api/v2', $dump, $how);
        }
        // No property of the object holds them, whatever its visibility.
        foreach ((new \ReflectionObject($config))->getProperties() as $property) {
            if (! $property->isStatic()) {
                self::assertStringNotContainsString('secret', print_r($property->getValue($config), true), $property->getName());
            }
        }
    }

    public function testTheKeysAreReadByTheirMethodsAndACopyKeepsThem(): void
    {
        $config = new Config('https://a.test/api/v2', 'secret-key', 'secret-token');
        $other = new Config('https://b.test/api/v2', 'other-key', 'other-token');
        $copy = clone $config;

        self::assertSame(['secret-key', 'secret-token'], [$config->apiKey(), $config->accessToken()]);
        self::assertSame(['secret-key', 'secret-token'], [$copy->apiKey(), $copy->accessToken()]);
        self::assertSame(['other-key', 'other-token'], [$other->apiKey(), $other->accessToken()]);

        // The copy holds the keys by itself, after the original is gone.
        unset($config);
        gc_collect_cycles();
        self::assertSame('secret-key', $copy->apiKey());
    }

    public function testAConfigCannotBeSerializedWithItsKeys(): void
    {
        $config = new Config('https://a.test/api/v2', 'secret-key', 'secret-token');

        foreach ([$config, new Esimba($config), ['job' => ['config' => $config]]] as $value) {
            try {
                serialize($value);
                self::fail('Expected a NotSerializableException');
            } catch (EsimbaThrowable $e) {
                self::assertInstanceOf(NotSerializableException::class, $e);
                self::assertStringContainsString('cannot be serialized', $e->getMessage());
                self::assertStringNotContainsString('secret', $e->getMessage());
            }
        }
    }

    public function testCacheTtlIsReadAndChecked(): void
    {
        $base = ['base_url' => 'https://a.test/api/v2', 'api_key' => 'k', 'access_token' => 't'];

        self::assertSame(600, Config::fromArray($base + ['cache_ttl' => 600])->cacheTtl);
        self::assertSame(86400, Config::fromArray($base + ['cache_ttl' => '86400'])->cacheTtl);

        foreach ([0, -1, 86401, 'soon', 1.5, null] as $wrong) {
            try {
                Config::fromArray($base + ['cache_ttl' => $wrong]);
                // null means "not given": the default applies.
                self::assertNull($wrong);
            } catch (ConfigException $e) {
                self::assertStringContainsString('cache_ttl', $e->getMessage());
            }
        }
    }
}
