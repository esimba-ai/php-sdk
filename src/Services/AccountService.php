<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;
use Esimba\Sdk\SortOrder;

/**
 * The partner account itself: its balance and its transactions.
 */
final class AccountService
{
    private const int MAX_PER_PAGE = 1000;

    /**
     * @internal use Esimba::account()
     */
    public function __construct(private readonly RequestSender $sender)
    {
    }

    /**
     * Current balance of the account. `GET /account_balance`
     *
     * @throws EsimbaException
     */
    public function balance(?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->get('account_balance', [], $options);
    }

    /**
     * One page of the account's transactions, exactly as the server sends it: the records are in
     * `['transactions']['data']`, the page numbers next to them. `GET /transactions`
     *
     * @param string|null $sortField    a field of a transaction record, e.g. created_at (the server's default)
     * @param string|null $commonFilter text to look for across the records, e.g. a part of an ICCID
     *
     * @throws EsimbaException
     */
    public function transactions(
        int $page = 1,
        int $perPage = 25,
        ?string $sortField = null,
        ?SortOrder $sortOrder = null,
        ?string $commonFilter = null,
        ?RequestOptions $options = null,
    ): ApiResponse {
        self::assertPaging($page, $perPage, $sortField, $commonFilter);

        return $this->sender->get('transactions', self::query($page, $perPage, $sortField, $sortOrder, $commonFilter), $options);
    }

    /**
     * Every transaction, one record at a time; the next page is requested only when the loop gets
     * to it, so stopping early costs nothing.
     *
     *     foreach ($esimba->account()->iterateTransactions() as $transaction) { ... }
     *
     * The pages are the server's: a transaction made while the loop runs shifts them, so with the
     * newest first (the default) a record may come twice. For an export sort by created_at with
     * SortOrder::Asc. Every page is one request against the per-minute limit, so take a larger
     * $perPage for a long list.
     *
     * @param int $startPage the page to begin with: to go on after a loop was cut short (by the request limit,
     *                       say), count the records you have read and start from the page after them
     *
     * @return \Generator<int, array<array-key, mixed>>
     *
     * @throws EsimbaException from the loop, when a page cannot be read
     */
    public function iterateTransactions(
        int $perPage = 25,
        ?string $sortField = null,
        ?SortOrder $sortOrder = null,
        ?string $commonFilter = null,
        int $startPage = 1,
        ?RequestOptions $options = null,
    ): \Generator {
        // Checked here, not inside the generator: a wrong argument fails at the call, not at the first loop turn.
        self::assertPaging($startPage, $perPage, $sortField, $commonFilter);

        return $this->pages($startPage, $perPage, $sortField, $sortOrder, $commonFilter, $options);
    }

    /**
     * @return \Generator<int, array<array-key, mixed>>
     */
    private function pages(int $startPage, int $perPage, ?string $sortField, ?SortOrder $sortOrder, ?string $commonFilter, ?RequestOptions $options): \Generator
    {
        $number = 0;
        for ($page = $startPage; ; $page++) {
            $response = $this->sender->get('transactions', self::query($page, $perPage, $sortField, $sortOrder, $commonFilter), $options);

            $paginator = $response['transactions'];
            $records = is_array($paginator) ? ($paginator['data'] ?? null) : null;
            if (! is_array($paginator) || ! is_array($records)) {
                throw self::unexpected($response);
            }

            foreach ($records as $record) {
                if (! is_array($record)) {
                    throw self::unexpected($response);
                }
                yield $number++ => $record;
            }

            $lastPage = $paginator['last_page'] ?? null;
            if ($records === [] || ! is_int($lastPage) || $page >= $lastPage) {
                return;
            }
        }
    }

    private static function assertPaging(int $page, int $perPage, ?string $sortField, ?string $commonFilter): void
    {
        if ($page < 1) {
            throw new InvalidArgumentException('page must be 1 or more');
        }
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new InvalidArgumentException('perPage must be between 1 and ' . self::MAX_PER_PAGE);
        }
        if ($sortField !== null && trim($sortField) === '') {
            throw new InvalidArgumentException('sortField must not be empty');
        }
        if ($commonFilter !== null && trim($commonFilter) === '') {
            throw new InvalidArgumentException('commonFilter must not be empty');
        }
    }

    /**
     * @return array<string, int|string>
     */
    private static function query(int $page, int $perPage, ?string $sortField, ?SortOrder $sortOrder, ?string $commonFilter): array
    {
        $query = ['page' => $page, 'per_page' => $perPage];
        if ($sortField !== null) {
            $query['sort_field'] = $sortField;
        }
        if ($sortOrder !== null) {
            $query['sort_order'] = $sortOrder->value;
        }
        if ($commonFilter !== null) {
            $query['common_filter'] = $commonFilter;
        }

        return $query;
    }

    private static function unexpected(ApiResponse $response): ApiException
    {
        return new ApiException(
            'The API answered the transactions request without a page of records',
            null,
            $response->httpStatus(),
            $response->requestId(),
            [],
            (string) json_encode($response->toArray()),
        );
    }
}
