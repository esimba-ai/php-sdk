# Changelog

What changed in each version of the SDK. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
the version numbers follow the rules in the [README](README.md#versions): an update inside 1.x
breaks nothing.

## 1.0.0 (not released yet)

The first version. It covers the partner API v2 as its documentation describes it.

### Added

- **The catalogue** (`bundles()`): bundles as a list, by type and one by id; countries, regions,
  network providers, product types and devices that take an eSIM. Kept in a PSR-16 cache when you
  give one.
- **The account** (`account()`): the balance and the transactions, page by page or in one loop.
- **Lines** (`lines()`): the list with its filters, the details of a line, its refills,
  transactions and audit log; refill, adding a plan, automatic refill on and off, notes, the
  deactivation date, block and restore.
- **Orders** (`orders()`): a line ordered at once or asynchronously, the state of an asynchronous
  order and the wait for it. An order the server has given up (`failed`) is told apart from one
  still being processed: `OrderFailedException` and `OrderPendingException`.
- **Refunds** (`refunds()`) and the sandbox call that imitates usage (`sandbox()`).
- **Webhooks** (`Webhooks::verify()`): the check of the signature and of the age of an event, with
  several keys accepted while a key is being changed.
- **Protection against a double charge**: every call that charges carries an `Idempotency-Key`,
  waits at least 90 seconds and is sent again only when the first try certainly did not start;
  `certainlyNotPerformed()` and `idempotencyKey()` on every failed call.
- **Errors by what you can do about them**: a class for each group of error codes, the code, the
  request id and the details of a refusal; a new code on the server does not break an older SDK.
- **Retries** after the request limit, by the time the server names, 15 seconds at most. Reads are
  also sent again after a timeout or a failure of the server; writes are not.
- **API keys that stay out of dumps, logs and stack traces**; a `Config` that cannot be serialized.
- **A choice of HTTP client**: curl by default, any PSR-18 client through `Psr18Transport`, or a
  transport of your own; a PSR-3 logger with one record per try of a request.
- **Tests without the network**: `Esimba::fake()` with a `FakeTransport` of queued answers.
- Examples that run as they are, in the `examples` folder.
