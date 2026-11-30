<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Response\ApiResponse;

/**
 * Walks a paged list one record at a time, asking for the next page only when the loop gets to
 * it. The lists differ in where they keep the records (`transactions.data`, `sim_cards.items`);
 * the page numbers are named the same.
 *
 * @internal
 */
final class RecordPages
{
    /**
     * @param \Closure(int): ApiResponse $fetch       reads the page with the given number
     * @param string                     $listKey     the field of the answer that holds the page
     * @param string                     $recordsKey  the field of the page that holds the records
     *
     * @return \Generator<int, array<array-key, mixed>>
     */
    public static function walk(int $startPage, \Closure $fetch, string $listKey, string $recordsKey): \Generator
    {
        $number = 0;
        for ($page = $startPage; ; $page++) {
            $response = $fetch($page);

            $list = $response[$listKey];
            $records = is_array($list) ? ($list[$recordsKey] ?? null) : null;
            if (! is_array($list) || ! is_array($records)) {
                throw self::unexpected($response, $listKey);
            }

            foreach ($records as $record) {
                if (! is_array($record)) {
                    throw self::unexpected($response, $listKey);
                }
                yield $number++ => $record;
            }

            $lastPage = $list['last_page'] ?? null;
            if ($records === [] || ! is_int($lastPage) || $page >= $lastPage) {
                return;
            }
        }
    }

    private static function unexpected(ApiResponse $response, string $listKey): ApiException
    {
        return new ApiException(
            'The API answered without a page of records in "' . $listKey . '"',
            null,
            $response->httpStatus(),
            $response->requestId(),
            [],
            (string) json_encode($response->toArray()),
        );
    }
}
