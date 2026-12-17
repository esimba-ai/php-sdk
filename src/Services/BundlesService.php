<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\BundleType;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Http\CatalogueCache;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;

/**
 * The catalogue: what can be sold and where it works.
 *
 * These answers change rarely and the largest of them takes seconds to build, so when a cache was
 * given to Esimba they are kept there for Config::$cacheTtl seconds. An answer that came from the
 * cache says so with isFromCache(); pass `new RequestOptions(fresh: true)` to read from the server.
 */
final class BundlesService
{
    /**
     * @internal use Esimba::bundles()
     */
    public function __construct(
        private readonly RequestSender $sender,
        private readonly CatalogueCache $cache,
    ) {
    }

    /**
     * Every bundle the account can sell, in one answer (there are no pages). `GET /bundles`
     *
     * @param bool $withAsync include bundles that can only be ordered with the asynchronous order call
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function list(bool $withAsync = false, ?RequestOptions $options = null): ApiResponse
    {
        return $this->read('bundles', $withAsync ? ['with_async' => 'true'] : [], $options);
    }

    /**
     * Bundles of one kind. `GET /bundles/{type}`
     *
     * The prices here are retail prices: what your own customers pay by the retail price list of
     * your account, not what the account is charged. list() and get() give the prices charged.
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function byType(BundleType $type, ?RequestOptions $options = null): ApiResponse
    {
        return $this->read(RequestSender::path('bundles/%s', $type->value), [], $options);
    }

    /**
     * One bundle with its networks and refills. `GET /bundles/{id}`
     *
     * For a bundle the server has no details for (the flexible unlimited kind) the answer is
     * HTTP 204 without a body: httpStatus() is 204 and the answer has no `bundle` in it. Ask with
     * `$answer['bundle'] ?? null`: reading a field that is not there warns.
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function get(int $id, ?RequestOptions $options = null): ApiResponse
    {
        if ($id < 1) {
            throw new InvalidArgumentException('id must be a positive number');
        }

        return $this->read(RequestSender::path('bundles/%s', $id), [], $options);
    }

    /**
     * Countries by their id. `GET /countries`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function countries(?RequestOptions $options = null): ApiResponse
    {
        return $this->read('countries', [], $options);
    }

    /**
     * Regions by their id. `GET /regions`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function regions(?RequestOptions $options = null): ApiResponse
    {
        return $this->read('regions', [], $options);
    }

    /**
     * Mobile networks by their id. `GET /network_providers`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function networkProviders(?RequestOptions $options = null): ApiResponse
    {
        return $this->read('network_providers', [], $options);
    }

    /**
     * Names of the product types. `GET /product_types`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function productTypes(?RequestOptions $options = null): ApiResponse
    {
        return $this->read('product_types', [], $options);
    }

    /**
     * Phones and other devices that can take an eSIM. `GET /esim_enabled_devices`
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function esimEnabledDevices(?RequestOptions $options = null): ApiResponse
    {
        return $this->read('esim_enabled_devices', [], $options);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function read(string $path, array $query, ?RequestOptions $options): ApiResponse
    {
        // Said here and not left to the request: an answer from the cache would otherwise pass the wrong option by.
        if ($options?->idempotencyKey !== null) {
            throw new InvalidArgumentException('This call does not accept an idempotencyKey');
        }

        return $this->cache->remember(
            $path,
            $query,
            $options !== null && $options->fresh,
            fn (): ApiResponse => $this->sender->get($path, $query, $options),
        );
    }
}
