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
is built. `items.send_ean` has no effect yet, because aFina's order lines carry no EAN.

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

## Review queue

When a person has to decide (the buyer's DIČ and IČ DPH disagree, the month's calls are used up), the package opens
an item in its review queue. There is one open item per connection, problem and order; the same problem again raises
its count. An item holds only listed keys with ids, codes, counts and field names, never the buyer's data or free
text. It is closed as resolved or dismissed, with
who closed it and why. Closing an item wakes the deliveries parked on it. The manager page and agent tools for the queue come later.

Documentation lives in [docs/](docs/).
