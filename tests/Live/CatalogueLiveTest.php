<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Live;

use Esimba\Sdk\BundleType;
use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Tests\Unit\Support\ArrayCache;

final class CatalogueLiveTest extends LiveTestCase
{
    public function testDictionariesAreAnswered(): void
    {
        $bundles = self::esimba()->bundles();

        $countries = $bundles->countries()['countries'];
        $regions = $bundles->regions()['regions'];
        $networks = $bundles->networkProviders()['network_providers'];
        $productTypes = $bundles->productTypes()['product_types'];
        $devices = $bundles->esimEnabledDevices()['data'];

        self::assertIsArray($countries);
        self::assertIsArray($regions);
        self::assertIsArray($networks);
        self::assertIsArray($productTypes);
        self::assertIsArray($devices);
        self::assertNotSame([], $countries);
        self::note(sprintf('countries: %d, regions: %d, networks: %d, product types: %d, device groups: %d', count($countries), count($regions), count($networks), count($productTypes), count($devices)));
    }

    public function testBundleListOneBundleAndAMissingOne(): void
    {
        $bundles = self::esimba()->bundles();

        $list = $bundles->list()['bundles'];
        self::assertIsArray($list);
        self::assertNotSame([], $list, 'The account has no bundles to sell');
        $first = $list[0] ?? null;
        self::assertIsArray($first);
        self::assertIsInt($first['id'] ?? null);

        $one = $bundles->get($first['id']);
        self::assertIsArray($one['bundle']);
        self::assertSame($first['id'], $one['bundle']['id'] ?? null);

        $ofType = $bundles->byType(BundleType::Regional);
        self::assertIsArray($ofType['bundles']);
        self::note(sprintf('bundles: %d; bundle %d fields: %s; regional: %d', count($list), $first['id'], implode(', ', array_keys($one['bundle'])), count($ofType['bundles'])));

        try {
            $bundles->get(999_999_999);
            self::fail('Expected a NotFoundException');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->httpStatus());
            self::note('missing bundle code: ' . ($e->errorCode() ?? 'none (a server without error codes)'));
            if ($e->errorCode() !== null) {
                self::assertSame(ErrorCode::BUNDLE_NOT_FOUND, $e->errorCode());
            }
        }
    }

    public function testTheCatalogueIsReadOnceWithACache(): void
    {
        $bundles = self::esimba(new ArrayCache())->bundles();

        $started = microtime(true);
        $first = $bundles->list();
        $firstTook = microtime(true) - $started;

        $started = microtime(true);
        $second = $bundles->list();
        $secondTook = microtime(true) - $started;

        self::assertFalse($first->isFromCache());
        self::assertTrue($second->isFromCache());
        self::assertSame($first->toArray(), $second->toArray());
        self::assertSame($first->requestId(), $second->requestId());
        self::note(sprintf('bundle list: %.2f s from the server, %.4f s from the cache', $firstTook, $secondTook));
    }

    public function testTransactionsPageAndLoop(): void
    {
        $account = self::esimba()->account();

        $page = $account->transactions(1, 5)['transactions'];
        self::assertIsArray($page);
        self::assertIsArray($page['data'] ?? null);
        self::assertSame(1, $page['current_page'] ?? null);
        self::assertIsInt($page['last_page'] ?? null);

        $seen = 0;
        foreach ($account->iterateTransactions(5) as $record) {
            self::assertNotSame([], $record);
            if (++$seen >= 12) {
                break;
            }
        }
        self::note(sprintf('transactions: total %s, pages %d, read in the loop: %d', is_scalar($page['total'] ?? null) ? (string) $page['total'] : '?', $page['last_page'], $seen));
    }
}
