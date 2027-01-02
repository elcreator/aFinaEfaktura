<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * aFinaEfaktura settings, merged under `cms.settings.aFinaEfaktura` (spec §21). A connection may override any key
 * in its undeclared setting `overrides`. No secrets here: the API key, OAuth tokens and the webhook secret are
 * credentials of the aFina connection.
 */

return [
    // false: nothing of the package is registered in the kernel (AFINAEFAKTURA_ENABLED=false); data stays and is
    // still erased and exported by aFina.
    'enabled' => (bool) env('AFINAEFAKTURA_ENABLED', true),

    // Legal dates (issue, delivery, payment, months of the quota) are local dates in this zone.
    'timezone' => 'Europe/Bratislava',

    'http' => [
        'timeout' => 30,
        'connect_timeout' => 10,
        // Requests kept back from efaktura.sk's per-minute window: at or below it the client waits for the reset
        // (up to 10 s) or defers.
        'reserve' => 3,
        // Only for the fake server (src/Testing); a live connection refuses it unless allow_custom_base_url is true.
        'base_url' => null,
        'allow_custom_base_url' => false,
        // The User-Agent is `<app_name>/<package version>`.
        'app_name' => 'aFinaEfaktura',
        // Pages one paginate() call reads at most (limit/offset lists).
        'max_pages' => 100,
    ],

    // "Connect with eFaktúra" (auth_mode oauth). aFina runs the flow; its own `oauth.*` settings hold the callback
    // URL and the refresh margin.
    'oauth' => [
        // Only for the fake server, like http.base_url (null follows http.base_url).
        'base_url' => null,
        // Shown on efaktura.sk's consent screen; null: "aFinaEfaktura · <site name>".
        'client_name' => null,
        // Asked at Connect; openid and offline_access are always added. Changing them needs a new Connect.
        // settings:update creates the webhook endpoint (efaktura:webhooks:install).
        'scopes' => ['invoice:read', 'invoice:create', 'invoice:update', 'invoice:send', 'invoice:download', 'settings:update'],
    ],

    // First matching rule picks the connection of an order: ['match' => ['currency' => 'EUR', 'country' => ['SK']],
    // 'connection' => 'org:<organisation id>'] on currency, lang, domain and country (billing). Also id:, key: (account
    // key) and config:; a plain name fitting several connections stops routing. A matching rule whose connection is
    // not usable parks the order, it never falls through.
    'routing' => ['rules' => []],

    // Shop status codes: a list for every order source, e.g. [9], or lists by source. The defaults are sCommerce's
    // (sOrder::ORDER_STATUS_*, PAYMENT_STATUS_*); another shop sets its own. `commerce_source` pins the order source
    // when several are bound.
    'orders' => [
        // A cancelled order: not invoiced, and the invoice it already has goes by `cancel_mode`. An empty list: none is.
        'cancelled_statuses' => ['scommerce' => [9]],
        // `auto` takes back the unpaid invoice of a cancelled order (owner decision, 2026-12-19): cancelled (storno) when it
        // was never sent through Peppol, credited in full when it was. A person is asked about any other, also about an
        // order that may have been cancelled before this version was installed; `review` always asks.
        'cancel_mode' => 'auto',
        // Payment statuses of money received or on its way: awaiting confirmation, partially paid, paid, refund requested,
        // refunded, partially refunded, disputed, authorized, pending verification. Such an invoice is never cancelled
        // or credited automatically.
        'paid_statuses' => ['scommerce' => [1, 2, 3, 5, 6, 7, 8, 11, 12]],
        'commerce_source' => null,
    ],

    'buyers' => [
        'send_contact' => ['company' => true, 'person' => false],
        // ISO-2 codes for shops that store only a country name.
        'country_map' => [],
        // true: an order that ships goods and names no delivery country counts as delivered in Slovakia (owner decision,
        // 2026-12-23). The seller answers for that: docs/legal-basis.md, LB-SK-EINV-DUTY. Off, such an order waits for a person.
        'assume_delivery_slovakia' => false,
        // Owner decision (Q5, 2026-12-08): never derive DIČ from IČ DPH by default. The VAT id is only compared
        // with DIČ; a mismatch is a review.
        'derive_dic_from_vat' => false,
    ],

    // `unit` unless an efaktura.unit mapping says otherwise. `description_max` cuts line names (efaktura.sk publishes no limit).
    'items' => ['unit' => 'ks', 'discount_line_name' => ['en' => 'Discount'], 'description_max' => 255],

    'tax' => [
        // Rates efaktura.sk accepts (LB-SK-VAT-RATES); never 0 % by default. Null price mode refuses (PRICE_MODE_UNKNOWN).
        'allowed_rates' => ['0', '5', '19', '23'],
        'prices_include_tax_default' => null,
        // What each efaktura.tax_treatment token means to the package: standard, reverse_charge, exempt or oss.
        // efaktura.sk does not publish its tokens; a mapped token missing here is refused (TAX_TREATMENT_UNKNOWN).
        'treatments' => ['standard' => 'standard', 'reverse_charge' => 'reverse_charge', 'exempt' => 'exempt', 'oss' => 'oss'],
        // `order` sends prices as the order stores them; `net` only prices without VAT, for an organisation that
        // refuses prices with VAT (PRICES_INCLUDE_VAT_UNSUPPORTED).
        'price_mode' => 'order',
    ],

    'rounding' => ['tolerance_minor' => 1, 'tolerance_max_minor' => 5, 'line_name' => ['en' => 'Rounding']],

    // A non-EUR order needs an exchange rate: `none` refuses (EXCHANGE_RATE_REQUIRED), `fixed` reads `fixed`.
    'currency' => ['rate_source' => 'none', 'fixed' => []],

    'shipping' => ['line_name' => []],

    'invoice' => [
        'trigger' => 'on_payment',
        // Owner decision (Q4, 2026-12-08): issue only documents that must go through Peppol (B2B/B2G). B2C orders
        // stay with the shop and get a `skipped: not_peppol` receipt; unclear cases go to review. eKasa is out of
        // scope. `all` also issues the other invoices in efaktura.sk, without Peppol.
        'scope' => 'peppol_only',
        'delivery_date' => 'payment_date',
        'supply_statuses' => [],
        'due_days' => 14,
        'note' => [],
        // Validates the invoice with `dry_run=true` before the create (it costs a call of the 30/min limit); a refusal issues nothing.
        'dry_run_first' => false,
        // Owner decision (Q8, 2026-12-08), a fixed rule with no option: the payment is recorded in efaktura.sk only after a
        // confirmed SENT, never via `already_paid` at create. No automatic reissue; a cancelled order's invoice: `orders.cancel_mode`.
    ],

    'peppol' => [
        // true: registered for VAT under § 4, 4b or 4c; false: not registered, or only under § 5 (no e-invoice duty).
        'supplier_sk_vat_payer' => null,
        'excluded_scenarios' => [],
        // No effect from 2027-01-01: while the e-invoice duty may apply, a person always decides.
        'block_on_unknown' => true,
        // Owner decision (Q3, 2026-12-08), a fixed rule with no option: a buyer not on Peppol is put on hold with a
        // notification, a deadline and a required operator action. Never a silent PDF, never a second invoice.
        // The operator's alternative path for a held invoice (efaktura:hold … alternative: the same structured invoice sent
        // outside Peppol with the buyer's consent, § 85o ods. 2) is offered until the transitional regime of § 85o ods. 1 ends
        // (LB-SK-EINV-CONSENT, docs/legal-basis.md).
        'alternative_until' => '2030-06-30',
        'preflight' => true,
        'lookup_retry_minutes' => 60,
        // Package policy, not law: a Peppol send not confirmed SENT this many hours after it was accepted raises
        // PEPPOL_STATUS_UNKNOWN (efaktura:deadlines, hourly).
        'status_alert_hours' => 4,
    ],

    // After this local time no new Peppol invoice is created that day (issue date = send date from 2027,
    // LB-SK-EINV-SENDDAY).
    'send' => ['cutoff_local' => '23:30'],

    // The rules stay in the package; storage, warnings and events come from a shared kernel card. `issue_days`: 15
    // days of § 85o ods. 6 until 2030-06-30 (LB-SK-EINV-ISSUE). `report_days` is null on purpose: handing the invoice
    // to the delivery service fulfils the duty (§ 85o ods. 10; ods. 9: five days from issue; LB-SK-EINV-DEADLINE),
    // so `report_by = issue + 5 days` is not universal. Set it only on your adviser's instruction. It watches only
    // invoices sent through Peppol, and no report is due for a supply before 2027.
    // `alert_days_before` (package policy): ISSUE_DEADLINE_NEAR that many days before a held invoice's issue_by.
    'deadlines' => ['issue_days' => 15, 'report_days' => null, 'alert_days_before' => 3],

    'original' => ['max_wait_hours' => 24],

    // Credit notes for refunds (spec §13.1). `mode`: `lines` uses the refund's order lines once they can be matched to
    // invoice items (aFina sends none yet, KR-50); until then one line `line_name` (by the invoice's language) at the
    // invoice's only VAT rate, and a review for an invoice of several rates. `amount_sign`: the sign of the credit
    // note's prices, `positive` or `negative` (not published by efaktura.sk; docs/efaktura-api-notes.md).
    // `no_invoice_review_days` (package policy): a refund waiting that long for its order's invoice opens
    // REFUND_NO_INVOICE, never later than a day before the kernel's park limit (`delivery.park.max_days`).
    // `blocked_codes`: efaktura.sk answers to a credit note that mean the invoice takes no more credit notes through the
    // API (not published; none known, so none by default): the correction stays reserved in aFina and CREDIT_NOTE_BLOCKED
    // asks a person to issue it by hand. Any other refusal frees the amount until the refund is tried again.
    'refunds' => ['mode' => 'lines', 'line_name' => ['en' => 'Refund'], 'amount_sign' => 'positive', 'no_invoice_review_days' => 30, 'blocked_codes' => []],

    // Sent invoices are read by the send's age (every `minutes` for 2 hours, then hourly, then daily up to 14 days).
    // From `events_from` (local date; LB-SK-EINV-START, docs/legal-basis.md) the Peppol event list backs up the report webhooks every `events_minutes`
    // while a report is awaited, else daily. `events_continuation`: the query parameter that pages after an event id,
    // if efaktura.sk offers one (not documented); null pages by time only.
    'poll' => ['minutes' => 5, 'events_minutes' => 60, 'events_from' => '2027-01-01', 'events_continuation' => null],

    // Inbound webhooks. A delivery signed more than `max_age_hours` ago or `future_seconds` ahead is refused; only
    // with `trust_signed_at` does the kernel's shorter replay window apply to the signed time (efaktura.sk may not
    // sign a retry again). `missing_mode`: the environment of an event without `data.mode`. `event_identity` (U):
    // the provider's event id alone tells two facts apart; only if efaktura.sk gives one event the same id on every
    // channel. Off: the invoice, kind, state, provider time and message id do.
    'webhooks' => ['max_age_hours' => 72, 'future_seconds' => 300, 'trust_signed_at' => false, 'missing_mode' => 'live', 'event_identity' => false],

    // Delivery evidence (A.16) is read after SENT and after the delivery ended, and kept with the document.
    // A missing answer is read again with backoff (5 minutes doubling, at most 6 hours) for `max_wait_hours`.
    'evidence' => ['fetch' => true, 'max_wait_hours' => 24],

    // `auto` takes the monthly call limit from the plan; `defer` waits for the next month when it is used up.
    'quota' => ['monthly' => 'auto', 'on_exhausted' => 'defer'],

    'operations' => ['absent_margin_seconds' => 120, 'idempotency_trust_hours' => 24],

    // Agent tools (efaktura.*) through eMCP, registered only when eMCP is installed. `server`: the eMCP server
    // handle; null follows aFina's own tools.
    'mcp' => ['enabled' => true, 'server' => null],
];
