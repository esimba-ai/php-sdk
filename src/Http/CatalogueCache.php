<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\Config;
use Esimba\Sdk\Response\ApiResponse;
use Psr\SimpleCache\CacheInterface;

/**
 * Keeps catalogue answers (bundles, countries and the like) in the cache the partner gave, so
 * that showing a price list does not spend the request limit. Without a cache it only passes
 * the call through. Balance, transactions and everything about a line never go through here.
 *
 * @internal
 */
final class CatalogueCache
{
    /** PSR-16 promises room for 64 characters in a key: 10 of the prefix and 54 of the hash. */
    private const string KEY_PREFIX = 'esimbasdk.';

    private const int FORMAT = 1;

    public function __construct(
        private readonly ?CacheInterface $cache,
        private readonly Config $config,
    ) {
    }

    /**
     * @param array<string, mixed>     $query
     * @param bool                     $fresh ask the server even when an entry is stored, and store the new answer
     * @param \Closure(): ApiResponse  $load  performs the request
     */
    public function remember(string $path, array $query, bool $fresh, \Closure $load): ApiResponse
    {
        if ($this->cache === null) {
            return $load();
        }

        $key = $this->key($path, $query);

        if (! $fresh) {
            $stored = $this->read($key);
            if ($stored !== null) {
                return $stored;
            }
        }

        $response = $load();
        // Only a plain 200 is worth keeping; a refusal never gets here, it is thrown by $load.
        if ($response->httpStatus() === 200) {
            $this->write($key, $response);
        }

        return $response;
    }

    /**
     * One partner's entries never meet another's: the key holds the server address and the API key
     * (hashed, so the cache does not learn it).
     *
     * @param array<string, mixed> $query
     */
    private function key(string $path, array $query): string
    {
        ksort($query);
        $source = implode("\n", [$this->config->baseUrl, $this->config->apiKey(), ltrim($path, '/'), http_build_query($query)]);

        return self::KEY_PREFIX . substr(hash('sha256', $source), 0, 64 - strlen(self::KEY_PREFIX));
    }

    private function read(string $key): ?ApiResponse
    {
        try {
            $entry = $this->cache?->get($key);
        } catch (\Throwable) {
            // A cache that fails is a cache that misses: the call goes to the server.
            return null;
        }

        if (! is_array($entry) || ($entry['format'] ?? null) !== self::FORMAT || ! is_array($entry['data'] ?? null)) {
            return null;
        }

        $requestId = $entry['request_id'] ?? null;

        return new ApiResponse($entry['data'], 200, is_string($requestId) ? ['x-request-id' => $requestId] : [], true);
    }

    private function write(string $key, ApiResponse $response): void
    {
        try {
            $this->cache?->set(
                $key,
                ['format' => self::FORMAT, 'data' => $response->toArray(), 'request_id' => $response->requestId()],
                $this->config->cacheTtl,
            );
        } catch (\Throwable) {
            // The answer is already in hand; failing to store it must not lose it.
        }
    }
}
