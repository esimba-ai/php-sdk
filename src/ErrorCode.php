<?php

declare(strict_types=1);

namespace Esimba\Sdk;

/**
 * Every refusal code the API can answer with (`error_info.code`). Kept in step with the server's
 * list by tools/check-error-codes.php. Compare ApiException::errorCode() against these constants.
 */
final class ErrorCode
{
    public const string USER_DEACTIVATED = 'user_deactivated';
    public const string OTP_EXPIRED = 'otp_expired';
    public const string OTP_INVALID = 'otp_invalid';
    public const string CHECKOUT_REJECTED = 'checkout_rejected';
    public const string PAYMENT_FAILED = 'payment_failed';
    public const string UNAUTHENTICATED = 'unauthenticated';
    public const string ACCOUNT_SUSPENDED = 'account_suspended';
    public const string FORBIDDEN = 'forbidden';
    public const string LINE_BLOCK_REFUSED_BY_ROLE = 'line_block_refused_by_role';
    public const string LINE_BLOCK_REFUSED_BY_OPERATOR = 'line_block_refused_by_operator';
    public const string LINE_NOT_FOUND = 'line_not_found';
    public const string BUNDLE_NOT_FOUND = 'bundle_not_found';
    public const string BUNDLE_FAMILY_NOT_FOUND = 'bundle_family_not_found';
    public const string REQUEST_NOT_FOUND = 'request_not_found';
    public const string PAYMENT_NOT_FOUND = 'payment_not_found';
    public const string REFILLS_NOT_FOUND = 'refills_not_found';
    public const string NOT_FOUND = 'not_found';
    public const string METHOD_NOT_ALLOWED = 'method_not_allowed';
    public const string VALIDATION_FAILED = 'validation_failed';
    public const string INVALID_PARAMETER = 'invalid_parameter';
    public const string BAD_REQUEST = 'bad_request';
    public const string INVALID_COUNTRY_CODE = 'invalid_country_code';
    public const string REFILL_NOT_AVAILABLE = 'refill_not_available';
    public const string REFILL_AMOUNT_BELOW_MINIMUM = 'refill_amount_below_minimum';
    public const string BUNDLE_OUT_OF_STOCK = 'bundle_out_of_stock';
    public const string BUNDLE_ARCHIVED = 'bundle_archived';
    public const string BUNDLE_NOT_PURCHASABLE = 'bundle_not_purchasable';
    public const string BUNDLE_TYPE_NOT_AVAILABLE = 'bundle_type_not_available';
    public const string BUNDLE_TYPE_NOT_SUPPORTED = 'bundle_type_not_supported';
    public const string ASYNC_ORDER_REQUIRED = 'async_order_required';
    public const string SYNC_ORDER_REQUIRED = 'sync_order_required';
    public const string ORDER_LIMIT_EXCEEDED = 'order_limit_exceeded';
    /**
     * Not a refusal of a request: it comes inside the result of an asynchronous order that failed,
     * in an answer with HTTP 200. See OrderFailedException::errorCode().
     */
    public const string ORDER_FAILED = 'order_failed';
    public const string FIRST_TOP_UP_REQUIRED = 'first_top_up_required';
    public const string BILLING_PROTECTION_EXCEEDED = 'billing_protection_exceeded';
    public const string PAYMENT_METHOD_MISSING = 'payment_method_missing';
    public const string PARTNER_PAYMENTS_DISABLED = 'partner_payments_disabled';
    public const string PAYMENT_FLOW_NOT_AVAILABLE = 'payment_flow_not_available';
    public const string ORDER_ID_REUSED = 'order_id_reused';
    public const string LINE_BLOCKED = 'line_blocked';
    public const string LINE_NOT_REFILLABLE = 'line_not_refillable';
    public const string LINE_ALREADY_BLOCKED = 'line_already_blocked';
    public const string LINE_NOT_BLOCKED = 'line_not_blocked';
    public const string REFUND_ALREADY_IN_PROGRESS = 'refund_already_in_progress';
    public const string IDEMPOTENCY_KEY_INVALID = 'idempotency_key_invalid';
    public const string IDEMPOTENCY_KEY_MISMATCH = 'idempotency_key_mismatch';
    public const string IDEMPOTENCY_CONFLICT = 'idempotency_conflict';
    public const string RATE_LIMITED = 'rate_limited';
    public const string TEMPORARILY_UNAVAILABLE = 'temporarily_unavailable';
    public const string INTERNAL_ERROR = 'internal_error';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $codes = [];
        foreach ((new \ReflectionClass(self::class))->getConstants() as $value) {
            if (is_string($value)) {
                $codes[] = $value;
            }
        }

        return $codes;
    }

    private function __construct()
    {
    }
}
