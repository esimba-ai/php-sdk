<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\AuthenticationException;
use Esimba\Sdk\Exception\BundleUnavailableException;
use Esimba\Sdk\Exception\IdempotencyException;
use Esimba\Sdk\Exception\InvalidRequestException;
use Esimba\Sdk\Exception\LineStateException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Exception\PaymentException;
use Esimba\Sdk\Exception\PermissionException;
use Esimba\Sdk\Exception\RateLimitException;
use Esimba\Sdk\Exception\ServerException;

/**
 * Tells a refusal from a success and turns it into the matching exception.
 *
 * A refusal is not only a 4xx/5xx: some arrive as HTTP 200 with `ack: fail`, and a redirect is one as well. The reason is read
 * from `error_info`, then from a root `code`, and only for servers that send neither — from the
 * older shapes of the body and the HTTP status.
 *
 * @internal
 */
final class ErrorParser
{
    /** @var array<string, class-string<ApiException>> */
    public const array CLASS_BY_CODE = [
        ErrorCode::UNAUTHENTICATED                => AuthenticationException::class,
        ErrorCode::OTP_EXPIRED                    => AuthenticationException::class,
        ErrorCode::OTP_INVALID                    => AuthenticationException::class,

        ErrorCode::FORBIDDEN                      => PermissionException::class,
        ErrorCode::ACCOUNT_SUSPENDED              => PermissionException::class,
        ErrorCode::USER_DEACTIVATED               => PermissionException::class,
        ErrorCode::LINE_BLOCK_REFUSED_BY_ROLE     => PermissionException::class,
        ErrorCode::LINE_BLOCK_REFUSED_BY_OPERATOR => PermissionException::class,

        ErrorCode::LINE_NOT_FOUND                 => NotFoundException::class,
        ErrorCode::BUNDLE_NOT_FOUND               => NotFoundException::class,
        ErrorCode::BUNDLE_FAMILY_NOT_FOUND        => NotFoundException::class,
        ErrorCode::REQUEST_NOT_FOUND              => NotFoundException::class,
        ErrorCode::PAYMENT_NOT_FOUND              => NotFoundException::class,
        ErrorCode::REFILLS_NOT_FOUND              => NotFoundException::class,
        ErrorCode::NOT_FOUND                      => NotFoundException::class,

        ErrorCode::VALIDATION_FAILED              => InvalidRequestException::class,
        ErrorCode::INVALID_PARAMETER              => InvalidRequestException::class,
        ErrorCode::BAD_REQUEST                    => InvalidRequestException::class,
        ErrorCode::INVALID_COUNTRY_CODE           => InvalidRequestException::class,
        ErrorCode::REFILL_NOT_AVAILABLE           => InvalidRequestException::class,
        ErrorCode::REFILL_AMOUNT_BELOW_MINIMUM    => InvalidRequestException::class,
        ErrorCode::METHOD_NOT_ALLOWED             => InvalidRequestException::class,
        // The bundle is there to be sold; it is the call that has to change: the other of create()
        // and createAsync(), or fewer lines in one order.
        ErrorCode::ASYNC_ORDER_REQUIRED           => InvalidRequestException::class,
        ErrorCode::SYNC_ORDER_REQUIRED            => InvalidRequestException::class,
        ErrorCode::ORDER_LIMIT_EXCEEDED           => InvalidRequestException::class,

        ErrorCode::BUNDLE_OUT_OF_STOCK            => BundleUnavailableException::class,
        ErrorCode::BUNDLE_ARCHIVED                => BundleUnavailableException::class,
        ErrorCode::BUNDLE_NOT_PURCHASABLE         => BundleUnavailableException::class,
        ErrorCode::BUNDLE_TYPE_NOT_AVAILABLE      => BundleUnavailableException::class,
        ErrorCode::BUNDLE_TYPE_NOT_SUPPORTED      => BundleUnavailableException::class,

        ErrorCode::PAYMENT_FAILED                 => PaymentException::class,
        ErrorCode::CHECKOUT_REJECTED              => PaymentException::class,
        ErrorCode::FIRST_TOP_UP_REQUIRED          => PaymentException::class,
        ErrorCode::BILLING_PROTECTION_EXCEEDED    => PaymentException::class,
        ErrorCode::PAYMENT_METHOD_MISSING         => PaymentException::class,
        ErrorCode::PARTNER_PAYMENTS_DISABLED      => PaymentException::class,
        ErrorCode::PAYMENT_FLOW_NOT_AVAILABLE     => PaymentException::class,

        ErrorCode::LINE_BLOCKED                   => LineStateException::class,
        ErrorCode::LINE_NOT_REFILLABLE            => LineStateException::class,
        ErrorCode::LINE_ALREADY_BLOCKED           => LineStateException::class,
        ErrorCode::LINE_NOT_BLOCKED               => LineStateException::class,
        ErrorCode::REFUND_ALREADY_IN_PROGRESS     => LineStateException::class,

        ErrorCode::IDEMPOTENCY_KEY_INVALID        => IdempotencyException::class,
        ErrorCode::IDEMPOTENCY_KEY_MISMATCH       => IdempotencyException::class,
        ErrorCode::IDEMPOTENCY_CONFLICT           => IdempotencyException::class,
        // A payment's order_id sent again with other details: a repeat that does not match, not a refusal about money.
        ErrorCode::ORDER_ID_REUSED                => IdempotencyException::class,

        ErrorCode::RATE_LIMITED                   => RateLimitException::class,

        ErrorCode::INTERNAL_ERROR                 => ServerException::class,
        ErrorCode::TEMPORARILY_UNAVAILABLE        => ServerException::class,
    ];

    /** Where the older refusal shapes keep their text, in the order they are looked at. */
    private const array MESSAGE_FIELDS = ['reason', 'message', 'error', 'detail'];

    /**
     * @param mixed $decoded the response body decoded from JSON, or null when it is not JSON
     *
     * @return ApiException|null null when the response is not a refusal
     */
    public function toException(Response $response, mixed $decoded): ?ApiException
    {
        $body = is_array($decoded) ? $decoded : [];
        $info = is_array($body['error_info'] ?? null) ? $body['error_info'] : [];

        $infoCode = is_string($info['code'] ?? null) && $info['code'] !== '' ? $info['code'] : null;

        // Anything outside 2xx is a refusal too: a redirect means base_url points at the wrong place.
        $looksLikeRefusal = $response->status < 200
            || $response->status >= 300
            || in_array($body['ack'] ?? null, ['fail', 'error'], true)
            || ($body['status'] ?? null) === 'Request rejected';

        if (! $looksLikeRefusal && $infoCode === null) {
            return null;
        }

        $code = $infoCode ?? (is_string($body['code'] ?? null) && $body['code'] !== '' ? $body['code'] : null);

        // A code this SDK does not know keeps the base class, so that a later SDK version naming it
        // does not change what a 4xx is caught as. A 5xx is a server failure whatever its code.
        $class = $code !== null
            ? (self::CLASS_BY_CODE[$code] ?? ($response->status >= 500 ? ServerException::class : ApiException::class))
            : self::classByStatus($response->status);

        $requestId = is_string($info['request_id'] ?? null) && $info['request_id'] !== ''
            ? $info['request_id']
            : $response->header('X-Request-Id');

        $details = match (true) {
            is_array($info['details'] ?? null) && $info['details'] !== [] => $info['details'],
            is_array($body['errors'] ?? null)                            => $body['errors'],
            default                                                      => [],
        };

        return new $class(
            self::message($info, $body, $response),
            $code,
            $response->status,
            $requestId,
            $details,
            $response->body,
            RetryPolicy::retryAfter($response),
        );
    }

    /**
     * For servers that do not send a code yet.
     *
     * @return class-string<ApiException>
     */
    private static function classByStatus(int $status): string
    {
        return match (true) {
            $status === 401                    => AuthenticationException::class,
            $status === 403                    => PermissionException::class,
            $status === 404                    => NotFoundException::class,
            $status === 400, $status === 405, $status === 422 => InvalidRequestException::class,
            $status === 429                    => RateLimitException::class,
            $status >= 500                     => ServerException::class,
            default                            => ApiException::class,
        };
    }

    /**
     * @param array<array-key, mixed> $info
     * @param array<array-key, mixed> $body
     */
    private static function message(array $info, array $body, Response $response): string
    {
        $status = $response->status;

        if (is_string($info['message'] ?? null) && $info['message'] !== '') {
            return $info['message'];
        }
        foreach (self::MESSAGE_FIELDS as $field) {
            if (is_string($body[$field] ?? null) && $body[$field] !== '') {
                return $body[$field];
            }
        }
        if (is_array($body['errors'] ?? null) && $body['errors'] !== []) {
            return 'The request did not pass validation';
        }

        if ($status >= 300 && $status < 400) {
            return 'The API answered with a redirect (HTTP ' . $status . ') to "' . QueryStrings::cutFromUrl($response->header('Location') ?? '') . '": check base_url';
        }

        return 'The API refused the request (HTTP ' . $status . ')';
    }
}
