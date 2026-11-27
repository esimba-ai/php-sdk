<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Live;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\AuthenticationException;
use Esimba\Sdk\Esimba;
use PHPUnit\Framework\TestCase;

/**
 * Real requests to the API named in ESIMBA_BASE_URL (the sandbox or a local server). Skipped unless ESIMBA_BASE_URL, ESIMBA_API_KEY and
 * ESIMBA_ACCESS_TOKEN are set (see .env.example). ESIMBA_ALLOW_INSECURE_HTTP=1 lets them talk to a development
 * server over http.
 */
final class AccountBalanceLiveTest extends TestCase
{
    private static function env(string $name): string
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

    private static function config(string $apiKey, string $accessToken, int $retries = 3): Config
    {
        return Config::fromArray([
            'base_url'            => self::env('ESIMBA_BASE_URL'),
            'api_key'             => $apiKey,
            'access_token'        => $accessToken,
            'retries'             => $retries,
            'allow_insecure_http' => self::env('ESIMBA_ALLOW_INSECURE_HTTP') === '1',
        ]);
    }

    public function testBalanceIsAnswered(): void
    {
        $esimba = new Esimba(self::config(self::env('ESIMBA_API_KEY'), self::env('ESIMBA_ACCESS_TOKEN')));

        $balance = $esimba->account()->balance();

        self::assertSame(200, $balance->httpStatus());
        self::assertNotSame([], $balance->toArray());
        fwrite(STDERR, "\nbalance fields: " . implode(', ', array_keys($balance->toArray())) . '; request id: ' . ($balance->requestId() ?? 'none') . "\n");
    }

    public function testWrongKeysAreAnAuthenticationError(): void
    {
        $esimba = new Esimba(self::config('wrong-key', 'wrong-token', 0));

        try {
            $esimba->account()->balance();
            self::fail('Expected an AuthenticationException');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->httpStatus());
            fwrite(STDERR, "\nrefusal code: " . ($e->errorCode() ?? 'none') . '; request id: ' . ($e->requestId() ?? 'none') . "\n");
        }
    }
}
