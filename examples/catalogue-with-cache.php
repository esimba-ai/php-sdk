<?php

declare(strict_types=1);

// The catalogue, kept in a cache of yours: the bundle list is large and changes rarely.
//
//   php examples/catalogue-with-cache.php

use Esimba\Sdk\BundleType;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\RequestOptions;
use Psr\SimpleCache\CacheInterface;

// Any PSR-16 cache. In Laravel: Cache::store(). With symfony/cache: new Psr16Cache(new FilesystemAdapter()).
// Without one the example still runs, and every call goes to the server.
/** @var CacheInterface|null $cache */
$cache ??= null;

// The cache is given when the SDK is built: new Esimba($config, cache: $cache). The bootstrap does that.
/** @var Esimba $esimba */
$esimba ??= require __DIR__ . '/bootstrap.php';

if ($cache === null) {
    echo "No cache given: every call below goes to the server.\n";
}

try {
    $first = $esimba->bundles()->list();
    $again = $esimba->bundles()->list();

    echo 'Bundles: ', count($first['bundles']), "\n";
    echo 'Second call from the cache: ', $again->isFromCache() ? 'yes' : 'no', "\n";

    // Past the cache, when you need what the server has right now:
    $fresh = $esimba->bundles()->list(options: new RequestOptions(fresh: true));
    echo 'Fresh call from the cache: ', $fresh->isFromCache() ? 'yes' : 'no', "\n";

    $regional = $esimba->bundles()->byType(BundleType::Regional);
    echo 'Regional bundles: ', count($regional['bundles']), "\n";

    foreach (array_slice($first['bundles'], 0, 3) as $bundle) {
        echo '  #', $bundle['id'], ' ', $bundle['name'], "\n";
    }
} catch (EsimbaException $e) {
    // A refusal (wrong keys, a suspended account) or no answer at all.
    echo 'Failed: ', $e->getMessage(), "\n";
}
