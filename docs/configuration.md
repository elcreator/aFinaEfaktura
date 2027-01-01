# Configuration reference

Every option of this package in one place. The detailed behaviour is in the linked pages. Options of the aFina kernel
are not repeated here: see [aFina's configuration reference](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).

## Where options live

| Place | What | Changed by |
|---|---|---|
| Package settings | `cms.settings.aFinaEfaktura`: the defaults in `config/aFinaEfaktura.php`, merged with the site's own file | Editing a file |
| Connection form | The fields of an efaktura.sk connection in aFina's manager (Connections) | Manager, or `afina:connection:create` |
| Connection `overrides` | A setting stored with one connection that overrides package settings for it | Per connection |
| Environment variables | Read by the fake server and by the shell commands you run | Environment |
| EVO | The site URL constant | The CMS |

The package has no manager screen of its own and registers no EVO permission. Its connections, reviews and health
appear in aFina's manager screens, with aFina's permissions.

### Package settings

The defaults live in `config/aFinaEfaktura.php`. Do not edit that file. To change an option, put only the keys you
want to change in `core/custom/config/cms/settings/aFinaEfaktura.php`:

```php
<?php

return [
    'timezone' => 'Europe/Bratislava',
    'http' => ['timeout' => 60],
    'invoice' => ['trigger' => 'on_payment', 'due_days' => 30],
];
```

- Site values win key by key at every depth: setting `http.timeout` keeps `http.reserve`.
- A list or a scalar from the site replaces the default whole. `tax.allowed_rates` and `oauth.scopes` are lists.
- No secret belongs in these settings. The API key, OAuth tokens and webhook secret are credentials of the connection.

### Precedence

1. The connection's `overrides` (per connection, key by key, same merge rule).
2. The site file `core/custom/config/cms/settings/aFinaEfaktura.php`.
3. The package defaults in `config/aFinaEfaktura.php`.

`overrides` is an array stored with the connection. It is not a field of the connection form. Environment variables
never override package settings.

### Restart and cache

- The site file is read when the application boots. After a change, clear the config cache if you use one and restart
  long-running queue workers so they boot again.
- A change of `oauth.scopes` applies at the next Connect: connect again.
- Connection form fields apply at once to new work. Work already queued reads the connection again when it runs.

## Package settings

Type and default are those of `config/aFinaEfaktura.php`. A "fixed" note means the key is in the file but no code
reads it yet, so changing it has no effect.

### General

| Option | Type, default | Meaning |
|---|---|---|
| `enabled` / `AFINAEFAKTURA_ENABLED` | bool, `true` | `false` registers nothing of the package in the kernel (connection kind, consumers, job handlers, webhook, Reviews source, schedules); polling, deadline checks and inbound jobs also stop at run time. Migrations, config and lang stay |
| `timezone` | string, `Europe/Bratislava` | Zone of legal dates: issue, delivery, payment, months of the quota |

### HTTP

See [Connection](connection.md).

| Option | Type, default | Meaning |
|---|---|---|
| `http.timeout` | int seconds, `30` | Request timeout |
| `http.connect_timeout` | int seconds, `10` | Connect timeout |
| `http.reserve` | int, `3` | Requests kept back from efaktura.sk's per-minute window; at or below it the client waits for the reset (up to 10 s) or defers |
| `http.base_url` | string or null, `null` | Fake server only. A live connection refuses it unless `http.allow_custom_base_url` is true |
| `http.allow_custom_base_url` | bool, `false` | Allows `http.base_url` on a live connection |
| `http.app_name` | string, `aFinaEfaktura` | The User-Agent is `<app_name>/<package version>` |
| `http.max_pages` | int, `100` | Pages one list call reads at most |

### OAuth

| Option | Type, default | Meaning |
|---|---|---|
| `oauth.base_url` | string or null, `null` | Fake server only; null follows `http.base_url` |
| `oauth.client_name` | string or null, `null` | Name on efaktura.sk's consent screen; null gives "aFinaEfaktura · <site name>" |
| `oauth.scopes` | list, the six `invoice:*` and `settings:update` scopes | Asked at Connect; `openid` and `offline_access` are always added |

The callback URL and refresh margin of OAuth are aFina's `oauth.*` settings.

### Routing, orders, buyer, lines

See [Routing, buyer, lines and mappings](routing-and-mappings.md).

| Option | Type, default | Meaning |
|---|---|---|
| `routing.rules` | list, `[]` | First matching rule picks the connection of an order. See [Routing](routing-and-mappings.md#routing) |
| `orders.cancelled_statuses` | list, or map of order source to list, `['scommerce' => [9]]` | Shop status codes that mean a cancelled order: it is not invoiced, and the invoice it has goes by `orders.cancel_mode`. A plain list applies to every order source; `[]` means no status. A status added later acts only on orders cancelled after that; a person decides about the others. See [Refunds and cancelled orders](invoicing.md#refunds-and-cancelled-orders) |
| `orders.cancel_mode` | `auto` or `review`, `auto` | `auto` cancels the unpaid invoice of a cancelled order that was never sent through Peppol, credits in full the unpaid one that was sent, and asks a person about any other, also about an order that may have been cancelled before the update to this version (`cancelled_before_update`); `review` (and any other value) always asks |
| `orders.paid_statuses` | list, or map of order source to list, `['scommerce' => [1, 2, 3, 5, 6, 7, 8, 11, 12]]` | Shop payment statuses of money received or on its way: the invoice of such an order is never cancelled or credited automatically |
| `orders.commerce_source` | string or null, `null` | Pins the order source when several are bound |
| `buyers.send_contact` | map, `company` true, `person` false | Whether the buyer's contact data is sent, per buyer kind |
| `buyers.country_map` | map, `[]` | Country name to ISO-2 code, for shops that store only a name |
| `buyers.assume_delivery_slovakia` | bool, `false` | `true`: an order that ships goods but names no delivery country counts as delivered in Slovakia instead of waiting for a person. See [Peppol](invoicing.md#no-delivery-country) and, for who answers for it, [LB-SK-EINV-DUTY](legal-basis.md) |
| `buyers.derive_dic_from_vat` | bool, `false` | Derive the DIČ from the IČ DPH. Off: the two are only compared, a mismatch is a review |
| `items.unit` | string, `ks` | Unit of a line unless an `efaktura.unit` mapping says otherwise |
| `items.discount_line_name` | map by language, `en` Discount | Name of the discount line |
| `items.description_max` | int, `255` | Line names are cut to this length |
| `shipping.line_name` | map by language, `[]` | Name of the shipping line |

### Tax, rounding, currency

See [Tax and the invoice](invoicing.md#tax-and-the-invoice).

| Option | Type, default | Meaning |
|---|---|---|
| `tax.allowed_rates` | list, `0`, `5`, `19`, `23` | VAT rates efaktura.sk accepts |
| `tax.prices_include_tax_default` | bool or null, `null` | Price mode when the order does not say; null refuses (`PRICE_MODE_UNKNOWN`) |
| `tax.treatments` | map, four tokens | What each `efaktura.tax_treatment` token means: `standard`, `reverse_charge`, `exempt` or `oss` |
| `tax.price_mode` | string, `order` | `order` sends prices as stored; `net` sends prices without VAT |
| `rounding.tolerance_minor` | int, `1` | Rounding difference accepted without a line, in minor units |
| `rounding.tolerance_max_minor` | int, `5` | Largest rounding difference added as a line |
| `rounding.line_name` | map by language, `en` Rounding | Name of the rounding line |
| `currency.rate_source` | string, `none` | A non-EUR order needs a rate: `none` refuses, `fixed` reads `currency.fixed` |
| `currency.fixed` | map, `[]` | Currency to exchange rate for `fixed` |

### Invoice and Peppol

See [Issuing, sending and payments](invoicing.md#issuing-sending-and-payments) and
[Peppol eligibility](invoicing.md#peppol-eligibility-and-the-recipient).

| Option | Type, default | Meaning |
|---|---|---|
| `invoice.trigger` | string, `on_payment` | What creates the invoice: payment, or (`on_status`) an order reaching one of `invoice.supply_statuses` |
| `invoice.scope` | string, `peppol_only` | `peppol_only` issues only documents that must go through Peppol; `all` also issues the others, without Peppol. Beside other invoicing services see [One invoicing service per order](invoicing.md#one-invoicing-service-per-order) |
| `invoice.delivery_date` | string, `payment_date` | Which date is the delivery date, for example `payment_date`; refused with `DELIVERY_DATE_UNKNOWN` when that date is not known |
| `invoice.supply_statuses` | list, `[]` | With `on_status`, the shop statuses that issue the invoice |
| `invoice.due_days` | int, `14` | Days from issue to the due date; not used with `on_payment`, where it is 0 |
| `invoice.note` | map by language, `[]` | Note text on the invoice |
| `invoice.dry_run_first` | bool, `false` | Validate the invoice with `dry_run=true` before the create; a refusal issues nothing. It costs one call of the 30 per minute limit |
| `peppol.supplier_sk_vat_payer` | bool or null, `null` | Whether the seller is a Slovak VAT payer, for Peppol eligibility. `true`: registered under § 4, 4b or 4c; `false`: not registered, or only under § 5, so without the e-invoice duty; null: not stated |
| `peppol.excluded_scenarios` | list, `[]` | Peppol scenarios treated as not expected. They also take the order out of the e-invoice duty from 2027, so list only what your accountant confirmed |
| `peppol.block_on_unknown` | bool, `true` | An unknown eligibility is held for a person; false treats it as not expected. No effect from 2027-01-01: it is always held |
| `peppol.alternative_until` | date, `2030-06-30` | The alternative path for a held invoice is offered until this date |
| `peppol.preflight` | bool, `true` | Check the recipient before sending |
| `peppol.lookup_retry_minutes` | int, `60` | Wait before a recipient lookup is repeated |
| `peppol.status_alert_hours` | int, `4` | Hours after acceptance before an unconfirmed send raises `PEPPOL_STATUS_UNKNOWN` |
| `send.cutoff_local` | time, `23:30` | After this local time no new Peppol invoice is created that day |
| `deadlines.issue_days` | int, `15` | Days to issue a held invoice |
| `deadlines.report_days` | int or null, `null` | Days in which efaktura.sk should tell that the report of a Peppol invoice was accepted; null on purpose, as handing the invoice over fulfils the duty. See [Deadlines](invoicing.md#deadlines) |
| `deadlines.alert_days_before` | int, `3` | Days before the issue deadline of a held invoice that raises `ISSUE_DEADLINE_NEAR` |
| `original.max_wait_hours` | int, `24` | How long the package waits for the original document |
| `evidence.fetch` | bool, `true` | Read delivery evidence after SENT and after the delivery ended |
| `evidence.max_wait_hours` | int, `24` | How long a missing evidence answer is read again |

### Refunds

See [Refunds and cancelled orders](invoicing.md#refunds-and-cancelled-orders).

| Option | Type, default | Meaning |
|---|---|---|
| `refunds.mode` | string, `lines` | How a credit note's lines are built |
| `refunds.line_name` | map by language, `en` Refund | Name of the single refund line |
| `refunds.amount_sign` | string, `positive` | Sign of the credit note's prices: `positive` or `negative` |
| `refunds.no_invoice_review_days` | int, `30` | A refund waiting this long for its invoice opens `REFUND_NO_INVOICE` |
| `refunds.blocked_codes` | list, `[]` | efaktura.sk error codes on a credit note that mean the invoice takes no more credit notes through the API: `CREDIT_NOTE_BLOCKED` instead of a retry |

### Polling, webhooks, quota, operations

See [Webhooks and statuses](webhooks-and-review.md#webhooks-and-statuses) and
[Plans, calls and Peppol credits](connection.md#plans-calls-and-peppol-credits).

| Option | Type, default | Meaning |
|---|---|---|
| `poll.minutes` | int, `5` | Interval of reading a sent invoice in its first 2 hours |
| `poll.events_minutes` | int, `60` | Interval of the Peppol event list while a report is awaited |
| `poll.events_from` | date, `2027-01-01` | Local date from which the event list backs up the webhooks |
| `poll.events_continuation` | string or null, `null` | Query parameter that pages after an event id, if efaktura.sk offers one |
| `webhooks.max_age_hours` | int, `72` | A delivery signed longer ago is refused |
| `webhooks.future_seconds` | int, `300` | A delivery signed further ahead is refused |
| `webhooks.trust_signed_at` | bool, `false` | Apply the kernel's shorter replay window to the signed time |
| `webhooks.missing_mode` | string, `live` | Environment of an event without `data.mode` |
| `webhooks.event_identity` | bool, `false` | The provider's event id alone tells two facts apart |
| `quota.monthly` | string or int, `auto` | Monthly call limit; `auto` takes it from the plan |
| `quota.on_exhausted` | string, `defer` | `defer` waits for the next month; `continue` goes on with paid calls |
| `operations.absent_margin_seconds` | int, `120` | Added to `http.timeout`: a request older than that with no answer is treated as absent |
| `operations.idempotency_trust_hours` | int, `24` | Within this time the same key and body are sent again |

### Agent tools (MCP)

| Option | Type, default | Meaning |
|---|---|---|
| `mcp.enabled` | bool, `true` | Offer the package's `efaktura.*` tools to AI agents. The tools exist only while `enabled` is true and eMCP (evolution-cms/emcp) is installed; without eMCP nothing happens |
| `mcp.server` | string or null, `null` | eMCP server the tools are listed on; `null` is the server aFina's own tools are on |

The tools run as the manager eMCP signs in for the agent (the actor `mcp:<id>` is always recorded) and answer with ids,
counts and statuses only: no keys, secrets, raw bodies, names, e-mails or addresses. The review queue needs no tool of
its own: aFina's review tools list and resolve it.

| Tool | Permission | What it does |
|---|---|---|
| `efaktura.status` | `afina_view` | Per connection: status, plan, quota, Peppol readiness, open reviews and deadlines, sent invoices by Peppol send and report state, and the current submission, delivery and response states of the newest 200 sent documents (`documents_sampled` of `documents_total`) |
| `efaktura.invoice.issue` | `afina_manage` | The manual trigger of `efaktura:invoice`: issues and sends the invoice of one order. Needs `confirm=true` |
| `efaktura.poll` | `afina_manage` | Queues the status poll of `efaktura:poll`; `now` defaults to true here |
| `efaktura.peppol.record` | `afina_manage` | `efaktura:peppol:record`: a delivery state or the buyer's answer recorded by hand |

The actions run through the services of the console commands, so they share their idempotency keys. A `reason` is
optional for an action: the tool asks the agent for a real one unless the person said to skip it, and a missing reason
is stored as NULL, never as filler text. Without `afina_manage` an action is refused.

## Connection form fields

Set in aFina's manager under Connections, or with `afina:connection:create --config=name=value`. Secrets are given
with `--secret-env=name=VARIABLE` or `afina:connection:credentials` and are never printed. See
[Connection](connection.md#fields).

| Field | Type | Meaning |
|---|---|---|
| `label` | text | Your name for the connection |
| `auth_mode` | `oauth` (default) or `api_key` | How the package signs in |
| `organization_id` | text, required | The efaktura.sk organisation; filled in by Connect, required with an API key |
| `seller_dic` | text, required | Your DIČ, 10 digits without `SK` |
| `vat_payer` | `yes` or `no`, required | Whether the seller is a VAT payer |
| `plan` | `auto` (default), `pro`, `ultra`, `max`, `partner` or `test` | Call limit and included Peppol sends |
| `api_key` | secret | API key sign-in only |
| `webhook_secret` | secret | Filled in by the webhook installer |

## Environment variables and constants

| Name | Read by | Meaning |
|---|---|---|
| `EFAKTURA_FAKE_STATE` | The fake server (`src/Testing`), development only | Path of its state file; default is a file in the system temp directory |
| `EVO_SITE_URL` | The webhook installer | The site's base URL, used when `--url` is not given |
| `MODX_SITE_URL` | The webhook installer | Same, tried after `EVO_SITE_URL` |

Any other variable, such as the one you pass with `--secret-env`, is named by you and read once when the connection
is created.
