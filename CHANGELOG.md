# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- Webhooks and statuses (EF06): `efaktura:webhooks:install` and `efaktura:webhooks:rotate` (the signing secret stored
  from efaktura.sk's answer, rotation by a second endpoint), a verifier for the kernel's webhook route (HMAC over
  `t.body`, current and next secret, age, organisation and mode; refusals fire `aFinaEfaktura.WebhookRejected`), the
  job `efaktura.inbound` (send state, delivery with the Peppol message id, report state and delivery evidence into
  K44, in the order of efaktura.sk's times, under the invoice's lock), participant events in the connection's health,
  `efaktura:poll` with the job `efaktura.poll` (status reads by the send's age, `PEPPOL_STATUS_UNKNOWN` after 14 days,
  the Peppol event list from 2027), the tables `efaktura_sent_documents` and `efaktura_inbound_facts`, the settings
  `webhooks.*`, `poll.events_minutes`, `poll.events_from`, `poll.events_continuation`, `evidence.fetch` and
  `evidence.max_wait_hours`, the review `PEPPOL_EVENTS_STUCK`, and the OAuth scope `settings:update`.
- `docs/legal-basis.md`: the legal basis of the 2027-01-01 date and of the tax authority report, by entry ID
  (`LB-SK-EINV-*`, unverified so far, with the owner questions).
- `FakeEfaktura`: webhook endpoints with signed deliveries, delivery and report events by its clock (`tick()`),
  participant events on enrolment, the Peppol event list and delivery evidence, and the switches
  `webhook_resign_retries`, `webhook_live_mode`, `webhook_test_flag_required`, `fs_report_event_style`,
  `fs_report_outcome`, `events_invoice_field`, `evidence_available`, `peppol_deliver_seconds`, `fs_report_seconds` and
  `events_continuation`.
  A route registered later overrides an earlier one of the same method and path.
- Issuing, sending and payments (EF05): the invoice of a fully paid order is issued once (create intents,
  recovery of a lost answer by key or by the order's invoices), recorded in K44 before the send, sent through
  Peppol after a preflight and inside the send window, and paid in efaktura.sk only after a confirmed `SENT` and
  a kept original. A buyer outside Peppol holds the invoice with a deadline row. Consumers for `payments.v1` and
  `orders.v1`, the job `efaktura.original`, the command `efaktura:invoice` and the tables `efaktura_payment_intents`,
  `efaktura_locks` and `efaktura_first_tries`.
- `FakeEfaktura`: preflight, Peppol send and status, invoice payments, credits, and the switches
  `peppol_settle_seconds`, `peppol_inactive_status`, `peppol_network_status`, `receiver_not_registered_on`,
  `payment_date_field`, `payment_idempotency` and `invoice_payments_listed`.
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
- Tax: `Tax\TaxResolver` reads the treatment from the `efaktura.tax_treatment` mapping of the buyer's country. It
  classifies the token by `tax.treatments`, resolves line and shipping rates (tax code, shop rate mapping, shop rate,
  wildcard) and the price mode. It never falls back to 0 %.
- Invoice: `Invoice\InvoiceBuilder` builds the unsent invoice body with exact integer totals. It adds line and order
  discounts and shipping as lines. A difference within the tolerance becomes a visible rounding line; a larger one
  goes to review (`TOTAL_MISMATCH`). It handles a fixed exchange rate and the header fields. The hook
  `aFinaEfaktura.InvoicePayload` cannot change the tax, the buyer's ids, the price mode or the total per rate.
  New settings: `tax.treatments` and `tax.price_mode`.
- Peppol: `Peppol\Eligibility` decides per document whether Peppol is expected, with reasons and `rules_version`.
  `Peppol\ParticipantId` builds the buyer's participant: the DIČ under `0245` on live or `9915` on test.
  `Peppol\RecipientLookup` looks up the recipient with a 24-hour site cache and waits while the directory is
  unavailable, then hands the decision to a person.
- `PRICES_INCLUDE_VAT_UNSUPPORTED` from efaktura.sk is a permanent refusal with a remedy.
- Fake: `GET /peppol/recipient`, registered participants (`POST /__fake/participants`), exact totals in cents, the
  price key check, and the switches `vat_rounding`, `negative_lines`, `prices_include_vat_supported`,
  `exemption_reason_required` and `recipient_scope`.
