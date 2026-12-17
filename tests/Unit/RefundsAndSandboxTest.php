<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\InvalidRequestException;
use Esimba\Sdk\Exception\LineStateException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Exception\PermissionException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Testing\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RefundsAndSandboxTest extends TestCase
{
    private const string ICCID = '8910300000005211234';

    private FakeTransport $transport;

    private Esimba $esimba;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->esimba = Esimba::fake($this->transport);
    }

    public function testARefundRequestSendsTheLinesTheReasonAndThatTheyWereNotInstalled(): void
    {
        $this->transport->push(FakeTransport::json(['status' => 'Request accepted', 'refund_id' => 'ref_144f6d622711']));

        $response = $this->esimba->refunds()->request([self::ICCID, '8910300000005211235'], 'Παραγγέλθηκε κατά λάθος');

        $request = $this->transport->requests()[0];
        self::assertSame('POST', $request->method);
        self::assertSame('https://sdk.invalid/api/v2/refund', $request->url);
        self::assertSame(
            ['iccids' => [self::ICCID, '8910300000005211235'], 'reason' => 'Παραγγέλθηκε κατά λάθος', 'installed' => false],
            json_decode((string) $request->body, true),
        );
        // The ICCIDs travel as strings: 19 or 20 digits do not fit an integer.
        self::assertStringContainsString('"' . self::ICCID . '"', (string) $request->body);
        self::assertNull($request->header('Idempotency-Key'));
        self::assertSame('ref_144f6d622711', $response['refund_id']);
        self::assertSame('Request accepted', $response['status']);
    }

    public function testKeysOfTheGivenListDoNotReachTheServer(): void
    {
        $this->transport->push(FakeTransport::json(['status' => 'Request accepted', 'refund_id' => 'ref_0a1b2c3d4e5f']));

        $this->esimba->refunds()->request(['first' => self::ICCID, 7 => '8910300000005211235'], 'x');

        self::assertStringContainsString('"iccids":["' . self::ICCID . '","8910300000005211235"]', (string) $this->transport->requests()[0]->body);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, class-string<\Throwable>, string}>
     */
    public static function refusals(): iterable
    {
        yield 'a line of another account' => [
            ['status' => 'Request rejected', 'error' => 'SIM card 1 not found', 'code' => ErrorCode::LINE_NOT_FOUND], 422, NotFoundException::class, ErrorCode::LINE_NOT_FOUND,
        ];
        yield 'already asked for' => [
            ['status' => 'Request rejected', 'error' => 'Refund request for ICCID 1 is already in progress', 'code' => ErrorCode::REFUND_ALREADY_IN_PROGRESS],
            422, LineStateException::class, ErrorCode::REFUND_ALREADY_IN_PROGRESS,
        ];
        yield 'refused by the form' => [
            ['errors' => ['reason' => ['The reason field is required.']], 'code' => ErrorCode::VALIDATION_FAILED], 422, InvalidRequestException::class, ErrorCode::VALIDATION_FAILED,
        ];
        // The server keeps HTTP 500 for an account without the right to refunds; the code says what it is.
        yield 'no right to refunds' => [
            ['status' => 'Request rejected', 'error' => 'Something went wrong. Please try again later.', 'code' => ErrorCode::FORBIDDEN], 500, PermissionException::class, ErrorCode::FORBIDDEN,
        ];
    }

    /**
     * @param array<string, mixed>     $body
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('refusals')]
    public function testARefusedRefundIsToldByItsCodeAndNotSentAgain(array $body, int $status, string $class, string $code): void
    {
        $this->transport->push(FakeTransport::json($body, $status), FakeTransport::json(['status' => 'Request accepted', 'refund_id' => 'ref_0a1b2c3d4e5f']));

        try {
            $this->esimba->refunds()->request([self::ICCID], 'Ordered by mistake');
            self::fail('Expected ' . $class);
        } catch (\Esimba\Sdk\Exception\ApiException $e) {
            self::assertInstanceOf($class, $e);
            self::assertSame($code, $e->errorCode());
            self::assertSame($status, $e->httpStatus());
            self::assertCount(1, $this->transport->requests());
        }
    }

    public function testUsageIsSimulatedOnTheSandboxRoute(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'used_mb' => 250]));

        $response = $this->esimba->sandbox()->simulateUsage(self::ICCID, 300);

        $request = $this->transport->requests()[0];
        self::assertSame('POST', $request->method);
        self::assertSame('https://sdk.invalid/api/v2/sandbox/line/' . self::ICCID . '/simulate_usage', $request->url);
        self::assertSame(['used_mb' => 300], json_decode((string) $request->body, true));
        // What was really taken off may be less than asked.
        self::assertSame(250, $response['used_mb']);
    }

    public function testOutsideTheSandboxTheCallIsNotFound(): void
    {
        $this->transport->push(FakeTransport::json(['message' => 'Not Found', 'code' => ErrorCode::NOT_FOUND], 404));

        $this->expectException(NotFoundException::class);

        $this->esimba->sandbox()->simulateUsage(self::ICCID, 1);
    }

    /**
     * @return iterable<string, array{\Closure(Esimba): mixed}>
     */
    public static function wrongArguments(): iterable
    {
        $i = self::ICCID;

        yield 'refund of nothing' => [static fn (Esimba $k): mixed => $k->refunds()->request([], 'x')];
        yield 'refund of 101 lines' => [static fn (Esimba $k): mixed => $k->refunds()->request(array_map(static fn (int $n): string => (string) (8910300000005200000 + $n), range(1, 101)), 'x')];
        yield 'refund, an iccid as a number' => [static fn (Esimba $k): mixed => $k->refunds()->request([8910300000005211234], 'x')];
        yield 'refund, an iccid with a path in it' => [static fn (Esimba $k): mixed => $k->refunds()->request([$i, '../lines'], 'x')];
        yield 'refund, an iccid twice' => [static fn (Esimba $k): mixed => $k->refunds()->request([$i, $i], 'x')];
        yield 'refund without a reason' => [static fn (Esimba $k): mixed => $k->refunds()->request([$i], '  ')];
        yield 'refund with an idempotency key' => [
            static fn (Esimba $k): mixed => $k->refunds()->request([$i], 'x', new RequestOptions(idempotencyKey: '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11')),
        ];
        yield 'usage of 0 MB' => [static fn (Esimba $k): mixed => $k->sandbox()->simulateUsage($i, 0)];
        yield 'usage above the limit' => [static fn (Esimba $k): mixed => $k->sandbox()->simulateUsage($i, 1_048_577)];
        yield 'usage, an iccid with a path in it' => [static fn (Esimba $k): mixed => $k->sandbox()->simulateUsage('../../refund', 1)];
    }

    /**
     * @param \Closure(Esimba): mixed $call
     */
    #[DataProvider('wrongArguments')]
    public function testWrongArgumentsAreRefusedBeforeAnyRequest(\Closure $call): void
    {
        try {
            $call($this->esimba);
            self::fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->transport->requests());
        }
    }

    public function testAHundredLinesAndTheLargestUsageAreAccepted(): void
    {
        $this->transport->push(FakeTransport::json(['status' => 'Request accepted', 'refund_id' => 'ref_0a1b2c3d4e5f']), FakeTransport::json(['ack' => 'success', 'used_mb' => 1]));

        $this->esimba->refunds()->request(array_map(static fn (int $n): string => (string) (8910300000005200000 + $n), range(1, 100)), 'x');
        $this->esimba->sandbox()->simulateUsage(self::ICCID, 1_048_576);

        self::assertCount(2, $this->transport->requests());
    }

    public function testAServerFailureOfARefundIsNotSentAgain(): void
    {
        $this->transport->push(
            FakeTransport::json(['status' => 'Request rejected', 'error' => 'Something went wrong. Please try again later.', 'code' => ErrorCode::INTERNAL_ERROR], 500),
            FakeTransport::json(['status' => 'Request accepted', 'refund_id' => 'ref_0a1b2c3d4e5f']),
        );

        try {
            $this->esimba->refunds()->request([self::ICCID], 'Ordered by mistake');
            self::fail('Expected a ServerException');
        } catch (\Esimba\Sdk\Exception\ServerException) {
            // The request may have been filed: a second one would be a second refund request.
            self::assertCount(1, $this->transport->requests());
        }
    }

    public function testOnTheSandboxAMissingLineIsALineNotFound(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'fail', 'reason' => 'SIM card not found', 'code' => ErrorCode::LINE_NOT_FOUND], 400));

        try {
            $this->esimba->sandbox()->simulateUsage(self::ICCID, 10);
            self::fail('Expected a NotFoundException');
        } catch (NotFoundException $e) {
            self::assertSame(ErrorCode::LINE_NOT_FOUND, $e->errorCode());
        }
    }
}
