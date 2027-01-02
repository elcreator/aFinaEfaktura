# Tax, Peppol eligibility, issuing and payments
## Tax and the invoice

`Invoice\InvoiceBuilder` turns an order into the body of `POST /v1/agent/invoices` without sending anything. The
package computes no tax: it sends the rates the shop stored or the merchant mapped, and refuses where neither says.

- **VAT status.** The connection's "VAT payer" setting is required (`VAT_STATUS_UNKNOWN`). A seller without VAT puts
  every line at 0 % with the price the buyer paid. A known net price is never sent as that price (`PRICE_MISSING`),
  unless the shop's rate is 0.
- **Treatment.** The `efaktura.tax_treatment` mapping of the buyer's billing country (then `*`) names a token.
  `tax.treatments` says what each token means: `standard`, `reverse_charge`, `exempt` or `oss`, and an unlisted token
  is refused. Reverse charge and exempt put every line at 0 % with that token and prices without VAT. They need the
  mapping's `exemption_reason`, and reverse charge needs the buyer's IČ DPH. Reverse charge or OSS from a seller
  without VAT, and OSS for a Slovak buyer, are refused.
- **Rates.** A line's rate, first found wins: the mapping `code:<tax code>`, the mapping `rate:<shop rate>`, the
  shop's rate, then `*`. Shipping: `rate:<shipping rate>`, the shipping rate, `shipping`, then `*`. `*` never
  overrides a rate the shop stored. Every rate, and the 0 % the package writes itself, must be one of
  `tax.allowed_rates`. Nothing found is `MAPPING_INVALID`, with the keys to add. The package never falls back to 0 %.
- **Price mode.** One invoice has one price mode: each line's flag, then the order totals', then
  `tax.prices_include_tax_default`. Unknown is `PRICE_MODE_UNKNOWN`, and lines that disagree are `PRICE_MODE_MIXED`.
  If an organisation refuses prices with VAT (`PRICES_INCLUDE_VAT_UNSUPPORTED`), set `tax.price_mode = net`.
- **Discounts.** A line discount becomes a negative line at the line's rate. It is read in the line's price mode
  and converted when the invoice needs the other one (net only, or a seller without VAT); a discount whose mode or
  rate is unknown is refused (`DISCOUNT_UNCONVERTIBLE`). A discount on the whole order becomes
  one negative line, only when all goods share one rate (`DISCOUNT_MIXED_RATES`). It is taken without VAT only on a
  standard invoice priced without VAT, and as charged otherwise.
- **Shipping** is a line named by `shipping.line_name`, then the shop's shipping method, then "Shipping". There is no
  line without delivery or at no cost.
- **Totals.** Amounts are integers in minor units. If the items do not add up to the order total exactly, a
  difference within `rounding.tolerance_minor` per line becomes a visible rounding line at 0 %. That difference is
  capped by `rounding.tolerance_max_minor`. A larger difference stops the order for review (`TOTAL_MISMATCH`).
- **Currency.** A non-euro order needs `currency.rate_source = fixed` and a rate in `currency.fixed`
  (`EXCHANGE_RATE_REQUIRED`). The rate is dated by the delivery date.
- **Header.** `issue_date` is today in Bratislava. `delivery_date` follows `invoice.delivery_date`. `due_days` is 0
  when the invoice follows the payment. `payment_method` and `language` come from their mappings.
  `invoice.note[lang]` takes `{reference}`. On test connections the body carries `made_up_details: true`. Never sent:
  `invoice_number` (efaktura.sk numbers), `already_paid`, `customer_id`, `due_date` and `variable_symbol`.

A listener may add to the body before it is sent:

```php
$events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) {
    $event->payload['note'] = 'Contract 2026/15';
});
```

The result is checked again. The type, currency, issue and delivery dates, price mode, exemption reason, exchange rate, sandbox
flag, and the buyer's IČO, DIČ, IČ DPH and billing country, must stay as they were. No line may be removed, and no line's rate,
treatment or price key may change. An added line uses a rate and treatment the invoice already has. The lines must
still add up to the order total, with the same tax base and VAT per rate. Anything else, or a listener that throws, refuses the order
(`PAYLOAD_HOOK_INVALID`).

## Peppol eligibility and the recipient

`Peppol\Eligibility` decides per document, before anything is issued, whether the Slovak eFaktúra mandate covers it
(spec §14.1). Peppol is expected only when all of these hold:

- the seller is a Slovak VAT payer: `peppol.supplier_sk_vat_payer`, or "VAT payer" with the organisation in SK;
- the buyer is a company in SK with a DIČ of 10 digits;
- the supply is not reverse charge or OSS, and not listed in `peppol.excluded_scenarios` (by kind or token);
- the document is an invoice, credit note or debit note.

The decision is `true`, `false` or `unknown`, with its reasons, the time and `rules_version`. A definite "no"
(`seller_not_vat_payer`, `seller_not_sk`, `buyer_person`, `buyer_foreign`, `reverse_charge`, `oss`,
`excluded_scenario`, `proforma`) wins over a missing fact (`seller_vat_status_unknown`, `seller_country_unknown`,
`buyer_country_unknown`, `buyer_dic_missing`, `buyer_dic_invalid`, `buyer_type_unclear`, `document_type_unknown`).
The IČO never decides. A person with a DIČ is left to a person: with `peppol.block_on_unknown` (the default), an
unknown decision stops the order for review (`PEPPOL_ELIGIBILITY_UNKNOWN`).

From 2027-01-01, when the Slovak e-invoice duty starts ([LB-SK-EINV-DUTY](legal-basis.md)), the decision is stricter,
because a wrong "no" would break the law. The day is the day of the decision in the connection's `timezone`:

- A buyer billed abroad with a Slovak DIČ, IČ DPH or IČO, or whose goods go to Slovakia, is unknown
  (`buyer_foreign_sk_signs`) instead of a definite "no": it may have its seat or a branch there. An IČO at a Czech
  address is taken for a Czech one.
- A Slovak buyer whose goods go to another country is unknown (`delivery_foreign`) until the place of supply is
  confirmed: map `delivery:<ISO>` in `efaktura.tax_treatment`. A treatment of the billing country or `*` does not
  settle it, also when it is exempt, OSS or an excluded scenario.
- An order that ships goods without a delivery country, or to one nobody can read, is unknown (`delivery_country_unknown`),
  also for a company billed abroad, as the goods may go to Slovakia. Have the checkout store the country; names go to
  `buyers.country_map`. Only an order the shop marks as without a delivery, and that has no shipped line, needs none.
- Reverse charge between two Slovak companies is unknown (`reverse_charge_domestic`), as is a seller outside
  Slovakia until `peppol.supplier_sk_vat_payer` says how it is registered (`seller_registration_unknown`).
- A seller registered only under § 5 has no duty: set `peppol.supplier_sk_vat_payer` to `false`.
- Facts that are missing or contradict each other are unknown: the code and the name of the billing country differ
  (`buyer_country_unclear`); a Slovak company has a VAT id that is not the IČ DPH of its DIČ, such as a foreign one
  (`buyer_vat_id_unclear`); the order has no customer, only an address (`buyer_type_unclear`); no line of a supply taxed as usual has a
  VAT rate above 0 % (`supply_vat_unknown`: map the exemption for `country:SK`); `peppol.supplier_sk_vat_payer = true`
  on a connection that says "not a VAT payer" (`seller_vat_status_unclear`). One taxed line is enough for the duty.
- A treatment mapped by country gives no definite "no" while the billing or delivery country is not known.

<a id="no-delivery-country"></a>
**No delivery country.** A shop that sells only in Slovakia may store none. With `buyers.assume_delivery_slovakia = true`
(off by default) an order that ships goods and names no delivery country counts as delivered in Slovakia. It is only for
a country that is not there. These still wait for a person: text `buyers.country_map` does not explain, a country under
any other key of the delivery, a missing billing country, and a billing country whose code and name differ. A buyer billed
abroad then counts as one who gets the goods in Slovakia (`buyer_foreign_sk_signs`) and waits too. The invoice itself is the
same; its reference in aFina and the delivery receipt keep `delivery_country_assumed: SK`. Switching the setting on has aFina
decide the waiting orders again.
- `peppol.block_on_unknown = false` has no effect any more: an unknown decision always waits for a person.

The buyer's participant is the DIČ under scheme `0245` on live and `9915` on test, never the IČO or the IČ DPH.
`Peppol\RecipientLookup` asks efaktura.sk whether it is registered. The answer is `found`, `not_registered`, or
`unknown` when the directory is unavailable or efaktura.sk fails. Refused credentials, limits and quota fail as
they are. A decided answer is kept for 24 hours in the site cache, under a hash of the participant and without the
DIČ; `unknown` is never kept, and a check asked for again drops the kept answer first. While the lookup is unavailable the delivery waits five minutes at a time. Once
`peppol.lookup_retry_minutes` have passed since that delivery's first failed lookup, a person decides
(`PEPPOL_LOOKUP_UNAVAILABLE`). The caller keeps that time (`LookupDeferred::$firstTriedAt`); the cache never
decides it, and each order has its own window. Nothing is issued blind.

## One invoicing service per order

aFina gives every order to one invoicing service, so a shop with several of them never invoices an order twice. This
package asks aFina before it sends the first request for an invoice, again at every attempt, and when an invoice is issued
by hand. The rules are aFina's (`document_issuers.rules`); with efaktura.sk as the only service nothing has to be set.

What efaktura.sk answers about an order, from local data only:

| Peppol decision | From 2027 | Before 2027 |
|---|---|---|
| expected, not exempt | must issue here, whatever the rules say | can issue |
| expected, an exempt supply | can issue | can issue |
| unknown | a person decides: the duty may apply | a person decides while `peppol.block_on_unknown`, else as "not expected" |
| not expected, `invoice.scope = all` | can issue | can issue |
| not expected, `invoice.scope = peppol_only` | does not issue | does not issue |

A delivery abroad that a `delivery:<ISO>` mapping says is taxed in Slovakia is expected like any other. When routing
cannot tell which connection sells, the answers of all of them are combined, and a difference is left to a person.

- **Another service's order** ends with the receipt `skipped: other_issuer`. Nothing is sent to efaktura.sk, and an
  open hold of the order is closed. `efaktura:invoice` and `efaktura.invoice.issue` refuse it with aFina's message.
- **An undecided order** waits with aFina's own code, such as `ISSUER_MAY_BE_REQUIRED`, and aFina keeps the review. It goes on
  by itself when the order is completed, the rules change or a person chooses a service there.
- **An order a person gave to efaktura.sk** counts as expected when only a judgement was missing, such as Slovak ids on
  a foreign address. Missing data, such as the DIČ, still stops it. If efaktura.sk would not issue it at all under
  `peppol_only`, the review `CHOSEN_NOT_PEPPOL` says so, because no other service will.
- **An invoice that exists here** needs no permission: payments, sending, credit notes, the storno and cancellations go on.
- **A create without an answer** is sent again only while the order is efaktura.sk's. If another service has a document of
  it too, the create is only looked up, until it is found or proven absent, also when a person chose that service.

`efaktura:poll` compares every minute what these answers depend on (settings, connections, tax treatment mappings, the start
of the duty). After a change aFina decides the waiting orders again.

## Issuing, sending and payments

By default (`invoice.trigger = on_payment`) an order is invoiced once it is paid in full, and only when Peppol is
expected (`invoice.scope = peppol_only`; `all` issues the other invoices too, with their PDF as the original). For
each order:

1. The buyer's participant is looked up. A buyer outside Peppol holds the invoice: nothing is issued, a review
   item (`PEPPOL_NO_RECIPIENT`) is opened with the due date and the operator's actions, and an `issue_by` deadline
   row (`deadlines.issue_days` after the supply) is kept. See [A buyer outside Peppol](#a-buyer-outside-peppol). Holding is a fixed rule, not an option.
   With `invoice.dry_run_first` on, the invoice is first validated with `dry_run=true`; a refusal ends the attempt
   before anything is issued. A retry of a create that may have landed is sent without it.
2. After `send.cutoff_local` (23:30 in Bratislava) the order waits until 00:05, so the invoice is sent on the day it
   is issued (required from 2027).
3. The invoice is created once per order. If the answer was lost, the package finds out before sending anything
   again, and before it checks the order, the payments or the buyer anew: those checks hold back only a new create. Within `operations.idempotency_trust_hours` it repeats the request with the same `Idempotency-Key`. After
   that it looks the order up in efaktura.sk: one match is adopted, several open a review (`IN_DOUBT_AMBIGUOUS`),
   and none on a complete list starts a new attempt. The lookup uses the order number the request was sent with.
   An order that changed in between is never sent while the first request is uncertain: it is looked up at once.
   If the invoice is found, it is adopted and recorded in K44, and `ORDER_CHANGED_AFTER_ISSUE` names the change.
   The delivery then waits on that review: nothing is sent through Peppol and no payment is posted. Resolving or
   dismissing the review accepts the invoice as it is, and the send and the payment follow. Correcting it is a credit
   note (see [Refunds and cancelled orders](#refunds-and-cancelled-orders)). If the invoice is proven absent, the
   changed order is created anew.
   This recovery also runs for an order cancelled or deleted since the request; such an invoice is held the same way.
   If the order cannot be read at all, or no longer builds an invoice (lines, mappings, tax, buyer), the invoice is
   looked up by the stored order number and held; it is recorded in K44 once the order can be used again.
   Before every send and every payment, whatever path issued the invoice, the order is rebuilt as it was issued and
   compared with what was stored then. A difference, a cancelled or deleted order, or an order that no longer builds
   is held on `ORDER_CHANGED_AFTER_ISSUE`. Closing the review accepts that difference; a later other change opens a
   new review. Every order that has an invoice goes through this check, whatever its status; the cancelled and
   deleted filters apply only to orders without one. If the invoice's legal document is missing in aFina, nothing
   is sent or posted (`LEGAL_DOCUMENT_MISSING`). `efaktura:invoice` takes the same route as deliveries.
   The K44 record describes the invoice as it was issued: number, totals and dates come from efaktura.sk, and the
   buyer from the create attempt, which keeps it only until K44 has recorded the invoice. If that buyer is not known,
   nothing is recorded and the delivery waits for a review (`ISSUED_RECIPIENT_UNKNOWN`). Legal dates are never
   guessed either: if efaktura.sk gives no issue or delivery date, the invoice is read once more and otherwise held
   (`INVOICE_DATE_UNKNOWN`) with nothing recorded, sent or posted.
4. The invoice is recorded in aFina's legal documents (K44) before the send, with the recipient, the variable
   symbol and the `issue_by` deadline.
5. The invoice is sent through Peppol after a preflight (`peppol.preflight`). Missing credits, a send day that has
   passed, a failed preflight or a buyer efaktura.sk does not find each open a review. Nothing is sent twice.
6. The job `efaktura.original` waits for `SENT` and keeps the archived UBL as the legal original. If the send is
   not confirmed within `original.max_wait_hours`, the job opens a review.
7. The payment is posted to efaktura.sk only after a confirmed `SENT` and once the original is kept (or the package
   has stopped waiting for it). It is dated by the capture in Bratislava, net of refunds, and never twice for one
   capture. This is a fixed rule, not an option: the payment is never sent as `already_paid` at create.
   With aFina's money ledger installed, the payment is recorded as aFina's export (`ExternalOrigins`) before it is
   sent and confirmed with the efaktura.sk payment id, also when it is recovered after a lost answer or adopted from an
   invoice paid by hand; a refusal marks it failed. aFina therefore never adopts it back. A Finance payment aFina
   adopted from this connection is not posted there again: the receipt says `payment_skipped: adopted_from_connection`.
   The document of the order's invoice in aFina still names it, as it names a posted payment (`payment_linked: true`), when
   aFina's money ledger says that the payment counts for this order. Otherwise nothing is linked and the receipt says why in
   `payment_not_linked`: `not_for_this_order` (it counts for another order or for none), `order_not_proven` (aFina before
   0.1.97, or no ledger entry), `refunded` (given back in full by now). The key is about that delivery only: a link made earlier stays when the payment is
   refunded or withdrawn later.
   An attempt already in doubt then is looked up first and confirmed if it landed; one that did not is not sent again.
   When it landed and aFina's ledger links the same Finance payment to another payment of the invoice, one receipt is
   counted there twice: the review `PAYMENT_LANDED_TWICE` names both efaktura.sk payments, the invoice, the amount and
   the day. The delivery ends as usual and the package deletes nothing in efaktura.sk. See
   [the review queue](webhooks-and-review.md#review-queue).

`efaktura:invoice {order} --reason="…"` issues the invoice of one order by hand (the `manual` trigger). With
`invoice.trigger = on_status`, an order reaching one of `invoice.supply_statuses` is invoiced.

### A buyer outside Peppol

A held invoice waits for the operator, who answers its review with
`php artisan efaktura:hold {review} {action} --reason="…" [--actor=manager:7]` (the same actions are
buttons in aFina's Reviews tab and open to agents, see [webhooks and review](webhooks-and-review.md)). Every action needs a reason
(only an agent acting through aFina's MCP tools may omit it; no reason is then stored) and is recorded with who took it (`manager:<id>`, `mcp:<id>` or `console:<id>`):

- `recheck` asks efaktura.sk afresh, past the cached answer. A buyer found now resolves the review, and the parked
  delivery issues and sends the invoice. Otherwise the review stays open.
- `send_anyway` issues the invoice and tries the Peppol send once. A refusal is recorded (`delivery: failed`) and
  opens the issued-stage review; the send is never repeated (the refusal is kept on the order reference, whatever
  delivery state K44 holds). The tax authority counts such a refused send as the
  sending duty met (guidance, LB-SK-EINV-SENDFAIL), but it is no delivery to the buyer.
- `alternative --channel=email|post|portal|in_person|other --basis=written|email|contract|terms|implied|other
  --consent-on=YYYY-MM-DD` (in the Reviews tab the fields `channel`, `basis` and `consent_on`) records that the buyer agreed to receive the e-invoice another way
  ([legal basis](legal-basis.md), LB-SK-EINV-CONSENT). The invoice is issued in the same structured format with
  no Peppol send (a plain PDF is no substitute), K44 records `delivery: sent` by the operator, and the UBL
  efaktura.sk serves (a preview before `SENT`) is kept as the original. `sent` records the operator's decision to
  hand the invoice over, not its receipt; `efaktura:peppol:record … delivery delivered` records that later. The consent date may not lie in the future, and the path is refused from
  2030-07-01 (`peppol.alternative_until`); a decision not carried out by then is set aside (kept for the record) and the
  delivery takes the Peppol path, holding a buyer still outside Peppol again. The package sends no e-mail and makes no second invoice: handing the
  invoice over is the operator's. No payment is posted to efaktura.sk for such an invoice
  (`PAYMENT_WITHOUT_SENT`), as a payment there follows only a confirmed send.

The decision is kept with the hold, so a lost create, a redelivery or `efaktura:invoice` follow it. On an issued
invoice whose send was refused, `recheck` only tells, and `alternative` records the other channel.

A new review fires `aFinaEfaktura.ReviewRaised` once, after its row is committed, with ids and codes only.

### Deadlines

`efaktura:deadlines [connection]` runs hourly from the CMS scheduler over the rows of `efaktura_deadlines`:

- `issue_by` of a held invoice: `ISSUE_DEADLINE_NEAR` `deadlines.alert_days_before` (3) days before, and
  `ISSUE_DEADLINE_MISSED` once the due day ended in Bratislava. Each is raised once; an invoice issued meanwhile
  closes the row.
- `report_by`, only when the seller set `deadlines.report_days`: `REPORT_STATUS_UNKNOWN` once the day ended without
  a reported state. A rejected report is `REPORT_REJECTED`, raised by the inbound job. Only invoices sent through
  Peppol are watched: the law has no report for one outside Peppol or on the alternative path, so such a row is
  closed as void. The report itself is efaktura.sk's work, and handing it the invoice fulfils your duty
  ([LB-SK-EINV-REPORT](legal-basis.md)); leave the setting empty unless your adviser tells you otherwise.
- `status_by` of every Peppol send: `PEPPOL_STATUS_UNKNOWN` when efaktura.sk neither confirmed nor refused it within
  `peppol.status_alert_hours` (4). The poll's 14-day review stays as it was.

A row whose K44 document is gone is voided. The aFina kernel's deadline watcher keeps watching the K44 deadlines
themselves.

On its first run after the upgrade, the watch writes the rows of invoices already in flight, once per connection:
`status_by` for each accepted send efaktura.sk has not settled yet, also one the poller has not found yet (from
its send time), and, with `deadlines.report_days`, `report_by` for each Peppol invoice not yet reported (from its
issue date). Rows already there stay; when `deadlines.report_days` changes, an open `report_by` moves to its issue
date plus the new days (a closed row keeps its day; unsetting the setting leaves open rows as they are). Held orders already have their `issue_by` row from the hold. An interrupted
pass runs again on the next run.

### Recording a state by hand

`php artisan efaktura:peppol:record {document} {dimension} {status} --reason="…" [--at=…] [--actor=…]` records what
the operator learned elsewhere: `delivery` as `delivered` or `failed`, or the buyer's answer (`response`) as
`accepted` or `rejected`. Submission and report states come only from efaktura.sk. The record carries the source
`operator` and the actor; a time in the future is refused, and one older than the state K44 holds stays in the
history only (`stale`).

## Refunds and cancelled orders

Every connection consumes `refunds.v1` (`PaymentRefunded`) and `orders.v1` (`OrderUpdated`), whatever its trigger.

A refund becomes a credit note (`type=credit_note`, `original_invoice_id`) on the invoice of each order it returns
money of:

- The invoice is found by the order's reference, never by reading the order (a refunded order is usually
  cancelled). Without an invoice the refund waits on the order (`AWAITING_INVOICE`; a refund delivered before its
  capture is credited once the invoice is recorded). Only an order that can never be invoiced here is
  `{skipped: no_invoice, reason}`: of another environment (`other_environment`) or pinned to another connection
  (`other_connection`), or of an order that another invoicing service issues for (`other_issuer`). A cancelled, deleted or vanished order (`order_not_found`), a buyer outside Peppol under
  `invoice.scope = peppol_only` or routing to another connection by the current rules (`routed_elsewhere`) may
  still change, and an invoice worker that read the order before it changed may still create its invoice, so these
  wait too (the reason is named in the park). A refund parked longer than `refunds.no_invoice_review_days` (30; never
  later than a day before the kernel's `delivery.park.max_days` for the refunds consumer) ends with the review
  `REFUND_NO_INVOICE` (details: the order, the reason, the amount) instead of `PARKED_EXPIRED`. An invoice cancelled
  in efaktura.sk is skipped.
- After an update to aFina 0.1.96 or newer a refund waits until aFina's migrations have run (`AWAITING_AFINA_MIGRATION`): before
  that nobody can tell whether it only follows money an accounting service took away. It goes on within minutes after them.
- One credit note per refund: a refund is keyed by its fact id, so a redelivery issues nothing more, and two refunds
  of the same amount on the same day issue two. Partial refunds add up; the one that would credit more than the
  invoice opens `REFUND_EXCEEDS_INVOICE` and issues nothing. A refund in another currency opens
  `REFUND_CURRENCY_MISMATCH`.
- The credit note has one line, `refunds.line_name` in the invoice's language, of the refunded amount at the
  invoice's VAT rate, tax treatment and price mode (for net prices, the net whose VAT gives the refund exactly), and
  the invoice's buyer, currency, language and order number. Its `delivery_date` is the invoice's supply date
  (LB-SK-VAT-CREDIT). The sign of its prices follows `refunds.amount_sign`. An invoice of several VAT rates or
  treatments is allocated by a person first (below).
- The request is frozen when the refund is accepted and sent again unchanged with the same `Idempotency-Key` while
  efaktura.sk keeps it; after that the invoice's credit notes are read. A refusal releases the amount, and the next
  delivery tries again.
- It is recorded in K44 as `credit_note`, in the invoice's format, linked to the order, `corrects` the invoice's
  document and `refund` the payment, with absolute totals. A total that differs from the refund opens
  `REFUND_TOTAL_MISMATCH`. The invoice itself is never cancelled.
- When the invoice went through Peppol, the credit note goes too (a send of its own, one credit from 2027), after
  the same send window as invoices; otherwise it is only issued, like the invoice.

**Corrections in aFina.** Every credit note of the package, a refund's or a cancelled order's, is also told to aFina's
correction ledger (`Documents\Corrections\CorrectionLedger`, aFina's
[Corrections](https://github.com/elcreator/aFina/blob/main/docs/legal-documents.md#corrections)), as a correction of the
invoice's K44 document under the source `efaktura`, one per attempt of the credit note:

- **Reserved** right before its request is first sent, with one line per VAT rate of the request (`reason_code` `refund` or
  `order_cancelled`). aFina checks it against what is left of the invoice after every correction it knows, also those of
  other sources (a credit note a manager recorded by hand, another package's). When aFina refuses it, nothing is sent: the
  refund ends with the review `REFUND_CORRECTION_REFUSED` (`correction_reason`: aFina's code, such as `exceeds_correctable`),
  a cancelled order with `CANCEL_SENT_INVOICE` (`correction_refused`) and its invoice free again.
- **Recorded** with its K44 document and issue date once issued, also when its answer was lost and it was found again.
  One issued with another total than requested is taken back instead (`total_mismatch`): aFina counts it from its own
  totals and shows it as recorded without a correction.
- **Taken back** (`abandon`) when the request was proven not sent: refused by efaktura.sk (`refused`) or stopped before the
  send (`not_sent`). The next attempt is reserved under a new key.
- **Blocked** when efaktura.sk refuses it with a code of `refunds.blocked_codes` (none by default, as none is known): the
  reservation keeps the amount and the code, the package never sends it again (`skipped: blocked`), and the review
  `CREDIT_NOTE_BLOCKED` (for a cancelled order `CANCEL_SENT_INVOICE` with `blocked`, the invoice staying closed) names the
  `correction_id`. Issue the credit note in efaktura.sk by hand and adopt it from the review (below), or record it there or in aFina by the
  external route under that correction's source and key, with its number as evidence; aFina's `issue_due` duty closes then.

**A refund of an invoice of several VAT rates or treatments** cannot be credited from its amount alone: aFina sends no
order lines with a refund yet, and efaktura.sk's invoice items do not carry the order line they came from. The refund
parks on its own review `REFUND_MIXED_RATES` (reason `no_lines` or `lines_unmatched`), one per refund, so two refunds
of the same amount are allocated apart. A refund once on this review stays on it when the invoice is edited to a
single rate meanwhile: its lines are allocated again, and only a confirmed allocation is credited. The review shows each line of the invoice by its position (description, one of more than 60 characters as its first 40, `…`
and its last 19,
quantity, VAT rate and treatment, amount with VAT and what is left of it after the package's confirmed refunds), the
credit notes of the invoice in efaktura.sk that the package did not issue (`invoice_ids`), and, as its deadline, the
last day to issue the credit note: 15 days after the end of the month of the refund (LB-SK-VAT-CREDIT). Its actions
need aFina's refund permission (`afina_refund`):

- `allocate` takes `line=amount` pairs, the amounts given back with VAT and signed like the line: goods and shipping
  above zero, a discount given back below zero (`1=40.00; 3=2.50; 4=-2.00`). Each amount must fit what is left of its
  line, and together they make the refund. Every allocated line becomes one credit note line with the line's
  description, VAT rate and treatment, in the invoice's price mode: whole units when the amount is exactly that many,
  else one unit of the amount. Amounts whose credit note would come to another total once efaktura.sk rounds the VAT
  (per line or per rate: which one is not published) are refused, never rounded. The proposal is shown under a code
  with each credit note line (count, price, VAT rate, amount with VAT) and the tax base and VAT per rate; the review
  stays open, also when the refund runs again meanwhile.
- `confirm_credit` takes that code and asks for a confirmation. The proposal is checked again against the other
  refunds of the invoice; one that changed meanwhile gets a new code and is refused. Confirmed, the review is resolved
  in the same transaction (a confirmation that cannot close the review is not kept) and the refund issues the credit note. A second confirmation finds the review closed.
  Before that, the refund's delivery to the refunds consumer is read in aFina (ACC-13c): a confirmation is refused, and
  nothing changes, when the delivery no longer waits for the review (dead as `PARKED_EXPIRED` after the kernel's
  `delivery.park.max_days`, cancelled, ignored, finished or missing). The message names the delivery: run it again in
  aFina, it parks on the still open review with the proposal kept, and the confirmation then issues the credit note. A
  parked, queued or retrying delivery passes, as it comes back to the refund by itself. With aFina
  0.1.86 or newer the check, the confirmation, the close of the review and the wake of the delivery are one transaction
  that holds the delivery (`Parking::hold()`, taken last, after the package's own rows), so the worker cannot end it in
  between; one it is running at that moment gets one more run, also past its park deadline. On an older aFina the worker
  may still bury it between the check and the close of the review: the confirmation looks again afterwards and queues a
  `PARKED_EXPIRED` delivery again, and one that was `running` then is queued again by `efaktura:poll` within a minute.
  That poll covers confirmations of the last 48 hours whose delivery expired parked on `REFUND_MIXED_RATES` and whose
  allocation is confirmed, as is every other part's of the refund (one that expired waiting for anything else, or was
  cancelled, is left alone); after the update to 0.1.86 it only finds deliveries buried before it. The details (`delivery`) show
  the delivery's state beside the deadline: parked since when, due, or ended and to be run again.
- `remap_lines` (ACC-13ef-remap) is offered when another confirmed refund of the invoice was allocated to lines that
  were edited or reordered in efaktura.sk since. The details (`remap`) show where each of its lines is now, under a
  code: `line 2 → line 1 Water filter (10.50 taken)`. A line is mapped only to the single line of the invoice now
  with the same content (description, quantity, unit, price, VAT rate, treatment and price mode, without its place),
  and only when it had no line alike among the lines its refund was confirmed on; several refunds of one line show
  together. Zero or several lines alike, or a line alike then, offer nothing: the details say which line and why, and
  the refund is credited by hand. The first match is never taken. Submitted without a code the action stores nothing and
  its refusal repeats the mapping with its code (aFina shows no other action result); with it, and a confirmation, the mapping is computed again under the invoice's lock and stored in
  `efaktura_refund_line_maps` (the earlier refund, both lines, both fingerprints, the content fingerprint, the
  operator, the optional reason and the time). A mapping of lines that changed again since gets a new code and is
  refused; a second confirmation finds nothing to map. The earlier allocation, its credit note and their history
  stay as they were. The review stays open for `allocate`.

Right before the request the confirmed allocation is checked once more under the invoice's lock: the invoice's lines as
efaktura.sk shows them then, what the other confirmed refunds take of each line, no credit note of the package without
lines (a cancelled order's), no other confirmed refund allocated to lines that changed since and not mapped to the
lines now, and no credit note in
efaktura.sk that the person did not see when confirming. Any change opens the review again (`lines_changed`,
`exceeds_line`, `proposal_stale`, `credited_otherwise`, `lines_edited`, `external_credit`, or `credit_notes_unread` when
efaktura.sk's list cannot be read) and sends nothing; the last allocation is kept to start from. With
`credited_otherwise` nothing more can be allocated: credit the refund in efaktura.sk by hand; with `lines_edited`,
map the earlier refund's lines again (`remap_lines`) where it is offered, else credit by hand. A review closed without a confirmation ends the refund (`skipped: reviewed`): its credit note is then issued in
efaktura.sk by hand. Reviews raised before this update (on the order) offer no actions.

**A credit note efaktura.sk did not take** (`CREDIT_NOTE_BLOCKED`, or `CANCEL_SENT_INVOICE` with the reason `blocked`
for a cancelled order's, with a `correction_id`) closes only through an action, once aFina's correction has an outcome:

- `adopt` takes the efaktura.sk id of the credit note a person issued there by hand and makes it the package's own. The
  package reads it from efaktura.sk (a read only) and refuses it, changing nothing, unless it is an issued, not cancelled
  credit note of the row's invoice (`original_invoice_id`), for exactly its amount (with the sign of `refunds.amount_sign`),
  tax base, VAT and currency, with its issue and delivery dates, and no other refund or cancellation holds it, nor another
  correction of the invoice was recorded by its number. It also waits while
  another refund of the same amount on the invoice is in doubt, as the credit note may be that one's. Then its K44 document
  (`corrects` the invoice, `refund` of the payment the review names), the correction by aFina's external route with that
  document, its number and its issue date, and the package's row are stored together under the invoice's credit-note lock;
  the refund settles the correction as below, and the review closes last. After an interruption, run it again with the same
  id. A later refund of the invoice no longer lists the credit note as foreign. **The package never sends an adopted
  credit note through Peppol**, also not when the refund is delivered again (`skipped: adopted`): who issued it sends it in
  efaktura.sk. Only a person takes this action: aFina 0.1.86 or newer refuses an agent, and on an older aFina the action
  itself does.
- `record_external` is for a credit note made outside efaktura.sk, or one that cannot be adopted. It takes the credit note's number as evidence and its issue date (not in the future), and
  records the correction by aFina's external route under the operator's name; aFina's `issue_due` duty closes. When the
  review names the refund (`refund_id`, `refunded_on`; a cancelled order's names none, nor one raised before this update),
  the correction is settled by it as below, under the operator's name.
- `check_again` closes the review when the correction was issued or taken back in aFina meanwhile (recorded there
  directly), and otherwise leaves it open with `recheck: pending`.

Each blocked refund has a review of its own, also several of one order and of the same amount: its subject is the order's
with the refund's ref, and its details name the order (`order_id`), the amount, the correction and, when known, the refund.
An action takes only its own refund. A cancelled order's review stays on the order: it has one credit note of its whole
invoice, and an invoice credited in full stands, so the order gets no other.

Before ACC-13b2 the blocked refunds of an order shared one review, which named only the last of them. `efaktura:poll`
splits those within a minute of the update (not a migration: a blocked refund is not delivered again, and a worker still
on the earlier version may raise one later). The review, open or closed, moves to the refund it names and keeps its id.
Every other blocked refund of the order whose correction is still awaited gets its own review, once, **also when a person
had closed the shared one**: only the refund it named was answered. One recorded, taken back or adopted gets none. Its
refund is read from the event aFina holds; without the event, or without the day of the refund, the review names no
refund, and the credit note recorded from it stays `settlement_due`. A refund of which aFina holds no correction (its
lines could not be told) is matched by its invoice, amount, refund and payment, and asked about once too, as whether it
was credited by hand is not known. When a shared review could have named several such refunds, it stays on the order and
each of them is asked about; an open one is then closed (`superseded`). With a closed one that includes the refund it
answered: check in efaktura.sk before crediting it again.

**Settled by the refund.** A credit note never starts a refund. Once a refund's credit note is recorded, the package
names the aFina refund that returned the money (`refund_id` of the `PaymentRefunded` event) as what settled its
correction (`Settlement::REFUND`), for the order's share of the refund, on the day of `refunded_at` in the connection's
time zone. It does so at every delivery of the refund and aFina keeps one settlement per refund and correction, so a
redelivery or a retry after a crash adds nothing. The receipt carries `settlement_id`, or `settlement` with aFina's
refusal (such as `refund_not_related`, `refund_exhausted`, `refund_unknown`): the delivery still succeeds, no review is
raised, and the credit stays `settlement_due` in aFina for a manager. A cancelled order's credit note, an event without
`refund_id` (another source, or a site whose minimisation policy for the refunds consumer leaves `/refund_id` out, which Test connection reports as `refund_id_hidden`) and a
credit note efaktura.sk issued with another total get no settlement and stay `settlement_due`.

**Settling earlier credit notes.** A refund's credit note recorded before the package named its refund stays
`settlement_due` until the refund is delivered again, or until this one-off command settles it by the same rule:

```bash
php artisan efaktura:refunds:settle {connection}          # dry run: lists them, writes nothing
php artisan efaktura:refunds:settle {connection} --apply  # settles them
```

`{connection}` is the connection id or the organisation id. It takes the issued refund credit notes whose correction has
no settlement at all and reads each refund from aFina's delivery to the connection's refunds consumer; efaktura.sk is
not called. A cancelled order's credit notes are left out. One it cannot settle is listed with the reason and stays
`settlement_due`:

| Reason | Why |
|---|---|
| `event_missing` | aFina has no delivery of the refund's event to this consumer, or the consumer's view of it cannot be read |
| `no_refund_id` | The event names no aFina refund: another source, or a minimisation policy without `/refund_id` |
| `refund_day_unknown` | The consumer's view of the event has no `refunded_at`: deliver the refund again in aFina instead |
| `refund_not_related`, `refund_exhausted`, `refund_unknown`, … | aFina refused the refund; seen only with `--apply`, as the dry run asks aFina nothing |

Running it again settles nothing twice. Run it again too when a refund was delivered while it ran.

A cancelled or deleted order that has an invoice is decided on the invoice as efaktura.sk shows it now.
`orders.cancelled_statuses` says which shop statuses mean cancelled: status 9 of sCommerce by default, none of any
other shop; a published `[]` stays "none". With `orders.cancel_mode = auto` (the default, owner decision of
2026-12-19) the package cancels what nobody paid and nobody received, and credits in full what nobody paid but Peppol
delivered:

| The order's invoice | What happens |
|---|---|
| none | nothing |
| cancelled in efaktura.sk, or credited in full by the package, already | nothing |
| paid | nothing: the refund decides |
| partially paid | `auto`: review `CANCEL_UNSENT_INVOICE`, or `CANCEL_SENT_INVOICE` for a sent one (`payment`); `review`: nothing, the refund decides |
| not paid, never sent through Peppol | `auto`: cancelled (storno). Anything listed below, or `review`: review `CANCEL_UNSENT_INVOICE` |
| not paid, confirmed `SENT` through Peppol | `auto`: one credit note of the whole invoice, sent through Peppol too. Anything listed below, or `review`: review `CANCEL_SENT_INVOICE` |
| not paid, its Peppol send on its way | `auto`: waits (`AWAITING_SENT`), then as above; `review`: review `CANCEL_SENT_INVOICE` |

The storno (`PATCH …/status`, A.10) is one operation per invoice. The order, its payments and the invoice are read
again right before it. Afterwards the K44 document is `lifecycle: cancelled`, its watched deadlines are void and the open
reviews about sending this invoice are closed by `afinaefaktura`. The invoice is never sent, paid or credited later,
and the order gets no second invoice from the package.

`auto` stops, writes nothing and raises `CANCEL_UNSENT_INVOICE` with the `reason`:

| `reason` | Why |
|---|---|
| `payment` | Money came or is being recorded: a payment in aFina, in efaktura.sk or by the shop's payment status (`orders.paid_statuses`), also when it was refunded; an invoice issued by a payment; a credit note |
| `payment_pending` | A payment of the order is pending in aFina |
| `payments_unread` | aFina's payments of the order could not all be read |
| `send_unclear` | A Peppol send whose answer was lost, and whose status efaktura.sk does not tell; one it shows as not sent, after the send window, is no obstacle |
| `send_refused`, `handed_over` | The Peppol send was refused for the buyer (the attempt may count as the delivery, LB-SK-EINV-SENDFAIL), or the invoice went the alternative way |
| `changed` | The invoice differs from the one issued; `fields` names what. Only the totals, dates, number and symbols are compared: a change of lines or of the buyer at the same totals is not seen |
| `status_unknown` | efaktura.sk shows a status the package does not know as unpaid |
| `order_restored`, `order_gone` | The order was active again, deleted or gone right before the storno |
| `not_recorded` | The invoice has no K44 document |
| `cancelled_before_update` | The order may have been cancelled before the package began to cancel and credit invoices itself, see below. Given only when none of the other reasons applies |
| `refused` | efaktura.sk refused the storno; `code` is its answer |

- An order that is deleted or gone from the shop is not a cancellation: it always gets the review.
- **Against a send.** A Peppol send and a storno each take a claim on the order's reference in one locked write, so only
  one of them goes. A send on its way makes the storno wait, a storno on its way makes sends and payments wait.
- **A lost answer.** The invoice is read again before anything else. `cancelled` is the storno. Otherwise nothing
  happens for `http.timeout` plus `operations.absent_margin_seconds`; then every check runs again before a second try.
- **An order active again.** Before the storno nothing is written, and the next cancellation is decided anew. After it,
  `CANCELLED_INVOICE_NEEDED` (`order_restored`) is raised once: issue the new invoice by hand. Money that comes after the
  storno raises the same review with the reason `payment`; nothing is posted.

**The credit note of a sent invoice.** A sent invoice cannot be cancelled (`ALREADY_SENT`, A.10), so it is taken back by
one credit note:

- It repeats every line of the invoice as efaktura.sk shows it, discounts, shipping and rounding included, each at its own
  VAT rate, tax treatment and price mode, with the sign of `refunds.amount_sign` (a discount keeps the opposite sign). The
  lines must give the invoice's total, tax base and VAT to the cent, else nothing is issued. Buyer, currency, language,
  order number and `delivery_date` are the invoice's, the issue date is the day it is issued (LB-SK-VAT-CREDIT).
- One per invoice: its operation and `Idempotency-Key` are keyed by the invoice (`credit.cancel/<invoice id>`), not by a
  payment. In K44 it is a `credit_note` linked to the order and `corrects` the invoice's document; no payment and no refund
  is named, as no money came. The invoice itself stays `issued`.
- It waits for the same send window as a refund's credit note. An unclear send of the invoice is looked up first
  (`peppol/status`): not sent means the storno above, `SENT` the credit note.
- Afterwards the invoice is closed: a payment is not posted and raises `CANCELLED_INVOICE_NEEDED`, a refund is skipped
  (`invoice_credited`), an order active again raises `CANCELLED_INVOICE_NEEDED`.

`auto` issues nothing and raises `CANCEL_SENT_INVOICE` with the `reason`: those of the storno that apply (`payment`,
`payment_pending`, `payments_unread`, `changed`, `status_unknown`, `order_restored`, `order_gone`, `not_recorded`, `refused`,
`send_unclear`, `cancelled_before_update`), and

| `reason` | Why |
|---|---|
| `credit_note` | The invoice has a credit note already, or a refund that reserved one: of the package, or made in efaktura.sk (`invoice_ids`) |
| `credit_notes_unread` | efaktura.sk has more credit notes than can be listed |
| `lines` | The lines cannot be repeated exactly, or do not add up to the invoice |
| `send_failed` | The Peppol send of the invoice ended in `ERROR`: the buyer may not have it |
| `sent_elsewhere` | The invoice was sent by hand in efaktura.sk, not by the package |
| `total_mismatch` | efaktura.sk issued the credit note with another total, tax base or VAT (`credit_note_id`): it is recorded but **not sent** |
| `credit_unclear` | The answer to the credit note was lost and it was not found, or not for certain, after `operations.idempotency_trust_hours`. The invoice stays closed |
| `correction_refused` | aFina's correction ledger refused the credit note before it was sent (`correction_reason`), see Corrections in aFina above. Nothing was sent; the invoice is free again |
| `blocked` | efaktura.sk refused it with a code of `refunds.blocked_codes` (`code`, `correction_id`): issue it by hand and adopt it. The invoice stays closed |

- **Against a payment or a refund.** The credit note takes the storno's claim on the order's reference before the payments
  are read, so a payment or a refund at that moment waits, or is seen and stops the credit note. It reserves the
  invoice's whole total where refunds reserve theirs, so together they never pass the invoice.
- **A lost answer.** A credit note that may be issued is always brought to its end, also when the order is active again: the
  same request under the same key, then a look at the credit notes of the invoice. One proven not sent starts over with
  every check, also the one for `cancelled_before_update`. The rule stops
  a new credit note only: one that is issued is still recorded and sent.

Each review is raised once per cancellation; a later update of the order does not raise it again and cancels or credits
nothing a person decided to keep.

An order event is what starts it, also an edit long after the cancellation, and aFina does not tell when an order was
cancelled. So the package keeps since when it does this: its migration stores the time once (`efaktura_starts`, UTC)
and nothing changes it later. An invoice is cancelled or credited automatically only when the cancellation is proven to
be newer:

- the order was created after that time, or
- the package saw the order not cancelled after that time: at an order event of an order that has an invoice, or when
  it issued the invoice. It keeps the first such moment and the shop status of then on the order's reference
  (`seen_open`), and a newer one after a status was added to the setting. A status that `orders.cancelled_statuses` lists by now is no proof.

Anything else is the review with the reason `cancelled_before_update` (`CANCEL_UNSENT_INVOICE`, or `CANCEL_SENT_INVOICE`
for a sent invoice), also when no time is stored: the package then asks about every cancellation. An order that becomes
active again and is cancelled anew is a new cancellation. On a new installation nothing is older than the start, as every
invoice is issued after it.

**A status added to `orders.cancelled_statuses` later** counts from when `efaktura:poll` noticed it (within a minute), per
connection and order source: for an order in that status this time stands in both proofs above. An order that got the status
before the change, or between the change and that minute, is a person's (`cancelled_before_update`). A status taken out and
added again starts anew, if the poll ran in between. The statuses the setting had when this version first looked at it keep the
start of the package. While `efaktura:poll` does not run (or `enabled` is `false`), a new status has no start and every order in it is a
person's.

`cancel_mode` set to `auto` later acts on earlier cancellations too: an order cancelled between the update and that change has
its unpaid invoice cancelled or credited at its next order event, unless a review was raised for it already.

### Known limits

- Between the K44 record of a credit note and its correction, aFina counts it twice (the reservation and the document):
  a credit reserved by another worker at that moment may be refused (`REFUND_CORRECTION_REFUSED`) though it would fit.
  A credit note issued before this update has no correction and is counted from its own totals.
- A blocked credit note stays blocked in the package, holding its amount, also when a person decides in aFina not to
  issue it.
- A refund's credit note recorded before the settlements were added is settled when its refund is delivered again or by
  `efaktura:refunds:settle --apply`, never by itself. The command leaves out blocked credit notes a person recorded by
  hand: settle those in aFina.
- The package issues no debit notes, and corrections carry no VAT category and no invoice line: K44 holds the invoice by
  its totals only, so aFina checks the credits of an invoice in total.

- The refund's order lines are not used yet: aFina sends none (KR-50), and efaktura.sk's invoice items do not carry
  the order line they came from. An invoice of several VAT rates or treatments is therefore allocated by a person, with
  or without lines in the refund. Lines whose prices are no exact amount (more decimals than the currency) cannot be
  allocated: the review then has no actions (`lines_unknown`), and an allocation proposed or confirmed before the lines
  changed so is dropped, so closing the review ends the refund.
- What a credit note made in efaktura.sk by hand took of each line is not known: the person allocating takes it into
  account, and aFina checks the total. A credit note of the package without lines (a cancelled order's) stops further
  allocations of the invoice. The corrections told to aFina stay one line per VAT rate, without the invoice's line.
- A refund parked on `REFUND_MIXED_RATES` longer than the kernel's `delivery.park.max_days` ends as `PARKED_EXPIRED`.
  A confirmation is then refused until the delivery is run again in aFina. An allocation opened before ACC-13c holds no
  event id until its refund runs again: its confirmation is not checked in advance (the details say so), and if the
  delivery had ended, nothing is issued until it is run again.
- `check_again` on a blocked credit note does not look into efaktura.sk. One issued there by hand and recorded only by its
  number (`record_external`, or in aFina) is listed among the invoice's credit notes the package did not issue when a later
  refund of the invoice is allocated, and has no K44 document; one adopted with `adopt` is not listed and has one.
- The Peppol state of an adopted credit note is not followed: aFina shows no `submission` for it.
- An adopted credit note is compared by its total, tax base and VAT, not by its lines: after a confirmed allocation, the
  allocated lines count as credited. A review raised before this update names no payment, so the K44 document of the credit
  note adopted from it has no `refund` link.
- After an edit of the invoice's lines in efaktura.sk, an earlier refund's allocation counts again only through a
  mapping a person confirms (`remap_lines`), and only to a single line of the same content. Lines alike (two identical
  lines then or now), a line whose quantity, price, VAT rate, treatment or the invoice's price mode changed, a deleted
  line, and a mapping too long for one detail of the review (300 characters) leave the refund to be credited by hand.
  A line at its own place with the same content counts there, as before, without a mapping. The law asks that the
  credit note names the invoice it corrects (§ 71 ods. 2 and § 25 ods. 1, LB-SK-VAT-CREDIT); it prescribes no way of
  matching the lines, so the mapping is the package's own rule.
- An operator has no command for a storno: cancel in efaktura.sk and resolve the review. The K44 document of an invoice
  cancelled there is marked cancelled only under `orders.cancel_mode = auto`, at an order event without an earlier review.
- The invoice of an order paid in the shop by hand is left to a person: without a `PaymentCaptured` nothing is posted.
- Payments on an efaktura.sk invoice that belong to no capture of the package (recorded there by hand) are not
  reported to aFina's money ledger: whether efaktura.sk lists them with an id is not verified, and a paid status or an
  `invoice.paid` webhook is no money. Such money is reported in aFina with the evidence basis (`ExternalMoneyLedger`,
  aFina's docs/external-money.md), never from the invoice's status.
- `PAYMENT_LANDED_TWICE` finds the other payment only on the same invoice, in the reading that recovers the attempt: aFina
  tells which Finance payment a remote payment stands for, but not the reverse. When the linked payment is on another
  invoice, was reported to the ledger with an allocation id, or was linked only after the recovery, nothing is opened.
  With an aFina without the money ledger nothing is checked. When both payments have the same amount and day and both
  fit the attempt's time, the review is `IN_DOUBT_AMBIGUOUS`, as before, which names both too.
- Payments posted before this update have no export origin; aFina's ledger does not see them as the package's own.
- One Finance payment that funds several efaktura.sk payments of a connection (captured in parts, or split over several
  orders) is recorded as one export each, as aFina keeps one export per local movement: the first capture that reaches
  the export under the payment's uuid (one voided by a refund before it was sent does not count), the others under
  their capture's ref and invoice (`capture/<fact ref>/invoice/<invoice id>`). Each keeps its ref across retries. aFina's check whether a shop receipt already crossed to the
  connection sees only the one under the uuid; a refused export there counts as crossed only before aFina 0.1.96.
- A payment whose outcome stays in doubt (`IN_DOUBT_AMBIGUOUS`) keeps its export open: aFina's ledger holds an equal
  payment of the order until it is decided, also when a person closes the review without binding one.
- Whether efaktura.sk still shows a sent, unpaid invoice as `issued`, and takes a negative discount line in a credit note, is
  not published. Another status ends in `status_unknown`, a refused line in `refused`; nothing is issued then.
- A cancellation that waits for the invoice's Peppol send (`AWAITING_SENT`) has no review of its own: the send has one
  (`PEPPOL_STATUS_UNKNOWN`), and the wait ends at the kernel's `delivery.park.max_days` as `PARKED_EXPIRED`.
- A credit note's Peppol send is recorded as `submission: pending` but not watched (webhooks and polling leave it
  and the invoice alone); the original PDF of a non-Peppol credit note is not fetched yet.
- A credit note whose answer was lost and that efaktura.sk no longer finds by its `Idempotency-Key` is looked for
  among the invoice's credit notes by amount; none stays in doubt without a review, several (or one that another
  refund of the same amount still in doubt could own) open `IN_DOUBT_AMBIGUOUS`.
- A credit note's send refused for a buyer outside Peppol goes through the invoice's refusal path; an order gone
  from the shop after the credit note was issued keeps it unsent.
- A refund of an order that is never invoiced (cancelled, outside Peppol, a trigger that never fires, an operator who
  never issues under `manual`) waits the full `refunds.no_invoice_review_days` before its review; a shop with many
  refunds of uninvoiced orders sees one `REFUND_NO_INVOICE` per order and connection (each connection of a shop
  with several consumes every refund: `not_peppol` on the routed one, `routed_elsewhere` on the others until the
  order is pinned). An invoice created after that review gets no credit note by itself, also not from a refund of
  several orders still waiting on another order (a credit note issued by hand is never doubled): credit it in
  efaktura.sk and resolve the review.
- The reason of a waiting refund (`not_peppol`, `routed_elsewhere`, `order_cancelled`) is read from the current
  order, buyer, routing rules and settings, not from those at the capture; only the route pin, stored before an
  invoice is created, is a durable decision. The reason only labels the wait and the review; it never acks a refund.
- The review's age counts from when the kernel parked the delivery in its current wait (a retry in between starts
  it again, as it does the kernel's deadline); a refund run outside the kernel's deliveries never reaches it.
- How `already_paid`, the sign of the amounts and the number of credit notes per invoice behave in efaktura.sk is
  not published (efaktura-api-notes.md).
