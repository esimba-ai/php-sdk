<?php

declare(strict_types=1);

namespace Esimba\Sdk\Response;

/**
 * A successful answer: the server's JSON exactly as sent, no field renamed or dropped.
 * Read it as an array (`$response['account_balance']`) or take toArray(). It behaves as an array
 * does: a field that is not in the answer reads as null with a warning, since it is most often a
 * misspelt name, and isset() and `??` ask about a field without one.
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
        if (array_key_exists($offset, $this->data)) {
            return $this->data[$offset];
        }

        // What PHP does for an array. Silence here would turn a misspelt field into a null that
        // looks like data: an empty install code, a balance of nothing. PHP names this file as the
        // place of the warning, so the message says where the field was read.
        $reader = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
        trigger_error(
            sprintf('Undefined field "%s" in the API response, read in %s on line %d', $offset, $reader['file'] ?? 'unknown', $reader['line'] ?? 0),
            E_USER_WARNING,
        );

        return null;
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
