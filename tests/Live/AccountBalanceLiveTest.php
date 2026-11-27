<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Live;

use Esimba\Sdk\Exception\AuthenticationException;
use Esimba\Sdk\Esimba;

final class AccountBalanceLiveTest extends LiveTestCase
{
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
