<?php

declare(strict_types=1);

namespace Esimba\Sdk;

use Esimba\Sdk\Exception\ConfigException;

/**
 * Connection settings of one partner account. Immutable. The keys are masked in var_dump, print_r
 * and json_encode output, so a config that ends up in a log does not give them away.
 */
final readonly class Config implements \JsonSerializable
{
    public string $baseUrl;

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
        #[\SensitiveParameter] public string $apiKey,
        #[\SensitiveParameter] public string $accessToken,
        public float $timeout = 30.0,
        public int $retries = 3,
        public ?string $userAgent = null,
        public bool $autoIdempotency = true,
        public bool $allowInsecureHttp = false,
        public int $cacheTtl = 3600,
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

    /** A host on this machine: nothing sent to it leaves the machine. */
    private static function isLocalHost(string $host): bool
    {
        $host = strtolower($host);

        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }
}
