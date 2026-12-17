# Changelog

All notable changes to the SDK are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow the rules in the
[README](README.md#versioning): an update within 1.x does not break your code.

## 1.0.0 (not released yet)

The first release. It covers the Partner API v2 as described in the API documentation.

### Added

- **Catalogue** (`bundles()`): list bundles, filter them by type or get one by ID; countries,
  regions, network providers, product types and eSIM-capable devices. Responses are stored in a
  PSR-16 cache when you provide one.
- **Account** (`account()`): the balance and the transactions, one page at a time or as a single
  iterator over all pages.
- **Lines** (`lines()`): the list with filters, line details, available refills, transactions and
  the audit log; refill, add a plan, turn auto-refill on and off, update notes, set the
  deactivation date, block and restore.
- **Orders** (`orders()`): order a line synchronously or asynchronously, check the status of an
  asynchronous order and wait for it to complete. An order the server has given up on (`failed`)
  is distinguished from one that is still being processed: `OrderFailedException` and
  `OrderPendingException`.
- **Refunds** (`refunds()`) and the sandbox request that simulates usage (`sandbox()`).
- **Webhooks** (`Webhooks::verify()`): signature verification and an age check for each event (two
  hours by default, so a delivery retried an hour later is still accepted), with several keys
  accepted during a key rotation. The example webhook handler processes each event once.
- **Protection against double charges**: every request that charges your account carries an
  `Idempotency-Key`, waits at least 90 seconds and is retried only when the first attempt was
  definitely not processed. Its response counts as a success only when it contains
  `"ack": "success"`. Every failed request provides `certainlyNotPerformed()` and
  `idempotencyKey()`. Your own idempotency key is rejected before sending if it was already used
  for a different request (another line, another amount).
- **Responses as the server sent them** (`ApiResponse`), read like an array. Reading a field that
  is not in the response returns `null` and triggers a warning, as with a PHP array, so a
  misspelled name is not mistaken for data.
- **Errors grouped by what you can do about them**: an exception class for each group of error
  codes, with the code, the request ID and the error details. A new error code on the server does
  not break an older SDK.
- **Retries** after a rate limit, using the delay the server specifies, up to 15 seconds. Reads
  are also retried after a timeout or a server error. Writes are not.
- **API keys kept out of dumps, logs and stack traces**, including when your own HTTP client
  fails: what it threw is stored as text (`TransportCause`), not as the exception that holds the
  request. A `Config` cannot be serialized. Plain HTTP is accepted only for localhost.
- **A choice of HTTP client**: curl by default, any PSR-18 client through `Psr18Transport`, or
  your own transport. A PSR-3 logger receives one record per attempt.
- **Testing without the network**: `Esimba::fake()` with a `FakeTransport` of queued responses.
- Examples that run as they are from the command line, in the `examples` folder. `first-line.php`
  is the complete first flow, from the catalogue to a line with data on it.
