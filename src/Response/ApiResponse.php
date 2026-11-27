<?php

declare(strict_types=1);

namespace Esimba\Sdk\Response;

/**
 * A successful answer: the server's JSON exactly as sent, no field renamed or dropped.
 * Read it as an array (`$response['account_balance']`) or take toArray(). As with an array and
 * isset(), a field that is absent or null reads as null.
 *
 * @implements \ArrayAccess<array-key, mixed>
 */
final class ApiResponse implements \ArrayAccess, \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $data
     * @param array<string, string>   $headers lower-case name => value
     */
    public function __construct(
        private readonly array $data,
        private readonly int $httpStatus = 200,
        private readonly array $headers = [],
        private readonly bool $fromCache = false,
    ) {
    }

    /**
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * True when the answer was taken from the cache given to Esimba instead of the server. Its
     * requestId() is then the id of the earlier request that filled the cache, and it has no
     * other headers.
     */
    public function isFromCache(): bool
    {
        return $this->fromCache;
    }

    /** The server's id of this request: quote it to support. */
    public function requestId(): ?string
    {
        return $this->header('X-Request-Id');
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /** Response header by name, case-insensitive. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->data[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new \LogicException('An API response cannot be changed');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new \LogicException('An API response cannot be changed');
    }

    /**
     * @return array<array-key, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
