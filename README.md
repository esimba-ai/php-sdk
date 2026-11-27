# esimba.ai PHP SDK

PHP client for the esimba.ai partner API v2. **Work in progress, not released yet:** only the request
plumbing and the account balance are in place.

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

## Development

```
composer install
composer test        # unit tests, no network
composer stan        # phpstan, level max
composer test-live   # real requests to the API from .env (sandbox or local server), see .env.example
php tools/check-error-codes.php <file with the API's list of codes>
```
