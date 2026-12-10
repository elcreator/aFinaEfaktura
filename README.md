# aFinaEfaktura

efaktura.sk e-invoicing for Evolution CMS shops, built on the aFina integration kernel: an invoice in efaktura.sk
for each paid order that must go through Peppol (Slovak B2B and B2G), sent through efaktura.sk's Peppol access point
and recorded as a legal document in aFina. The package talks to the shop only through aFina.

> **Status: early development.** The package skeleton, the efaktura.sk HTTP client, the connection (OAuth and API
> key, organisation, Peppol state, health check, quotas) and a fake efaktura.sk for tests exist. No invoices are
> issued yet. Nothing here is ready for production use yet.

Requires aFina 0.1.7 or newer (OAuth connect, K47). On an older aFina the package registers nothing and says so in
the log.

## Connection

An efaktura.sk connection is an aFina connection of the provider `efaktura` (type `invoicing`, environments `live`
and `test`). It appears in aFina > Connections, in `afina:connection:*` commands and in aFina's agent tools.

### Connect with eFaktúra (recommended)

1. Create the connection with **Sign-in** `oauth` on `live`, the seller DIČ and VAT payer. Leave the organisation
   empty. The connection is `pending_auth`.
2. Press **Connect** on its card. efaktura.sk asks you to sign in, to approve the permissions and to choose your
   company. efaktura.sk sends you an e-mail about each new connection.
3. Back in the shop, aFina stores the authorization and tests the connection. The test reads the company you chose
   (the token's `org_id`), and binds it as the connection's organisation only when its DIČ is the seller DIČ of the
   connection; otherwise nothing is bound and you can connect again with the right company. The connection is then
   `active`, or `degraded` with the reason.

aFina registers the shop as an OAuth client on the first Connect and refreshes the access token (1 hour) by itself.
One connection serves one company: if you choose several, the first one is used. To change the company, create a
new connection. A Connect approved later for another company leaves the connection in `error` (`ORG_CHANGED`) and
nothing is sent until you connect it again with its own company.

Connect is offered on `live` only. Whether efaktura.sk's Free plan allows OAuth access is not confirmed; the Free plan
has no live API for keys.

To revoke access, remove the connection in efaktura.sk (Settings → Integrations). The aFina connection then moves to
`needs_reauth` on its next request. Disconnecting in aFina forgets the tokens only (efaktura.sk documents no
revocation endpoint).

For local test sites whose callback URL must not be `localhost`, use a wildcard DNS name such as
`shop.127.0.0.1.nip.io`.

### API key (fallback, and the sandbox)

With **Sign-in** `api_key`, store a key of your company and its organisation id:

- live: efaktura.sk app → Nastavenia → API kľúče (plan Pro or higher). A live key issues real invoices.
- test: the free sandbox key (`efk_pk_test_…`) from the developer portal.

The key needs the scopes `invoice:read`, `invoice:create`, `invoice:update`, `invoice:send` and `invoice:download`
(scopes of a key cannot be changed later). A key of the other environment is refused before any request is sent.
`php artisan efaktura:organizations <connection>` lists the organisations a key can use, with their DIČ and Peppol
state.

```
EFAKTURA_KEY=efk_pk_test_… php artisan afina:connection:create efaktura --environment=test --account=<organisation id> \
    --config="label=Demo shop" --config=auth_mode=api_key --config=organization_id=<organisation id> \
    --config=seller_dic=2099000100 --config=vat_payer=yes --secret-env=api_key=EFAKTURA_KEY
```

A key can also be set later with `afina:connection:credentials <connection id> --stdin` (a line `api_key=…`).

The same connection can be declared in `cms.settings.aFina.connections` with `credentials_env` and applied with
`afina:connections:sync`. The organisation bound by Connect and the stored organisation snapshot survive a sync.

### Fields

| Field | Meaning |
|---|---|
| `label` | Your name for the connection |
| `auth_mode` | `oauth` (default) or `api_key` |
| `organization_id` | The efaktura.sk organisation. Filled in by Connect; required with an API key |
| `seller_dic` | Your DIČ, 10 digits without `SK` (the IČ DPH is refused with a hint). Must match the organisation |
| `vat_payer` | `yes` or `no` |
| `plan` | `auto` (default), `pro`, `ultra`, `max`, `partner` or `test`: the call limit and Peppol sends included |
| `api_key` | Secret, API key sign-in only |
| `webhook_secret` | Secret, filled in by the webhook installer (a later version) |

The account key of a connection is fixed when it is created. Use the organisation id for an API key connection; for
an OAuth connection any name (the organisation is not known until Connect).

### Health check

Test connection (and `php artisan efaktura:doctor`) runs these read-only steps:

1. credentials: an API key, or an authorization from Connect (`pending_auth` otherwise);
2. API key only: the key's prefix fits the environment (`error: KEY_ENVIRONMENT_MISMATCH`, nothing sent);
3. the organisation list: a refused key or authorization is `needs_reauth`; an organisation the credentials cannot
   use is `error`, with a pointer to `efaktura:organizations`;
4. the organisation: its DIČ against `seller_dic` (`error: seller_mismatch`, or `degraded: seller_unverified` when
   efaktura.sk does not show it) and its Peppol state (`peppol_inactive`, `peppol_pending`, `peppol_send_only`);
5. webhooks: none registered is `degraded: no_webhooks`;
6. the month's calls (`quota_low` from 75 %, `quota_exhausted`), Peppol sends over the plan (`sends_over_plan`) and
   refusals seen in the last day (`insufficient_credit`, `org_read_only`, `peppol_inactive`).

At run time a refused key or authorization moves the connection to `needs_reauth`; a read-only organisation, missing
Peppol credit or an inactive Peppol account move it to `degraded`. Nothing but the check's own reads is sent while the
connection is not `active` or `degraded`; only those reads also pass a used-up month or a throttle.

Peppol is activated on the Financial Administration portal by choosing efaktura.sk as your provider; the package
does not enrol organisations.

### Why a package connection source

The package registers its own aFina `ConnectionSource` rather than a connector manifest: only a source gets
`pending_auth`, validation before anything is stored, fields bound after Connect and the kernel's OAuth connect. The
price is that aFina's manager does not validate mapping values for it; the package checks them when it uses them.

## Plans, calls and Peppol credits

Read on efaktura.sk/cennik on 2026-12-08; check the current terms there.

| Plan | API calls a month | Requests a minute | Peppol sends a month included from 2027 |
|---|---|---|---|
| Pro | 1 000 | 40 | 80 |
| Ultra | 4 000 | 80 | 200 |
| Max | 12 000 | 200 | 500 |
| Partner | no monthly quota | 100 | — |
| Sandbox (test) | no monthly quota | 100 | — |

- Sending through Peppol is free on every plan until 2026-12-31. From 2027 sends above the plan cost credits.
- An OAuth connection counts as one API key, whatever the number of companies.
- The package counts calls per connection and month (Bratislava time). From 75 % the check is `degraded`. When the
  month is used up, or efaktura.sk answers `API_LIMIT_EXCEEDED`, requests wait until the 1st of the next month at
  00:05 and a review item is opened; set `quota.on_exhausted = continue` only if you allowed paid calls in
  efaktura.sk. After `API_LIMIT_EXCEEDED` the month counts as used up until it ends, even if you raise the plan;
  `continue` resumes earlier.
- Since 2026-12-01 efaktura.sk splits the quota between the active companies of an account. The package cannot see
  that: set `quota.monthly` to your share by hand.
- `efaktura:doctor` shows the calls used, the limit, about how many orders the month still holds, and the Peppol
  sends against the plan.

## Routing

Each order goes to at most one efaktura.sk connection of its environment (live orders to live connections, test
orders to test connections). Without rules, the only connection takes it. With several connections, set
`routing.rules`; the first matching rule wins:

```php
'routing' => ['rules' => [
    ['match' => ['currency' => 'EUR', 'country' => ['SK', 'CZ']], 'connection' => 'org:<organisation id>'],
    ['match' => ['domain' => 'b2b.example.test'], 'connection' => 'id:<connection id>'],
]],
```

- `match` takes `currency`, `lang`, `domain` and `country` (the billing country), case-insensitive, one value or a
  list. A field the order lacks does not match.
- `connection` names a connection as `id:<connection id>`, `org:<organisation id>`, `key:<account key>` or
  `config:<config key>`. A plain name without a prefix is looked up as all four; if it fits more than one
  connection, routing stops (`ROUTING_RULES_INVALID`) and the message names the connections.
- If the matching rule's connection is not usable (not connected, paused, failing), the order waits. It never falls
  through to the next rule, because that rule may invoice from another company.
- Without a matching rule, the one connection no rule names takes the order. If there is none, the order waits. If
  there are several, the order is refused with `ROUTING_AMBIGUOUS`.
- A malformed rule stops all routing (`ROUTING_RULES_INVALID`) until it is fixed.
- Once the first document of an order is issued, its connection is fixed for good.

## Buyer

efaktura.sk takes the buyer inside each invoice. The package keeps no contact book there; it sends the buyer as the
order stored them:

| `customer` field | From the order |
|---|---|
| `name` | the company (customer, else billing address), else the person's name |
| `ico` | IČO (company id), only as 8 digits |
| `dic` | DIČ (tax id) without a country prefix |
| `ic_dph` | IČ DPH (VAT id) |
| `address` | billing address: `street` (lines 1 and 2), `city`, `postalCode`, `country` (ISO code, or `buyers.country_map`) |
| `email`, `phone` | only when `buyers.send_contact` allows it (on for companies, off for private persons), and only valid ones (phone in E.164) |

- The three ids stay apart. The IČO never stands in for the DIČ: Peppol finds the buyer by the DIČ.
- DIČ and IČ DPH are checked and sent without spaces, dots and dashes, in upper case (`sk 2099.000.001` goes as
  `SK2099000001`).
- A tax id typed with an `SK` prefix is an IČ DPH, not a DIČ. It is sent as `ic_dph` if the order has no VAT id.
- If the DIČ differs from the digits of a Slovak IČ DPH, or the tax id field holds another VAT id than the VAT id field, the
  order stops and a review item `BUYER_IDS_MISMATCH` is opened.
- The DIČ is never taken from the IČ DPH unless you set `buyers.derive_dic_from_vat = true`.
- An IČO that is not 8 digits is left out.
- An order without a buyer name is refused (`BUYER_NAME_MISSING`). So is a country name that `buyers.country_map`
  does not know (`COUNTRY_UNKNOWN`).

## Lines

Each line carries its name (cut to `items.description_max`, 255 by default) and its quantity. Its unit comes from the
`efaktura.unit` mapping of its SKU, then `*`, then `items.unit` (`ks`). Prices and VAT rates are set when the invoice
is built (see "Tax and the invoice"). `items.send_ean` has no effect yet, because aFina's order lines carry no EAN.

## Mappings

Mappings are kept per connection in aFina (its manager, or the agent tools `afina.mappings` and `afina.mapping.save`):

| Domain | Keys | Value |
|---|---|---|
| `efaktura.vat_rate` | `rate:<percent>`, `code:<tax code>`, `shipping`, `*` | `{"vat_rate": "23"}`, one of `tax.allowed_rates` |
| `efaktura.tax_treatment` | `country:<ISO>`, `*` | `{"tax_treatment": "…", "exemption_reason": "…"}` |
| `efaktura.payment_method` | the shop's method code, `kind:<kind>`, `*` | `{"payment_method": "…"}` |
| `efaktura.language` | `<lang>` in lower case with `-` (`sk`, `en-us`), `*` | `{"language": "sk"}` |
| `efaktura.unit` | `sku:<sku>`, `*` | `{"unit": "ks"}` |

efaktura.sk does not publish the values of `tax_treatment` and `payment_method`, nor its list of languages. The
package checks only their form (see [docs/efaktura-api-notes.md](docs/efaktura-api-notes.md)). Without a mapping
nothing is sent and the organisation's default applies. A mapping of the order source wins over the connection-wide
one; the most specific key wins over `*`.

aFina's manager does not check mapping values of this package yet. The package checks each value when it uses it,
and a broken one stops the order with `MAPPING_INVALID`. To find broken mappings first, and to copy mappings between
connections:

```
php artisan efaktura:mappings:check <connection>
php artisan efaktura:mappings:export <connection> [--domain=efaktura.vat_rate] > mappings.json
php artisan efaktura:mappings:import <connection> mappings.json [--dry-run]
```

An order in `en_US` uses `en-us`, then `en`, then `*`. Keys written another way (`en_US`, `sk-SK`, `rate:20.0`) are
refused with the form to use. The import checks the whole file first and writes nothing if one row is wrong, a
malformed `source` included; a row whose `source` is absent, `null` or empty is connection-wide. aFina cannot list a site's order sources, so a well-formed source is not checked against
them: the import warns about each source no mapping of the connection uses yet. Check it is the source your shop
sends, or those mappings never apply. It leaves mappings managed by config alone and reports them.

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

The buyer's participant is the DIČ under scheme `0245` on live and `9915` on test, never the IČO or the IČ DPH.
`Peppol\RecipientLookup` asks efaktura.sk whether it is registered. The answer is `found`, `not_registered`, or
`unknown` when the directory is unavailable or efaktura.sk fails. Refused credentials, limits and quota fail as
they are. A decided answer is kept for 24 hours in the site cache, under a hash of the participant and without the
DIČ; `unknown` is never kept, and a check asked for again drops the kept answer first. While the lookup is unavailable the delivery waits five minutes at a time. Once
`peppol.lookup_retry_minutes` have passed since that delivery's first failed lookup, a person decides
(`PEPPOL_LOOKUP_UNAVAILABLE`). The caller keeps that time (`LookupDeferred::$firstTriedAt`); the cache never
decides it, and each order has its own window. Nothing is issued blind.

## Issuing, sending and payments

By default (`invoice.trigger = on_payment`) an order is invoiced once it is paid in full, and only when Peppol is
expected (`invoice.scope = peppol_only`; `all` issues the other invoices too, with their PDF as the original). For
each order:

1. The buyer's participant is looked up. A buyer outside Peppol holds the invoice: nothing is issued, a review
   item (`PEPPOL_NO_RECIPIENT`) is opened with the due date and the operator's actions, and an `issue_by` deadline
   row (`deadlines.issue_days` after the supply) is kept. See [A buyer outside Peppol](#a-buyer-outside-peppol).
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
   capture.

`efaktura:invoice {order} --reason="…"` issues the invoice of one order by hand (the `manual` trigger). With
`invoice.trigger = on_status`, an order reaching one of `invoice.supply_statuses` is invoiced.

### A buyer outside Peppol

A held invoice waits for the operator, who answers its review with
`php artisan efaktura:hold {review} {action} --reason="…" [--actor=manager:7]`. Every action needs a reason and is
recorded with who took it (`manager:<id>`, `mcp:<id>` or `console:<id>`):

- `recheck` asks efaktura.sk afresh, past the cached answer. A buyer found now resolves the review, and the parked
  delivery issues and sends the invoice. Otherwise the review stays open.
- `send_anyway` issues the invoice and tries the Peppol send once. A refusal is recorded (`delivery: failed`) and
  opens the issued-stage review; the send is never repeated (the refusal is kept on the order reference, whatever
  delivery state K44 holds). The tax authority counts such a refused send as the
  sending duty met (guidance, LB-SK-EINV-SENDFAIL), but it is no delivery to the buyer.
- `alternative --channel=email|post|portal|in_person|other --basis=written|email|contract|terms|implied|other
  --consent-on=YYYY-MM-DD` records that the buyer agreed to receive the e-invoice another way
  ([legal basis](docs/legal-basis.md), LB-SK-EINV-CONSENT). The invoice is issued in the same structured format with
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
  a reported state. A rejected report is `REPORT_REJECTED`, raised by the inbound job.
- `status_by` of every Peppol send: `PEPPOL_STATUS_UNKNOWN` when efaktura.sk neither confirmed nor refused it within
  `peppol.status_alert_hours` (4). The poll's 14-day review stays as it was.

A row whose K44 document is gone is voided. The aFina kernel's deadline watcher keeps watching the K44 deadlines
themselves.

On its first run after the upgrade, the watch writes the rows of invoices already in flight, once per connection:
`status_by` for each accepted send efaktura.sk has not settled yet, also one the poller has not found yet (from
its send time), and, with `deadlines.report_days`, `report_by` for each issued document not yet reported (from its
issue date). Rows already there stay; when `deadlines.report_days` changes, an open `report_by` moves to its issue
date plus the new days (a closed row keeps its day; unsetting the setting leaves open rows as they are). Held orders already have their `issue_by` row from the hold. An interrupted
pass runs again on the next run.

### Recording a state by hand

`php artisan efaktura:peppol:record {document} {dimension} {status} --reason="…" [--at=…] [--actor=…]` records what
the operator learned elsewhere: `delivery` as `delivered` or `failed`, or the buyer's answer (`response`) as
`accepted` or `rejected`. Submission and report states come only from efaktura.sk. The record carries the source
`operator` and the actor; a time in the future is refused, and one older than the state K44 holds stays in the
history only (`stale`).

## Webhooks and statuses

What happens to a sent invoice reaches aFina two ways, and either is enough:

- **Webhooks.** `php artisan efaktura:webhooks:install {connection} [--url=https://shop.example]` creates the
  connection's endpoint at efaktura.sk (https only, the sandbox's marked as a test endpoint). efaktura.sk shows the
  signing secret once, in its answer: the package stores it with the connection at once and never prints it. Endpoints
  of the same URL whose secret the site does not hold are removed. OAuth connections need the scope
  `settings:update`, so connect again after updating. `efaktura:webhooks:rotate {connection}` replaces the secret by
  replacing the endpoint, in phases stored with the connection (`creating`, `created_next`, `promoted`, `old_deleted`,
  `done`): both secrets are accepted until the rotation is done. A rotation that stopped goes on from its phase when
  run again, or on install, and never creates a second new endpoint. Install replaces an endpoint for another URL the
  same way. The secret and the endpoint it belongs to are stored in one write. Install, rotation and cleanup of a
  connection run one at a time (a lease of 10 minutes, taken over once expired); a second run is refused with "webhook
  change in progress" and changes nothing. Install also removes other endpoints of its URL; one it cannot remove yet
  is reported and retried by the next install, rotation or poll (hourly).
  Deliveries come to aFina's route `afina/webhooks/{publicId}` (listed for the edge bypass). The package checks the
  HMAC-SHA256 signature over `t.body` against the current and the next secret, its age (`webhooks.max_age_hours`, 72,
  because efaktura.sk may not sign a retry again; `webhooks.future_seconds`), and in the body the organisation
  (`data.orgId`) and the environment (`data.mode`: `test`, anything else live). A refused delivery fires
  `aFinaEfaktura.WebhookRejected` with the reason and the request's IP, never the body or the secret.
- **Polling.** Every sent invoice is read by its age: every `poll.minutes` for 2 hours, then hourly up to 48 hours,
  then daily. After 14 days without `SENT` or `ERROR` a review (`PEPPOL_STATUS_UNKNOWN`) is opened and the invoice is
  read no more. `efaktura:poll` runs every minute from the CMS scheduler and queues the job `efaktura.poll` only when
  something is due; `--now` polls at once. From `poll.events_from` (2027-01-01, see [legal basis](docs/legal-basis.md))
  the Peppol event list also backs up the tax authority's report webhooks. It is read every `poll.events_minutes` while
  an invoice waits for its report, else daily; a send or a `SENT` brings a later read forward. The first read looks a
  day back from its first attempt, and keeps that start through failures. Its cursor is the last event read (time,
  id): a truncated page goes on from there, a complete one starts 15 minutes back. A page of more than 1,000 events within one second can be paged only
  with `poll.events_continuation` (the query parameter that pages after an event id, if efaktura.sk offers one);
  without it the review `PEPPOL_EVENTS_STUCK` is opened once and the cursor stays. After an upgrade, the poll also
  finds invoices sent before the watch existed: the package's create intents whose K44 submission is still pending.
  They are watched from the time K44 recorded that pending state, which is the send, never the invoice's creation.
  Without that time they are watched from the discovery, with a fresh 14 days.

The job `efaktura.inbound` brings what came in into the K44 document, under the invoice's lock and in the order of
efaktura.sk's own times, so late, repeated or reordered events change nothing twice:

- `SENT` → `submission: accepted` with the archived UBL as the original (also after the original job gave up);
  `ERROR` → `submission: failed` and `PEPPOL_SEND_FAILED`, or a buyer outside Peppol;
- `peppol.document.delivered` → `delivery: delivered` with the Peppol message and transaction ids. Only a webhook
  tells this, and only with the access point's message id; a delivery under another message id than the one kept
  opens `DOCUMENT_CHANGED_AFTER_ISSUE`. A failed delivery → `delivery: failed` and `PEPPOL_DELIVERY_FAILED`;
- the report to the tax authority → `reporting: pending | reported | rejected | failed`; a rejection opens
  `REPORT_REJECTED`;
- the delivery evidence (`evidence.fetch`) is kept with the document after `SENT` and after the delivery ended, as
  K44 holds them once the facts were applied (a stale or conflicting delivery ends nothing); a
  missing one is read again with backoff (5 minutes doubling, at most 6 hours) for `evidence.max_wait_hours` (24),
  then recorded as given up.

The facts applied, the K44 changes and the reviews they open commit together: a review that cannot be stored leaves
the facts to the job's retry. A fact older than the state K44 holds in its dimension (a failure reported before a
delivery already recorded) changes nothing, opens no review and adds no recipient check; it is kept as `stale`. A
failed delivery and the recipient check carry efaktura.sk's time, not the time they were applied.

A participant event (activation failed, reception held by another provider, deactivated) sets the connection's
health (`participant_failed`, `peppol_send_only`, `peppol_inactive`) and runs the connection check again.

## Refunds and cancelled orders

Every connection consumes `refunds.v1` (`PaymentRefunded`) and `orders.v1` (`OrderUpdated`), whatever its trigger.

A refund becomes a credit note (`type=credit_note`, `original_invoice_id`) on the invoice of each order it returns
money of:

- The invoice is found by the order's reference, never by reading the order (a refunded order is usually
  cancelled). Without an invoice the refund waits on the order (`AWAITING_INVOICE`; a refund delivered before its
  capture is credited once the invoice is recorded). Only an order that can never be invoiced here is
  `{skipped: no_invoice, reason}`: of another environment (`other_environment`) or pinned to another connection
  (`other_connection`). A cancelled, deleted or vanished order (`order_not_found`), a buyer outside Peppol under
  `invoice.scope = peppol_only` or routing to another connection by the current rules (`routed_elsewhere`) may
  still change, and an invoice worker that read the order before it changed may still create its invoice, so these
  wait too (the reason is named in the park). A refund parked longer than `refunds.no_invoice_review_days` (30; never
  later than a day before the kernel's `delivery.park.max_days` for the refunds consumer) ends with the review
  `REFUND_NO_INVOICE` (details: the order, the reason, the amount) instead of `PARKED_EXPIRED`. An invoice cancelled
  in efaktura.sk is skipped.
- One credit note per refund: a refund is keyed by its fact id, so a redelivery issues nothing more, and two refunds
  of the same amount on the same day issue two. Partial refunds add up; the one that would credit more than the
  invoice opens `REFUND_EXCEEDS_INVOICE` and issues nothing. A refund in another currency opens
  `REFUND_CURRENCY_MISMATCH`.
- The credit note has one line, `refunds.line_name` in the invoice's language, of the refunded amount at the
  invoice's VAT rate, tax treatment and price mode (for net prices, the net whose VAT gives the refund exactly), and
  the invoice's buyer, currency, language and order number. Its `delivery_date` is the invoice's supply date
  (LB-SK-VAT-CREDIT). The sign of its prices follows `refunds.amount_sign`.
- The request is frozen when the refund is accepted and sent again unchanged with the same `Idempotency-Key` while
  efaktura.sk keeps it; after that the invoice's credit notes are read. A refusal releases the amount, and the next
  delivery tries again.
- It is recorded in K44 as `credit_note`, in the invoice's format, linked to the order, `corrects` the invoice's
  document and `refund` the payment, with absolute totals. A total that differs from the refund opens
  `REFUND_TOTAL_MISMATCH`. The invoice itself is never cancelled.
- When the invoice went through Peppol, the credit note goes too (a send of its own, one credit from 2027), after
  the same send window as invoices; otherwise it is only issued, like the invoice.

A cancelled or deleted order (`orders.cancelled_statuses`) that has an invoice follows spec §13.3; the package
never cancels or credits on its own here (owner decision 8):

| The order's invoice | What happens |
|---|---|
| none | nothing |
| cancelled in efaktura.sk already | nothing |
| paid or partially paid | nothing: the refund decides |
| not paid, not sent | review `CANCEL_UNSENT_INVOICE`: a person may cancel it in efaktura.sk (storno) |
| not paid, sent through Peppol | review `CANCEL_SENT_INVOICE`: a credit note is needed |

Each review is raised once per invoice; a later update of the order does not raise it again.

### Known limits

- The refund's order lines are not used yet: aFina sends none (KR-50), and efaktura.sk's invoice items do not carry
  the order line they came from. An invoice of several VAT rates or treatments therefore opens `REFUND_MIXED_RATES`,
  with or without lines in the refund.
- The operator's storno (`invoice.cancel`, `PATCH …/status`) is not offered by a command yet; cancel in efaktura.sk
  and resolve the review.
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
  not published (docs/efaktura-api-notes.md).

## Review queue

When a person has to decide (the buyer's DIČ and IČ DPH disagree, the month's calls are used up), the package opens
an item in its review queue. There is one open item per connection, problem and order; the same problem again raises
its count. An item holds only listed keys with ids, codes, counts and field names, never the buyer's data or free
text. It is closed as resolved or dismissed, with
who closed it and why. Closing an item wakes the deliveries parked on it. The manager page and agent tools for the queue come later.

Documentation lives in [docs/](docs/).
