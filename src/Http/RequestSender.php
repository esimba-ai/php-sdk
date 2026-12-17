<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\ResponseException;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Exception\UnexpectedResponseException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;
use Esimba\Sdk\Testing\NoAnswerQueuedException;
use Psr\Log\LoggerInterface;

/**
 * The one place every API call goes through: headers, the Idempotency-Key, retries,
 * telling a refusal from a success. Services only name the route and the parameters.
 *
 * @internal
 */
final class RequestSender
{
    /**
     * Calls that charge the account (orders, refills) get at least this long: the server may be
     * waiting for a card payment, and giving up early leaves the caller not knowing whether it went through.
     */
    private const float CHARGING_CALL_MIN_TIMEOUT = 90.0;

    /** A request cut to fit the time its caller allowed still gets this long. */
    private const float SHORTEST_TIMEOUT = 1.0;

    public function __construct(
        private readonly Config $config,
        private readonly Transport $transport,
        private readonly RetryPolicy $retryPolicy,
        private readonly Sleeper $sleeper,
        private readonly ErrorParser $errorParser = new ErrorParser(),
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param float|null           $within seconds the whole call may take, its retries and their pauses included;
     *                                     null for no limit beyond the timeout of each try
     *
     * @throws InvalidArgumentException when the options do not fit the call; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function get(string $path, array $query = [], ?RequestOptions $options = null, ?float $within = null): ApiResponse
    {
        return $this->send('GET', $path, $query, null, $options, false, $within);
    }

    /**
     * @param array<string, mixed> $body
     * @param bool                 $acceptsIdempotencyKey the route accepts an Idempotency-Key (orders, refills): the call
     *                                                    gets a key and a longer timeout
     *
     * @throws InvalidArgumentException when the options do not fit the call; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function post(string $path, array $body = [], ?RequestOptions $options = null, bool $acceptsIdempotencyKey = false): ApiResponse
    {
        return $this->send('POST', $path, [], $body, $options, $acceptsIdempotencyKey);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws InvalidArgumentException when the options do not fit the call; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function put(string $path, array $body = [], ?RequestOptions $options = null): ApiResponse
    {
        return $this->send('PUT', $path, [], $body, $options, false);
    }

    /**
     * A route with values put into it, each encoded as one path segment, so that a value holding
     * "/", "?" or ".." cannot lead the request to another route.
     *
     *     RequestSender::path('line/%s/get_details', $iccid)
     */
    public static function path(string $template, string|int ...$segments): string
    {
        return vsprintf($template, array_map(static fn (string|int $segment): string => rawurlencode((string) $segment), $segments));
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, array $query, ?array $body, ?RequestOptions $options, bool $acceptsIdempotencyKey, ?float $within = null): ApiResponse
    {
        $options ??= new RequestOptions();
        $idempotencyKey = $this->idempotencyKeyFor($options, $acceptsIdempotencyKey);

        if ($acceptsIdempotencyKey && $options->timeout !== null && $options->timeout < self::CHARGING_CALL_MIN_TIMEOUT) {
            // Refused rather than quietly raised: the caller would believe the call gives up when told to.
            throw new InvalidArgumentException(sprintf(
                'timeout must be %d seconds or more for a call that charges the account: one given up earlier leaves it unknown whether the order went through',
                self::CHARGING_CALL_MIN_TIMEOUT,
            ));
        }

        // Built once: a repeat must carry the same Idempotency-Key and the same body.
        $request = $this->build($method, $path, $query, $body, $options, $idempotencyKey);
        $timeout = $options->timeout
            ?? ($acceptsIdempotencyKey ? max($this->config->timeout, self::CHARGING_CALL_MIN_TIMEOUT) : $this->config->timeout);
        // A write may be sent again only when the first try is known not to have started; a key does not change that.
        $repeat = $method === 'GET' ? Repeat::Always : Repeat::IfNotStarted;
        $deadline = $within !== null ? microtime(true) + $within : null;

        for ($attempt = 1; ; $attempt++) {
            $started = microtime(true);
            $response = null;
            $failure = null;
            $refusal = null;
            $decoded = null;

            try {
                $response = $this->transport->send(
                    $request,
                    $deadline === null ? $timeout : max(self::SHORTEST_TIMEOUT, min($timeout, $deadline - microtime(true))),
                );
            } catch (TransportException $e) {
                $failure = $e;
            } catch (NoAnswerQueuedException $e) {
                // A mistake in the caller's test, not a call that failed.
                throw $e;
            } catch (\Throwable $e) {
                // A transport that breaks its contract, whatever it threw: still a failed call that
                // carries its key, and what the server did is unknown.
                $failure = TransportException::noAnswer(
                    sprintf('%s %s failed: %s', $method, $path, QueryStrings::cutFromText($e->getMessage())),
                    false,
                    $e,
                );
            }

            if ($response !== null) {
                try {
                    // Numbers too big for an integer (an ICCID has 19-20 digits) stay exact as strings.
                    // An empty body is an answer only with 204; an empty 200 is a proxy's doing, not the API's.
                    $decoded = $response->body === '' && $response->status === 204
                        ? []
                        : json_decode($response->body, true, 512, JSON_BIGINT_AS_STRING);
                    $refusal = $this->errorParser->toException($response, $decoded);
                } catch (\Throwable $e) {
                    // An answer came and reading it broke. It must not pass for a success: a refusal
                    // may be what could not be read. The outcome is unknown and the key is kept.
                    $failure = TransportException::noAnswer(
                        sprintf('%s %s: the answer (HTTP %d) could not be read: %s', $method, $path, $response->status, $e->getMessage()),
                        false,
                        $e,
                    );
                }
            }

            if ($failure === null && $response !== null && $refusal === null && ! is_array($decoded)) {
                $refusal = new UnexpectedResponseException(
                    'The API answered with something that is not a JSON object or list (HTTP ' . $response->status . ')',
                    $response->status,
                    $response->header('X-Request-Id'),
                    $response->body,
                );
            }

            $this->log($method, $path, $attempt, $started, $response, $failure, $refusal);

            // A success only when nothing failed on the way to it, the reading of the answer included.
            if ($failure === null && $response !== null && $refusal === null && is_array($decoded)) {
                return new ApiResponse($decoded, $response->status, $response->headers);
            }

            if (! $this->retryPolicy->shouldRetry($attempt, $repeat, $response, $failure)) {
                throw ($failure ?? $refusal ?? TransportException::noAnswer('The request failed for an unknown reason'))
                    ->withIdempotencyKey($idempotencyKey);
            }

            $delay = $this->retryPolicy->delay($attempt, $response);
            if ($deadline !== null && microtime(true) + $delay >= $deadline) {
                // No time left for another try within what the caller allowed.
                throw ($failure ?? $refusal ?? TransportException::noAnswer('The request failed for an unknown reason'))
                    ->withIdempotencyKey($idempotencyKey);
            }

            $this->sleeper->sleep($delay);
        }
    }

    /**
     * The key a request is sent with: the caller's own, a generated one, or none.
     * A key given to a call whose route ignores it is refused rather than silently dropped:
     * the caller would believe the call is protected from running twice.
     */
    private function idempotencyKeyFor(RequestOptions $options, bool $acceptsIdempotencyKey): ?string
    {
        if (! $acceptsIdempotencyKey) {
            if ($options->idempotencyKey !== null) {
                throw new InvalidArgumentException('This call does not accept an idempotencyKey');
            }

            return null;
        }

        return $options->idempotencyKey ?? ($this->config->autoIdempotency ? Esimba::newIdempotencyKey() : null);
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    private function build(string $method, string $path, array $query, ?array $body, RequestOptions $options, ?string $idempotencyKey): Request
    {
        $url = $this->config->baseUrl . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $userAgent = 'esimba-php-sdk/' . Esimba::VERSION . ' php/' . PHP_VERSION;
        if ($this->config->userAgent !== null && $this->config->userAgent !== '') {
            $userAgent = $this->config->userAgent . ' ' . $userAgent;
        }

        $headers = [
            'Accept'      => 'application/json',
            'apiKey'      => $this->config->apiKey(),
            'accessToken' => $this->config->accessToken(),
            'User-Agent'  => $userAgent,
        ];

        $encoded = null;
        if ($body !== null) {
            try {
                $encoded = json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (\JsonException $e) {
                throw new InvalidArgumentException('The request body cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
            }
            $headers['Content-Type'] = 'application/json';
        }

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        if ($options->clientRequestId !== null) {
            $headers['X-Request-Id'] = $options->clientRequestId;
        }

        return new Request($method, $url, $headers, $encoded);
    }

    private function log(string $method, string $path, int $attempt, float $started, ?Response $response, ?TransportException $failure, ?ResponseException $refusal): void
    {
        if ($this->logger === null) {
            return;
        }

        try {
            // Keys and bodies are never logged.
            $context = [
                'method'      => $method,
                'path'        => $path,
                'attempt'     => $attempt,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'status'      => $response?->status,
                'request_id'  => $refusal?->requestId() ?? $response?->header('X-Request-Id'),
                'error_code'  => $refusal instanceof ApiException ? $refusal->errorCode() : null,
            ];

            if ($failure !== null) {
                $this->logger->warning('API request got no answer: ' . $failure->getMessage(), $context);
            } elseif ($refusal instanceof UnexpectedResponseException) {
                // Not a refusal: after an order it most likely went through.
                $this->logger->warning('API answer could not be read: ' . $refusal->getMessage(), $context);
            } elseif ($refusal !== null) {
                $this->logger->warning('API request refused: ' . $refusal->getMessage(), $context);
            } else {
                $this->logger->debug('API request', $context);
            }
        } catch (\Throwable) {
            // Logging that fails, the gathering of what to log included, must not turn a request the
            // server has already performed into an error.
        }
    }
}
