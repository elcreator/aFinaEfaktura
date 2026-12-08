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

Documentation lives in [docs/](docs/).
