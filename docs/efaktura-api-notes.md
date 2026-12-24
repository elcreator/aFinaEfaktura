# efaktura.sk API notes

This page lists what the package and its fake (`src/Testing/FakeEfaktura.php`, `src/Testing/FakeApi.php`) assume
about the efaktura.sk agent API, `https://api.efaktura.sk/v1/agent`. Sources were read on 2026-12-08:

- the public developer docs, https://developers.efaktura.sk/sk/docs (invoices, organisations, Peppol, webhooks,
  errors, limits);
- the sandbox terms, https://developers.efaktura.sk/en/sandbox-terms (version 2026-11-16-v4);
- the partner portal and the docs the owner provided (enroll, `organizations/{id}`, OAuth, webhooks);
- read-only calls against the sandbox with a partner sandbox key.

Each fact is marked one of two ways:

- **V** (verified): read on one of those pages, or seen in the sandbox.
- **U** (unverified): assumed, conflicting, or impossible to check without an organisation.

Every U behaviour the fake models is either a named switch or listed below, so it can be corrected in one place. Re-check
this page against a sandbox organisation before a release.

## Verified in the sandbox (read-only, 2026-12-08)

| Fact | Status |
|---|---|
| `GET /v1/agent/organizations` needs only `X-API-Key` and answers `{"data": [...]}`. A partner sandbox key with no organisations gets `{"data": []}` | V |
| `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset` (Unix seconds) are sent on 200 and 403, not on 401. `X-RateLimit-Limit` is 100 for a partner key | V |
| `X-Request-Id` is sent on every answer. Error bodies carry the same id as `error.request_id` | V |
| A missing key gives 401 `{"error": {"code": "UNAUTHORIZED", "message": "Chýba hlavička X-API-Key.", "request_id": ...}}`. A wrong key gives 401 `UNAUTHORIZED` with a text pointing to the developer portal | V |
| An organisation endpoint without `X-Organization-Id` gives 403 `FORBIDDEN` "X-Organization-Id header is required for this endpoint" | V |
| Error texts mix Slovak and English | V |
| Everything that needs an organisation: list filters, `limit`/`offset` paging, `X-Efaktura-Ubl-Source`, recipient lookup, `organizations/{id}`, enroll, create and send | U (the sandbox key has no organisation, and creating one was not allowed for this check) |

The client was also run against the sandbox through the opt-in suite (see "Live tests" below): it lists the
organisations and classifies the refused key as `ACCESS_REFUSED` with the request id. The connection check of EF02
ran against the sandbox the same way (read-only): the key still lists no organisation, so the check stops at
`error: organization_missing`, and the organisation detail and webhook list could not be seen.

## Switches of the fake

Set them with `FakeEfaktura::switch($name, $value)` or `POST /__fake/switches {"name": value}`.

| Switch | Default | Unverified fact | Effect |
|---|---|---|---|
| `idempotency_ttl_hours` | 24 | How long efaktura.sk keeps an `Idempotency-Key` (the docs give no time) | The same key and body replay the stored answer for that many hours. A different body gets 409 `CONFLICT`. `null` keeps the key forever |
| `list_filter_order_number` | off | Whether `GET /invoices?order_number=` filters | Off: the parameter is ignored and the full list comes back. On: the list is filtered |
| `data_envelope` | on | Whether single invoice answers and lists are wrapped in `{"data": ...}` (the organisation list is, V) | Off: the fake answers bare objects and arrays. The client unwraps either way |
| `organization_fields` | `full` | Which fields `organizations` and `organizations/{id}` carry (only `id` and `name` are certain) | `none`: id and name. `basic`: plus `ico` and `dic`. `full`: plus `ic_dph`, `country` and `plan`. The check reads each field only if present; without a DIČ it is `degraded: seller_unverified`, without a plan `auto` assumes Pro |
| `peppol_status_field` | on | Whether `organizations/{id}` carries `peppol_status` (from the owner's docs) | Off: no Peppol state, the check shows `unknown` and adds no code |
| `webhooks_list` | on | Whether `GET /v1/agent/webhooks` lists the organisation's endpoints | Off: 404. The check then treats the webhook state as unknown, not as a fault |
| `customer_address_strict` | on | Which keys `customer` and `customer.address` take. A.6 names `name`, `ico`, `dic`, `ic_dph`, `address`, `email` and `phone`; the address keys `street`, `city`, `postalCode` and `country` are assumed | On: any other key of `customer` (except `made_up_details`) or of the address, or a country that is no ISO-2 code, gets 400 `VALIDATION_ERROR` naming the field. Off: anything is accepted |
| `item_description_max` | 255 | The longest line description efaktura.sk takes (not published) | Longer gets 400 on `items[i].description`. `null`: no limit. The package cuts names to `items.description_max` |
| `payment_method_values` | `null` | The values of `payment_method` (not published) | A comma-separated list: any other value gets 400 on `payment_method`. `null`: any non-empty value |
| `language_values` | `null` | The document languages efaktura.sk takes (not published) | As above, on `language` |
| `tax_treatment_values` | `null` | The values of `items[].tax_treatment` (not published) | As above, on `items[i].tax_treatment` |
| `vat_rounding` | `line` | Whether efaktura.sk rounds VAT per item or per rate summary (A.6 names the fields only) | `line`: round(item × rate) per item, as the package predicts. `document`: per rate. Totals are exact integers in cents either way |
| `negative_lines` | on | Whether an item may have a negative price (discounts, rounding) | Off: 400 on `items[i].unit_price` (or `unit_price_gross`) |
| `credit_note_sign` | `positive` | The sign of a credit note's prices (A.11 names `type=credit_note` and `original_invoice_id` only) | `negative`: 400 on a positive price; `positive`: 400 on a negative one; a document whose total has the right sign may hold lines of the other (the discounts of an invoice credited in full), which is assumed. The package sends what `refunds.amount_sign` says (default `positive`) |
| `prices_include_vat_supported` | on | Whether every organisation takes prices with VAT | Off: `prices_include_vat: true` gets 400 `PRICES_INCLUDE_VAT_UNSUPPORTED`, which the package refuses permanently with the remedy `tax.price_mode = net` |
| `exemption_reason_required` | on | Whether a 0 % item with an exempt or reverse charge `tax_treatment` needs the document's `exemption_reason` | On: 400 on `exemption_reason` without it, for the tokens of `exemption_reason_treatments`. Off: accepted |
| `exemption_reason_treatments` | `exempt,reverse_charge` | Which `tax_treatment` tokens need a reason (the tokens are not published; these are the package's defaults in `tax.treatments`) | A comma-separated list. Any other token at 0 %, such as `standard`, needs none |
| `recipient_scope` | `null` | The scope `GET /peppol/recipient` needs (not published) | A scope name: a key without it gets 403 `FORBIDDEN` "does not have scope". `null`: no scope asked |
| `peppol_settle_seconds` | 0 | How long a queued send takes to reach `SENT` (A.15) | A send stays `QUEUED` for that many seconds of the fake's clock, then becomes `SENT` (or `ERROR` with the message set by `peppolError()`) on the next read |
| `peppol_inactive_status` | 422 | The HTTP status of "Peppol účet nie je aktívny" on a send (spec question V-8) | The status the send answers for an organisation whose Peppol state is not `enrolled` or `send_only` |
| `peppol_network_status` | 422 | The HTTP status of "registrovaná v inej Peppol sieti" | The status the send answers when the organisation's Peppol network is not the key's |
| `receiver_not_registered_on` | `send` | When efaktura.sk tells that the buyer is not in Peppol (A.19) | `send`: 422 `RECEIVER_NOT_REGISTERED` from the send. `status`: the send is queued and its status becomes `ERROR` with a `RECEIVER_NOT_REGISTERED: …` message |
| `payment_date_field` | `payment_date` | The date field of `POST /invoices/{id}/payments` (A.36) | The body must carry `amount` and this field, else 422 `VALIDATION_ERROR` |
| `payment_idempotency` | off | Whether the payment endpoint honours `Idempotency-Key` (A.36) | On: the same key and body replay the stored answer. Off: every call records a payment. The package recovers either way by reading the invoice's payments |
| `invoice_payments_listed` | on | Whether `GET /invoices/{id}` lists `payments` (A.36) | Off: no `payments` key. A payment whose answer was lost then becomes a review (`IN_DOUBT_AMBIGUOUS`) instead of a guess |
| `webhook_resign_retries` | off | Whether efaktura.sk signs a retried delivery again at its own time (A.22) | Off: `redeliver()` keeps the first signature, which is why the package accepts signatures up to `webhooks.max_age_hours` old. On: signed anew |
| `webhook_live_mode` | `live` | What `data.mode` of a live event says (A.51 describes only `test`) | The value sent; `null` leaves `mode` out (the package then takes `webhooks.missing_mode`) |
| `webhook_test_flag_required` | on | Whether sandbox events go only to endpoints created with `test: true` (A.51; the field name is assumed) | On: sandbox events skip unflagged endpoints and live events skip flagged ones. Off: every subscribed endpoint gets them |
| `fs_report_event_style` | `partner` | How report webhooks are named (A.45 and A.17 differ) | `partner`: `peppol.document.fs_report_<status>`. `events`: `fs_report.<status>`. The package reads both |
| `fs_report_outcome` | `accepted` | What the clock-driven report says | `accepted`, `rejected` or `failed` |
| `events_invoice_field` | `invoice_id` | The invoice id's field in `GET /peppol/events` (A.17) | The key used in each event; the package reads `invoice_id` and `invoiceId` |
| `evidence_available` | on | Whether `GET /peppol/sent/{id}/evidence` serves evidence after `SENT` (A.16) | Off: 404, and the package keeps no evidence file |
| `peppol_deliver_seconds` | 60 | How long after `SENT` the buyer's access point confirms (A.15) | `tick()` then emits `peppol.document.delivered` with an AS4 message id |
| `fs_report_seconds` | 3600 | How long after `SENT` the tax authority's report comes (A.45) | `tick()` then emits the report webhook and adds the event to the event list |
| `unsent_ubl_download` | `preview` | Whether `GET /invoices/{id}/xml` serves the UBL of an invoice never sent through Peppol (the alternative channel) | `preview`: the UBL as built, marked `X-Efaktura-Ubl-Source: preview`. `none`: 404, and the original job of such an invoice gives up (`ORIGINAL_MISSING`) |
| `events_continuation` | null | Whether `GET /peppol/events` pages within one second after an event id (A.17 names none) | A parameter name such as `after_id`: events of the `from` second up to that id are left out. Null: paging by time only, and a second of more than `limit` events cannot be passed |

## Assumptions without a switch

| Topic | What the fake does | Why it is an assumption |
|---|---|---|
| Paging | `limit` (default 100, at most 1000) and `offset`. Lists carry `total`, `limit` and `offset`. The client stops at a short page or at `meta.has_more === false` | Paging is not documented for every list. Never seen in the sandbox |
| Foreign organisation | 403 `FORBIDDEN` "The API key has no access to this organization." | Only the status is assumed. The wording is invented |
| Monthly limit | 429 `API_LIMIT_EXCEEDED` past the organisation's monthly calls. The count restarts in a new Bratislava month. The client defers to the 1st at 00:05 Bratislava time | The code is documented. The month boundary and its time zone are not |
| Per-key window | A fixed 60-second window per key, then 429 `RATE_LIMITED` with `Retry-After` and the `X-RateLimit-*` headers | Whether the window is fixed or sliding is not documented |
| `POST /invoices` 30 a minute, `GET …/pdf` 10 a minute | Counted per organisation, with 429 `RATE_LIMITED` and `Retry-After` | The limits are documented. Whether they count per organisation or per key is not |
| Register check in the sandbox | Company ids absent from the fake's registry, without `made_up_details: true`, get 409 `IDENTITY_MISMATCH` | The behaviour is documented. The body is assumed |
| 402 credit | Flat body `{"error": "…", "code": "INSUFFICIENT_CREDIT"}` | Peppol send errors use the flat shape (V for the send-day codes). Credit is assumed to be the same |
| Peppol state errors | Mapped from text: "Peppol účet nie je aktívny" → `PEPPOL_INACTIVE`, "… v inej Peppol sieti …" → `PEPPOL_NETWORK_MISMATCH`, both permanent with a remedy | The texts are documented. The status and code are not (spec question V-8) |
| Scope missing | 403 "API key does not have scope: X" → `SCOPE_MISSING`. Any other 403 `FORBIDDEN` stays `FORBIDDEN` | Only this text is documented |
| Numbers | `YYYYNNNN` per organisation and issue year, with the organisation's prefix | The format of the organisation's number series is not documented |
| Totals | Exact integers in cents, half away from zero. Net prices: round(quantity × price) per item plus its VAT (switch `vat_rounding`). Gross prices (`prices_include_vat`): round(quantity × price) per item, the base taken out of it | Rounding is not documented |
| Price key | Each item carries `unit_price` (without VAT) or `unit_price_gross` (with VAT) as `prices_include_vat` says, and only that one; the other key or both get 400 on the item | A.6 names both keys. Whether efaktura.sk takes a mix is unknown, so the package never sends one |
| Every item has `vat_rate` | One of 0, 5, 19, 23. The package writes it on every item, the rounding line included | A.6 lists the rates. Whether an item may omit it is unknown |
| Reverse charge and exempt | Items at `vat_rate: "0"` with `tax_treatment` (the mapped token) and the document's `exemption_reason`; all three are stored and shown in the answer and the dry run | The token values are not published (switch `tax_treatment_values`). The rate efaktura.sk wants on such items is assumed to be 0 |
| `exchange_rate` | Stored as sent, a decimal string. The package sends `currency.fixed[<ISO>]` as it is configured | Whether it means euros per unit of the currency or the reverse is not documented. Check with the sandbox before configuring a rate |
| Recipient lookup | `GET /peppol/recipient?peppolId=<scheme>:<value>` answers 200 `{"data": {peppol_id, found, sml_state, pd_state?, lookup_unavailable?, held_by?{provider, ap_host, cert_org}}}` also when not found. Found: the organisations' own enrolled participants and the registered list (seeded `9915:2099000001`, `0245:2099000001`). On test `0245:` stands for `9915:`. A participant enrolled with `…beef` answers `held_by.provider: "other"`. A malformed id gets 400 on `peppolId` | The answer shape and the alias are from the owner's docs (A.18, A.65, A.66). The states' values and the 400 are assumed |
| UBL | One Peppol BIS 3 skeleton (`fixtures/ubl-invoice.xml`). `X-Efaktura-Ubl-Source` is `archive` after `SENT`, otherwise `preview` | The header is documented (V from the docs, U in the sandbox). The content is a stub |
| Send-day rule | `FakeEfaktura::sendDayRefusal()`: from 2027-01-01 the issue date must be today in Bratislava (422 `INVOICE_ISSUE_DATE_NOT_SEND_DATE`). Until then, a live invoice older than 10 days is refused (422 `INVOICE_ISSUE_DATE_TOO_OLD`). `POST /peppol/send/{id}` applies it | Documented |
| Preflight | `POST /invoices/{id}/preflight` answers `{send_ready, repair: [codes]}`; repairs are set with `FakeEfaktura::preflightRepair()`. The package sends only on an explicit `send_ready: true` without repairs | The endpoint is from the owner's docs (A.14). The answer shape and the code format are assumed |
| Send | `POST /peppol/send/{id}` answers 202 `{id, status: "QUEUED"}`, spends one credit when credits are set, and answers 409 `ALREADY_SENT` once the invoice has any Peppol state | The endpoint is from the owner's docs (A.13). The 202, the body and `ALREADY_SENT` are assumed |
| Send status | `GET /peppol/status/{id}` answers `{id, status, error_message?, updated_at?}` with `not_sent`, `QUEUED`, `SENT` or `ERROR` | The states are from the owner's docs (A.15); the field names are assumed. efaktura.sk reports no buyer receipt |
| Refusal codes | `RECEIVER_NOT_REGISTERED`, `ALREADY_SENT` and `ALREADY_PAID` come as the `error.code` of a 4xx and are read as refusals with their own code | The codes are assumed. Matching the code keeps them apart from a validation error |
| Payments | `POST /invoices/{id}/payments` with `{amount: "123.00", <payment_date_field>: "YYYY-MM-DD"}` answers 201 `{id, amount, <date field>, created_at}` and moves the invoice to `partially_paid` or `paid`; a payment past the total gets 422 `ALREADY_PAID`. Payment ids are strings | The endpoint is from the owner's docs (A.36). Field names, statuses and the over-payment code are assumed (switches above) |
| Payments on the invoice | `GET /invoices/{id}` lists `payments`, each `{id, amount, <payment_date_field>, created_at}`: `id` a string, `amount` a JSON number in major units (not the decimal string the POST takes), the date `YYYY-MM-DD`, `created_at` ISO 8601 UTC. No status, method or reference of a payment is listed. The package reads the date from `payment_date`, `paid_on` or `date` and the amount at the currency's exponent | Unverified: A.36 names the endpoint only; whether the list is served at all (`invoice_payments_listed`), its fields and whether a payment made by hand in efaktura.sk appears there with an id are assumed. The package uses the list only to recover its own payments; one bound to no intent is never reported to aFina's money ledger |
| Credit notes | `type=credit_note` needs `original_invoice_id` of an issued, not cancelled invoice of the organisation (400 `original_invoice_id` otherwise); stored and answered like an invoice, sent through Peppol like one (A.11) | Whether `already_paid` applies, whether a credit note may exceed its invoice, and how many credit notes one invoice may have are not published: the fake checks none of them, the package caps all credit notes of an invoice at its total. Which answer means "no more credit notes of this invoice" is not known either: `refunds.blocked_codes` names such codes (none by default); the suites inject one. Also unknown: whether the list can be filtered by `original_invoice_id`, so the package reads all credit notes before it credits an invoice in full |
| Credit notes made by hand | `GET /invoices/{id}` of a credit note made in efaktura.sk itself answers as for one made through the API: `type`, `original_invoice_id`, `status`, `number`, `currency`, the totals, `issue_date` and `delivery_date` | Unverified. The action `adopt` reads it and refuses a credit note that lacks one of them (only the tax base and VAT may be missing), so a different answer adopts nothing; `record_external` remains |
| Storno | `PATCH /invoices/{id}/status {"status": "cancelled"}` answers the record with `status: cancelled` and `cancelled_at`; 422 `INVOICE_DRAFT` (draft), `INVOICE_PAID` (paid or partially paid), `ALREADY_SENT` (sent through Peppol); a cancelled invoice answers again unchanged and refuses payments and sends (422 `INVOICE_CANCELLED`) and credit notes (400 on `original_invoice_id`) | The rules are A.10; the error codes, the answer and a repeated storno are assumed. The package cancels only an invoice whose status is `issued`, the one documented for an issued, unpaid invoice; another unpaid status would end in a review, never in a storno |
| Archived UBL as the original | After `SENT` the package keeps `GET /invoices/{id}/xml` with `X-Efaktura-Ubl-Source: archive` as the legal original of a Peppol invoice, read before the payment is posted | That the archive is the AS4-sent document is from the owner's docs (A.16) |
| Enroll | Sandbox tokens: `000000000000dead` → 400, `000000000000beef` → `send_only` with reception held by another provider (unless a `migrationCode` is sent), any other hex → `enrolled` as `9915:<DIČ>`. Live: any hex → `0245:<DIČ>` | From the owner's docs. Status codes and answer bodies are assumed |
| Bearer tokens | A token acts for the companies the user chose; the first is its `org_id`, and `X-Organization-Id` picks another. Another company gets 403 "Token je viazaný na inú organizáciu". An expired token gets 401 `invalid_token`. A revoked one gets 401 with `WWW-Authenticate: …error_description="connection_revoked"` | From the owner's OAuth docs. The package always sends `X-Organization-Id`, though the docs say the first company needs none |
| Key and token together | 400 `BAD_REQUEST` | Undocumented. The client never sends both |
| Organisation id | Letters, digits, `-` and `_`, at most 64 (the fake uses UUIDs) | The format is not published. The package refuses anything else before sending |
| OAuth registration (DCR) | `POST /api/auth/oauth2/register` with `client_name`, `redirect_uris`, `client_secret_basic` and `resources`. A client without the Agent API resource gets tokens the Agent API refuses (401) | From the owner's docs (A.56). Never called on the real server: it creates a real client |
| OAuth authorize and token | PKCE S256 required; `resource` must be the Agent API. Codes last 10 minutes and work once. Access tokens are unsigned JWT look-alikes with `org_id`, valid 1 hour on the fake's clock. `offline_access` adds a refresh token | From the owner's docs (A.57, A.58). The code lifetime is assumed |
| Refresh tokens | Rotate on every refresh. Using an old one again revokes the whole grant (OAuth 2.1 reuse detection) | Rotation is not documented. The package treats them as rotating, so aFina never refreshes inside a database transaction |
| Revocation | `FakeEfaktura::revokeConnection()` plays the user removing the connection in efaktura.sk. No revocation endpoint | efaktura.sk documents none. Disconnecting in aFina forgets the tokens only |
| OAuth on the sandbox and on Free | Not modelled: the package offers Connect on `live` only | Unknown whether the sandbox or the Free plan accept OAuth |
| Organisation detail | The package reads `organizations/{id}` with `X-Organization-Id` set to that organisation; the fake accepts it with or without | Whether the header is required there is unknown; organisation endpoints without it answer 403 (V) |
| Webhook list | `GET /v1/agent/webhooks` answers `{"data": [{id, url, events, active}]}` without secrets | The path of the list is not documented (switch `webhooks_list`) |
| Webhook create and delete | `POST /webhooks {url, events, test?}` (scope `settings:update`) answers 201 `{"data": {id, url, events, active, test, secret}}`; https only (400), at most 20 per organisation (422 `WEBHOOK_LIMIT`). `DELETE /webhooks/{id}` answers 204 or 404 | The secret shown once is from the owner's docs (A.22); the scope, the limit's code and the `test` field are assumed |
| Webhook delivery | `X-Webhook-Signature: t=<unix>,v1=<hex>` (HMAC-SHA256 of `t.body`), `X-Webhook-Id`, `X-Webhook-Event`; body `{event, timestamp, data{orgId, mode, invoiceId, state, messageId?, transactionId?, error?{code, message}, code?}}` | The signature scheme is from the owner's docs (A.22); the headers' names besides the signature and the body's fields are assumed |
| Events emitted | `peppol.document.sent` / `.failed` when a send settles, `peppol.document.delivered`, the report, `participant.failed` (`VERIFICATION_FAILED` for `…dead`, `PARTICIPANT_HELD_ELSEWHERE` for `…beef`) and `participant.activated` on enrolment | The participant events are from the owner's docs (A.65); their codes are assumed |
| Peppol event list | `GET /peppol/events?from&to&direction&format&limit` answers `{"data": [{id, type, invoice_id, occurred_at}]}` oldest first; past `limit` the page is cut with `X-Events-Truncated: true` | From the owner's docs (A.17); the fields and the header's value are assumed. No continuation token or id order is documented: the package pages by the last event's time and, with `poll.events_continuation`, its id (U, to confirm on G4) |
| Webhook event names | The endpoint is subscribed to the report events in both spellings, `peppol.document.fs_report_<status>` (A.45) and `fs_report.<status>` (A.17), all four states | Which spelling a webhook uses, and whether efaktura.sk refuses an unknown name at the create, is U. There is no documented update of an endpoint's list, so a changed list is applied by replacing the endpoint (install or rotate) |
| Event identity | `X-Webhook-Id` names a delivery; the event list gives each event an `id` | Whether one event has the same id on both channels is U. Until then a fact is one by its content (invoice, kind, state, time, message id), and `webhooks.event_identity` switches to the provider's id |
| Delivery evidence | `GET /peppol/sent/{id}/evidence` answers `{"data": {invoice_id, as4_receipt{message_id, received_at}, delivered_at?}}` after `SENT`, else 404 | The endpoint is from the owner's docs (A.16); its shape is not published, so the package keeps the answer whole as a JSON file |
| Buyer | The package always sends the whole `customer` and never `customer_id`; the fake keeps no contact book | No contact endpoints were found (A.37) |
| `made_up_details` | Accepted at the top of the invoice body or inside `customer` | The sandbox needs it for invented company ids (A.21, A.68); where it goes in an invoice is not documented. The package puts it at the top on test connections |
| Customer text fields | The package cuts `name`, `street`, `city` and `postalCode` to 255 characters; the fake has no limit | No limits are published |
| Phone and email | The package sends a phone only in E.164 and an email only when it is a valid address; the fake does not check them | The expected formats are not documented |
| Mapping values | The package checks `tax_treatment` and `payment_method` as lower-case tokens, `language` as a two-letter code and `unit` as up to 20 characters | The lists and limits are not published (switches above) |

## Not served yet

Later cards add these:

- `PATCH` of an invoice (the storno `PATCH …/status` and credit notes are served), EF09 and later.

The partner API (creating organisations) and SAPI-SK are outside the MVP.

## Control endpoints of the HTTP mode

These endpoints have no authentication and are not journaled. Use them locally and for demos only:

- `GET /__fake/health`;
- `GET` and `DELETE /__fake/journal`;
- `POST /__fake/reset`;
- `POST` and `DELETE /__fake/faults`, with `{kind, status, code, message, flat, retry_after, delay, method, path, times}`;
- `POST /__fake/clock` with `{freeze, advance}`;
- `POST /__fake/limits` with `{key, per_minute}` or `{organization, monthly}`;
- `POST /__fake/switches`;
- `POST /__fake/mark-sent` with `{invoice, organization}`;
- `POST /__fake/participants` with `{register: [...], unregister: [...], unavailable: true|false}`;
- `POST /__fake/credits` with `{organization, credits}` (`null` for unlimited);
- `POST /__fake/preflight` with `{invoice, repair: [codes], organization}`;
- `POST /__fake/peppol-error` with `{invoice, message, organization}`: the next settle of a queued send ends in `ERROR`;
- `GET /__fake/records?organization=`;
- `GET /__fake/deliveries` (the signed webhook outbox) and `POST /__fake/tick` with `{organization}`: settles sends
  and emits the deliveries and reports the clock made due;
- `POST /__fake/deliver` with `{invoice, organization}` and `POST /__fake/report` with `{invoice, status,
  organization}`: emit those webhooks now.

To start it:

```
EFAKTURA_FAKE_STATE=/tmp/fake-efaktura.json php -S 127.0.0.1:8099 src/Testing/fake-efaktura-router.php
```

Then set `http.base_url = http://127.0.0.1:8099` on a **test** connection. A live connection refuses a custom base URL
unless `http.allow_custom_base_url` is set. For a local OAuth redirect, use a wildcard DNS name such as
`shop.127.0.0.1.nip.io`.

The fake's OAuth endpoints are served there too, so a **live** OAuth connection can be connected against it on a demo
site (`oauth.base_url` or `http.base_url` with `http.allow_custom_base_url = true`). The browser's authorize step
answers at once with a redirect for the live demo organisation.

## Live tests

`tests/Live` runs only on request, with your own sandbox key:

```
EFAKTURA_SANDBOX_KEY=<your efk_pk_test_ key> pest --testsuite live
```

It makes only read calls, never creates, enrolls or sends, and is skipped when the variable is unset or the sandbox is
unreachable or failing. Follow the sandbox terms (CONTRIBUTING.md):

- use your own key and never share it;
- send no real data;
- stay under 1,000 calls a day;
- run no load tests;
- use the fake, not the sandbox, for demos and videos.
