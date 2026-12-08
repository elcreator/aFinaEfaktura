# Contributing

Thanks for helping. Please read this before opening a pull request.

## Developer Certificate of Origin

This project uses the [Developer Certificate of Origin 1.1](https://developercertificate.org/) (DCO) instead of a
contributor licence agreement. Every commit must be signed off. A sign-off certifies that you wrote the change, or
otherwise have the right to submit it, under the project's licence (GPL-3.0-or-later):

```
Signed-off-by: Your Name <you@example.test>
```

`git commit -s` adds the line for you. Use your real name. Pull requests with unsigned commits cannot be merged.

## Ground rules

- Use English in code, comments and commit messages. Commit messages say *why*.
- Every PHP file starts with `// SPDX-License-Identifier: GPL-3.0-or-later` (a test enforces it).
- The package talks to the shop only through aFina. `src/` names no shop package, no shop table and no `afina_*`
  table; `tests/Unit/SourceGuardTest.php` enforces it. What the kernel cannot do yet becomes a kernel card, never a
  direct dependency.
- User-visible text goes through `aFinaEfaktura::global.*` keys. Only `lang/en/global.php` is edited by hand; the
  other locales are produced from it in a separate translation pass.
- Never add secrets, real credentials, tokens, organisation ids, customer data or payment data to code, fixtures,
  docs or issues. Use invented values (`example.test`, fictitious IČO and DIČ, `made_up_details: true`).
- Production code must run on PHP 8.3.

## Tests

Every change comes with tests. The suite borrows an Evolution CMS core's autoloader and loads aFina from a
checkout; never run Composer inside that core:

```sh
export AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core
php8.3 "$EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest" --no-coverage
php8.4 "$EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest" --no-coverage
```

The default suite never calls efaktura.sk: it runs against the fake in `src/Testing`.

### The efaktura.sk sandbox

The live tests in `tests/Live` are opt-in and outside the default suite. They make a few read-only calls to the
efaktura.sk sandbox and need a sandbox key in an environment variable:

```sh
EFAKTURA_SANDBOX_KEY=... php8.3 "$EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest" --no-coverage --testsuite live
```

- Use your **own** sandbox key. Registration on the efaktura.sk developer portal is self-service and free. Never ask
  for, share or borrow someone else's key: efaktura.sk's sandbox terms revoke a key that is shared.
- Never put a key in code, docs, fixtures, demo stands or CI logs. Keep it in your shell or in private CI secrets.
- The sandbox is for developing and testing the integration only: no real people, companies or payments, and test
  organisations with `made_up_details: true`.
- Keep live runs small. The sandbox allows about 1,000 documents or requests per day per account; no load tests
  there (load tests run on the fake).
- The sandbox has no SLA and may delete test data. A live test that cannot reach it is skipped, not failed.
- Demos and recordings use the fake server only.

## Security

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md), not in a public issue or pull request.
