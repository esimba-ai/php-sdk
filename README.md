# esimba.ai PHP SDK

PHP client for the esimba.ai partner API v2: the catalogue, the account, lines, orders, refunds and the
check of incoming webhooks.

- [Install](#install)
- [First call](#first-call)
- [Settings](#settings)
- [Methods](#methods)
- [Answers](#answers)
- [Errors](#errors)
- [Calls that charge the account](#calls-that-charge-the-account)
- [Webhooks](#webhooks)
- [Your own HTTP client](#your-own-http-client)
- [Testing your code without the network](#testing-your-code-without-the-network)
- [Examples](#examples)
- [Versions](#versions)
- [Support](#support)
- [Development](#development)
- [License](#license)

## Install

```
composer require esimba/php-sdk
```

Requires PHP 8.3 or newer with the `curl` and `json` extensions.

## First call

The API key and the access token are under "API Credentials" in your account. The address is the
host of your account with `/api/v2` after it. To try the SDK without real money or real lines,
register an account on the sandbox, as the API documentation describes.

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

## Settings

`new Config($baseUrl, $apiKey, $accessToken, ...)` takes the settings as named arguments;
`Config::fromArray([...])` takes them as an array, for a framework's settings file. Values read from
the environment may be strings.

| Array key | Argument | Default | What it is |
|---|---|---|---|
| `base_url` | `$baseUrl` | required | API root with the version: `https://<your account host>/api/v2`. Only https; http is accepted for a local host |
| `api_key` | `$apiKey` | required | the API key of the account. Spaces and line breaks around it are dropped; anything else in it but printable ASCII is a `ConfigException` |
| `access_token` | `$accessToken` | required | the access token of the account, by the same rule |
| `timeout` | `$timeout` | `30` | seconds one request may take. Calls that charge wait at least 90 whatever is set here |
| `retries` | `$retries` | `3` | how many times a failed request is sent again, 0 to 10. See what is sent again: [reads](#errors), [calls that charge](#calls-that-charge-the-account) |
| `user_agent` | `$userAgent` | none | the name of your application, put in front of the SDK's own `User-Agent` |
| `idempotency` | `$autoIdempotency` | `auto` | `auto` makes an `Idempotency-Key` for every call that charges; `off` sends one only when you give it |
| `cache_ttl` | `$cacheTtl` | `3600` | seconds a catalogue answer stays in the cache you gave, 1 to 86400 |
| `allow_insecure_http` | `$allowInsecureHttp` | `false` | accept an `http://` address of a host that is not local. The keys travel in headers: only for a development server you trust |

`new Esimba($config, $transport, $logger, $cache)` takes three more things, all optional:

- **a cache**, any PSR-16 one. The catalogue changes rarely and the bundle list is large, so with a
  cache the SDK keeps catalogue answers there. Nothing else is cached, and without a cache nothing is.
- **a logger**, any PSR-3 one. It gets one record per try, so a request that is sent again leaves
  several: `debug` for a success, `warning` for anything else. The context of a record has `method`,
  `path`, `attempt`, `duration_ms`, `status`, `request_id` and `error_code`; the message of a
  warning ends with the text of the failure, which for a refusal is the server's own words. Never
  the keys, a query string, or a body as a whole.
- **a transport**, see [Your own HTTP client](#your-own-http-client).

```php
$esimba = new Esimba($config, logger: $yourPsr3Logger, cache: $yourPsr16Cache);
```

The API keys are not kept in the `Config` object, so no dump of it or of an `Esimba` object shows
them (`var_dump`, `var_export`, `dd()` and `dump()` in Laravel); read them with `$config->apiKey()`
and `$config->accessToken()`. For the same reason a `Config` cannot be serialized, and neither can
an `Esimba` object: `serialize()` throws a `NotSerializableException`. Give a queue job the name of
the account and build the config inside it.

## Methods

Every method takes a last optional argument, `RequestOptions`: a key of your own for a call that
charges (`idempotencyKey`), your own id of the request (`clientRequestId`), a timeout for this call
(`timeout`) and, for the catalogue, `fresh: true` to go past the cache.

The links lead to the method on the API documentation page at `docs.esimba.ai`.

### Catalogue: `$esimba->bundles()`

| Method | API call | Documentation |
|---|---|---|
| `list(bool $withAsync = false)` | `GET /bundles` | [getBundlesList](https://docs.esimba.ai/#tag/Bundles/operation/getBundlesList) |
| `byType(BundleType $type)` | `GET /bundles/{type}` | [getBundlesByType](https://docs.esimba.ai/#tag/Bundles/operation/getBundlesByType) |
| `get(int $id)` | `GET /bundles/{id}` | [showBundle](https://docs.esimba.ai/#tag/Bundles/operation/showBundle) |
| `countries()` | `GET /countries` | [Countries / Regions](https://docs.esimba.ai/#tag/Countries-Regions) |
| `regions()` | `GET /regions` | [Countries / Regions](https://docs.esimba.ai/#tag/Countries-Regions) |
| `networkProviders()` | `GET /network_providers` | [getNetworkProvidersList](https://docs.esimba.ai/#tag/Network-Providers/operation/getNetworkProvidersList) |
| `productTypes()` | `GET /product_types` | [getProductTypesList](https://docs.esimba.ai/#tag/Product-Types/operation/getProductTypesList) |
| `esimEnabledDevices()` | `GET /esim_enabled_devices` | [getEsimEnabledDevices](https://docs.esimba.ai/#tag/eSIM-devices/operation/getEsimEnabledDevices) |

```php
$bundles = $esimba->bundles()->list();                       // all of them at once
$europe  = $esimba->bundles()->byType(BundleType::Regional);
$bundle  = $esimba->bundles()->get(42);
$bundles->isFromCache();                                     // true when the cache answered
$esimba->bundles()->list(options: new RequestOptions(fresh: true)); // past the cache
```

### Account: `$esimba->account()`

| Method | API call | Documentation |
|---|---|---|
| `balance()` | `GET /account_balance` | [getAccountBalance](https://docs.esimba.ai/#tag/Account-Balance/operation/getAccountBalance) |
| `transactions(int $page = 1, int $perPage = 25, ?string $sortField, ?SortOrder $sortOrder, ?string $commonFilter)` | `GET /transactions` | [getTransactions](https://docs.esimba.ai/#tag/Transactions/operation/getTransactions) |
| `iterateTransactions(int $perPage = 25, ?string $sortField, ?SortOrder $sortOrder, ?string $commonFilter, int $startPage = 1)` | `GET /transactions`, page by page | the same |

```php
foreach ($esimba->account()->iterateTransactions() as $transaction) {
    // one record at a time, pages are requested as the loop reaches them
}
```

### Lines: `$esimba->lines()`

| Method | API call | Documentation |
|---|---|---|
| `list(int $page = 1, int $perPage = 25, ?LineStatus $status, ?bool $autoRefill, bool $esimOnly = false)` | `GET /lines` | [getLinesList](https://docs.esimba.ai/#tag/Lines/operation/getLinesList) |
| `iterate(int $perPage = 25, ?LineStatus $status, ?bool $autoRefill, bool $esimOnly = false, int $startPage = 1)` | `GET /lines`, page by page | the same |
| `filterData()` | `GET /lines/filter_data` | [getFiltersList](https://docs.esimba.ai/#tag/Lines/operation/getFiltersList) |
| `get(string $iccid)` | `GET /line/{iccid}/get_details` | [getLineDetails](https://docs.esimba.ai/#tag/Lines/operation/getLineDetails) |
| `availableRefills(string $iccid)` | `GET /line/{iccid}/available_refills` | [getAvailableRefills](https://docs.esimba.ai/#tag/Lines/operation/getAvailableRefills) |
| `transactions(string $iccid, int $page = 1, int $perPage = 25, ?string $sortField, ?SortOrder $sortOrder)` | `GET /line/{iccid}/transactions` | [getLineTransactions](https://docs.esimba.ai/#tag/Lines/operation/getLineTransactions) |
| `auditLogs(string $iccid, int $page = 1, int $perPage = 25, ?string $sortField, ?SortOrder $sortOrder)` | `GET /line/{iccid}/audit_logs` | [getAuditLogs](https://docs.esimba.ai/#tag/Lines/operation/getAuditLogs) |
| `refill(string $iccid, ?int $amountMb, ?int $amountDays, ?int $voiceMinutes, ?int $smsCount)` **charges** | `POST /line/{iccid}/refill` | [refillLine](https://docs.esimba.ai/#tag/Lines/operation/refillLine) |
| `addPlan(string $iccid, int $bundleId, ?int $amountMb)` **charges when `$amountMb` is given** | `POST /line/{iccid}/add_plan` | [addPlanToPSIMLine](https://docs.esimba.ai/#tag/Lines/operation/addPlanToPSIMLine) |
| `turnOnAutoRefill(string $iccid, int $amountMb, ?int $amountDays, ?float $billProtectAmount, ?int $voiceMinutes, ?int $smsCount)` | `POST /line/{iccid}/turn_on_auto_refill` | [turnOnAutoRefill](https://docs.esimba.ai/#tag/Lines/operation/turnOnAutoRefill) |
| `turnOffAutoRefill(string $iccid)` | `PUT /line/{iccid}/turn_off_auto_refill` | [turnOffAutoRefill](https://docs.esimba.ai/#tag/Lines/operation/turnOffAutoRefill) |
| `updateNotes(string $iccid, ?string $notes)` | `PUT /line/{iccid}/update_notes` | [updateNotes](https://docs.esimba.ai/#tag/Lines/operation/updateNotes) |
| `setDeactivationDate(string $iccid, DateTimeInterface\|string $date)` | `PUT /line/{iccid}/deactivation_date` | [updateDeactivationDate](https://docs.esimba.ai/#tag/Lines/operation/updateDeactivationDate) |
| `block(string $iccid, string $reason)` | `POST /line/{iccid}/block` | [blockLine](https://docs.esimba.ai/#tag/Lines/operation/blockLine) |
| `restore(string $iccid)` | `POST /line/{iccid}/restore` | [restoreLine](https://docs.esimba.ai/#tag/Lines/operation/restoreLine) |

```php
$esimba->lines()->refill($iccid, amountMb: 1024);
$esimba->lines()->block($iccid, 'reported lost');
```

### Orders: `$esimba->orders()`

| Method | API call | Documentation |
|---|---|---|
| `create(LineOrder $order)` **charges** | `POST /line/create` | [createLine](https://docs.esimba.ai/#tag/Lines/operation/createLine) |
| `createAsync(LineOrder $order)` **charges** | `POST /line/create_async` | [createLineAsync](https://docs.esimba.ai/#tag/Lines/operation/createLineAsync) |
| `status(string $orderRequestId)` | `GET /request/{requestId}` | [getFlowResult](https://docs.esimba.ai/#tag/Lines/operation/getFlowResult) |
| `waitUntilCompleted(string $orderRequestId, float $timeout = 60.0, float $interval = 3.0)` | `GET /request/{requestId}`, until the order is done | the same |

An order is described by a `LineOrder`: `LineOrder::forBundle(int $bundleId, ...)` for a bundle you
chose from the catalogue, `LineOrder::byCountry(string $countryCode, BundleKind $kind, int $refillMb, ...)`
to let the server choose one for a country.

```php
$order = $esimba->orders()->create(LineOrder::forBundle(42, refillMb: 1024));
$iccid = $order['sim_card']['iccid'];        // for several lines ['sim_card'] is a list of them
$lpa   = $order['sim_card']['lpa_code'];     // what the phone needs to install the eSIM

// Bundles that are ordered asynchronously answer with a request id:
$placed = $esimba->orders()->createAsync(LineOrder::forBundle(77, refillDays: 7));
$done   = $esimba->orders()->waitUntilCompleted($placed['request_id']);
```

When the server answers, the wait ends in one of three ways:

- **the answer**, when the order is completed: the lines are in `$done['result']['sim_cards']`;
- **`OrderPendingException`**, when the order was still being processed as the wait ended. That is
  not a failure: most orders are done within minutes, a few take hours. Ask again later with
  `orders()->status($e->orderRequestId())`;
- **`OrderFailedException`**, when the server has given the order up (the status `failed`, the code
  `order_failed`). The order was charged when it was placed and is not refunded by itself. Do not
  place it again from code: quote `$e->orderRequestId()` to support. `$e->reason()` is the server's
  text for people. In a rare case such an order is picked up again and `status()` reads
  `processing` or `completed`: once it is completed, the lines are on the account and no refund is due.

Any other `EsimbaException` means that a question about the order failed, not the order itself:
the order was placed, its state is unknown, ask again with `orders()->status()`.

`orders()->status()` never throws for a failed order: it gives the answer as it came, with `failed`
in `['status']` and the error in `['result']`.

### Refunds: `$esimba->refunds()`

| Method | API call | Documentation |
|---|---|---|
| `create(array $iccids, string $reason)` | `POST /refund` | [refundEsimLines](https://docs.esimba.ai/#tag/Refund-eSIM-lines/operation/refundEsimLines) |

```php
$refund = $esimba->refunds()->create(['8910300000005211234'], 'Ordered by mistake');   // $refund['refund_id']
```

### Sandbox: `$esimba->sandbox()`

| Method | API call | Documentation |
|---|---|---|
| `simulateUsage(string $iccid, int $usedMb)` | `POST /sandbox/line/{iccid}/simulate_usage` | the "Sandbox" block at the top of the documentation page |

Only the sandbox server answers this call; on a production account it is refused with `not_found`.

```php
$esimba->sandbox()->simulateUsage('8910300000005211234', usedMb: 300);
```

## Answers

A method returns an `ApiResponse`: the server's JSON as it came, with no fields renamed. Read it as
an array (`$answer['sim_card']['iccid']`) or take all of it (`$answer->toArray()`); it cannot be
written to. Next to the body it has `requestId()`, `httpStatus()`, `header($name)` and
`isFromCache()`.

## Errors

What the SDK throws comes in three kinds. An `EsimbaException` is a call that failed: no answer
(`TransportException`), a refusal (`ApiException` and its subclasses, by what you can do about it),
a success that cannot be read (`UnexpectedResponseException`, not an `ApiException`: after an
order it was most likely placed), an asynchronous order still being processed
(`OrderPendingException`) or one the server has given up (`OrderFailedException`). An `InvalidArgumentException` or a
`ConfigException` is a mistake in the calling code, thrown before anything is sent, and is not an
`EsimbaException`, so a catch written for failed orders does not hide it. A
`WebhookVerificationException` is a webhook that was not accepted. All of them carry the
`EsimbaThrowable` interface.

```
EsimbaThrowable                      everything the SDK throws on purpose
├── EsimbaException                  a call failed: idempotencyKey(), certainlyNotPerformed()
│   ├── TransportException           no answer: isRetryable()
│   ├── ResponseException            an answer came: httpStatus(), requestId(), rawBody()
│   │   ├── ApiException             a refusal: errorCode(), details(), retryAfter()
│   │   │   └── its subclasses, see the table below
│   │   └── UnexpectedResponseException   a success that cannot be read
│   ├── OrderPendingException        orderRequestId(), lastResponse()
│   └── OrderFailedException         orderRequestId(), lastResponse(), reason(), errorCode()
├── InvalidArgumentException         a wrong argument, nothing was sent
├── ConfigException                  a wrong setting
├── NotSerializableException         a Config or an Esimba object given to serialize()
└── WebhookVerificationException     reason(), cameFromTheServer()
```

A refusal is an `ApiException` of the class its code belongs to. Catch the class when the reaction
is the same for the whole group, compare `errorCode()` with a constant of `ErrorCode` when it is not.

| Class | Codes | What to do |
|---|---|---|
| `AuthenticationException` | `unauthenticated`, `otp_expired`, `otp_invalid` | check the keys and the address |
| `PermissionException` | `forbidden`, `account_suspended`, `user_deactivated`, `line_block_refused_by_role`, `line_block_refused_by_operator` | the account may not do this; talk to esimba.ai |
| `NotFoundException` | `not_found`, `line_not_found`, `bundle_not_found`, `bundle_family_not_found`, `request_not_found`, `payment_not_found`, `refills_not_found` | check the ICCID or the id |
| `InvalidRequestException` | `validation_failed`, `invalid_parameter`, `bad_request`, `invalid_country_code`, `refill_not_available`, `refill_amount_below_minimum`, `method_not_allowed`, `async_order_required`, `sync_order_required`, `order_limit_exceeded` | fix the request; `details()` names the fields |
| `BundleUnavailableException` | `bundle_out_of_stock`, `bundle_archived`, `bundle_not_purchasable`, `bundle_type_not_available`, `bundle_type_not_supported` | offer another bundle |
| `PaymentException` | `payment_failed`, `checkout_rejected`, `first_top_up_required`, `billing_protection_exceeded`, `payment_method_missing`, `partner_payments_disabled`, `payment_flow_not_available` | top up the balance or fix the payment method |
| `LineStateException` | `line_blocked`, `line_not_refillable`, `line_already_blocked`, `line_not_blocked`, `refund_already_in_progress` | the line is not in a state for this call |
| `IdempotencyException` | `idempotency_key_invalid`, `idempotency_key_mismatch`, `idempotency_conflict`, `order_id_reused` | see [Calls that charge the account](#calls-that-charge-the-account) |
| `RateLimitException` | `rate_limited` | wait `retryAfter()` seconds |
| `ServerException` | `internal_error`, `temporarily_unavailable`, and a 5xx with a code the SDK does not know or with no code | try later; after a call that charges look at the lines first |

A code this version of the SDK does not know is a plain `ApiException` with that code, so a new
code on the server does not break your code. A refusal without a code (an older server) gets its
class from the HTTP status.

The request limit is handled for you: a call it turned away is sent again after the time the server
names, when that is 15 seconds or less. A longer wait comes back as a `RateLimitException` with
`retryAfter()`.

A read (any GET) is also sent again after a timeout, a broken connection and the answers 500, 502,
503 and 504: up to `retries` times, with pauses of about 1, 2 and 4 seconds. With the defaults a
read that keeps timing out takes about two minutes before it fails; inside a web request set
`retries` to 0 or 1 and a shorter `timeout`. A write is never sent again after any of these.

## Calls that charge the account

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

## Webhooks

Webhooks are checked without an Esimba object, with the webhook key of the account:

```php
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\WebhookVerificationException;
use Esimba\Sdk\Webhook\EventType;
use Esimba\Sdk\Webhook\Webhooks;

try {
    $event = Webhooks::verify(file_get_contents('php://input'), $_SERVER['HTTP_X_KEEPGO_SIGNATURE'] ?? null, $webhookKey);
    // In Laravel: Webhooks::verify($request->getContent(), $request->header(Webhooks::SIGNATURE_HEADER), $webhookKey)
    // While the key is being changed, pass both: Webhooks::verify($body, $signature, [$newKey, $oldKey])
} catch (InvalidArgumentException $e) {
    // The webhook key cannot be used (empty, blank, or with a character that cannot be seen):
    // your settings are wrong, not the caller. The message names the key, it never holds it.
    error_log('The webhook key cannot be used: ' . $e->getMessage());
    http_response_code(500);
    exit;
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

A key that is empty or blank, alone or in a list, is an `InvalidArgumentException`, not a webhook to
refuse: answer 500 and look at your settings. Spaces and line breaks around a key do not matter, so
a key read from a file that ends with a line break works as it is. A key with anything in it but
printable ASCII, such as the mark some editors put at the start of a file, is an
`InvalidArgumentException` too: with it no signature would fit. The same rules hold for the API key
and the access token in `Config`, where the mistake is a `ConfigException`.

The names of the events are constants of `EventType`. An event the SDK does not name yet still
passes the check: compare `$event->type` with the string from the documentation.

## Your own HTTP client

By default the SDK sends requests with curl. To send them through an HTTP client you already have,
give the `Esimba` object a `Psr18Transport` built on any PSR-18 client and PSR-17 factories, or a
`Transport` of your own.

If you pass your own HTTP client (`Psr18Transport`), give it a timeout of 90 seconds or more: the
SDK cannot set one on a client it did not make. And make it open a new connection for every write.
A client built on libcurl otherwise sends a write again by itself when a kept connection dies
without an answer, and the order is placed twice. For Guzzle: `'curl' => [CURLOPT_FRESH_CONNECT => true]`.
The default transport does this already.

Whatever a `Transport` of your own throws, the caller gets a `TransportException` with the cause in
`getPrevious()`. That takes in a failed assertion of a test made inside the transport, which the
code under test may then handle as a failed call: check what was sent after the call
(`FakeTransport::requests()`), not inside `send()`.

In a `Transport` of your own do not print the `Request`: its headers carry the API keys, and
`var_export()` or `dump()` show them. Mark the parameter `#[\SensitiveParameter]`, as the SDK's
transports do, so that the keys stay out of stack traces as well.

## Testing your code without the network

`Esimba::fake()` gives an SDK that sends nothing: the answers come from a `FakeTransport` in the
order you queued them, nothing is sent again, and waiting for an asynchronous order does not really
wait.

```php
use Esimba\Sdk\Exception\PaymentException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\Testing\FakeTransport;

$transport = (new FakeTransport())->push(
    FakeTransport::json(['ack' => 'success', 'account_balance' => 12.5]),
    FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'payment_failed', 'message' => 'Card declined']], 422),
);
$esimba = Esimba::fake($transport);

$esimba->account()->balance()['account_balance'];   // 12.5

try {
    $esimba->lines()->refill('8910300000005211234', amountMb: 1024);
} catch (PaymentException $e) {
    $e->errorCode();   // 'payment_failed'
}

$transport->requests()[1]->method;   // 'POST': what your code sent, to assert on
```

Queue an exception instead of an answer to try a failure of the network:
`$transport->push(TransportException::noAnswer('timed out'))`. A test that asks for more answers
than it queued fails with a `NoAnswerQueuedException`, which is not an `EsimbaThrowable`, so the code
under test does not swallow it.

## Examples

The `examples` folder has scripts that run as they are. They take the account from the environment;
use the keys of a sandbox account, since some of them charge.

```
ESIMBA_BASE_URL=https://myaccount.sandbox.esimba.ai/api/v2 ESIMBA_API_KEY=... ESIMBA_ACCESS_TOKEN=... php examples/balance.php
```

| Script | What it shows |
|---|---|
| `balance.php` | the first call, a refusal and a failure of the network |
| `catalogue-with-cache.php` | the bundle list kept in a cache of yours |
| `order-sync.php` | an order with a key of your own; "not ordered" told from "outcome unknown" |
| `order-async-and-wait.php` | an asynchronous order and the wait for it |
| `refill.php` | what a line can be refilled with, and the refill |
| `refund.php` | a refund of one or several lines |
| `webhook-receiver.php` | the address webhooks are sent to |
| `testing-without-network.php` | a test of your code with queued answers; needs no keys |

## Versions

- Versions are numbered 1.2.3. An update inside 1.x breaks nothing.
- A change that breaks (a method removed or renamed, the shape of an answer changed) comes only in 2.0.
- A new error code on the server does not break an older SDK: it is a plain `ApiException` with that code.
- The lowest PHP version is raised when the old one stops getting security fixes; older versions of
  the SDK stay available.
- After 2.0 is out, 1.x gets fixes for 12 more months.

The SDK works with API v2. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## Support

When you write to your Personal Manager at esimba.ai about a call, quote its request id: `$answer->requestId()` of an answer,
`$e->requestId()` of a refusal. For a call that charges add `$e->idempotencyKey()`, and for an
asynchronous order `$e->orderRequestId()`.

## Development

```
composer install
composer test        # unit tests, no network
composer stan        # phpstan, level max
composer test-live   # real requests to the API from .env (sandbox or local server), see .env.example
php tools/check-error-codes.php <file with the API's list of codes>
```

## License

MIT, see [LICENSE](LICENSE).
