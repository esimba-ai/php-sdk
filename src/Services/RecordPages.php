<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\UnexpectedResponseException;
use Esimba\Sdk\Response\ApiResponse;

/**
 * Walks a paged list one record at a time, asking for the next page only when the loop gets to
 * it. The lists differ in where they keep the records (`transactions.data`, `sim_cards.items`);
 * the page numbers are named the same.
 *
 * A page that does not say which page is the last is an error, not the end of the list: a loop
 * that stopped there would hand over a part of the records as all of them.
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

            // Asked about, not read: an answer without the list must end as the error below, not as a warning.
            $list = $response[$listKey] ?? null;
            $records = is_array($list) ? ($list[$recordsKey] ?? null) : null;
            if (! is_array($list) || ! is_array($records)) {
                throw self::unexpected($response, 'without a page of records in "' . $listKey . '"');
            }
            $lastPage = $list['last_page'] ?? null;
            if (! is_int($lastPage)) {
                throw self::unexpected($response, 'without the number of the last page in "' . $listKey . '"');
            }

            foreach ($records as $record) {
                if (! is_array($record)) {
                    throw self::unexpected($response, 'with a record that is not an object in "' . $listKey . '"');
                }
                yield $number++ => $record;
            }

            if ($records === [] || $page >= $lastPage) {
                return;
            }
        }
    }

    private static function unexpected(ApiResponse $response, string $how): UnexpectedResponseException
    {
        return new UnexpectedResponseException(
            'The API answered ' . $how,
            $response->httpStatus(),
            $response->requestId(),
            (string) json_encode($response->toArray()),
        );
    }
}
