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

    /** How many keys of the caller's own are remembered, the newest ones: a worker that runs for days must not grow. */
    private const int KEYS_REMEMBERED = 1000;

    /**
     * The keys of the caller's own that went out through this object, each with the call it went with.
     *
     * @var array<string, string>
     */
    private array $callsByKey = [];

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
     *                                                    gets a key and a longer timeout, and its answer is a success
     *                                                    only when it says so with "ack": "success"
     * @param string|null          $namedByKey            what a key of the caller's own names when two routes carry one
     *                                                    and the same thing (an order goes to create or create_async);
     *                                                    null when the key names a call to this route alone
     *
     * @throws InvalidArgumentException when the options do not fit the call; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function post(string $path, array $body = [], ?RequestOptions $options = null, bool $acceptsIdempotencyKey = false, ?string $namedByKey = null): ApiResponse
    {
        return $this->send('POST', $path, [], $body, $options, $acceptsIdempotencyKey, null, $namedByKey);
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
     * "/" or "?" cannot lead the request to another route. A value that is "." or ".." alone is
     * refused: encoding leaves the dots as they are, and a server reads such a segment as "here"
     * or "one up".
     *
     *     RequestSender::path('line/%s/get_details', $iccid)
     *
     * @throws InvalidArgumentException when a value is "." or ".."; nothing is sent
     */
    public static function path(string $template, string|int ...$segments): string
    {
        return vsprintf($template, array_map(static function (string|int $segment): string {
            $segment = (string) $segment;
            if ($segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('A value of dots alone cannot be put into the path of a request');
            }

            return rawurlencode($segment);
        }, $segments));
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, array $query, ?array $body, ?RequestOptions $options, bool $acceptsIdempotencyKey, ?float $within = null, ?string $namedByKey = null): ApiResponse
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
        // The caller's key, when this call is the first to carry it: forgotten again if the call certainly did nothing.
        $keyFirstSentHere = $options->idempotencyKey !== null && $this->keepKeyWithItsCall($options->idempotencyKey, $request, $namedByKey)
            ? $options->idempotencyKey
            : null;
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
                // A mistake in the caller's test, not a call that failed. Nothing went out, so the key
                // names no call: the test that queues its answer next must not be refused for the key.
                if ($keyFirstSentHere !== null) {
                    unset($this->callsByKey[$keyFirstSentHere]);
                }

                throw $e;
            } catch (\Throwable $e) {
                // A transport that breaks its contract, whatever it threw: still a failed call that
                // carries its key, and what the server did is unknown. TransportException keeps the
                // cause as text: an HTTP client's exception let through holds the request with the keys.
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

            // Every call that charges says so when it goes through. Any other answer that is not a refusal
            // (an empty object, an "ack" the API never sends) came from something that is not the API, or
            // is a refusal of a kind this version does not know: it must not pass for a line that was
            // ordered or refilled.
            if ($failure === null && $response !== null && $refusal === null && $acceptsIdempotencyKey && is_array($decoded) && ($decoded['ack'] ?? null) !== 'success') {
                $refusal = new UnexpectedResponseException(
                    'The API answered HTTP ' . $response->status . ' without "ack": "success", which it gives to every call that charges when the call goes through: whether this one did is unknown',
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

            $error = $failure ?? $refusal ?? TransportException::noAnswer('The request failed for an unknown reason');
            if (! $this->retryPolicy->shouldRetry($attempt, $repeat, $response, $failure, $refusal)) {
                throw $this->failed($error, $idempotencyKey, $keyFirstSentHere);
            }

            $delay = $this->retryPolicy->delay($attempt, $response);
            if ($deadline !== null && microtime(true) + $delay >= $deadline) {
                // No time left for another try within what the caller allowed.
                throw $this->failed($error, $idempotencyKey, $keyFirstSentHere);
            }

            $this->sleeper->sleep($delay);
        }
    }

    /**
     * The error a call ends with, carrying the key it went with.
     *
     * A key of the caller's own that first went out with this call is forgotten when the server
     * certainly did nothing with it: such a key names no call yet, and an order refused with
     * validation_failed may be corrected and sent with it. A write is tried again only after a try
     * that certainly did nothing, so the error of the last try speaks for the whole call.
     */
    private function failed(EsimbaException $error, ?string $idempotencyKey, ?string $keyFirstSentHere): EsimbaException
    {
        if ($keyFirstSentHere !== null && $error->certainlyNotPerformed()) {
            unset($this->callsByKey[$keyFirstSentHere]);
        }

        return $error->withIdempotencyKey($idempotencyKey);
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
     * A key of the caller's own names one call, and is remembered with it here. Sent again for
     * another line or with another body, it is refused by the server (idempotency_key_mismatch), but
     * only within one kind of call and only once the first call went through. So a key that already
     * went out with another call is refused here, before anything is sent. The same call with the
     * same key passes: that is what the key is for.
     *
     * The key stays with its first call unless that call certainly did nothing, see failed(): an order
     * that may have gone through and was then changed needs a new key. Keys are compared as they are
     * written, as the server compares them. Only what this object has sent is known here; across
     * processes the server is the one to refuse.
     *
     * What the key names is the route and the body, or the body under $namedByKey for routes that
     * carry one and the same thing. The server sends an order from create to create_async, and a job
     * that is run again goes the same way: to the key both routes are one call for the same order.
     *
     * @return bool true when this call is the first to carry the key
     *
     * @throws InvalidArgumentException when the key already went out with another call; nothing is sent
     */
    private function keepKeyWithItsCall(string $idempotencyKey, #[\SensitiveParameter] Request $request, ?string $namedByKey): bool
    {
        $call = hash('sha256', ($namedByKey ?? $request->method . "\n" . $request->url) . "\n" . ($request->body ?? ''));
        $known = $this->callsByKey[$idempotencyKey] ?? null;

        if ($known === $call) {
            return false;
        }
        if ($known !== null) {
            // The advice of a new key comes with a condition: taken after a call that may have gone
            // through, a new key is how an account gets charged twice.
            throw new InvalidArgumentException(
                'idempotencyKey was already sent with another call. One key is for one order, or for one refill of one line: '
                . 'another order or refill needs a key of its own, from Esimba::newIdempotencyKey(). If this is the same order, '
                . 'changed after a call that may have gone through, look at the account\'s lines and transactions before sending it with a new key',
            );
        }

        if (count($this->callsByKey) >= self::KEYS_REMEMBERED) {
            unset($this->callsByKey[array_key_first($this->callsByKey)]);
        }
        $this->callsByKey[$idempotencyKey] = $call;

        return true;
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
                // Not a refusal: after an order it may well have gone through.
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
