# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- Package skeleton: service provider, `config/aFinaEfaktura.php` merged under `cms.settings.aFinaEfaktura`, English
  messages, and the four package tables (`efaktura_quota`, `efaktura_reviews`, `efaktura_create_intents`,
  `efaktura_deadlines`). The provider checks that the installed aFina has the kernel APIs the package needs and
  registers nothing, with an error in the log, when it does not.
- Source guard test: `src/` names no shop package, no shop table and no kernel table.
- `EfakturaClient`: the `/v1/agent` API with either an API key (`X-API-Key`, `X-Organization-Id`, key prefix checked
  against the environment before any request) or an OAuth bearer token, `Idempotency-Key`, both error body formats,
  the `X-RateLimit-*` headers and `Retry-After`, limit/offset paging, PDF and XML downloads with the UBL source
  header and a size limit, `X-Request-Id`, and redacted request logs. `OutcomeMapper` turns its errors into kernel
  delivery outcomes.
- `FakeEfaktura`: an in-process and HTTP fake of the efaktura.sk API (organisations, Peppol enrolment with the
  sandbox test tokens, invoices with `Idempotency-Key` and `dry_run`, PDF and XML) with a call journal, fault
  injection, a controllable clock and named switches for unverified API behaviour (`docs/efaktura-api-notes.md`).
