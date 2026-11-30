# esimba.ai PHP SDK

PHP client for the esimba.ai partner API v2. **Work in progress, not released yet:** every call of the
API and the check of incoming webhooks are in place; the documentation and the examples are not.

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

Ordering and managing lines:

```php
$order = $esimba->orders()->create(LineOrder::forBundle(42, refillMb: 1024));
$iccid = $order['sim_card']['iccid'];        // for several lines ['sim_card'] is a list of them
$lpa   = $order['sim_card']['lpa_code'];     // what the phone needs to install the eSIM

$esimba->lines()->refill($iccid, amountMb: 1024);
$esimba->lines()->block($iccid, 'reported lost');

// Bundles that are ordered asynchronously answer with a request id:
$placed = $esimba->orders()->createAsync(LineOrder::forBundle(77, refillDays: 7));
$done   = $esimba->orders()->waitForRequest($placed['request_id']);   // RequestPendingException when it takes too long
```

Orders, refills and `addPlan()` charge the account, so the SDK is careful with them. Each carries an
`Idempotency-Key` and is sent again by itself only when the first try certainly did not start (no
connection, or the request limit turned it away). Every other write, a block or a note, is repeated
by the same rule. For the calls that charge the SDK waits at least 90 seconds, since the server may
be waiting for a card payment: run them from a queue job or a console command, not inside a web
request.

After a timeout or a server failure you get the error, and the order may have gone through. Only
a `TransportException` whose `failedBeforeSending()` is true says the order was certainly not
placed; `isRetryable()` does not. Look at the account's lines and transactions first. Repeating the call with the same key
(`new RequestOptions(idempotencyKey: $uuid)`) is safe only when the first try ended well: the
server then answers with its result. A first try that failed half-way, or is still running, is
carried out again. The key the failed call went with, yours or the one the SDK made, is in the
exception: `$e->idempotencyKey()`.

If you pass your own HTTP client (`Psr18Transport`), make it open a new connection for every write.
A client built on libcurl otherwise sends a write again by itself when a kept connection dies
without an answer, and the order is placed twice. For Guzzle: `'curl' => [CURLOPT_FRESH_CONNECT => true]`.
The default transport does this already.

Refunds, and the one call only the sandbox server has:

```php
$refund = $esimba->refunds()->request(['8910300000005211234'], 'Ordered by mistake');   // $refund['refund_id']
$esimba->sandbox()->simulateUsage('8910300000005211234', usedMb: 300);
```

Webhooks are checked without an Esimba object, with the webhook key of the account:

```php
use Esimba\Sdk\Exception\WebhookVerificationException;
use Esimba\Sdk\Webhook\EventType;
use Esimba\Sdk\Webhook\Webhooks;

try {
    $event = Webhooks::verify(file_get_contents('php://input'), $_SERVER['HTTP_X_KEEPGO_SIGNATURE'] ?? null, $webhookKey);
    // In Laravel: Webhooks::verify($request->getContent(), $request->header(Webhooks::SIGNATURE_HEADER), $webhookKey)
} catch (WebhookVerificationException $e) {
    // $e->cameFromTheServer() is false for a missing or a wrong signature: someone else is calling this address.
    http_response_code(400);
    exit;
}

if ($event->type === EventType::SIMCARD_USAGE_LOW_DATA) {
    // $event->data is the line; $event->id is the same on a delivery that is tried again
}
```

Pass the body byte for byte as it came: the signature is made over it. An event older than an hour
is refused (the fourth argument changes that); a delivery that failed is tried again with the same
`id`, so remember the ids you have handled.

## Development

```
composer install
composer test        # unit tests, no network
composer stan        # phpstan, level max
composer test-live   # real requests to the API from .env (sandbox or local server), see .env.example
php tools/check-error-codes.php <file with the API's list of codes>
```
