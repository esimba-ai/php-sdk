<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\LineStatus;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\SortOrder;
use Esimba\Sdk\Testing\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LinesServiceTest extends TestCase
{
    private const string ICCID = '8910300000005211234';

    private const string BASE = 'https://sdk.invalid/api/v2/';

    private FakeTransport $transport;

    private Esimba $esimba;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->esimba = Esimba::fake($this->transport);
    }

    /**
     * @param list<string> $iccids
     */
    private static function page(int $current, int $last, array $iccids): Response
    {
        return FakeTransport::json([
            'ack'       => 'success',
            'sim_cards' => [
                'current_page' => $current,
                'last_page'    => $last,
                'per_page'     => 2,
                'total'        => 3,
                'items'        => array_map(static fn (string $iccid): array => ['iccid' => $iccid], $iccids),
            ],
        ]);
    }

    /**
     * Every call with what it must send: method, path with query, body (null for none), whether it carries a key.
     *
     * @return iterable<string, array{\Closure(Esimba): mixed, string, string, array<string, mixed>|null, bool}>
     */
    public static function calls(): iterable
    {
        $i = self::ICCID;

        yield 'list' => [static fn (Esimba $k): mixed => $k->lines()->list(), 'GET', 'lines?page=1&per_page=25', null, false];
        yield 'list, narrowed' => [
            static fn (Esimba $k): mixed => $k->lines()->list(2, 50, LineStatus::Activated, false, true),
            'GET', 'lines?page=2&per_page=50&status_id=2&auto_refills_status_id=0&esim_only=1', null, false,
        ];
        yield 'filter data' => [static fn (Esimba $k): mixed => $k->lines()->filterData(), 'GET', 'lines/filter_data', null, false];
        yield 'details' => [static fn (Esimba $k): mixed => $k->lines()->get($i), 'GET', "line/$i/get_details", null, false];
        yield 'available refills' => [static fn (Esimba $k): mixed => $k->lines()->availableRefills($i), 'GET', "line/$i/available_refills", null, false];
        yield 'transactions' => [
            static fn (Esimba $k): mixed => $k->lines()->transactions($i, 2, 10, 'amount', SortOrder::Asc),
            'GET', "line/$i/transactions?page=2&per_page=10&sort_field=amount&sort_order=asc", null, false,
        ];
        yield 'audit logs' => [static fn (Esimba $k): mixed => $k->lines()->auditLogs($i), 'GET', "line/$i/audit_logs?page=1&per_page=25", null, false];
        yield 'refill by megabytes' => [static fn (Esimba $k): mixed => $k->lines()->refill($i, 1024), 'POST', "line/$i/refill", ['amount_mb' => 1024], true];
        yield 'refill, everything' => [
            static fn (Esimba $k): mixed => $k->lines()->refill($i, 1024, 30, -1, 0),
            'POST', "line/$i/refill", ['amount_mb' => 1024, 'amount_days' => 30, 'voice_minutes' => -1, 'sms_count' => 0], true,
        ];
        yield 'refill by days' => [static fn (Esimba $k): mixed => $k->lines()->refill($i, amountDays: 7), 'POST', "line/$i/refill", ['amount_days' => 7], true];
        yield 'add plan' => [static fn (Esimba $k): mixed => $k->lines()->addPlan($i, 42), 'POST', "line/$i/add_plan", ['bundle_id' => 42], true];
        yield 'add plan with a refill' => [static fn (Esimba $k): mixed => $k->lines()->addPlan($i, 42, 500), 'POST', "line/$i/add_plan", ['bundle_id' => 42, 'amount_mb' => 500], true];
        yield 'auto refill on' => [static fn (Esimba $k): mixed => $k->lines()->turnOnAutoRefill($i, 500), 'POST', "line/$i/turn_on_auto_refill", ['amount_mb' => 500], false];
        yield 'auto refill on, everything' => [
            static fn (Esimba $k): mixed => $k->lines()->turnOnAutoRefill($i, 1024, 30, 49.5, 100, -1),
            'POST', "line/$i/turn_on_auto_refill",
            ['amount_mb' => 1024, 'amount_days' => 30, 'bill_protect_amount' => 49.5, 'voice_minutes' => 100, 'sms_count' => -1], false,
        ];
        yield 'auto refill off' => [static fn (Esimba $k): mixed => $k->lines()->turnOffAutoRefill($i), 'PUT', "line/$i/turn_off_auto_refill", [], false];
        yield 'notes' => [static fn (Esimba $k): mixed => $k->lines()->updateNotes($i, 'Μασσαλία, ξενοδοχείο'), 'PUT', "line/$i/update_notes", ['notes' => 'Μασσαλία, ξενοδοχείο'], false];
        yield 'notes cleared' => [static fn (Esimba $k): mixed => $k->lines()->updateNotes($i, null), 'PUT', "line/$i/update_notes", ['notes' => null], false];
        yield 'deactivation date as text' => [
            static fn (Esimba $k): mixed => $k->lines()->setDeactivationDate($i, '2026-12-31'),
            'PUT', "line/$i/deactivation_date", ['deactivation_date' => '2026-12-31'], false,
        ];
        yield 'deactivation date as a date' => [
            static fn (Esimba $k): mixed => $k->lines()->setDeactivationDate($i, new \DateTimeImmutable('2027-01-05 23:59:59')),
            'PUT', "line/$i/deactivation_date", ['deactivation_date' => '2027-01-05'], false,
        ];
        yield 'block' => [static fn (Esimba $k): mixed => $k->lines()->block($i, 'lost'), 'POST', "line/$i/block", ['reason' => 'lost'], false];
        yield 'restore' => [static fn (Esimba $k): mixed => $k->lines()->restore($i), 'POST', "line/$i/restore", [], false];
    }

    /**
     * @param \Closure(Esimba): mixed   $call
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('calls')]
    public function testEachCallSendsWhatTheServerReads(\Closure $call, string $method, string $pathAndQuery, ?array $body, bool $carriesKey): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success']));

        $call($this->esimba);

        $request = $this->transport->requests()[0];
        self::assertSame($method, $request->method);
        self::assertSame(self::BASE . $pathAndQuery, $request->url);
        self::assertSame($body, $request->body === null ? null : json_decode($request->body, true));
        self::assertSame($carriesKey, $request->header('Idempotency-Key') !== null);
    }

    public function testCallsThatChargeAcceptTheCallersKeyAndTheOthersRefuseIt(): void
    {
        $options = new RequestOptions(idempotencyKey: '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11');
        // One key is for one call, so the plan gets a key of its own.
        $forThePlan = new RequestOptions(idempotencyKey: '7a1d3c5e-2b4f-4a6c-8e0d-1f3b5d7a9c2e');
        $this->transport->push(FakeTransport::json(['ack' => 'success']), FakeTransport::json(['ack' => 'success']));
        $lines = $this->esimba->lines();

        $lines->refill(self::ICCID, 1024, options: $options);
        $lines->addPlan(self::ICCID, 42, options: $forThePlan);
        self::assertSame(
            ['5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11', '7a1d3c5e-2b4f-4a6c-8e0d-1f3b5d7a9c2e'],
            array_map(static fn ($request): ?string => $request->header('Idempotency-Key'), $this->transport->requests()),
        );

        foreach ([
            static fn (): mixed => $lines->block(self::ICCID, 'lost', $options),
            static fn (): mixed => $lines->turnOnAutoRefill(self::ICCID, 500, options: $options),
            static fn (): mixed => $lines->get(self::ICCID, $options),
        ] as $call) {
            try {
                $call();
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }
        }
        self::assertCount(2, $this->transport->requests());
    }

    /**
     * @return iterable<string, array{\Closure(Esimba): mixed}>
     */
    public static function wrongArguments(): iterable
    {
        $i = self::ICCID;

        yield 'empty iccid' => [static fn (Esimba $k): mixed => $k->lines()->get('')];
        yield 'iccid with a path in it' => [static fn (Esimba $k): mixed => $k->lines()->get('../lines')];
        yield 'iccid with a line break' => [static fn (Esimba $k): mixed => $k->lines()->get($i . "\n")];
        yield 'iccid too long' => [static fn (Esimba $k): mixed => $k->lines()->restore(str_repeat('1', 33))];
        yield 'page 0' => [static fn (Esimba $k): mixed => $k->lines()->list(0)];
        yield 'per page too large' => [static fn (Esimba $k): mixed => $k->lines()->list(1, 1001)];
        yield 'iterate, per page 0' => [static fn (Esimba $k): mixed => $k->lines()->iterate(0)];
        yield 'transactions, empty sort field' => [static fn (Esimba $k): mixed => $k->lines()->transactions($i, sortField: '')];
        yield 'audit logs, page 0' => [static fn (Esimba $k): mixed => $k->lines()->auditLogs($i, 0)];
        yield 'refill of nothing' => [static fn (Esimba $k): mixed => $k->lines()->refill($i)];
        yield 'refill of 0 MB' => [static fn (Esimba $k): mixed => $k->lines()->refill($i, 0)];
        yield 'refill of 0 days' => [static fn (Esimba $k): mixed => $k->lines()->refill($i, 100, 0)];
        yield 'refill, voice -2' => [static fn (Esimba $k): mixed => $k->lines()->refill($i, 100, voiceMinutes: -2)];
        yield 'add plan, bundle 0' => [static fn (Esimba $k): mixed => $k->lines()->addPlan($i, 0)];
        // Zero and a number below it, both: zero alone would not tell "less than 1" from "is 0".
        yield 'add plan, a refill of 0' => [static fn (Esimba $k): mixed => $k->lines()->addPlan($i, 1, 0)];
        yield 'add plan, negative refill' => [static fn (Esimba $k): mixed => $k->lines()->addPlan($i, 1, -1)];
        yield 'auto refill under the minimum' => [static fn (Esimba $k): mixed => $k->lines()->turnOnAutoRefill($i, 499)];
        yield 'auto refill, a limit of 0' => [static fn (Esimba $k): mixed => $k->lines()->turnOnAutoRefill($i, 500, billProtectAmount: 0.0)];
        yield 'auto refill, negative limit' => [static fn (Esimba $k): mixed => $k->lines()->turnOnAutoRefill($i, 500, billProtectAmount: -1.0)];
        yield 'auto refill, endless limit' => [static fn (Esimba $k): mixed => $k->lines()->turnOnAutoRefill($i, 500, billProtectAmount: INF)];
        yield 'date in another format' => [static fn (Esimba $k): mixed => $k->lines()->setDeactivationDate($i, '31.12.2026')];
        yield 'date that does not exist' => [static fn (Esimba $k): mixed => $k->lines()->setDeactivationDate($i, '2026-02-30')];
        yield 'date with a time' => [static fn (Esimba $k): mixed => $k->lines()->setDeactivationDate($i, '2026-12-31 10:00')];
        // The checks of the call pass it; the body is what cannot be written, and that too is said before sending.
        yield 'notes that are not text' => [static fn (Esimba $k): mixed => $k->lines()->updateNotes($i, "hotel \xC3\x28")];
        yield 'block reason too short' => [static fn (Esimba $k): mixed => $k->lines()->block($i, 'abc')];
        yield 'block reason of spaces' => [static fn (Esimba $k): mixed => $k->lines()->block($i, '      ')];
        yield 'block reason that is not text' => [static fn (Esimba $k): mixed => $k->lines()->block($i, "lost \xC3\x28 phone")];
        yield 'block reason too long' => [static fn (Esimba $k): mixed => $k->lines()->block($i, str_repeat('ω', 192))];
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

    public function testABlockReasonIsMeasuredInCharactersNotBytes(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success']), FakeTransport::json(['ack' => 'success']));

        // 4 and 191 Greek letters: twice as many bytes.
        $this->esimba->lines()->block(self::ICCID, 'χάθη');
        $this->esimba->lines()->block(self::ICCID, str_repeat('ω', 191));

        self::assertCount(2, $this->transport->requests());
    }

    public function testALineThatIsNotThereIsANotFoundException(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'fail', 'reason' => 'SIM card not found', 'code' => ErrorCode::LINE_NOT_FOUND], 400));

        try {
            $this->esimba->lines()->get(self::ICCID);
            self::fail('Expected a NotFoundException');
        } catch (NotFoundException $e) {
            self::assertSame(ErrorCode::LINE_NOT_FOUND, $e->errorCode());
            self::assertSame(400, $e->httpStatus());
        }
    }

    public function testIterationWalksEveryPageOfLines(): void
    {
        $this->transport->push(self::page(1, 2, ['1', '2']), self::page(2, 2, ['3']));

        $lines = iterator_to_array($this->esimba->lines()->iterate(2, LineStatus::Registered, true, true));

        self::assertSame([['iccid' => '1'], ['iccid' => '2'], ['iccid' => '3']], $lines);
        self::assertSame(
            [
                self::BASE . 'lines?page=1&per_page=2&status_id=1&auto_refills_status_id=1&esim_only=1',
                self::BASE . 'lines?page=2&per_page=2&status_id=1&auto_refills_status_id=1&esim_only=1',
            ],
            array_map(static fn ($request): string => $request->url, $this->transport->requests()),
        );
    }

    public function testIterationOfLinesCanBeginAtALaterPageAndAsksNothingUntilLooped(): void
    {
        $this->transport->push(self::page(2, 2, ['3']));

        $lines = $this->esimba->lines()->iterate(2, startPage: 2);
        self::assertSame([], $this->transport->requests());

        self::assertSame([['iccid' => '3']], iterator_to_array($lines));
        self::assertSame(self::BASE . 'lines?page=2&per_page=2', $this->transport->requests()[0]->url);
    }

    public function testAWrongStartPageIsNamedAsSuch(): void
    {
        foreach ([fn (): mixed => $this->esimba->lines()->iterate(startPage: 0), fn (): mixed => $this->esimba->account()->iterateTransactions(startPage: 0)] as $call) {
            try {
                $call();
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('startPage', $e->getMessage());
            }
        }
    }
}
