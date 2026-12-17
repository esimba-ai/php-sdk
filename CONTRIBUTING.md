# Contributing

Thanks for taking the time. This page says how to report a problem and how to send a change.

## Reporting a problem

Open an issue and include:

- what you called and what you expected;
- what happened: the exception class, its message and `errorCode()`;
- the request ID (`$answer->requestId()` or `$e->requestId()`), so that the request can be found in the server logs;
- the version of the SDK and of PHP.

Never put an API key, an access token or a webhook key into an issue.

A security problem is not reported in a public issue: see [SECURITY.md](SECURITY.md).

A question about your account, your balance or a line goes to your Personal Manager at esimba.ai, not here.

## Sending a change

1. Fork the repository and make a branch from `master`.
2. Install the dependencies: `composer install`.
3. Make the change with a test that fails without it.
4. Run the checks. All three must pass:

   ```
   composer validate --strict
   composer test
   composer stan
   ```

5. Open a pull request that says what changed and why.

The rules the code follows, and what must not be broken, are in [AGENTS.md](AGENTS.md). Read
"What must not be broken" before you touch a request that charges the account.

Only calls that the API documentation describes are added to the SDK.
