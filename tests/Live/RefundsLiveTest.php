<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Live;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\NotFoundException;

/**
 * Only calls that change nothing: a refund of a line the account does not have, and the sandbox
 * call. A real refund request is not made here, it cannot be taken back.
 */
final class RefundsLiveTest extends LiveTestCase
{
    public function testARefundOfALineThatIsNotTheAccountsIsRefused(): void
    {
        try {
            self::esimba()->refunds()->request(['8900000000000000000'], 'SDK live test');
            self::fail('Expected the refund to be refused');
        } catch (ApiException $e) {
            self::note('refund of a missing line: ' . $e::class . ', HTTP ' . $e->httpStatus() . ', code ' . ($e->errorCode() ?? 'none'));
            // An account without the right to refunds is told so before its lines are looked at.
            self::assertContains($e->errorCode(), [ErrorCode::LINE_NOT_FOUND, ErrorCode::FORBIDDEN, null]);
            self::assertNull($e->idempotencyKey());
        }
    }

    public function testTheSandboxCallIsAnsweredOnlyByTheSandbox(): void
    {
        try {
            $answer = self::esimba()->sandbox()->simulateUsage('8900000000000000000', 1);
            self::fail('A line that does not exist used data: ' . json_encode($answer->toArray()));
        } catch (NotFoundException $e) {
            // On the sandbox: the line is not found. Anywhere else: the route itself is not there.
            self::note('sandbox call: HTTP ' . $e->httpStatus() . ', code ' . ($e->errorCode() ?? 'none'));
            self::assertContains($e->httpStatus(), [400, 404]);
        }
    }
}
