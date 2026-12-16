<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ConfigException;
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
        self::assertSame('k', $config->apiKey);
        self::assertSame('t', $config->accessToken);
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
        yield 'empty key' => [['api_key' => '  ']];
        yield 'empty token' => [['access_token' => '']];
        yield 'line break in key' => [['api_key' => "k\r\nX-Evil: 1"]];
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
