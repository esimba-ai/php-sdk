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
$done   = $esimba->orders()->waitUntilCompleted($placed['request_id']);   // OrderPendingException when it takes too long
```

Orders, refills and `addPlan()` charge the account, so the SDK is careful with them. Each carries an
`Idempotency-Key` (unless `idempotency` is `off` in the config and you give no key of your own) and
is sent again by itself only when the first try certainly did not start (no
connection, or the request limit turned it away). Every other write, a block or a note, is repeated
by the same rule. For the calls that charge the SDK waits at least 90 seconds, since the server may
be waiting for a card payment: run them from a queue job or a console command, not inside a web
request. A shorter `timeout` in `RequestOptions` is refused for these calls.

**Give the job more time than the call.** A call that charges can take longer than its 90 seconds:
when the request limit turns it away it is sent again, up to `retries` times with up to 15 seconds
in between, so the longest it takes is the timeout (90 seconds, or the config's when that is
larger) plus 15 seconds for every retry: 135 seconds with the default of 3 retries. A queue that
takes the job for stuck before that ends it with the outcome unknown. In Laravel the defaults do
just that: a worker's time for a job is 60 seconds and the queue takes the job for lost after 90.
With one try (the default) the job is then marked as failed while the order may still go through;
with more tries a second worker runs it and orders next to the first. Set the job's `$timeout`
above the longest the call takes (150, say, for the defaults), the queue's `retry_after` above
that (180, say; on SQS it is the queue's visibility timeout), and `$tries` to 1 unless your own
code decides about repeats as shown below.

**Give an order a key of your own.** Without one the SDK makes a new key for every call, so a
queue job that is run again places a second order and the account is charged twice. Make the key
once, save it with your record of the order, and only then call:

```php
// When the customer pays, before the job is queued:
$order->esimba_key = Esimba::newIdempotencyKey();   // a UUID; one key for one order, or one refill of one line
$order->esimba_state = 'new';
$order->save();

// In the job. A wrong argument throws here, before the order is marked:
$lineOrder = LineOrder::forBundle($order->bundle_id, refillMb: 1024);
$options = new RequestOptions(idempotencyKey: $order->esimba_key);

// Take the order in one step, so that of two runs started together only one goes on. 'unknown'
// until proven otherwise: it stays so when the worker is killed.
$taken = Order::whereKey($order->id)->where('esimba_state', 'new')->update(['esimba_state' => 'unknown']);
if ($taken !== 1) {
    return;   // done, taken by another run, or a try has ended unknown: a person looks at it first
}

try {
    $line = $esimba->orders()->create($lineOrder, $options);
    $order->esimba_state = 'done';
    $order->save();
} catch (EsimbaException $e) {
    if ($e->certainlyNotPerformed()) {
        $order->esimba_state = 'new';   // this call ordered and charged nothing: the job may be run again
        $order->save();
        throw $e;
    }
    // Unknown: the order may have gone through. It stays 'unknown' and is not run again by itself.
    $order->markForReview($e->getMessage(), $e->idempotencyKey());
}
```

The state is what keeps a second run from ordering: the key alone does not, as the next paragraph
says. `Order`, `esimba_state`, `esimba_key` and `markForReview()` are yours to name and build; the
example writes them the Laravel way.

`certainlyNotPerformed()` is true only when the server certainly did nothing: the request was never
sent, or it was refused before the server took money or touched a line (wrong keys, the request
limit). True says the call may be made again,
not that it will pass then: wrong keys stay wrong. False means unknown, not "done": a timeout, a
server failure, an answer that cannot be read (`UnexpectedResponseException`), and also refusals
the server can give after the account was charged, the code `invalid_parameter` among them. So is
`idempotency_key_mismatch`: it says a call with this key has already gone through with another
body, so the order is there; do not answer it with a new key. Then
look at the account's lines and transactions first, and keep doing so once a try has ended unknown:
true on a later repeat speaks of that repeat only, not of the try before it. Repeating the call with the same key is safe
when the first try ended well (the server answers with its result, and remembers it for 24 hours)
and for about half a minute while it is still running (the server answers `idempotency_conflict`).
A first try that failed half-way, one that runs longer, or a repeat later than 24 hours is carried
out again, so the key lowers the chance of a second order and does not rule it out: do not run a
job older than a day again without looking at the lines. The key the failed call went with, yours
or the one the SDK made, is in the exception: `$e->idempotencyKey()`.

Never use one key for two lines: the server tells keys apart by the kind of call, not by the line,
and answers the second refill of the same amount with the result of the first without refilling
anything.

What the SDK throws comes in three kinds. An `EsimbaException` is a call that failed: no answer
(`TransportException`), a refusal (`ApiException` and its subclasses, by what you can do about it),
a success that cannot be read (`UnexpectedResponseException`, not an `ApiException`: after an
order it was most likely placed) or an asynchronous order still being processed (`OrderPendingException`). An `InvalidArgumentException` or a
`ConfigException` is a mistake in the calling code, thrown before anything is sent, and is not an
`EsimbaException`, so a catch written for failed orders does not hide it. A
`WebhookVerificationException` is a webhook that was not accepted. All of them carry the
`EsimbaThrowable` interface.

The API keys are not kept in the `Config` object, so no dump of it or of an `Esimba` object shows
them (`var_dump`, `var_export`, `dd()` and `dump()` in Laravel); read them with `$config->apiKey()`
and `$config->accessToken()`. For the same reason a `Config` cannot be serialized, and neither can
an `Esimba` object: `serialize()` throws a `NotSerializableException` (an `EsimbaThrowable` too). Give
the job the name of the account and build the config inside it.

Whatever a `Transport` of your own throws, the caller gets a `TransportException` with the cause in
`getPrevious()`. That takes in a failed assertion of a test made inside the transport, which the
code under test may then handle as a failed call: check what was sent after the call
(`FakeTransport::requests()`), not inside `send()`.

In a `Transport` of your own do not print the `Request`: its headers carry the API keys, and
`var_export()` or `dump()` show them. Mark the parameter `#[\SensitiveParameter]`, as the SDK's
transports do, so that the keys stay out of stack traces as well.

If you pass your own HTTP client (`Psr18Transport`), give it a timeout of 90 seconds or more: the
SDK cannot set one on a client it did not make. And make it open a new connection for every write.
A client built on libcurl otherwise sends a write again by itself when a kept connection dies
without an answer, and the order is placed twice. For Guzzle: `'curl' => [CURLOPT_FRESH_CONNECT => true]`.
The default transport does this already.

Refunds, and the one call only the sandbox server has:

```php
$refund = $esimba->refunds()->create(['8910300000005211234'], 'Ordered by mistake');   // $refund['refund_id']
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
    // While the key is being changed, pass both: Webhooks::verify($body, $signature, [$newKey, $oldKey])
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
