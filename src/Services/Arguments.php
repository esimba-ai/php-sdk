<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\SortOrder;

/**
 * Checks shared by the services: what can be told to be wrong before a request is spent on it.
 *
 * @internal
 */
final class Arguments
{
    private const int MAX_PER_PAGE = 1000;

    public static function iccid(string $iccid): string
    {
        if (preg_match('/\A[0-9A-Za-z]{1,32}\z/', $iccid) !== 1) {
            throw new InvalidArgumentException('iccid must be 1 to 32 digits or letters');
        }

        return $iccid;
    }

    public static function page(int $page, string $name = 'page'): void
    {
        if ($page < 1) {
            throw new InvalidArgumentException($name . ' must be 1 or more');
        }
    }

    public static function perPage(int $perPage): void
    {
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new InvalidArgumentException('perPage must be between 1 and ' . self::MAX_PER_PAGE);
        }
    }

    public static function notBlank(?string $value, string $name): void
    {
        if ($value !== null && trim($value) === '') {
            throw new InvalidArgumentException($name . ' must not be empty');
        }
    }

    /** Minutes or messages: null (not given), 0 or more, or -1 for unlimited. */
    public static function allowance(?int $value, string $name): void
    {
        if ($value !== null && $value < -1) {
            throw new InvalidArgumentException($name . ' must be 0 or more, or -1 for unlimited');
        }
    }

    /**
     * The query of a page of records sorted the server's way.
     *
     * @return array<string, int|string>
     */
    public static function sortedPage(int $page, int $perPage, ?string $sortField, ?SortOrder $sortOrder): array
    {
        self::page($page);
        self::perPage($perPage);
        self::notBlank($sortField, 'sortField');

        $query = ['page' => $page, 'per_page' => $perPage];
        if ($sortField !== null) {
            $query['sort_field'] = $sortField;
        }
        if ($sortOrder !== null) {
            $query['sort_order'] = $sortOrder->value;
        }

        return $query;
    }
}
