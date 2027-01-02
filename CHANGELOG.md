# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- Test connection and `efaktura:doctor` warn (`refund_id_hidden`) when a minimisation policy of the site hides or masks `/refund_id`:
  aFina then settled no credit note of a refund and nothing said so. It stops nothing.
- Setting `buyers.assume_delivery_slovakia`, off by default: an order that ships goods and names no delivery country counts as
  delivered in Slovakia instead of waiting for a person from 2027-01-01. The seller answers for the assumption
  (docs/legal-basis.md); the invoice's reference keeps `delivery_country_assumed`.
- The invoice's document in aFina names a Finance payment that aFina adopted from this connection, when aFina (0.1.97 or newer)
  says it counts for the order; otherwise the receipt says why not (`payment_not_linked`). Still nothing is posted to efaktura.sk.

### Changed

- A status added to `orders.cancelled_statuses` cancels or credits by itself only the invoices of orders cancelled after
  `efaktura:poll` noticed the change; about the others a person is asked. It acted on orders that were in that status before, too.

### Fixed

- On Evolution CMS 3.6 (Laravel 13) `efaktura:poll` did not queue again the deliveries of refunds whose allocation was
  confirmed while the worker held them.
- Each refund whose credit note efaktura.sk does not take has its own `CREDIT_NOTE_BLOCKED` review. The blocked refunds of
  one order shared one that named only the last, so an earlier one could no longer be adopted once it was closed.
- No credit note for a refund that only follows money an accounting service took away or lowered, when a person takes it out of aFina
  (aFina 0.1.96 or newer): nothing was sold back. An older aFina cannot tell such a refund from any other.
  Between the update of aFina and its migrations a refund waits (`AWAITING_AFINA_MIGRATION`) and goes on within minutes after them.
- On MariaDB with `explicit_defaults_for_timestamp` off, `set_at`, `first_tried_at` and `sent_at` got
  `ON UPDATE CURRENT_TIMESTAMP` from the server, so a later update of the row replaced the time by the present one.
  Times already replaced cannot be restored.
- The package installs on MySQL and MariaDB: an index of `efaktura_sent_documents` had a name over 64 characters, which
  stopped its migration. An install it stopped on lacks only that index.

### Upgrade notes

- ACC-29ef: nothing to run. The statuses in `orders.cancelled_statuses` at the first `efaktura:poll` or order event after the update
  keep the start they had; add new ones after that. Payments adopted and delivered before the update are linked only when their delivery runs again.
- ACC-13b2: nothing to run; `efaktura:poll` splits the shared `CREDIT_NOTE_BLOCKED` reviews within a minute. **New reviews
  may appear after the update** for blocked refunds of the same order whose credit note is still awaited, also where the
  shared review was closed before: that answered only the refund it named, and none when nothing tells which. Each is asked once. Existing reviews keep
  their ids, and their subject becomes the refund's; `subject_key` in `aFinaEfaktura.ReviewRaised` is the refund's too for
  this code (`order_hash` in the details is the SHA-256 of the order's).
- DBTS: run migration `2026_12_27_200018_remove_efaktura_timestamp_on_update`. Only MariaDB with
  `explicit_defaults_for_timestamp` off (the default up to 10.9) is changed.
- ACC-13h-ef: nothing to run in this package, and aFina 0.1.81 is enough as before. From aFina 0.1.86 (run its migrations
  first) confirming a refund allocation holds the refund's delivery.
- ACC-13b: run the package's migrations (new nullable column `efaktura_credit_notes.adopted_by`). The new action `adopt`
  needs aFina's refund permission; aFina 0.1.81 is enough as before, 0.1.86 also marks it as for people only.
- ACC-12ef-c: optional, once per connection: `efaktura:refunds:settle {connection}` lists the refund credit notes recorded
  before ACC-12ef-b that aFina still shows as `settlement_due`; `--apply` settles them.
- ACC-13c: run the package's migrations (new nullable column `efaktura_refund_allocations.event_id`, filled when a
  refund runs). Allocations opened before are not checked against their delivery until their refund runs again.
- ACC-07ef: run the package's migrations (new column `efaktura_payment_intents.origin_ref`). With aFina's money ledger tables (`afina_finance_external_origins`) present, posted
  payments are recorded as aFina's exports, and a Finance payment adopted from the same connection is no longer posted
  (`payment_skipped: adopted_from_connection`). Without them nothing changes.
- ACC-13ef-remap: run the package's migrations (new table `efaktura_refund_line_maps`). Nothing else changes until an
  invoice's lines are edited after a confirmed refund allocation; the new action needs aFina's refund permission.
- ACC-12ef-b: nothing to run. The refunds consumer's default minimisation allowlist gains `/refund_id`; a site with its
  own policy for that consumer adds it to get settlements. Needs aFina 0.1.81 as before.
- ACC-13: run the package's migrations (new table `efaktura_refund_allocations`). A refund of an invoice of several VAT
  rates or treatments now parks on a review of its own instead of ending, and is credited once a person allocates and
  confirms it; reviews `REFUND_MIXED_RATES` raised before stay as they are, without actions. A `CREDIT_NOTE_BLOCKED`
  review, and a `CANCEL_SENT_INVOICE` one with the reason `blocked`, is no longer resolved or dismissed: record the
  credit note from it, or check it again. The actions need aFina's
  refund permission.
- ACC-12: run the migrations (two columns of `efaktura_credit_notes`). Credit notes are now told to aFina's correction
  ledger (needs aFina 0.1.81 and its migrations, as before). Credit notes issued before the update have no correction
  there and are counted from their own totals; one still in flight is recorded without a reservation once issued.
  Optional: `refunds.blocked_codes`.
- EF18: nothing to run or set. With `deadlines.report_days` set, open `report_by` rows of invoices without Peppol or on
  the alternative path are closed as void at the next run of `efaktura:deadlines`; a `REPORT_STATUS_UNKNOWN` review already
  raised for one can be resolved. aFina's own `report_by` deadline stays on documents recorded before and on those of the
  alternative path, as a package cannot set one aside; waive it in aFina.
- EF17: needs aFina 0.1.81 or newer; on an older one the package registers nothing. Update aFina first and run its
  migrations. With efaktura.sk as the only invoicing service nothing has to be set. Beside another one, set
  `document_issuers.rules` in aFina, otherwise new orders wait for a person there.
- EF17: from 2027-01-01 more orders wait for a person, because the Slovak e-invoice duty may apply to them: a foreign
  buyer with Slovak ids, a Slovak buyer whose goods go abroad, a company's goods shipped without a delivery country on the
  order (make the checkout store it), a Slovak company with a foreign VAT id, an order without VAT on any line (map the exemption in
  `efaktura.tax_treatment`), domestic reverse charge, and every unknown decision even
  with `peppol.block_on_unknown = false`. A seller outside Slovakia states `peppol.supplier_sk_vat_payer` (`false` when registered only under § 5),
  and map `delivery:<ISO>` in `efaktura.tax_treatment` for countries you deliver to.
- EF16: `orders.cancel_mode = auto` (the default) also credits sent invoices. An order with a cancelled status whose unpaid
  invoice Peppol delivered gets a credit note of the whole invoice, sent through Peppol (one credit from 2027). As with
  EF15 below, this is only for cancellations after the update: an order cancelled earlier, or not known to be cancelled
  later, gets the review `CANCEL_SENT_INVOICE` with the reason `cancelled_before_update` at its next order event. It uses
  the time EF15's migration stores and has no migration of its own. Before updating, set `orders.cancel_mode` to `review`
  to be asked about every order. An order whose `CANCEL_SENT_INVOICE` was raised before stays with the person who decides it.
- EF15: cancelled orders now cancel their invoices. By default status 9 of sCommerce counts as cancelled, so such an order
  is not invoiced any more (also when a payment for it arrives), and its existing invoice, when it is unpaid and was never sent through Peppol, is cancelled
  in efaktura.sk without asking. This is only for cancellations after the update, whose time the migration stores: an order
  cancelled earlier, or not known to be cancelled later, gets the review `CANCEL_UNSENT_INVOICE` with the reason
  `cancelled_before_update` at its next order event. Run the migrations with the update. Before updating, set
  `orders.cancel_mode` to `review` to be asked about every order as before. A list in the site's config wins; a published
  `cancelled_statuses => []` stays "no status", so remove that line to get the default. Another shop than sCommerce sets
  its own codes in `orders.cancelled_statuses` and `orders.paid_statuses`. An order whose `CANCEL_UNSENT_INVOICE` was raised
  before the update stays with the person who decides it.

### Fixed

- ACC-13h-ef: with aFina 0.1.86 or newer, `confirm_credit` holds the refund's delivery, checks that it still waits, stores
  the confirmation, closes the review and wakes the delivery in one transaction, so the kernel's worker can no longer end
  it as `PARKED_EXPIRED` in between. Queueing such a delivery again, by the confirmation or `efaktura:poll`, stays for
  older kernels and for deliveries ended before the update.
- ACC-12ef-085: an issued credit note that cannot be told to aFina as a correction (aFina 0.1.85 refuses one named
  as the invoice itself already at construction) takes its reservation back (`not_recorded`) and the refund's
  delivery finishes, instead of failing with the reservation left open.
- ACC-13c: confirming a refund allocation (`confirm_credit`) whose delivery the kernel ended as `PARKED_EXPIRED`, or
  that is cancelled or missing, is refused with a message naming the delivery to run again in aFina, instead of
  closing the review and issuing nothing. The review details show the refund delivery's state, so an invoice of 7
  lines is now paged by `show_lines` too (6 always fit). If the kernel's worker buries the delivery as `PARKED_EXPIRED`
  between that check and the close of the review, the confirmation queues the delivery again so the credit note is issued.
  One the worker held `running` at the close and then ended as `PARKED_EXPIRED` is queued again by the next
  `efaktura:poll` (within 48 hours of the confirmation, only when it expired parked on `REFUND_MIXED_RATES`).
- With the package installed, eMCP's `tools/list` answered with an error for every chat, on all tools of the site: three
  `efaktura.*` tools limited `reason` with a schema method that does not exist.
- EF18: with `deadlines.report_days` set, an invoice without Peppol or on the alternative path is no longer watched
  for a tax report, and raises no `REPORT_STATUS_UNKNOWN` for a report nobody makes: the law has only an e-invoice sent through the delivery
  service reported (§ 85o ods. 9).
- EF16: a refund's credit note whose answer was lost is no longer given up, and issued a second time, when its order is
  being cancelled at that moment.
- EF16: a cancelled order whose invoice had a Peppol send without an answer is cancelled once efaktura.sk shows it as not
  sent, instead of always asking a person (`send_unclear`).
- EF15: a deadline watch of the tax report is not started, and is closed as void, for an invoice cancelled in K44.

- The warning of the `send_anyway` review action showed as asterisks: aFina masks a translation key with a word of 32 characters
  or more as a secret. The key is now `review_send_anyway_confirm`.

### Changed

- The MCP tool `efaktura.invoice.issue` tells chats that it destroys nothing and is safe to repeat, as
  `fakturoid.invoice.issue` does. It stays a write tool and still needs `confirm=true`.
- The legal basis follows zákon č. 335/2026 Z. z., published on 2026-12-19 (EF18): the recipient's report is dropped and
  § 85o ods. 11–24 are now ods. 10–23 (the report through the delivery service is ods. 10, fines are ods. 11–13); no
  fines for a late e-invoice or report from 2027-01-01 to 2027-06-30 (§ 85q), while the duties and deadlines stand. The
  default `deadlines.report_days = null` stays right. The deadline of credit notes (§ 85o ods. 6 písm. c) is now quoted.
- Peppol eligibility from 2027-01-01 (EF17): what is uncertain is no longer a definite "no" (rules version
  `sk-2026-12-19`, LB-SK-EINV-DUTY). Before that date nothing changes.
- Review queue (EF10b): the free-text reason of a recheck that leaves a hold open is no longer in the review's details
  (seen in aFina's Reviews tab and by agents) but in a new audit column `efaktura_reviews.recheck_reason`; the
  migration moves reasons already stored in details there.

### Added

- ACC-13b: `CREDIT_NOTE_BLOCKED`, and `CANCEL_SENT_INVOICE` with the reason `blocked`, offer `adopt`: the credit note a person
  issued in efaktura.sk by hand is read there by its id and, when its invoice, amount, VAT and currency are the awaited
  ones and no other refund holds it, taken as the package's own, with its K44 document, the correction by aFina's
  external route and the refund that settles it. A later refund of the invoice no longer lists it as foreign. The
  package never sends it through Peppol (`skipped: adopted` on redelivery). For people only.
- ACC-07ef-dup: the review `PAYMENT_LANDED_TWICE` when a payment whose answer was lost turns out to have landed in
  efaktura.sk while aFina's money ledger links its Finance payment to another payment of the invoice. It names both
  payments, is raised once per pair and closes by itself when a later reading of the invoice lists only one of them.
  The delivery ends as before, nothing is deleted in efaktura.sk and no request is added.
- ACC-12ef-c: `efaktura:refunds:settle {connection} [--apply]` settles in aFina's correction ledger the refund credit notes
  recorded before the package named their refund, from the refund's event in aFina's delivery. A dry run by default; what
  cannot be settled is listed with the reason. efaktura.sk is not called.
- ACC-07ef: export origins of efaktura.sk payments (`PaymentOrigins`): recorded before the POST, confirmed with the
  payment id (also after recovery or adoption), failed on a refusal; `mayExport()` checked before a new export and again at the send, after an attempt in doubt is
  recovered. The Finance payment's uuid goes to the first capture that exports it (one voided before it was sent takes
  none), the others to `capture/<fact ref>/invoice/<invoice id>`, and each intent keeps its ref across retries. The
  answer of `GET /invoices/{id}` for payments is written down in docs/efaktura-api-notes.md (unverified).
- ACC-13ef-remap: an earlier refund allocated to an invoice's lines that were edited or reordered in efaktura.sk since
  no longer forces every later refund of the invoice to be credited by hand. The review offers `remap_lines` when each
  allocated line has exactly one line of the same content now (and had none alike then): the mapping is shown under a
  code, confirmed with it under the invoice's lock and stored apart, with the operator and an optional reason; the
  earlier allocation and its credit note never change. Zero or several lines alike leave the refund by hand, with the
  reason in the review. What is left of each line is shown only once every earlier refund and the package's credit
  notes are accounted for.
- ACC-12ef-b: a refund's credit note is settled in aFina's correction ledger by the aFina refund the event names
  (`Settlement::REFUND`, the order's share, on the refund's day), once whatever the redeliveries; aFina's refusals
  (`refund_not_related`, `refund_exhausted`, ...) leave its `settlement_due` duty and the receipt names them. A blocked
  credit note recorded by hand with `record_external` is settled by the refund its review names (`refund_id`,
  `refunded_on`).
- ACC-13: a refund of an invoice of several VAT rates or treatments is allocated by a person to the invoice's lines
  (shipping, discounts and rounding included) from its review `REFUND_MIXED_RATES`: the review shows each line with what
  is left of it, the credit notes of the invoice the package did not issue and the last day to credit it; the proposed
  credit note, at the lines' own VAT rates and treatments, is confirmed by its code and checked again right before the
  request; once another refund was allocated to lines that changed since, nothing more is allocated (`lines_edited`); `show_lines` pages through an invoice of more lines than the details hold, and `show_credits` through more than 20 credit notes made in efaktura.sk. `CREDIT_NOTE_BLOCKED` (and `CANCEL_SENT_INVOICE` with `blocked`) gets the actions `record_external` (the credit note issued by hand, recorded by aFina's
  external route with its number) and `check_again`.
- ACC-12: every credit note is reserved in aFina's correction ledger before it is sent, recorded with its K44 document once
  issued, taken back when proven not sent, and blocked with a code of `refunds.blocked_codes`. New reviews
  `REFUND_CORRECTION_REFUSED` (aFina refused it; nothing sent) and `CREDIT_NOTE_BLOCKED` (efaktura.sk takes no more credit
  notes of the invoice: issue it by hand and record it by aFina's external route); new `CANCEL_SENT_INVOICE` reasons
  `correction_refused` and `blocked`.
- One invoicing service per order (EF17): the package asks aFina before it issues, at every attempt and by hand. Another
  service's order ends with `skipped: other_issuer` and nothing is sent to efaktura.sk; an undecided one waits with aFina's
  code. From 2027-01-01 efaktura.sk claims the orders the Slovak e-invoice duty covers, whatever the rules say. A refund of
  another service's order is acknowledged. New review `CHOSEN_NOT_PEPPOL` for an order given to efaktura.sk that it does not
  issue under `invoice.scope = peppol_only`.
- Automatic credit note for a cancelled order (EF16, owner decision 2026-12-19): the unpaid invoice that Peppol delivered
  (`SENT`) is taken back by one credit note with all its lines, discounts and VAT rates, recorded in K44 as `corrects` the
  invoice and sent through Peppol. A send on its way is waited for. It stops for a person (`CANCEL_SENT_INVOICE` with a
  `reason`) when money came, the invoice has a credit note already, its lines cannot be repeated to the cent, or the order may
  have been cancelled before the update; a credit note
  issued with another total is never sent. A payment after it raises `CANCELLED_INVOICE_NEEDED`. Receipts name such an invoice
  `invoice_credited`.
- Automatic storno (EF15, owner decision 2026-12-19): the unpaid invoice of a cancelled order that was never sent through Peppol
  is cancelled in efaktura.sk and in K44 (`orders.cancel_mode = auto`, the default; `review` asks as before). It stops for a
  person with a `reason` when money came or is on its way, a send is unclear, the invoice was changed, the order is
  active again, it may have been cancelled before the update, or efaktura.sk refuses. A send and a storno of one invoice never both go. New review code `CANCELLED_INVOICE_NEEDED`
  for money or an order that comes back after the storno; new settings `orders.cancel_mode` and `orders.paid_statuses`;
  `orders.cancelled_statuses` may be a map of order source to codes and defaults to sCommerce's 9.
- Review action `alternative` (EF14) on a `PEPPOL_NO_RECIPIENT` hold, before and after the invoice is issued: a button with
  the fields `channel`, `basis` and `consent_on` in aFina's Reviews tab, and `afina.review.act` with `inputs` for agents.
  Same checks and record as `efaktura:hold … alternative`, which stays. An agent may omit the reason (stored as NULL).
- MCP tools (EF12), with eMCP installed: `efaktura.status`, `efaktura.invoice.issue` (needs `confirm=true`), `efaktura.poll`
  and `efaktura.peppol.record`. Reading needs `afina_view`, actions `afina_manage`; the actor `mcp:<id>` is always
  recorded, the reason of an action is optional and stored as NULL when missing. The actions share the services of
  `efaktura:invoice`, `efaktura:poll` and `efaktura:peppol:record`. Config `mcp.enabled` and `mcp.server` are back.
- The connection form asks for a short account name (or the organisation id) and checks the form of the API key.
- Manager icon constants `MODULE_ICON` (Tabler, for 3.6) and `MODULE_ICON_FALLBACK` (Font Awesome 5, for 3.5).
- Docs: `docs/configuration.md` lists every option of the package, where it is set and its default, with a test that
  keeps it complete.
- Review source (EF09): with aFina that has `ReviewSource`, the open items of the review queue appear in aFina's Reviews
  tab, the daily digest and health, and can be resolved or dismissed there. A `PEPPOL_NO_RECIPIENT` hold closes
  only through an action (EF10): `recheck` and, before the invoice is issued, `send_anyway` are buttons there. A refund without an invoice
  (`REFUND_NO_INVOICE`) shows its amount and refund in the item. If the invoice is recorded after that review, a new
  review `REFUND_INVOICE_APPEARED` is raised once per refund; the refund still gets no automatic credit note.

### Changed

- Needs aFina 0.1.78 or newer (EF14, review action fields); on an older one nothing of the package is registered.
- Config (EN1): `enabled` (env `AFINAEFAKTURA_ENABLED`) now turns the whole package off: with `false` nothing is registered
  in the kernel (connection kind, event consumers, job handlers, webhook, Reviews source, schedules, console commands).
- Config (EF11): `invoice.dry_run_first` now works (a `dry_run=true` call before the create; a refusal issues nothing,
  and a retry of a create that may have landed skips it). The keys that never had an effect are removed: `invoice.mark_paid` and `peppol.on_not_registered` (both are fixed
  rules, described in the docs), `items.send_ean` (back with an EAN on the order line) and `mcp.enabled`/`mcp.server`
  (the package had no MCP tools yet; they return with EF12).
- README shortened; the manuals moved to docs pages (connection, routing and mappings, invoicing, webhooks).

### Fixed

- Refunds without an invoice (EF08c): a refund of a cancelled or deleted order, of a buyer outside Peppol or of an
  order routed elsewhere by the current rules is no longer acknowledged as `no_invoice`, as an invoice may still be
  created for it (also by a worker that read the order before the change), nor one of an order unknown to the
  shop; it waits on the order. Only an order of another environment or pinned to another connection is skipped. A refund that waited
  longer than the new setting `refunds.no_invoice_review_days` (30, kept a day short of the kernel's park limit)
  ends as the new review `REFUND_NO_INVOICE` instead of the kernel's `PARKED_EXPIRED`; that refund gets no credit
  note by itself any more, even when its invoice appears later. Tests for a three-decimal
  currency (KWD) through the refund path and for the fake's payments outside EUR.

### Added

- Refunds and cancelled orders (EF08): the consumer `refunds.v1` turns each order part of a `PaymentRefunded` into a
  credit note on the order's invoice (one line at the invoice's only rate, the draft frozen per refund ref under
  `credit.create`, refunds capped at the invoice total, K44 `credit_note` linked `corrects` and `refund`, a Peppol
  send when the invoice went that way); `orders.v1` for every trigger, with the table of spec §13.3 for a cancelled
  order with an invoice; the reviews `REFUND_MIXED_RATES`, `REFUND_EXCEEDS_INVOICE`, `REFUND_CURRENCY_MISMATCH`,
  `REFUND_TOTAL_MISMATCH`, `CANCEL_UNSENT_INVOICE`, `CANCEL_SENT_INVOICE`; the table `efaktura_credit_notes`; the
  setting `refunds.amount_sign`; the fake's credit notes, storno `PATCH invoices/{id}/status` and switch
  `credit_note_sign`; LB-SK-VAT-CREDIT in `docs/legal-basis.md`.

- Exceptions and deadlines (EF07): `efaktura:hold {review} recheck|send_anyway|alternative` for a buyer outside
  Peppol (a fresh lookup; issue and send once; another channel with the buyer's consent recorded, no Peppol send,
  `delivery: sent` by the operator and the UBL as the original, no payment posted), the decision kept with the hold
  row; efaktura.sk's send refusal kept on the order reference (`send_refused`), so it is never sent again; the hold
  review names its due date and actions; `aFinaEfaktura.ReviewRaised` on every new review;
  `efaktura:deadlines` hourly (a one-off backfill of the watches of invoices in flight at the upgrade, then
  `ISSUE_DEADLINE_NEAR`, `ISSUE_DEADLINE_MISSED`, `REPORT_STATUS_UNKNOWN` when `deadlines.report_days` is set,
  `PEPPOL_STATUS_UNKNOWN` after `peppol.status_alert_hours`);
  `efaktura:peppol:record` for a delivery state or the buyer's answer by hand; the setting
  `peppol.alternative_until`; the review `PAYMENT_WITHOUT_SENT`; the migration extending `efaktura_deadlines`; the
  fake's switch `unsent_ubl_download`; LB-SK-EINV-CONSENT (§ 85o ods. 2 quoted, consent of any form,
  `implied` included) and LB-SK-EINV-SENDFAIL (guidance) in `docs/legal-basis.md`.

- Webhooks and statuses (EF06): `efaktura:webhooks:install` and `efaktura:webhooks:rotate` (the signing secret stored
  from efaktura.sk's answer, rotation by a second endpoint), a verifier for the kernel's webhook route (HMAC over
  `t.body`, current and next secret, age, organisation and mode; refusals fire `aFinaEfaktura.WebhookRejected`), the
  job `efaktura.inbound` (send state, delivery with the Peppol message id, report state and delivery evidence into
  K44, in the order of efaktura.sk's times, under the invoice's lock), participant events in the connection's health,
  `efaktura:poll` with the job `efaktura.poll` (status reads by the send's age, `PEPPOL_STATUS_UNKNOWN` after 14 days,
  the Peppol event list from 2027), the tables `efaktura_sent_documents` and `efaktura_inbound_facts`, the settings
  `webhooks.*`, `poll.events_minutes`, `poll.events_from`, `poll.events_continuation`, `evidence.fetch` and
  `evidence.max_wait_hours`, the review `PEPPOL_EVENTS_STUCK`, and the OAuth scope `settings:update`.
- `docs/legal-basis.md`: the legal basis by entry ID (`LB-SK-*`). It covers the e-invoicing obligation from
  2027-01-01, the report to the Finančná správa and its deadlines (zákon č. 222/2004 Z. z., § 85o, as amended by
  zákon č. 385/2025 Z. z.), the issue deadline and the VAT rates. "Issue date = send day" is cited as the tax
  authority's guidance. The pending bill 1454 is listed with the owner questions.
- A send confirmed by the original job queues the invoice job in the same transaction, so a deferred failed
  delivery and the evidence follow.
- `efaktura:poll` discovers invoices sent before the upgrade from the package's create intents, and watches those
  whose K44 submission is still pending, from the time of that pending state (the send), else from the discovery.
- Webhook endpoints are subscribed to every event the processor handles, the reports in both spellings. Install
  replaces an endpoint subscribed to an older list, and so does rotation; run `efaktura:webhooks:install` after the
  upgrade.
- A fact older than the delivery or report state K44 holds is applied as `stale`, without effect: no review, no
  recipient check, no identifiers. Failed deliveries and recipient checks are recorded at the provider's time. A
  watch row's schedule moves only together with the queued read. The evidence stage follows the delivery state K44
  holds after the facts were applied.
- `FakeEfaktura`: `peppol_deliver_seconds` and `fs_report_seconds` set to null mean that it never comes by itself.
- Webhook rotation is a state machine stored in the setting `webhook.rotation` (`creating`, `created_next`,
  `promoted`, `old_deleted`, `done`; the state is written before each external step); the promotion of the new
  endpoint and secret is one write, and a stopped rotation goes on from its phase. The event list keeps the start of a
  first read that fails, and a send or `SENT` brings a daily read forward to `poll.events_minutes`, in the transaction
  of the watch row. Install stores an endpoint and its secret in one write, with `webhook.secret_endpoint_id`; an
  endpoint whose stored secret belongs to another one is not taken as installed. Install replaces an endpoint for
  another URL through the rotation. Install, rotation and cleanup hold a per-connection lease (the table
  `efaktura_leases`, Support\Leases): a second run is refused (`console_webhooks_busy`), an expired lease is taken
  over, and a run whose lease was taken over never writes (`console_webhooks_lease_lost`). Install removes other
  endpoints of its URL; one it cannot remove leaves `webhook.cleanup_pending`, reported by the command and retried by
  the next install, rotation or the poll, at most hourly.
- An inbound fact is one by its invoice, kind, state, provider time and message id (the setting
  `webhooks.event_identity`: by the provider's event id). Two deliveries of one time under different message ids are
  both kept, and their conflict is reviewed.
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

### Changed

- EF08: an order event of a cancelled order that has an invoice raises `CANCEL_UNSENT_INVOICE` or
  `CANCEL_SENT_INVOICE` instead of holding it on `ORDER_CHANGED_AFTER_ISSUE`; payments of such an order are still
  held by the check before every send and payment.
