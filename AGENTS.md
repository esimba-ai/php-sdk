# Notes for AI assistants and new contributors

How this package is built and what must not be broken. The README is for people who use the SDK;
this file is for whoever changes it.

## What it is

`esimba/php-sdk`: a PHP client (PHP 8.3 or newer) for the esimba.ai partner API v2. It returns the
server's JSON as it came (`ApiResponse`), with no fields renamed, and turns refusals into exceptions.

## Where things are

| Path | What is there |
|---|---|
| `src/Esimba.php` | the one entry point; hands out the services |
| `src/Config.php` | the settings of one account; the API keys are kept outside the object |
| `src/Services/` | one class per part of the API: `bundles`, `account`, `lines`, `orders`, `refunds`, `sandbox`. `Arguments` checks arguments, `RecordPages` reads lists page by page |
| `src/Http/` | sending: `RequestSender` (headers, retries, the idempotency key, errors), `RetryPolicy`, the transports (`CurlTransport`, `Psr18Transport`), `ErrorParser` (refusal to exception), `CatalogueCache`, `QueryStrings` |
| `src/Exception/` | what the SDK throws; the tree is in the README |
| `src/Webhook/` | the check of incoming webhooks; needs no `Esimba` object |
| `src/Testing/` | `FakeTransport` for the tests of whoever uses the SDK |
| `src/ErrorCode.php` | every refusal code of the server, as constants |
| `examples/` | scripts a partner copies; each is run by `tests/Unit/ExamplesTest.php` |
| `tests/Unit/` | no network. `tests/Live/` sends real requests to the API named in `.env` |
| `tools/check-error-codes.php` | compares `ErrorCode` with the server's list of codes |

## Commands

```
composer test        # unit tests, no network
composer stan        # phpstan, level max
composer test-live   # real requests; needs .env, see .env.example
```

Both `composer test` and `composer stan` must pass before a commit. CI runs them on PHP 8.3, 8.4 and 8.5.

## What must not be broken

1. **A call that charges is never sent twice by the SDK unless the first try certainly did not
   start.** Orders, refills and `addPlan()` charge. They go through `RequestSender::post()` with
   `acceptsIdempotencyKey: true`, wait at least 90 seconds, and are repeated only after the request
   limit turned them away or the request was never sent. Do not add a retry after a timeout, a 5xx
   or an answer that could not be read. Their answer is a success only with `"ack": "success"`;
   anything else that is not a refusal is an `UnexpectedResponseException` (outcome unknown).
   A key of the caller's own that already went out with another call is refused before sending
   (`RequestSender::keepKeyWithItsCall()`). The server refuses such a key too
   (`idempotency_key_mismatch`), but only within one kind of call and once the first call went
   through. The key is free again only when its first call certainly did nothing
   (`RequestSender::failed()`).
   To the key, `create()` and `createAsync()` with the same order are one call (`namedByKey`).
2. **`certainlyNotPerformed()` is true only when the server did nothing.** The list of codes is
   `ApiException::REFUSED_BEFORE_ANYTHING_WAS_DONE`. Add a code there only after reading the server
   code and seeing that the refusal comes before any charge and any change of a line. A test pins
   the exact list.
3. **The API keys appear nowhere**: not in a dump of `Config` or `Esimba`, not in a log record, an
   exception message or a stack trace. Parameters that carry them are marked `#[\SensitiveParameter]`.
   The query string of a request stays out of messages and logs too (`QueryStrings`). An exception
   that is not the SDK's own (an HTTP client's, a transport's) is never kept as the previous one:
   it may hold the request with the keys. `TransportException` turns such a cause into text by
   itself (`TransportCause`); any other exception that chains a foreign one does the same.
4. **Answers are the server's JSON as it came.** No renamed fields, and in 1.x no method stops
   returning `ApiResponse`. A class with fields may be added beside it, as long as it still reads
   as `$line['status']`. A field that is not in the answer reads as null with a warning, as in a
   PHP array: inside the SDK read a field the server may leave out with `??`.
5. **Nothing breaks inside 1.x**: no method removed or renamed, no argument reordered. A new
   argument goes last, before `$options`, with a default.
6. **A refusal code the SDK does not know stays a plain `ApiException`**, so a later version that
   names it does not change what existing code catches.
7. **One entry point.** No static copy of the methods, no second facade.
8. **Only what the API documentation describes.** Routes that exist on the server but are not in
   its documentation are not added.

## Adding a method for a new API call

1. Read the call in the API documentation and see how the server really answers it: the route, the
   arguments, the answer, every refusal code, and whether it charges or changes a line.
2. Add the method to the service it belongs to. The docblock says what it does, names the route
   the way the others do (`` `POST /line/{iccid}/refill` ``), and lists `@throws`.
3. Check the arguments before anything is sent (`Arguments`, `InvalidArgumentException`).
4. Send it through `RequestSender`. If it charges, pass `acceptsIdempotencyKey: true` and read
   point 1 above again.
5. New refusal codes go into `ErrorCode` and into `ErrorParser::CLASS_BY_CODE`; run
   `tools/check-error-codes.php` against the server's list. A code that never comes as a refusal
   of a request, such as `order_failed` (it is inside an answer with HTTP 200), goes into
   `ErrorCode` only, and `ErrorParserTest::testEveryKnownCodeHasAClass` names it as the exception.
6. Tests in `tests/Unit/` with `FakeTransport`: the request that is sent, the answer, each refusal,
   wrong arguments. For a call that charges: no repeat after a timeout.
7. A row in the method table of the README with the link to the documentation, a line in
   `CHANGELOG.md`, and an example in `examples/` with its test when the call is one partners will
   copy.

## Style

- Comments say why, in plain words. No references to tickets, reviews or commits.
- `declare(strict_types=1)`, final classes, no public setters; phpstan level max without ignores.
- Messages of exceptions are for the developer who reads them: what was wrong and what to do.
