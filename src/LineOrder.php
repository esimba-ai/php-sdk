<?php

declare(strict_types=1);

namespace Esimba\Sdk;

use Esimba\Sdk\Exception\InvalidArgumentException;

/**
 * What to order: lines of a named bundle, or of whichever bundle fits a country.
 *
 *     LineOrder::forBundle(42, refillMb: 1024)
 *     LineOrder::byCountry('FR', BundleKind::Travel, refillMb: 3072, refillDays: 30)
 */
final readonly class LineOrder
{
    /**
     * @param array<string, mixed> $body
     */
    private function __construct(private array $body)
    {
    }

    /**
     * @param int|null $refillMb       megabytes of the refill to start with; required by the synchronous order,
     *                                 optional for the asynchronous one
     * @param int|null $refillDays     days of the refill, for bundles sold by days
     * @param int      $count          how many lines
     * @param bool     $addInInventory keep the lines in the account's inventory
     * @param int|null $voiceMinutes   minutes to add, -1 for unlimited; only for bundles with voice
     * @param int|null $smsCount       messages to add, -1 for unlimited; only for bundles with SMS
     *
     * @throws InvalidArgumentException
     */
    public static function forBundle(
        int $bundleId,
        ?int $refillMb = null,
        ?int $refillDays = null,
        int $count = 1,
        bool $addInInventory = false,
        ?int $voiceMinutes = null,
        ?int $smsCount = null,
    ): self {
        if ($bundleId < 1) {
            throw new InvalidArgumentException('bundleId must be a positive number');
        }

        return new self(['bundle_id' => $bundleId] + self::common($refillMb, $refillDays, $count, $addInInventory, $voiceMinutes, $smsCount));
    }

    /**
     * @param string $countryCode two letters, ISO 3166-1 alpha-2 ("FR")
     * @param int    $refillMb    megabytes of the refill to start with
     * @param int|null $refillDays days of the refill; required for BundleKind::Travel
     *
     * @throws InvalidArgumentException
     */
    public static function byCountry(
        string $countryCode,
        BundleKind $type,
        int $refillMb,
        ?int $refillDays = null,
        BundlePreference $preference = BundlePreference::Default,
        int $count = 1,
        bool $addInInventory = false,
        ?int $voiceMinutes = null,
        ?int $smsCount = null,
    ): self {
        if (preg_match('/\A[A-Za-z]{2}\z/', $countryCode) !== 1) {
            throw new InvalidArgumentException('countryCode must be two letters, e.g. FR');
        }
        if ($type === BundleKind::Travel && $refillDays === null) {
            throw new InvalidArgumentException('refillDays is required for a travel bundle');
        }

        $filters = ['country_code' => strtoupper($countryCode), 'type' => $type->value, 'preference' => $preference->value];

        return new self(['filters' => $filters] + self::common($refillMb, $refillDays, $count, $addInInventory, $voiceMinutes, $smsCount));
    }

    /**
     * The request body, with the server's field names.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->body;
    }

    /**
     * @return array<string, mixed>
     */
    private static function common(?int $refillMb, ?int $refillDays, int $count, bool $addInInventory, ?int $voiceMinutes, ?int $smsCount): array
    {
        if ($refillMb !== null && $refillMb < 1) {
            throw new InvalidArgumentException('refillMb must be 1 or more');
        }
        if ($refillDays !== null && $refillDays < 1) {
            throw new InvalidArgumentException('refillDays must be 1 or more');
        }
        if ($count < 1) {
            throw new InvalidArgumentException('count must be 1 or more');
        }
        if ($voiceMinutes !== null && $voiceMinutes < -1) {
            throw new InvalidArgumentException('voiceMinutes must be 0 or more, or -1 for unlimited');
        }
        if ($smsCount !== null && $smsCount < -1) {
            throw new InvalidArgumentException('smsCount must be 0 or more, or -1 for unlimited');
        }

        $body = ['count' => $count];
        if ($refillMb !== null) {
            $body['refill_mb'] = $refillMb;
        }
        if ($refillDays !== null) {
            $body['refill_days'] = $refillDays;
        }
        if ($addInInventory) {
            $body['add_in_inventory'] = true;
        }
        if ($voiceMinutes !== null) {
            $body['voice_minutes'] = $voiceMinutes;
        }
        if ($smsCount !== null) {
            $body['sms_count'] = $smsCount;
        }

        return $body;
    }
}
