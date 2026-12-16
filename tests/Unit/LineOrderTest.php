<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\BundleKind;
use Esimba\Sdk\BundlePreference;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\LineOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LineOrderTest extends TestCase
{
    public function testAnOrderForABundleSendsOnlyWhatWasGiven(): void
    {
        self::assertSame(['bundle_id' => 42, 'count' => 1], LineOrder::forBundle(42)->toArray());
        self::assertSame(
            ['bundle_id' => 42, 'count' => 3, 'refill_mb' => 1024, 'refill_days' => 30, 'add_in_inventory' => true, 'voice_minutes' => -1, 'sms_count' => 0],
            LineOrder::forBundle(42, 1024, 30, 3, true, -1, 0)->toArray(),
        );
    }

    public function testAnOrderByCountrySendsTheFilters(): void
    {
        self::assertSame(
            ['filters' => ['country_code' => 'FR', 'type' => 'travel', 'preference' => 'cheapest'], 'count' => 1, 'refill_mb' => 3072, 'refill_days' => 30],
            LineOrder::byCountry('fr', BundleKind::Travel, 3072, 30, BundlePreference::Cheapest)->toArray(),
        );
        self::assertSame(
            ['filters' => ['country_code' => 'US', 'type' => 'lifetime', 'preference' => 'default'], 'count' => 2, 'refill_mb' => 500],
            LineOrder::byCountry('US', BundleKind::Lifetime, 500, count: 2)->toArray(),
        );
    }

    /**
     * @return iterable<string, array{\Closure(): LineOrder}>
     */
    public static function wrongOrders(): iterable
    {
        yield 'bundle id 0' => [static fn (): LineOrder => LineOrder::forBundle(0)];
        yield 'refill 0 MB' => [static fn (): LineOrder => LineOrder::forBundle(1, 0)];
        yield 'refill 0 days' => [static fn (): LineOrder => LineOrder::forBundle(1, 100, 0)];
        yield 'count 0' => [static fn (): LineOrder => LineOrder::forBundle(1, 100, count: 0)];
        yield 'voice -2' => [static fn (): LineOrder => LineOrder::forBundle(1, 100, voiceMinutes: -2)];
        yield 'sms -2' => [static fn (): LineOrder => LineOrder::forBundle(1, 100, smsCount: -2)];
        yield 'country of three letters' => [static fn (): LineOrder => LineOrder::byCountry('FRA', BundleKind::Lifetime, 100)];
        yield 'country with a line break' => [static fn (): LineOrder => LineOrder::byCountry("FR\n", BundleKind::Lifetime, 100)];
        yield 'travel without days' => [static fn (): LineOrder => LineOrder::byCountry('FR', BundleKind::Travel, 100)];
    }

    /**
     * @param \Closure(): LineOrder $make
     */
    #[DataProvider('wrongOrders')]
    public function testAWrongOrderIsRefusedWhenItIsMade(\Closure $make): void
    {
        $this->expectException(InvalidArgumentException::class);

        $make();
    }
}
