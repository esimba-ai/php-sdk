<?php

declare(strict_types=1);

namespace Esimba\Sdk;

use Esimba\Sdk\Exception\ConfigException;
use Esimba\Sdk\Exception\NotSerializableException;

/**
 * Connection settings of one partner account. Immutable.
 *
 * The API keys are not kept in the object, so nothing that prints an object gives them away:
 * var_dump, print_r, var_export, json_encode, a cast to an array, and the dumpers built on that
 * cast (dd() and dump() in Laravel) show the settings without the keys. Read them with apiKey()
 * and accessToken(). The config cannot be serialized, and neither can an Esimba object, which
 * holds it: it would come back from a queue without its keys. Give the job the name of the account
 * and build the config inside the job.
 */
final class Config implements \JsonSerializable
{
    /**
     * The keys of every config, by the handle each config holds. A static of the class is in no
     * dump of an object, and an entry goes away with the last config (or copy of it) that holds
     * its handle.
     *
     * @var \WeakMap<object, array{string, string}>|null
     */
    private static ?\WeakMap $keys = null;

    public readonly string $baseUrl;

    /** What the keys are found by. An empty object: a copy of the config shares it, and with it the keys. */
    private readonly object $keysHandle;

    /**
     * @param string      $baseUrl         API root including the version, e.g. https://myaccount.esimba.ai/api/v2
     * @param float       $timeout         seconds one request may take
     * @param int         $retries         how many times a failed request is repeated (0 turns retries off)
     * @param string|null $userAgent       your application's name, put in front of the SDK's own User-Agent
     * @param bool        $autoIdempotency generate an Idempotency-Key for orders and refills when none is given
     * @param bool        $allowInsecureHttp accept an http:// base_url for a host that is not local. The keys travel
     *                                     in request headers, so use it only for a development server you trust
     * @param int         $cacheTtl        seconds a catalogue answer stays in the cache given to Esimba; without a
     *                                     cache nothing is stored
     *
     * @throws ConfigException
     */
    public function __construct(
        string $baseUrl,
        #[\SensitiveParameter] string $apiKey,
        #[\SensitiveParameter] string $accessToken,
        public readonly float $timeout = 30.0,
        public readonly int $retries = 3,
        public readonly ?string $userAgent = null,
        public readonly bool $autoIdempotency = true,
        public readonly bool $allowInsecureHttp = false,
        public readonly int $cacheTtl = 3600,
    ) {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);
        if (
            $parts === false
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7F]/', $baseUrl) === 1
        ) {
            throw new ConfigException('base_url must be an absolute http(s) URL without credentials or a query string, e.g. https://<your-account-host>/api/v2');
        }
        if (strtolower($parts['scheme']) === 'http' && ! $allowInsecureHttp && ! self::isLocalHost($parts['host'])) {
            throw new ConfigException('base_url must use https: the keys travel in request headers (http is accepted for a local host, or with allow_insecure_http)');
        }
        if (trim($apiKey) === '' || trim($accessToken) === '') {
            throw new ConfigException('api_key and access_token must not be empty');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $apiKey . $accessToken) === 1) {
            throw new ConfigException('api_key and access_token must not contain line breaks or other control characters');
        }
        if ($userAgent !== null && preg_match('/\A[\x20-\x7E]*\z/', $userAgent) !== 1) {
            throw new ConfigException('user_agent must consist of printable ASCII characters');
        }
        if (! is_finite($timeout) || $timeout <= 0) {
            throw new ConfigException('timeout must be a finite number greater than zero');
        }
        if ($retries < 0 || $retries > 10) {
            throw new ConfigException('retries must be between 0 and 10');
        }
        if ($cacheTtl < 1 || $cacheTtl > 86400) {
            throw new ConfigException('cache_ttl must be between 1 and 86400 seconds');
        }

        $this->baseUrl = $baseUrl;
        $this->keysHandle = new \stdClass();
        self::$keys ??= new \WeakMap();
        self::$keys[$this->keysHandle] = [$apiKey, $accessToken];
    }

    public function apiKey(): string
    {
        return $this->keyAt(0);
    }

    public function accessToken(): string
    {
        return $this->keyAt(1);
    }

    /**
     * Builds the config from an array, e.g. from your framework's settings.
     * Keys: base_url, api_key, access_token (required); timeout, retries, user_agent, idempotency ("auto" or "off"),
     * allow_insecure_http, cache_ttl.
     *
     * @param array<string, mixed> $options
     *
     * @throws ConfigException
     */
    public static function fromArray(#[\SensitiveParameter] array $options): self
    {
        $known = ['base_url', 'api_key', 'access_token', 'timeout', 'retries', 'user_agent', 'idempotency', 'allow_insecure_http', 'cache_ttl'];
        $unknown = array_diff(array_keys($options), $known);
        if ($unknown !== []) {
            throw new ConfigException('Unknown config keys: ' . implode(', ', $unknown));
        }

        foreach (['base_url', 'api_key', 'access_token'] as $required) {
            if (! is_string($options[$required] ?? null)) {
                throw new ConfigException($required . ' is required and must be a string');
            }
        }

        $timeout = $options['timeout'] ?? 30.0;
        $retries = $options['retries'] ?? 3;
        $userAgent = $options['user_agent'] ?? null;
        $idempotency = $options['idempotency'] ?? 'auto';
        // Settings read from the environment arrive as strings: "30" is as good as 30.
        if (! is_int($timeout) && ! is_float($timeout) && ! (is_string($timeout) && is_numeric($timeout))) {
            throw new ConfigException('timeout must be a number');
        }
        if (! is_int($retries) && ! (is_string($retries) && ctype_digit($retries))) {
            throw new ConfigException('retries must be an integer');
        }
        $cacheTtl = $options['cache_ttl'] ?? 3600;
        if (! is_int($cacheTtl) && ! (is_string($cacheTtl) && ctype_digit($cacheTtl))) {
            throw new ConfigException('cache_ttl must be an integer');
        }
        if ($userAgent !== null && ! is_string($userAgent)) {
            throw new ConfigException('user_agent must be a string');
        }
        if (! in_array($idempotency, ['auto', 'off'], true)) {
            throw new ConfigException('idempotency must be "auto" or "off"');
        }
        $allowInsecureHttp = filter_var($options['allow_insecure_http'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($allowInsecureHttp === null) {
            throw new ConfigException('allow_insecure_http must be true or false');
        }

        /** @var string $baseUrl */
        $baseUrl = $options['base_url'];
        /** @var string $apiKey */
        $apiKey = $options['api_key'];
        /** @var string $accessToken */
        $accessToken = $options['access_token'];

        return new self($baseUrl, $apiKey, $accessToken, (float) $timeout, (int) $retries, $userAgent, $idempotency === 'auto', $allowInsecureHttp, (int) $cacheTtl);
    }

    /**
     * @return never
     *
     * @throws NotSerializableException always
     */
    public function __serialize(): array
    {
        throw new NotSerializableException('An Esimba config holds the API keys and cannot be serialized: build it where it is used, e.g. inside the queue job');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws NotSerializableException always
     */
    public function __unserialize(array $data): void
    {
        throw new NotSerializableException('An Esimba config cannot be unserialized');
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'baseUrl'           => $this->baseUrl,
            'apiKey'            => '***',
            'accessToken'       => '***',
            'timeout'           => $this->timeout,
            'retries'           => $this->retries,
            'userAgent'         => $this->userAgent,
            'autoIdempotency'   => $this->autoIdempotency,
            'allowInsecureHttp' => $this->allowInsecureHttp,
            'cacheTtl'          => $this->cacheTtl,
        ];
    }

    private function keyAt(int $index): string
    {
        $keys = self::$keys[$this->keysHandle] ?? null;
        if ($keys === null) {
            // Not reachable through the constructor; an object made around it (by reflection) has no keys.
            throw new ConfigException('This config was not made by its constructor and has no keys');
        }

        return $keys[$index];
    }

    /** A host on this machine: nothing sent to it leaves the machine. */
    private static function isLocalHost(string $host): bool
    {
        $host = strtolower($host);

        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }
}
