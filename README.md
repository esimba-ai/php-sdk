# esimba.ai PHP SDK

PHP client for the esimba.ai partner API v2. **Work in progress, not released yet:** the request
plumbing, the catalogue and the account (balance, transactions) are in place; lines and orders are not.

Requires PHP 8.3 or newer with the `curl` and `json` extensions.

```php
use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Esimba;

$esimba = new Esimba(new Config('https://myaccount.esimba.ai/api/v2', $apiKey, $accessToken));

try {
    $balance = $esimba->account()->balance();   // the server's JSON as is: $balance['...'], $balance->toArray()
} catch (ApiException $e) {
    $e->errorCode();    // one of Esimba\Sdk\ErrorCode::*
    $e->requestId();    // quote it to support
}
```

The catalogue changes rarely and the bundle list is large, so give the SDK any PSR-16 cache and it
keeps catalogue answers there (an hour by default, `cache_ttl` in the config). Nothing else is cached.

```php
$esimba = new Esimba($config, cache: $yourPsr16Cache);

$bundles = $esimba->bundles()->list();                       // GET /bundles, all of them at once
$europe  = $esimba->bundles()->byType(BundleType::Regional); // GET /bundles/regional
$bundle  = $esimba->bundles()->get(42);                      // GET /bundles/42
$bundles->isFromCache();                                     // true when the cache answered
$esimba->bundles()->list(options: new RequestOptions(fresh: true)); // past the cache

foreach ($esimba->account()->iterateTransactions() as $transaction) {
    // one record at a time, pages are requested as the loop reaches them
}
```

## Development

```
composer install
composer test        # unit tests, no network
composer stan        # phpstan, level max
composer test-live   # real requests to the API from .env (sandbox or local server), see .env.example
php tools/check-error-codes.php <file with the API's list of codes>
```
