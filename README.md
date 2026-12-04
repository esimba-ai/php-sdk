# esimba.ai PHP SDK

The PHP client for the esimba.ai Partner API v2. Use it to browse the eSIM catalogue, check your
balance, order and manage lines, request refunds and verify incoming webhooks.

- [Installation](#installation)
- [Quick start](#quick-start)
- [Configuration](#configuration)
- [Methods](#methods)
- [Responses](#responses)
- [Errors](#errors)
- [Requests that charge your account](#requests-that-charge-your-account)
- [Webhooks](#webhooks)
- [Custom HTTP client](#custom-http-client)
- [Testing without the network](#testing-without-the-network)
- [Examples](#examples)
- [Versioning](#versioning)
- [Support](#support)
- [Development](#development)
- [License](#license)

## Installation

```
composer require esimba/php-sdk
```

Requires PHP 8.3 or newer with the `curl` and `json` extensions.

## Quick start

Start with the sandbox: it uses no real money and no real lines. Register a sandbox account at
<https://myaccount.sandbox.esimba.ai/partner/register>: a new account comes with a test
balance. You will find the API key and the access token under "API Credentials" in your
account. The base URL is your account host followed by `/api/v2`. For production, use the base
URL and the keys of your esimba.ai account instead. How the sandbox differs from production is
described in the "Sandbox" block of the
[API documentation](https://docs.esimba.ai/).

```php
use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Esimba;

// The sandbox. A real account: https://myaccount.esimba.ai/api/v2
$esimba = new Esimba(new Config('https://myaccount.sandbox.esimba.ai/api/v2', $apiKey, $accessToken));

try {
    $balance = $esimba->account()->balance();   // the server's JSON as is: $balance['...'], $balance->toArray()
} catch (ApiException $e) {
    $e->errorCode();    // one of Esimba\Sdk\ErrorCode::*
    $e->requestId();    // quote it to support
}
```

The complete first flow, from picking a bundle to a line with data on it, takes three requests.
`examples/first-line.php` runs the same flow with every failure handled.

```php
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;

$bundle = $esimba->bundles()->list()['bundles'][0];   // the catalogue: choose the bundle you sell
$refill = $bundle['refills'][0];                      // what a line of it is ordered with

$key = Esimba::newIdempotencyKey();                   // save it with your record of the order before the call

$order = $esimba->orders()->create(                   // charges the account
    LineOrder::forBundle($bundle['id'], refillMb: $refill['amount_mb'], refillDays: $refill['amount_days'] ?? null),
    new RequestOptions(idempotencyKey: $key),         // one key for this one order
);
$iccid = $order['sim_card']['iccid'];                 // names the line in every later call
$lpa   = $order['sim_card']['lpa_code'];              // what the phone needs to install the eSIM

$left = $esimba->lines()->get($iccid)['sim_card']['remaining_usage_kb'];
```

An order charges your account. Read
[Requests that charge your account](#requests-that-charge-your-account) before you place a real one.

## Configuration

`new Config($baseUrl, $apiKey, $accessToken, ...)` takes the options as named arguments.
`Config::fromArray([...])` takes them as an array, which suits a framework config file. Values
read from environment variables can be strings.

| Array key | Argument | Default | Description |
|---|---|---|---|
| `base_url` | `$baseUrl` | required | The API root, including the version: `https://<your account host>/api/v2`. HTTPS only. Plain HTTP is accepted only for localhost (`localhost`, a name under `.localhost`, `127.0.0.1`, `[::1]`) or with `allow_insecure_http` |
| `api_key` | `$apiKey` | required | Your account's API key. Leading and trailing whitespace is trimmed. Any character outside printable ASCII throws a `ConfigException` |
| `access_token` | `$accessToken` | required | Your account's access token. The same rules apply |
| `timeout` | `$timeout` | `30` | Seconds one attempt may take, up to 3600. A request that is retried takes longer. Requests that charge your account wait at least 90 seconds per attempt regardless of this value |
| `retries` | `$retries` | `3` | How many times a failed request is retried, 0 to 10. For what is retried, see [reads](#errors) and [requests that charge your account](#requests-that-charge-your-account) |
| `user_agent` | `$userAgent` | none | The name of your application. It is prepended to the SDK's own `User-Agent` |
| `idempotency` | `$autoIdempotency` | `auto` | `auto` generates an `Idempotency-Key` for every request that charges your account. `off` sends one only when you provide it |
| `cache_ttl` | `$cacheTtl` | `3600` | Seconds a catalogue response stays in the cache you provide, 1 to 86400 |
| `allow_insecure_http` | `$allowInsecureHttp` | `false` | Accept an `http://` address for a host that is not local. Your API keys travel in the request headers, so use this only with a development server you trust |

`new Esimba($config, $transport, $logger, $cache)` accepts three more optional arguments:

- **A cache**: any PSR-16 implementation. The catalogue changes rarely and the bundle list is
  large, so with a cache the SDK stores catalogue responses there. Nothing else is cached, and
  without a cache nothing is cached at all.
- **A logger**: any PSR-3 implementation. It receives one record per attempt, so a retried
  request produces several: `debug` for a success, `warning` for anything else. The record
  context contains `method`, `path`, `attempt`, `duration_ms`, `status`, `request_id` and
  `error_code`. A warning message ends with the failure text, which for an API error is the
  server's own message. Records never contain your API keys, a query string or a full body.
  For a request about a line, `path` contains the ICCID, which identifies your customer's
  device: treat these logs like any other customer data.
- **A transport**: see [Custom HTTP client](#custom-http-client).

```php
$esimba = new Esimba($config, logger: $yourPsr3Logger, cache: $yourPsr16Cache);
```

The `Config` object does not store your API keys, so dumping it or an `Esimba` object never
shows them (`var_dump`, `var_export`, and `dd()` or `dump()` in Laravel). Read them with
`$config->apiKey()` and `$config->accessToken()`. For the same reason, neither `Config` nor
`Esimba` can be serialized: `serialize()` throws a `NotSerializableException`. Pass a queue
job the name of the account and build the config inside the job.

## Methods

Every method accepts an optional last argument, `RequestOptions`: your own idempotency key for
a request that charges your account (`idempotencyKey`), your own request ID
(`clientRequestId`), a timeout for each attempt of this request (`timeout`) and, for catalogue
methods, `fresh: true` to bypass the cache.

The links point to each method in the API documentation at `docs.esimba.ai`.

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

The prices differ between these methods. `list()` and `get()` return the prices your account is
charged. `byType()` returns retail prices: what your own customers pay according to the retail
price list in your account. To know what an order will cost you, use `list()` or `get()`.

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

A `LineOrder` describes an order. Use `LineOrder::forBundle(int $bundleId, ...)` for a bundle
you picked from the catalogue, or
`LineOrder::byCountry(string $countryCode, BundleKind $kind, int $refillMb, ...)` to let the
server pick one for a country.

With `byCountry()` the response does not say which bundle the server picked. The server picks
it by the country and the preference alone: it does not look at how the bundle is ordered or
which amounts it is sold in. So the order can be rejected with `async_order_required` (or
`bundle_type_not_supported`, when your account has no access to such bundles) or with
`refill_not_available`, whichever `BundlePreference` you pass: another preference only makes
the server pick another bundle. To know what you order, pick the bundle from the catalogue and
use `forBundle()`.

```php
$order = $esimba->orders()->create(LineOrder::forBundle(42, refillMb: 1024));
$iccid = $order['sim_card']['iccid'];        // for several lines ['sim_card'] is a list of them
$lpa   = $order['sim_card']['lpa_code'];     // what the phone needs to install the eSIM

// Bundles that are ordered asynchronously answer with a request id. The list of bundles has them
// only when asked: $esimba->bundles()->list(withAsync: true) (the unlimited ones, for example).
$placed = $esimba->orders()->createAsync(LineOrder::forBundle(77, refillDays: 7));
$done   = $esimba->orders()->waitUntilCompleted($placed['request_id']);
```

Once the server responds, the wait ends in one of three ways:

- **A response**, when the order is completed. The lines are in `$done['result']['sim_cards']`.
- **`OrderPendingException`**, when the order is still being processed as the wait ends. This
  is not a failure: most orders complete within minutes, a few take hours. Check again later
  with `orders()->status($e->orderRequestId())`.
- **`OrderFailedException`**, when the server has given up on the order (status `failed`, error
  code `order_failed`). Your account was charged when the order was placed, and the charge is
  not refunded automatically. Do not place the order again from code: contact support and
  quote `$e->orderRequestId()`. `$e->reason()` is the server's message for people. In rare
  cases the server picks such an order up again and `status()` returns `processing` or
  `completed`. Once it is completed, the lines are on your account and no refund is due.

Any other `EsimbaException` means that the status request failed, not the order. The order was
placed and its state is unknown: check again with `orders()->status()`.

`orders()->status()` never throws for a failed order. It returns the response as it came, with
`failed` in `['status']` and the error in `['result']`.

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

Only the sandbox server handles this request. A production account gets a `not_found` error.

```php
$esimba->sandbox()->simulateUsage('8910300000005211234', usedMb: 300);
```

## Responses

A method returns an `ApiResponse`: the server's JSON response exactly as received, with no
fields renamed. Read it like an array (`$answer['sim_card']['iccid']`) or get all of it with
`$answer->toArray()`. It is read-only. Besides the body it provides `requestId()`,
`httpStatus()`, `header($name)` and `isFromCache()`. The two exceptions are `lines()->iterate()`
and `account()->iterateTransactions()`: they yield the records one by one, as arrays.

It behaves like a PHP array. Reading a field that is not in the response returns `null` and
triggers a warning ("Undefined field"), because that is usually a misspelled name. For a field
the server may omit, check first: `isset($answer['data_bundles'])` or
`$answer['data_bundles'] ?? []`.

## Errors

The SDK throws three kinds of exceptions.

An `EsimbaException` is a request that failed: no response (`TransportException`), an API error
(`ApiException` and its subclasses, grouped by what you can do about it), a 2xx response that
cannot be read (`UnexpectedResponseException`, which is not an `ApiException`: after an order
the outcome is unknown), an asynchronous order that is still being processed
(`OrderPendingException`) or one the server has given up on (`OrderFailedException`).

An `InvalidArgumentException` or a `ConfigException` is a mistake in the calling code. It is
thrown before anything is sent and is not an `EsimbaException`, so a `catch` written for failed
orders does not hide it.

A `WebhookVerificationException` is a webhook that was not accepted.

All of them implement the `EsimbaThrowable` interface.

```
EsimbaThrowable                      everything the SDK throws on purpose
├── EsimbaException                  a request failed: idempotencyKey(), certainlyNotPerformed()
│   ├── TransportException           no response: isRetryable()
│   ├── ResponseException            a response arrived: httpStatus(), requestId(), rawBody()
│   │   ├── ApiException             an API error: errorCode(), details(), retryAfter()
│   │   │   └── its subclasses, see the table below
│   │   └── UnexpectedResponseException   a 2xx response that cannot be read
│   ├── OrderPendingException        orderRequestId(), lastResponse()
│   └── OrderFailedException         orderRequestId(), lastResponse(), reason(), errorCode()
├── InvalidArgumentException         an invalid argument, nothing was sent
├── ConfigException                  an invalid configuration value
├── NotSerializableException         a Config or an Esimba object passed to serialize()
└── WebhookVerificationException     reason(), cameFromTheServer()
```

An API error is an `ApiException` of the class its error code belongs to. Catch the class when
you handle the whole group the same way. Compare `errorCode()` with an `ErrorCode` constant
when you do not.

| Class | Codes | What to do |
|---|---|---|
| `AuthenticationException` | `unauthenticated`, `otp_expired`, `otp_invalid` | Check your API keys and base URL |
| `PermissionException` | `forbidden`, `account_suspended`, `user_deactivated`, `line_block_refused_by_role`, `line_block_refused_by_operator` | Your account is not allowed to do this. Contact esimba.ai |
| `NotFoundException` | `not_found`, `line_not_found`, `bundle_not_found`, `bundle_family_not_found`, `request_not_found`, `payment_not_found`, `refills_not_found` | Check the ICCID or the ID |
| `InvalidRequestException` | `validation_failed`, `invalid_parameter`, `bad_request`, `invalid_country_code`, `refill_not_available`, `refill_amount_below_minimum`, `method_not_allowed`, `async_order_required`, `sync_order_required`, `order_limit_exceeded` | Fix the request. `details()` lists the fields |
| `BundleUnavailableException` | `bundle_out_of_stock`, `bundle_archived`, `bundle_not_purchasable`, `bundle_type_not_available`, `bundle_type_not_supported` | Offer another bundle |
| `PaymentException` | `payment_failed`, `checkout_rejected`, `first_top_up_required`, `billing_protection_exceeded`, `payment_method_missing`, `partner_payments_disabled`, `payment_flow_not_available` | Top up your balance or fix the payment method |
| `LineStateException` | `line_blocked`, `line_not_refillable`, `line_already_blocked`, `line_not_blocked`, `refund_already_in_progress` | The line is not in the right state for this request |
| `IdempotencyException` | `idempotency_key_invalid`, `idempotency_key_mismatch`, `idempotency_conflict`, `order_id_reused` | See [Requests that charge your account](#requests-that-charge-your-account) |
| `RateLimitException` | `rate_limited` | Wait `retryAfter()` seconds |
| `ServerException` | `internal_error`, `temporarily_unavailable`, and a 5xx with a code the SDK does not know or with no code | Try again later. After a request that charges your account, check the lines first |

An error code that this version of the SDK does not know becomes a plain `ApiException` with
that code, so a new code on the server does not break your code. An error without a code (from
an older server) gets its class from the HTTP status.

Rate limits are handled for you. A rate-limited request is retried after the delay the server
specifies, if that is 15 seconds or less. A longer delay throws a `RateLimitException` with
`retryAfter()`.

A read (any GET) is also retried after a timeout, a dropped connection, and 500, 502, 503 and
504 responses: up to `retries` times, with delays of about 1, 2 and 4 seconds. With the
defaults, a read that keeps timing out takes about two minutes to fail. Inside a web request,
set `retries` to 0 or 1 and use a shorter `timeout`. A write is never retried after any of these.

## Requests that charge your account

Orders, refills and `addPlan()` charge your account, so the SDK handles them with extra care:

- Each one carries an `Idempotency-Key`, unless `idempotency` is `off` in the config and you
  provide no key of your own.
- It is retried automatically only when the first attempt was definitely not processed: there
  was no connection, or the request was rate limited. Every other write, such as blocking a
  line or updating a note, follows the same rule.
- The SDK waits at least 90 seconds for the response, because the server may be waiting for a
  card payment. Run these requests from a queue job or a console command, not inside a web
  request. A shorter `timeout` in `RequestOptions` is rejected for them.
- The response counts as a success only when it contains `"ack": "success"`, which the API
  returns for every such request that goes through. Any other response that is not an error
  throws an `UnexpectedResponseException`: the outcome is unknown.

**Give the job more time than the request.** A request that charges your account can take
longer than the 90 seconds one attempt is given. When it is rate limited it is retried, up to
`retries` times with up to 15 seconds between attempts. A rate-limited attempt is answered at
once, so it is the waiting that adds up: the longest the request can take is the timeout (90
seconds, or the config value if that is larger) plus 15 seconds per retry, 135 seconds with the
default of 3 retries. If your queue decides the job is stuck before that, the job ends with the
outcome unknown. Laravel's defaults do exactly that: a worker allows a job 60 seconds, and the
queue considers the job lost after 90. With one try (the default), the job is marked as failed
while the order may still go through. With more, set by `$tries` on the job or by `--tries` on
the worker, a second worker runs the job and places a second order alongside the first. Set the
job's `$timeout` above the longest the request can take (for example 150 with the defaults),
the queue's `retry_after` above that (for example 180; on SQS this is the queue's visibility
timeout), and `$tries` to 1, unless your own code decides when to run the job again, as shown
below.

**Use your own idempotency key for every order.** Without one, the SDK generates a new key each
time you call the method, so a queue job that runs again places a second order and your account
is charged twice. Generate the key once, save it with your order record, and only then send the
request:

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

The state is what stops a second run from placing an order. The key alone does not, as
explained below. `Order`, `esimba_state`, `esimba_key` and `markForReview()` are yours to name
and build. The example uses Laravel conventions.

**When the outcome is unknown, do not order again right away.** If `certainlyNotPerformed()` is
false:

1. Do not resend the request with a new key. That is how an account gets charged twice.
2. Check the account: look for the new line in `lines()->list()`, or for the charge in
   `account()->transactions()`. For an asynchronous order whose `request_id` you already have,
   call `orders()->status()`.
3. If the order is there, record it as done. If it is not, resend the same request with the
   same key, or contact support with `$e->requestId()` and `$e->idempotencyKey()`.

`certainlyNotPerformed()` is true only when the server definitely did nothing: the request was
never sent, or it was rejected before the server took any money or changed a line (invalid
keys, the rate limit). True means the request can be sent again, not that it will succeed:
invalid keys stay invalid.

False means unknown, not "done". It covers a timeout, a server error, a response that cannot
be read or lacks `"ack": "success"` (`UnexpectedResponseException`), and errors the server can
return after your account was charged, such as `invalid_parameter`. It also covers
`idempotency_key_mismatch`, which says that a different request has already gone through with
this key: another body, another line or other query parameters. If it is the same order, changed
after a request that may have gone through, the order exists, so do not send it again with a
new key. If the key was reused for another line by mistake, this request did nothing and needs
a key of its own. In all of these cases, check the account's lines and transactions first, and
keep doing so once a request has ended with an unknown outcome: when you send it again and get
true, that describes only the second time, not the first.

Sending a request again with the same key is safe in two cases: when the first one succeeded
(the server returns its result, and remembers it for 24 hours), and for about half a minute
while the first one is still running (the server responds with `idempotency_conflict`). A first
request that failed halfway, one that runs longer, or a repeat more than 24 hours later is
processed again. So the key lowers the chance of a duplicate order but does not rule it out: do
not re-run a job older than a day without checking the lines. The key the failed request was
sent with, yours or one the SDK generated, is available on the exception: `$e->idempotencyKey()`.

Never use one key for two lines. The SDK rejects a key it has already sent with a different
request (another line, another amount, another type of request) before anything is sent. It
only knows about requests sent through the same `Esimba` object. From another process, such a
request reaches the server, which tells keys apart by the type of request. Within one type it
rejects a key that has already gone through with another line, another body or other query
parameters (`idempotency_key_mismatch`): the second line is not refilled.

For the key, `create()` and `createAsync()` with the same order are one request: when `create()`
is rejected with `async_order_required`, send the order to `createAsync()` with the same key. A
job that does this can be run again with its key.

A key stays with the request it was first sent with. The SDK lets it go only when that request
was definitely not processed (`certainlyNotPerformed()` is true): the corrected order can then
go with the same key after `validation_failed`. In every other case, first find out whether the
order went through, as described above. If it did not and you change the order (another bundle,
another amount), generate a new key and save it with the order.

## Webhooks

Verify a webhook signature with your account's webhook key: the "Secret Key" field on the
Webhooks page of your account. No `Esimba` object is needed:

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

Pass the raw request body, byte for byte: the signature is computed over it. An event older
than two hours is rejected (the fourth argument changes that limit). A failed delivery may be
retried with the original body, including its timestamp, and the last retry may arrive more
than an hour after the event. A limit shorter than that would reject it.

Neither the signature nor the age check stops an event from arriving twice. A retried delivery
carries the same signature as the first, and so does a webhook that someone intercepted and
replays. Process each event once: store its `id` in the same database transaction as your own
changes, in a column with a unique index, and respond 200 to a duplicate without processing it
again, as [`examples/webhook-receiver.php`](examples/webhook-receiver.php) does. A server that
sends no `id` retries with identical bytes, so a hash of the body works instead.

An empty or blank key, alone or in a list, throws an `InvalidArgumentException`. That is not a
webhook to reject: respond 500 and check your configuration. Leading and trailing whitespace
in a key is ignored, so a key read from a file that ends with a line break works as is. A key
that contains anything other than printable ASCII, such as a byte order mark at the start of a
file, also throws an `InvalidArgumentException`: no signature would ever match it. The same
rules apply to the API key and the access token in `Config`, where the error is a
`ConfigException`.

Event names are constants of `EventType`. An event the SDK has no constant for still passes
verification: compare `$event->type` with the string from the API documentation.

## Custom HTTP client

By default the SDK sends requests with curl. To use an HTTP client you already have, pass the
`Esimba` object a `Psr18Transport` built on any PSR-18 client and PSR-17 factories, or your own
`Transport`.

When you pass your own HTTP client (`Psr18Transport`):

- **Set its timeout to 90 seconds or more.** The SDK cannot set a timeout on a client it did
  not create.
- **Disable redirects.** Your API keys travel in the request headers, and a client that follows
  a redirect sends them to whatever host the redirect names. The default transport follows no
  redirects and treats one as an error that names the address. Guzzle follows none through
  PSR-18. Symfony's client does, unless you create it with
  `HttpClient::create(['max_redirects' => 0])`.
- **Open a new connection for every write.** Otherwise a client built on libcurl resends a
  write on its own when a reused connection dies without a response, and the order is placed
  twice. For Guzzle: `'curl' => [CURLOPT_FRESH_CONNECT => true]`. The default transport
  already does this.

Whatever your HTTP client or your own `Transport` throws, the caller gets a
`TransportException` with the cause in `getPrevious()`. This includes a failed test assertion
made inside the transport, which the code under test may then handle as a failed request.
Assert on what was sent after the call (`FakeTransport::requests()`), not inside `send()`.

The cause is a `TransportCause`, not the exception your client threw. That exception holds the
request it failed on, with your API keys in its headers, and anything that prints the whole
failure (`print_r()`, a debugger dump) would reveal them. The SDK keeps text instead: the
class of the original exception in `thrownClass()`, its message in `getMessage()` with query
strings removed (they may hold a filter by name or by ICCID), and where it was thrown in
`thrownTrace()`. So do not test the cause with `instanceof` against your client's exception
classes. With `Psr18Transport`, `isRetryable()` on the `TransportException` is true for a
network failure. If your own `Transport` creates the `TransportException` itself, it can pass
along what its client threw, `TransportException::noAnswer($message, false, $e)`: the cause is
stored as text there too.

In your own `Transport`, never print the `Request`: its headers contain your API keys, and
`var_export()`, `json_encode()` or `dump()` would show them. Mark the parameter
`#[\SensitiveParameter]`, as the SDK's transports do, to keep the keys out of stack traces too.

## Testing without the network

`Esimba::fake()` returns an SDK that sends nothing. Responses come from a `FakeTransport` in the
order you queued them, nothing is retried, and waiting for an asynchronous order does not
actually wait.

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

To simulate a network failure, queue an exception instead of a response:
`$transport->push(TransportException::noAnswer('timed out'))`. A test that requests more
responses than it queued fails with a `NoAnswerQueuedException`. It is not an `EsimbaThrowable`,
so the code under test does not swallow it.

## Examples

The `examples` folder contains scripts that run as they are. They read the account from
environment variables. Use sandbox keys, because some of them charge the account.

```
ESIMBA_BASE_URL=https://myaccount.sandbox.esimba.ai/api/v2 ESIMBA_API_KEY=... ESIMBA_ACCESS_TOKEN=... php examples/balance.php
```

| Script | What it shows |
|---|---|
| `balance.php` | The first request, an API error and a network failure |
| `first-line.php` | The complete first flow: a bundle from the catalogue, the order, the install code and the remaining data |
| `catalogue-with-cache.php` | The bundle list stored in your own cache |
| `order-sync.php` | An order with your own idempotency key, and how to tell "not ordered" from "outcome unknown" |
| `order-async-and-wait.php` | An asynchronous order and waiting for it to complete |
| `refill.php` | The refills available for a line, and a refill |
| `refund.php` | A refund request for one or more lines |
| `webhook-receiver.php` | A webhook endpoint that processes each event once |
| `testing-without-network.php` | A test of your code with queued responses. Needs no keys |

## Versioning

- Versions are numbered 1.2.3. An update within 1.x does not break your code.
- A breaking change (a method, an argument or an exception class removed or renamed) happens
  only in 2.0.
- The shape of a response is not something the SDK guarantees. A response is the API v2 JSON
  as received, and its contents are defined by the API documentation, not by an SDK version.
- Anything marked `@internal` in the code (the classes that send requests and parse errors, the
  service constructors) is outside this guarantee and may change in any version.
- A new error code on the server does not break an older SDK: it becomes a plain
  `ApiException` with that code.
- The minimum PHP version is raised when the old one stops receiving security fixes. Older
  SDK versions stay available.
- After 2.0 is released, 1.x receives fixes for 12 more months.

The SDK works with API v2. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## Support

When you contact your Personal Manager at esimba.ai about a request, quote its request ID:
`$answer->requestId()` for a response, `$e->requestId()` for an error. For a request that
charges your account, add `$e->idempotencyKey()`, and for an asynchronous order,
`$e->orderRequestId()`.

Report a security issue in the SDK privately, not in a public issue: see [SECURITY.md](SECURITY.md).

## Development

```
composer install
composer test        # unit tests, no network
composer stan        # phpstan, level max
composer test-live   # real requests to the API from .env (sandbox or local server), see .env.example
php tools/check-error-codes.php <file with the API's list of codes>
```

To report a problem or contribute a change, see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

MIT, see [LICENSE](LICENSE).
