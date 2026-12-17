<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\LineStatus;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;
use Esimba\Sdk\SortOrder;

/**
 * Lines (SIM and eSIM cards) of the account: reading them and managing one by its ICCID.
 * New lines are ordered with Esimba::orders().
 *
 * A line that does not exist and a line of another account are answered the same way, as a rule
 * with a NotFoundException and the code line_not_found.
 */
final class LinesService
{
    /** The smallest automatic refill the server accepts. */
    private const int MIN_AUTO_REFILL_MB = 500;

    private const int REASON_MIN_LENGTH = 4;

    private const int REASON_MAX_LENGTH = 191;

    /**
     * @internal use Esimba::lines()
     */
    public function __construct(private readonly RequestSender $sender)
    {
    }

    /**
     * One page of the account's lines, as the server sends it: the records are in
     * `['sim_cards']['items']`, the page numbers next to them. `GET /lines`
     *
     * @param bool|null $autoRefill only lines with automatic refill on (true) or off (false)
     * @param bool      $esimOnly   leave physical SIM cards out
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function list(
        int $page = 1,
        int $perPage = 25,
        ?LineStatus $status = null,
        ?bool $autoRefill = null,
        bool $esimOnly = false,
        ?RequestOptions $options = null,
    ): ApiResponse {
        return $this->sender->get('lines', self::listQuery($page, $perPage, $status, $autoRefill, $esimOnly), $options);
    }

    /**
     * Every line, one record at a time; the next page is requested only when the loop gets to it.
     *
     *     foreach ($esimba->lines()->iterate(status: LineStatus::Activated) as $line) { ... }
     *
     * Every page is one request against the per-minute limit, so take a larger $perPage for a
     * long list. A line created while the loop runs may shift the pages.
     *
     * @param int $startPage the page to begin with, to go on after a loop was cut short
     *
     * @return \Generator<int, array<array-key, mixed>>
     *
     * @throws EsimbaException from the loop, when a page cannot be read
     */
    public function iterate(
        int $perPage = 25,
        ?LineStatus $status = null,
        ?bool $autoRefill = null,
        bool $esimOnly = false,
        int $startPage = 1,
        ?RequestOptions $options = null,
    ): \Generator {
        // Checked here, not inside the generator: a wrong argument fails at the call, not at the first loop turn.
        Arguments::page($startPage, 'startPage');
        self::listQuery($startPage, $perPage, $status, $autoRefill, $esimOnly);

        return RecordPages::walk(
            $startPage,
            fn (int $page): ApiResponse => $this->sender->get('lines', self::listQuery($page, $perPage, $status, $autoRefill, $esimOnly), $options),
            'sim_cards',
            'items',
        );
    }

    /**
     * The values the list of lines can be narrowed by, with their names. `GET /lines/filter_data`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function filterData(?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->get('lines/filter_data', [], $options);
    }

    /**
     * One line with its balance, bundles and settings. `GET /line/{iccid}/get_details`
     *
     * To install an eSIM, take `['sim_card']['lpa_code']`: the server gives no QR image, draw one
     * from that string.
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function get(string $iccid, ?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->get(self::path($iccid, 'get_details'), [], $options);
    }

    /**
     * Refills the line can buy now. `GET /line/{iccid}/available_refills`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function availableRefills(string $iccid, ?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->get(self::path($iccid, 'available_refills'), [], $options);
    }

    /**
     * One page of the line's transactions; the records are in `['transactions']['data']`.
     * `GET /line/{iccid}/transactions`
     *
     * The server looks the ICCID up as a part of the text: pass the full ICCID, a shorter value
     * also brings transactions of the account's other lines. An unknown ICCID gives an empty
     * page, not an error.
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function transactions(
        string $iccid,
        int $page = 1,
        int $perPage = 25,
        ?string $sortField = null,
        ?SortOrder $sortOrder = null,
        ?RequestOptions $options = null,
    ): ApiResponse {
        return $this->sender->get(self::path($iccid, 'transactions'), Arguments::sortedPage($page, $perPage, $sortField, $sortOrder), $options);
    }

    /**
     * One page of what was changed on the line and by whom; the records are in
     * `['audit_logs']['data']`. `GET /line/{iccid}/audit_logs`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function auditLogs(
        string $iccid,
        int $page = 1,
        int $perPage = 25,
        ?string $sortField = null,
        ?SortOrder $sortOrder = null,
        ?RequestOptions $options = null,
    ): ApiResponse {
        return $this->sender->get(self::path($iccid, 'audit_logs'), Arguments::sortedPage($page, $perPage, $sortField, $sortOrder), $options);
    }

    /**
     * Adds data (and, for bundles that have them, minutes and messages) to the line and charges
     * the account. `POST /line/{iccid}/refill`
     *
     * The call carries an Idempotency-Key, and the SDK waits at least 90 seconds for it. It is sent again by itself
     * only when the first try certainly did not start. Give it a key of your own, made with
     * Esimba::newIdempotencyKey() and saved before the call, one key for one refill of one line:
     * without it a job that is run again refills twice.
     *
     * When the call fails, `$e->certainlyNotPerformed()` tells whether it may simply be made again.
     * When it is false the refill may have gone through: look at the line and its transactions
     * first. Repeating the call with the same key is safe when the first try ended well (the
     * server answers with its result, for 24 hours) and for about half a minute while it is still
     * running (the server answers idempotency_conflict). A first try that failed half-way, or one
     * that runs longer, is carried out again. The key the failed call went with is in the
     * exception: `$e->idempotencyKey()`.
     *
     * @param int|null $amountMb     megabytes; give this, $amountDays, or both, as the refill is sold
     * @param int|null $voiceMinutes minutes, -1 for unlimited
     * @param int|null $smsCount     messages, -1 for unlimited
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function refill(
        string $iccid,
        ?int $amountMb = null,
        ?int $amountDays = null,
        ?int $voiceMinutes = null,
        ?int $smsCount = null,
        ?RequestOptions $options = null,
    ): ApiResponse {
        if ($amountMb === null && $amountDays === null) {
            throw new InvalidArgumentException('Give amountMb, amountDays, or both');
        }
        self::positive($amountMb, 'amountMb');
        self::positive($amountDays, 'amountDays');
        Arguments::allowance($voiceMinutes, 'voiceMinutes');
        Arguments::allowance($smsCount, 'smsCount');

        $body = self::withoutNulls([
            'amount_mb'     => $amountMb,
            'amount_days'   => $amountDays,
            'voice_minutes' => $voiceMinutes,
            'sms_count'     => $smsCount,
        ]);

        return $this->sender->post(self::path($iccid, 'refill'), $body, $options, acceptsIdempotencyKey: true);
    }

    /**
     * Puts a bundle on a physical SIM card that has none yet (a card from the account's inventory);
     * with $amountMb it is refilled and charged at once, without it nothing is charged. `POST /line/{iccid}/add_plan`
     *
     * It is not a way to change the bundle of a line in use. The server refuses an eSIM and a
     * card that already has a bundle with the code invalid_parameter, and a bundle that cannot be
     * put on a card this way with bundle_not_found.
     *
     * Carries an Idempotency-Key and is repeated the same careful way as refill().
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function addPlan(string $iccid, int $bundleId, ?int $amountMb = null, ?RequestOptions $options = null): ApiResponse
    {
        if ($bundleId < 1) {
            throw new InvalidArgumentException('bundleId must be a positive number');
        }
        self::positive($amountMb, 'amountMb');

        return $this->sender->post(self::path($iccid, 'add_plan'), self::withoutNulls(['bundle_id' => $bundleId, 'amount_mb' => $amountMb]), $options, acceptsIdempotencyKey: true);
    }

    /**
     * Makes the line refill itself when its data runs low. `POST /line/{iccid}/turn_on_auto_refill`
     *
     * @param int        $amountMb          megabytes of each automatic refill, 500 or more
     * @param float|null $billProtectAmount the most the automatic refills may cost, more than 0; null for no
     *                                      limit of the line's own
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function turnOnAutoRefill(
        string $iccid,
        int $amountMb,
        ?int $amountDays = null,
        ?float $billProtectAmount = null,
        ?int $voiceMinutes = null,
        ?int $smsCount = null,
        ?RequestOptions $options = null,
    ): ApiResponse {
        if ($amountMb < self::MIN_AUTO_REFILL_MB) {
            throw new InvalidArgumentException('amountMb must be ' . self::MIN_AUTO_REFILL_MB . ' or more');
        }
        self::positive($amountDays, 'amountDays');
        if ($billProtectAmount !== null && (! is_finite($billProtectAmount) || $billProtectAmount <= 0)) {
            throw new InvalidArgumentException('billProtectAmount must be more than 0, or null for no limit');
        }
        Arguments::allowance($voiceMinutes, 'voiceMinutes');
        Arguments::allowance($smsCount, 'smsCount');

        $body = self::withoutNulls([
            'amount_mb'           => $amountMb,
            'amount_days'         => $amountDays,
            'bill_protect_amount' => $billProtectAmount,
            'voice_minutes'       => $voiceMinutes,
            'sms_count'           => $smsCount,
        ]);

        return $this->sender->post(self::path($iccid, 'turn_on_auto_refill'), $body, $options);
    }

    /**
     * `PUT /line/{iccid}/turn_off_auto_refill`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function turnOffAutoRefill(string $iccid, ?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->put(self::path($iccid, 'turn_off_auto_refill'), [], $options);
    }

    /**
     * Your own note on the line; null clears it. `PUT /line/{iccid}/update_notes`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function updateNotes(string $iccid, ?string $notes, ?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->put(self::path($iccid, 'update_notes'), ['notes' => $notes], $options);
    }

    /**
     * The day the line is switched off; today or a past day switches it off at once.
     * `PUT /line/{iccid}/deactivation_date`
     *
     * @param \DateTimeInterface|string $date a date, or a string as Y-m-d ("2026-12-31"). Of a date object the
     *                                        calendar day in its own time zone is sent; the server reads the day as UTC
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function setDeactivationDate(string $iccid, \DateTimeInterface|string $date, ?RequestOptions $options = null): ApiResponse
    {
        if ($date instanceof \DateTimeInterface) {
            $date = $date->format('Y-m-d');
        } else {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException('date must be a real date written as Y-m-d, e.g. 2026-12-31');
            }
        }

        return $this->sender->put(self::path($iccid, 'deactivation_date'), ['deactivation_date' => $date], $options);
    }

    /**
     * Blocks the line at the operator. `POST /line/{iccid}/block`
     *
     * Whether a blocked line can be restored depends on its bundle: see `block_tier` in the line's
     * details.
     *
     * @param string $reason why, 4 to 191 characters; kept in the line's history
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function block(string $iccid, string $reason, ?RequestOptions $options = null): ApiResponse
    {
        // The server trims the text before it counts.
        $reason = trim($reason);
        $length = preg_match_all('/./us', $reason);
        if ($length === false || $length < self::REASON_MIN_LENGTH || $length > self::REASON_MAX_LENGTH) {
            throw new InvalidArgumentException('reason must be ' . self::REASON_MIN_LENGTH . ' to ' . self::REASON_MAX_LENGTH . ' characters of valid UTF-8');
        }

        return $this->sender->post(self::path($iccid, 'block'), ['reason' => $reason], $options);
    }

    /**
     * Takes the block off. `POST /line/{iccid}/restore`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function restore(string $iccid, ?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->post(self::path($iccid, 'restore'), [], $options);
    }

    private static function path(string $iccid, string $action): string
    {
        return RequestSender::path('line/%s/' . $action, Arguments::iccid($iccid));
    }

    /**
     * @return array<string, int>
     */
    private static function listQuery(int $page, int $perPage, ?LineStatus $status, ?bool $autoRefill, bool $esimOnly): array
    {
        Arguments::page($page);
        Arguments::perPage($perPage);

        $query = ['page' => $page, 'per_page' => $perPage];
        if ($status !== null) {
            $query['status_id'] = $status->value;
        }
        if ($autoRefill !== null) {
            $query['auto_refills_status_id'] = $autoRefill ? 1 : 0;
        }
        if ($esimOnly) {
            $query['esim_only'] = 1;
        }

        return $query;
    }

    private static function positive(?int $value, string $name): void
    {
        if ($value !== null && $value < 1) {
            throw new InvalidArgumentException($name . ' must be 1 or more');
        }
    }

    /**
     * @param array<string, int|float|null> $body
     *
     * @return array<string, int|float>
     */
    private static function withoutNulls(array $body): array
    {
        return array_filter($body, static fn (int|float|null $value): bool => $value !== null);
    }
}
