<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\RateLimitException;
use Esimba\Sdk\Exception\ServerException;
use Esimba\Sdk\Exception\UnexpectedResponseException;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\SortOrder;
use Esimba\Sdk\Testing\FakeTransport;
use Esimba\Sdk\Tests\Unit\Support\WarningsAsExceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountServiceTest extends TestCase
{
    private FakeTransport $transport;

    private Esimba $esimba;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->esimba = Esimba::fake($this->transport);
    }

    /**
     * @param list<string> $ids
     */
    private static function page(int $current, int $last, array $ids): Response
    {
        return FakeTransport::json([
            'ack'          => 'success',
            'transactions' => [
                'current_page' => $current,
                'last_page'    => $last,
                'per_page'     => 2,
                'total'        => 5,
                'data'         => array_map(static fn (string $id): array => ['transaction_id' => $id], $ids),
            ],
        ], 200, ['X-Request-Id' => 'req-' . $current]);
    }

    /**
     * @param iterable<array<array-key, mixed>> $records
     *
     * @return list<mixed>
     */
    private static function ids(iterable $records): array
    {
        $ids = [];
        foreach ($records as $record) {
            $ids[] = $record['transaction_id'] ?? null;
        }

        return $ids;
    }

    public function testOnePageIsAskedWithTheServersDefaults(): void
    {
        $this->transport->push(self::page(1, 1, ['a']));

        $response = $this->esimba->account()->transactions();

        self::assertSame('https://sdk.invalid/api/v2/transactions?page=1&per_page=25', $this->transport->requests()[0]->url);
        self::assertIsArray($response['transactions']);
        self::assertSame([['transaction_id' => 'a']], $response['transactions']['data']);
        self::assertSame(1, $response['transactions']['last_page']);
    }

    public function testFiltersGoIntoTheQuery(): void
    {
        $this->transport->push(self::page(3, 3, []));

        $this->esimba->account()->transactions(3, 100, 'refill_amount_mb', SortOrder::Asc, '8910 30');

        self::assertSame(
            'https://sdk.invalid/api/v2/transactions?page=3&per_page=100&sort_field=refill_amount_mb&sort_order=asc&common_filter=8910%2030',
            $this->transport->requests()[0]->url,
        );
    }

    /**
     * @return iterable<string, array{\Closure(Esimba): mixed}>
     */
    public static function wrongArguments(): iterable
    {
        yield 'page 0' => [static fn (Esimba $k): mixed => $k->account()->transactions(0)];
        yield 'per page 0' => [static fn (Esimba $k): mixed => $k->account()->transactions(1, 0)];
        yield 'per page too large' => [static fn (Esimba $k): mixed => $k->account()->transactions(1, 1001)];
        yield 'empty sort field' => [static fn (Esimba $k): mixed => $k->account()->transactions(sortField: ' ')];
        yield 'empty filter' => [static fn (Esimba $k): mixed => $k->account()->transactions(commonFilter: '')];
        // Not looped over: the check must not wait for the first turn of the loop.
        yield 'iterate, per page 0' => [static fn (Esimba $k): mixed => $k->account()->iterateTransactions(0)];
        yield 'iterate, empty filter' => [static fn (Esimba $k): mixed => $k->account()->iterateTransactions(commonFilter: '')];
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

    public function testIterationWalksEveryPage(): void
    {
        $this->transport->push(self::page(1, 3, ['a', 'b']), self::page(2, 3, ['c', 'd']), self::page(3, 3, ['e']));

        $records = iterator_to_array($this->esimba->account()->iterateTransactions(2, 'created_at', SortOrder::Desc, 'x'));

        self::assertSame(['a', 'b', 'c', 'd', 'e'], self::ids($records));
        self::assertSame([0, 1, 2, 3, 4], array_keys($records));
        self::assertSame(
            [
                'https://sdk.invalid/api/v2/transactions?page=1&per_page=2&sort_field=created_at&sort_order=desc&common_filter=x',
                'https://sdk.invalid/api/v2/transactions?page=2&per_page=2&sort_field=created_at&sort_order=desc&common_filter=x',
                'https://sdk.invalid/api/v2/transactions?page=3&per_page=2&sort_field=created_at&sort_order=desc&common_filter=x',
            ],
            array_map(static fn ($request): string => $request->url, $this->transport->requests()),
        );
    }

    public function testNothingIsAskedUntilTheLoopStartsAndNoMoreThanItReads(): void
    {
        $this->transport->push(self::page(1, 3, ['a', 'b']), self::page(2, 3, ['c', 'd']));

        $records = $this->esimba->account()->iterateTransactions(2);
        self::assertSame([], $this->transport->requests());

        foreach ($records as $record) {
            if ($record['transaction_id'] === 'c') {
                break;
            }
        }

        self::assertCount(2, $this->transport->requests());
    }

    public function testAnAccountWithoutTransactionsGivesAnEmptyLoop(): void
    {
        $this->transport->push(self::page(1, 1, []));

        self::assertSame([], iterator_to_array($this->esimba->account()->iterateTransactions()));
        self::assertCount(1, $this->transport->requests());
    }

    public function testAnEmptyPageEndsTheLoopWhateverTheLastPageSays(): void
    {
        $this->transport->push(self::page(1, 9, ['a']), self::page(2, 9, []));

        self::assertSame(['a'], self::ids($this->esimba->account()->iterateTransactions()));
        self::assertCount(2, $this->transport->requests());
    }

    public function testAFailureOnALaterPageReachesTheLoop(): void
    {
        $this->transport->push(self::page(1, 2, ['a']), FakeTransport::json(['message' => 'Server Error'], 500, ['X-Request-Id' => 'req-broken']));

        $seen = [];
        try {
            foreach ($this->esimba->account()->iterateTransactions() as $record) {
                $seen[] = $record['transaction_id'];
            }
            self::fail('Expected a ServerException');
        } catch (ServerException $e) {
            self::assertSame(['a'], $seen);
            self::assertSame('req-broken', $e->requestId());
        }
    }

    public function testAnAnswerWithoutAPageOfRecordsIsAnError(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'transactions' => 'none'], 200, ['X-Request-Id' => 'req-odd']));

        try {
            iterator_to_array($this->esimba->account()->iterateTransactions());
            self::fail('Expected an UnexpectedResponseException');
        } catch (UnexpectedResponseException $e) {
            self::assertSame('req-odd', $e->requestId());
            self::assertSame(200, $e->httpStatus());
            self::assertStringContainsString('"transactions":"none"', (string) $e->rawBody());
        }
    }

    public function testOptionsOfTheCallGoWithEveryPage(): void
    {
        $this->transport->push(self::page(1, 2, ['a']), self::page(2, 2, ['b']));

        iterator_to_array($this->esimba->account()->iterateTransactions(options: new RequestOptions(clientRequestId: 'export-7', timeout: 5.0)));

        foreach ($this->transport->requests() as $request) {
            self::assertSame('export-7', $request->header('X-Request-Id'));
        }
        self::assertSame([5.0, 5.0], $this->transport->timeouts());
    }

    /**
     * @param array<string, mixed> $page
     */
    #[DataProvider('pagesThatDoNotNameTheLastOne')]
    public function testAPageThatDoesNotNameTheLastOneIsAnErrorNotTheEndOfTheList(array $page): void
    {
        $this->transport->push(FakeTransport::json(['transactions' => $page]));

        $seen = [];
        try {
            foreach ($this->esimba->account()->iterateTransactions() as $record) {
                $seen[] = $record['transaction_id'];
            }
            self::fail('Expected an UnexpectedResponseException');
        } catch (UnexpectedResponseException $e) {
            // Nothing of a page that cannot be trusted is handed over as the whole list.
            self::assertSame([], $seen);
            self::assertStringContainsString('last page', $e->getMessage());
            self::assertCount(1, $this->transport->requests());
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function pagesThatDoNotNameTheLastOne(): iterable
    {
        yield 'no last_page' => [['data' => [['transaction_id' => 'a']], 'total' => 10]];
        yield 'last_page as text' => [['data' => [['transaction_id' => 'a']], 'last_page' => '3']];
        yield 'an empty page without it' => [['data' => []]];
    }

    public function testAnAnswerWithoutTheListItselfIsAnErrorAndNotAWarning(): void
    {
        // Not the API's answer, or one of a server that changed: the list is not there at all.
        $this->transport->push(FakeTransport::json(['ack' => 'success'], 200, ['X-Request-Id' => 'req-odd']));

        try {
            WarningsAsExceptions::run(fn (): array => iterator_to_array($this->esimba->account()->iterateTransactions()));
            self::fail('Expected an UnexpectedResponseException');
        } catch (UnexpectedResponseException $e) {
            self::assertSame('req-odd', $e->requestId());
            self::assertStringContainsString('without a page of records', $e->getMessage());
        }
    }

    public function testARecordThatIsNotAnObjectIsAnError(): void
    {
        $this->transport->push(FakeTransport::json(['transactions' => ['data' => [['transaction_id' => 'a'], 'broken'], 'last_page' => 1]]));

        $seen = [];
        try {
            foreach ($this->esimba->account()->iterateTransactions() as $record) {
                $seen[] = $record['transaction_id'];
            }
            self::fail('Expected an UnexpectedResponseException');
        } catch (UnexpectedResponseException) {
            self::assertSame(['a'], $seen);
        }
    }

    public function testTheLoopCanBeginAtALaterPage(): void
    {
        $this->transport->push(self::page(2, 3, ['c', 'd']), self::page(3, 3, ['e']));

        $records = iterator_to_array($this->esimba->account()->iterateTransactions(2, startPage: 2));

        self::assertSame(['c', 'd', 'e'], self::ids($records));
        self::assertSame(
            ['https://sdk.invalid/api/v2/transactions?page=2&per_page=2', 'https://sdk.invalid/api/v2/transactions?page=3&per_page=2'],
            array_map(static fn ($request): string => $request->url, $this->transport->requests()),
        );
    }

    public function testALoopCutShortByTheRequestLimitGoesOnFromThePageItStoppedAt(): void
    {
        $this->transport->push(
            self::page(1, 3, ['a', 'b']),
            FakeTransport::json(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '40']),
            self::page(2, 3, ['c', 'd']),
            self::page(3, 3, ['e']),
        );
        $account = $this->esimba->account();

        $seen = [];
        try {
            foreach ($account->iterateTransactions(2) as $record) {
                $seen[] = $record['transaction_id'];
            }
            self::fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(40.0, $e->retryAfter());
        }

        foreach ($account->iterateTransactions(2, startPage: intdiv(count($seen), 2) + 1) as $record) {
            $seen[] = $record['transaction_id'];
        }

        self::assertSame(['a', 'b', 'c', 'd', 'e'], $seen);
    }
}
