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
- Routing: `Routing\Router` picks at most one efaktura.sk connection of the order's environment by `routing.rules`
  (currency, language, domain, billing country). A rule whose connection is not usable parks the order instead of
  falling through; several candidates without a rule are refused (`ROUTING_AMBIGUOUS`). `pin()` fixes the decision
  once a document is issued. `OutcomeMapper` turns a wait into a kernel park.
- Buyer: `Buyers\BuyerPayload` builds the whole `customer` of an invoice from the order snapshot. IČO, DIČ and IČ DPH
  stay apart, a DIČ that differs from a Slovak IČ DPH stops the order for review (`BUYER_IDS_MISMATCH`), and the DIČ
  is never derived from the IČ DPH unless `buyers.derive_dic_from_vat` is on.
- Lines: `Items\LineItems` gives the description (cut to `items.description_max`), the quantity and the unit of a
  line.
- Mappings: five `efaktura.*` domains (VAT rate, tax treatment, payment method, language, unit), checked on use, and
  `efaktura:mappings:export`, `efaktura:mappings:import` (all or nothing, `--dry-run`) and `efaktura:mappings:check`.
- Review queue: `ReviewQueue::raise()`, `resolve()`, `dismiss()`, listing, and `settle()` to end or park a delivery
  that needs a person.
