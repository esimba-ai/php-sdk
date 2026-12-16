<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Live;

use Esimba\Sdk\Config;
use Esimba\Sdk\Esimba;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

/**
 * Real requests to the API named in ESIMBA_BASE_URL (the sandbox or a local server). Skipped unless ESIMBA_BASE_URL, ESIMBA_API_KEY and
 * ESIMBA_ACCESS_TOKEN are set (see .env.example). ESIMBA_ALLOW_INSECURE_HTTP=1 lets them talk to a development
 * server over http.
 */
abstract class LiveTestCase extends TestCase
{
    protected static function env(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? trim($value) : '';
    }

    protected function setUp(): void
    {
        foreach (['ESIMBA_BASE_URL', 'ESIMBA_API_KEY', 'ESIMBA_ACCESS_TOKEN'] as $name) {
            if (self::env($name) === '') {
                self::markTestSkipped($name . ' is not set');
            }
        }
    }

    protected static function config(string $apiKey, string $accessToken, int $retries = 3): Config
    {
        return Config::fromArray([
            'base_url'            => self::env('ESIMBA_BASE_URL'),
            'api_key'             => $apiKey,
            'access_token'        => $accessToken,
            'retries'             => $retries,
            // The bundle list of a large account takes a while to build the first time.
            'timeout'             => 60,
            'allow_insecure_http' => self::env('ESIMBA_ALLOW_INSECURE_HTTP') === '1',
        ]);
    }

    protected static function esimba(?CacheInterface $cache = null): Esimba
    {
        return new Esimba(self::config(self::env('ESIMBA_API_KEY'), self::env('ESIMBA_ACCESS_TOKEN')), null, null, $cache);
    }

    protected static function note(string $line): void
    {
        fwrite(STDERR, "\n" . $line . "\n");
    }
}
