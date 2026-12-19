<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/**
 * The endpoints of FakeEfaktura that EF01 and EF02 need (spec §28.1): organisations (list, one), the webhook list,
 * Peppol enrolment with the sandbox test tokens, invoices (create with `dry_run` and `Idempotency-Key`, one, list) and their PDF and
 * XML, the Peppol send with its status and preflight, and payments (EF05). Business rules: no drafts (a created
 * invoice is `issued` and numbered from the organisation's series at once), `made_up_details` for invented buyer ids
 * in the sandbox, the per-organisation limits, the send-day rule and Peppol credits.
 *
 * Shapes follow Appendix A; field names the documentation does not publish (organisation fields, invoice totals)
 * are the fake's assumption, listed in docs/efaktura-api-notes.md. Later cards add Peppol send and status, the
 * recipient lookup, webhooks, credit notes and status changes the same way.
 */
final class FakeApi
{
    public const ALL_SCOPES = ['invoice:read', 'invoice:create', 'invoice:update', 'invoice:send', 'invoice:download', 'settings:read', 'settings:update'];

    public function __construct(private readonly FakeEfaktura $fake)
    {
    }

    public function register(): void
    {
        $this->fake
            ->route('GET', '/organizations', $this->organizations(...), false)
            ->route('GET', '/organizations/{id}', $this->organization(...), false)
            ->route('GET', '/webhooks', $this->webhooks(...))
            ->route('POST', '/peppol/enroll', $this->enroll(...))
            ->route('GET', '/peppol/recipient', $this->recipient(...))
            ->route('POST', '/invoices', $this->createInvoice(...), true, 'invoice:create')
            ->route('GET', '/invoices', $this->listInvoices(...), true, 'invoice:read')
            ->route('GET', '/invoices/{id}', fn (FakeRequest $r) => $this->wrapped(200, $this->present($this->find($r))), true, 'invoice:read')
            ->route('GET', '/invoices/{id}/pdf', $this->pdf(...), true, 'invoice:download')
            ->route('GET', '/invoices/{id}/xml', $this->xml(...), true, 'invoice:download')
            ->route('POST', '/invoices/{id}/preflight', $this->preflight(...), true, 'invoice:send')
            ->route('POST', '/invoices/{id}/payments', $this->payment(...), true, 'invoice:update')
            ->route('PATCH', '/invoices/{id}/status', $this->changeStatus(...), true, 'invoice:update')
            ->route('POST', '/peppol/send/{id}', $this->send(...), true, 'invoice:send')
            ->route('GET', '/peppol/status/{id}', $this->status(...), true, 'invoice:read');
    }

    // ---- Organisations and Peppol ---------------------------------------------------------------------------

    /** The organisations the caller may use, always in the `data` envelope (sandbox, 2026-12-08). */
    private function organizations(FakeRequest $request): FakeResponse
    {
        $rows = [];

        foreach ($request->principal['organizations'] as $id) {
            if (isset($this->fake->state()->organizations[$id])) {
                $rows[] = $this->fields($this->fake->state()->organizations[$id]['organization']);
            }
        }

        return FakeResponse::json(200, ['data' => $rows]);
    }

    /** One organisation with its `peppol_status`, as a plain object without an envelope (owner-supplied docs). */
    private function organization(FakeRequest $request): FakeResponse
    {
        $id = $request->params['id'];

        if (!in_array($id, $request->principal['organizations'], true)) {
            return FakeResponse::error(403, 'FORBIDDEN', 'The API key has no access to this organization.');
        }

        $org = $this->fake->organization($id);
        $peppol = $this->fake->switchValue('peppol_status_field') && $org['peppol_status'] !== null ? ['peppol_status' => $org['peppol_status']] : [];

        return FakeResponse::json(200, $this->fields($org['organization']) + $peppol);
    }

    /** The organisation record with the fields the `organization_fields` switch lets through. */
    private function fields(array $record): array
    {
        $keep = match ($this->fake->switchValue('organization_fields')) {
            'none' => ['id', 'name'],
            'basic' => ['id', 'name', 'ico', 'dic'],
            default => ['id', 'name', 'ico', 'dic', 'ic_dph', 'country', 'plan'],
        };

        return array_intersect_key($record, array_flip($keep));
    }

    /** `GET /v1/agent/webhooks`: the organisation's endpoints, without their secrets (list path unverified: U). */
    private function webhooks(FakeRequest $request): FakeResponse
    {
        if (!$this->fake->switchValue('webhooks_list')) {
            return FakeResponse::error(404, 'NOT_FOUND', 'FakeEfaktura does not serve this path.');
        }

        return FakeResponse::json(200, ['data' => array_values($this->fake->organization((string) $request->organization)['webhooks'] ?? [])]);
    }

    /**
     * `POST /v1/agent/peppol/enroll {verificationTokenHex, migrationCode?}` (owner-supplied docs, 2026-12-08). With a
     * sandbox key: `000000000000dead` is refused, `000000000000beef` gives a send-only participant whose reception is
     * held by another provider (unless a migration code moves it), any other hex enrols. Live: any hex enrols (it
     * stands for the client's code from the Financial Administration portal). Each outcome is also a webhook
     * (FakeWebhooks): `participant.failed` (`VERIFICATION_FAILED`, `PARTICIPANT_HELD_ELSEWHERE`) or
     * `participant.activated`.
     */
    private function enroll(FakeRequest $request): FakeResponse
    {
        $input = $request->input();
        $token = $input['verificationTokenHex'] ?? null;

        if (!is_string($token) || preg_match('~^[0-9a-fA-F]{2,128}$~', $token) !== 1) {
            return FakeResponse::error(400, 'VALIDATION_ERROR', 'Verifikačný token nie je platný.', [['field' => 'verificationTokenHex', 'message' => 'Must be hex.']]);
        }

        $org = (string) $request->organization;
        $state = &$this->fake->state()->organizations[$org];
        $scheme = $request->environment() === 'live' ? '0245' : '9915';
        $participant = $scheme . ':' . ($state['organization']['dic'] ?? '');
        $token = strtolower($token);
        $migration = is_string($input['migrationCode'] ?? null) && $input['migrationCode'] !== '';

        if ($request->environment() === 'test' && $token === FakeEfaktura::ENROLL_INVALID) {
            $this->fake->webhooks()->participant($org, 'participant.failed', 'VERIFICATION_FAILED');

            return FakeResponse::error(400, 'VALIDATION_ERROR', 'Verifikačný token nie je platný.');
        }

        if ($request->environment() === 'test' && $token === FakeEfaktura::ENROLL_HELD_ELSEWHERE && !$migration) {
            $heldBy = ['ap_host' => 'ap.other-provider.example.test', 'cert_org' => 'Other Provider Example s.r.o.'];
            $state['peppol_status'] = ['status' => 'send_only', 'participant_id' => $participant, 'held_by' => ['provider' => 'other'] + $heldBy];
            $this->fake->webhooks()->participant($org, 'participant.failed', 'PARTICIPANT_HELD_ELSEWHERE');

            return FakeResponse::json(201, ['status' => 'send_only', 'participant_id' => $participant, 'reception' => ['held_by' => $heldBy]]);
        }

        $state['peppol_status'] = ['status' => 'enrolled', 'participant_id' => $participant];
        $this->fake->webhooks()->participant($org, 'participant.activated');

        return FakeResponse::json(201, ['status' => 'enrolled', 'participant_id' => $participant]);
    }

    /**
     * `GET /v1/agent/peppol/recipient?peppolId=` (A.18): `{data: {peppol_id, found, sml_state?, pd_state?,
     * lookup_unavailable?, held_by?}}`, 200 also when not found. Found: the organisations' own participants and the
     * registered list. A participant whose reception another provider holds (enrolment with `beef`) answers
     * `held_by.provider: "other"` (A.65). In the sandbox `0245:` stands for `9915:` (A.66).
     */
    private function recipient(FakeRequest $request): FakeResponse
    {
        $scope = $this->fake->switchValue('recipient_scope');

        if (is_string($scope) && !in_array($scope, $request->principal['scopes'] ?? [], true)) {
            return FakeResponse::error(403, 'FORBIDDEN', 'API key does not have scope: ' . $scope);
        }

        $id = is_string($request->query['peppolId'] ?? null) ? trim($request->query['peppolId']) : '';

        if (preg_match('~^(\d{4}):([A-Za-z0-9]{1,40})$~', $id, $m) !== 1) {
            return FakeResponse::error(400, 'VALIDATION_ERROR', 'Neplatný Peppol identifikátor.', [['field' => 'peppolId', 'message' => 'Formát <schéma>:<hodnota>.']]);
        }

        if ($this->fake->state()->recipientUnavailable) {
            return FakeResponse::json(200, ['data' => ['peppol_id' => $id, 'found' => false, 'lookup_unavailable' => true]]);
        }

        [$found, $heldBy] = $this->participant($id, $request->environment() === 'test');

        return FakeResponse::json(200, ['data' => array_filter([
            'peppol_id' => $id,
            'found' => $found,
            'sml_state' => $found ? 'registered' : 'not_registered',
            'pd_state' => $found ? 'listed' : null,
            'held_by' => $heldBy,
        ], static fn ($v) => $v !== null)]);
    }

    /**
     * Whether a participant is registered (the organisations' own and the registered list) and who holds its
     * reception. In the sandbox `0245:` stands for `9915:` (A.66).
     *
     * @return array{0: bool, 1: ?array<string, ?string>}
     */
    private function participant(string $id, bool $test): array
    {
        $normalize = static fn (string $p): string => $test && str_starts_with($p, '0245:') ? '9915:' . substr($p, 5) : $p;
        $lookup = $normalize($id);
        $heldBy = null;
        $found = in_array($lookup, array_map($normalize, $this->fake->state()->participants), true);

        foreach ($this->fake->state()->organizations as $org) {
            $peppol = is_array($org['peppol_status'] ?? null) ? $org['peppol_status'] : [];

            if ($normalize((string) ($peppol['participant_id'] ?? '')) === $lookup && in_array($peppol['status'] ?? null, ['enrolled', 'send_only'], true)) {
                $found = true;
                $heldBy = is_array($peppol['held_by'] ?? null) ? ['provider' => (string) ($peppol['held_by']['provider'] ?? 'other'),
                    'ap_host' => $peppol['held_by']['ap_host'] ?? null, 'cert_org' => $peppol['held_by']['cert_org'] ?? null] : null;
            }
        }

        return [$found, $heldBy];
    }

    // ---- Invoices -------------------------------------------------------------------------------------------

    /**
     * `POST /v1/agent/invoices` (A.6–A.9): validated, numbered and stored as `issued` (`paid` with `already_paid`).
     * `?dry_run=true` validates and answers the preview without a number or a record. `Idempotency-Key`: the same
     * key and body answer the stored answer again, another body 409 `CONFLICT`, for `idempotency_ttl_hours`.
     */
    private function createInvoice(FakeRequest $request): FakeResponse
    {
        $org = (string) $request->organization;

        if (!$this->fake->countWindow('org:' . $org . ':invoices', FakeEfaktura::INVOICE_CREATES_PER_MINUTE)) {
            return $this->fake->windowExceeded('org:' . $org . ':invoices', 'vytvorení faktúr');
        }

        $input = $request->input();
        $dryRun = in_array(strtolower((string) ($request->query['dry_run'] ?? '')), ['1', 'true'], true);
        $key = $request->headers['idempotency-key'] ?? null;
        $hash = hash('sha256', (string) json_encode(self::canonical($input)));

        if (!$dryRun && $key !== null && ($replay = $this->replay($org, $key, $hash)) !== null) {
            return $replay;
        }

        $refusal = $this->validate($input, $request->environment(), $org);

        if ($refusal !== null) {
            return $refusal;
        }

        if ($dryRun) {
            return $this->wrapped(200, ['dry_run' => true] + $this->present($this->build($org, $input, null)));
        }

        $response = $this->wrapped(201, $this->present($this->store($org, $input)));

        if ($key !== null) {
            $this->fake->state()->idempotency[$org][$key] = ['hash' => $hash, 'status' => $response->status, 'body' => $response->body, 'at' => $this->fake->now()->getTimestamp()];
        }

        return $response;
    }

    private function replay(string $org, string $key, string $hash): ?FakeResponse
    {
        $entry = $this->fake->state()->idempotency[$org][$key] ?? null;
        $ttl = $this->fake->switchValue('idempotency_ttl_hours');

        if ($entry === null || ($ttl !== null && (int) $entry['at'] + (int) $ttl * 3600 <= $this->fake->now()->getTimestamp())) {
            return null;
        }

        if ($entry['hash'] !== $hash) {
            return FakeResponse::error(409, 'CONFLICT', 'Idempotency-Key bol použitý s iným telom požiadavky.');
        }

        return new FakeResponse((int) $entry['status'], (string) $entry['body'], ['Content-Type' => 'application/json; charset=utf-8']);
    }

    private function validate(array $input, string $environment, string $org): ?FakeResponse
    {
        $details = [];
        $customer = $input['customer'] ?? null;

        if (!in_array($input['type'] ?? 'invoice', FakeEfaktura::DOCUMENT_TYPES, true)) {
            $details[] = ['field' => 'type', 'message' => 'Neplatný typ dokladu.'];
        }

        if (!isset($input['customer_id']) && (!is_array($customer) || trim((string) ($customer['name'] ?? '')) === '')) {
            $details[] = ['field' => 'customer.name', 'message' => 'Povinné pole.'];
        }

        if (is_array($customer)) {
            $details = [...$details, ...$this->customerShape($customer)];
        }

        $items = $input['items'] ?? null;

        if (!is_array($items) || $items === []) {
            $details[] = ['field' => 'items', 'message' => 'Aspoň jedna položka je povinná.'];
        }

        foreach (is_array($items) ? array_values($items) : [] as $i => $item) {
            if (!is_array($item) || trim((string) ($item['description'] ?? '')) === '') {
                $details[] = ['field' => "items[{$i}].description", 'message' => 'Povinné pole.'];
            }

            if (!is_array($item) || !is_numeric($item['quantity'] ?? null) || (float) $item['quantity'] <= 0) {
                $details[] = ['field' => "items[{$i}].quantity", 'message' => 'Musí byť kladné číslo.'];
            }

            if (!is_array($item) || !in_array((string) ($item['vat_rate'] ?? ''), FakeEfaktura::VAT_RATES, true)) {
                $details[] = ['field' => "items[{$i}].vat_rate", 'message' => 'Povolené sadzby: 0, 5, 19, 23.'];
            }

            // One price per item, in the key of the document's price mode.
            $priceKey = ($input['prices_include_vat'] ?? false) === true ? 'unit_price_gross' : 'unit_price';
            $otherKey = $priceKey === 'unit_price' ? 'unit_price_gross' : 'unit_price';

            if (!is_array($item) || !is_numeric($item[$priceKey] ?? null) || array_key_exists($otherKey, $item)) {
                $details[] = ['field' => "items[{$i}].{$priceKey}", 'message' => 'Povinné pole podľa prices_include_vat.'];
            } elseif (!$this->fake->switchValue('negative_lines') && (float) $item[$priceKey] < 0) {
                $details[] = ['field' => "items[{$i}].{$priceKey}", 'message' => 'Cena nesmie byť záporná.'];
            }

            $needsReason = array_map('trim', explode(',', (string) $this->fake->switchValue('exemption_reason_treatments')));

            if (is_array($item) && $this->fake->switchValue('exemption_reason_required') && (string) ($item['vat_rate'] ?? '') === '0'
                && in_array((string) ($item['tax_treatment'] ?? ''), $needsReason, true) && trim((string) ($input['exemption_reason'] ?? '')) === '') {
                $details[] = ['field' => 'exemption_reason', 'message' => 'Povinné pole pre oslobodenie a prenesenie daňovej povinnosti.'];
            }

            $max = $this->fake->switchValue('item_description_max');

            if (is_array($item) && is_int($max) && mb_strlen((string) ($item['description'] ?? '')) > $max) {
                $details[] = ['field' => "items[{$i}].description", 'message' => "Najviac {$max} znakov."];
            }

            if (is_array($item) && array_key_exists('tax_treatment', $item) && !$this->accepts('tax_treatment_values', $item['tax_treatment'])) {
                $details[] = ['field' => "items[{$i}].tax_treatment", 'message' => 'Neplatná hodnota.'];
            }
        }

        foreach (['payment_method' => 'payment_method_values', 'language' => 'language_values'] as $field => $switch) {
            if (array_key_exists($field, $input) && !$this->accepts($switch, $input[$field])) {
                $details[] = ['field' => $field, 'message' => 'Neplatná hodnota.'];
            }
        }

        if (isset($input['due_days'], $input['due_date'])) {
            $details[] = ['field' => 'due_date', 'message' => 'Zadajte due_days alebo due_date, nie oboje.'];
        }

        if (isset($input['order_number']) && mb_strlen((string) $input['order_number']) > 100) {
            $details[] = ['field' => 'order_number', 'message' => 'Najviac 100 znakov.'];
        }

        if (isset($input['issue_date']) && preg_match('~^\d{4}-\d{2}-\d{2}$~', (string) $input['issue_date']) !== 1) {
            $details[] = ['field' => 'issue_date', 'message' => 'Formát YYYY-MM-DD.'];
        }

        if (($input['type'] ?? 'invoice') === 'credit_note') {
            $details = [...$details, ...$this->creditNoteShape($input, $org)];
        }

        if ($details !== []) {
            return FakeResponse::error(400, 'VALIDATION_ERROR', 'Neplatné údaje.', array_values(array_unique($details, SORT_REGULAR)));
        }

        if (($input['prices_include_vat'] ?? false) === true && !$this->fake->switchValue('prices_include_vat_supported')) {
            return FakeResponse::error(400, 'PRICES_INCLUDE_VAT_UNSUPPORTED', 'Ceny s DPH nie sú pre túto organizáciu podporované.');
        }

        $number = $input['invoice_number'] ?? null;

        if ($number !== null && $this->numberTaken($org, (string) $number)) {
            return FakeResponse::error(409, 'CONFLICT', 'Číslo dokladu už existuje.');
        }

        // A.21: invented company ids need made_up_details in the sandbox, else they are checked against the register.
        $ids = array_filter([is_array($customer) ? ($customer['ico'] ?? null) : null, is_array($customer) ? ($customer['dic'] ?? null) : null]);
        $madeUp = ($input['made_up_details'] ?? false) === true || (is_array($customer) && ($customer['made_up_details'] ?? false) === true);

        if ($environment === 'test' && !$madeUp && array_diff(array_map('strval', $ids), $this->fake->state()->registry) !== []) {
            return FakeResponse::error(409, 'IDENTITY_MISMATCH', 'Údaje odberateľa sa nezhodujú s registrom. Pre vymyslené údaje použite made_up_details: true.',
                [['field' => 'customer.ico', 'message' => 'Nenájdené v registri.']]);
        }

        return null;
    }

    /**
     * Unknown keys of `customer` and its address, and a country that is no ISO-2 code, while `customer_address_strict`
     * is on (the address keys are assumed: docs/efaktura-api-notes.md).
     *
     * @param array<array-key, mixed> $customer
     * @return list<array{field: string, message: string}>
     */
    private function customerShape(array $customer): array
    {
        if (!$this->fake->switchValue('customer_address_strict')) {
            return [];
        }

        $details = [];

        foreach (array_diff(array_map('strval', array_keys($customer)), FakeEfaktura::CUSTOMER_KEYS) as $key) {
            $details[] = ['field' => "customer.{$key}", 'message' => 'Neznáme pole.'];
        }

        $address = $customer['address'] ?? null;

        if ($address !== null && !is_array($address)) {
            return [...$details, ['field' => 'customer.address', 'message' => 'Musí byť objekt.']];
        }

        foreach (array_diff(array_map('strval', array_keys($address ?? [])), FakeEfaktura::ADDRESS_KEYS) as $key) {
            $details[] = ['field' => "customer.address.{$key}", 'message' => 'Neznáme pole.'];
        }

        if (isset($address['country']) && (!is_string($address['country']) || preg_match('~^[A-Z]{2}$~', $address['country']) !== 1)) {
            $details[] = ['field' => 'customer.address.country', 'message' => 'Kód krajiny ISO 3166-1 alpha-2.'];
        }

        return $details;
    }

    /**
     * A credit note (A.11) needs `original_invoice_id` of an issued, not cancelled invoice of the organisation. The
     * sign of its prices is not published: `credit_note_sign` `positive` refuses negative prices, `negative` positive
     * ones (docs/efaktura-api-notes.md), unless the document as a whole has the right sign: a discount line of a
     * reversed invoice has the opposite one.
     *
     * @return list<array{field: string, message: string}>
     */
    private function creditNoteShape(array $input, string $org): array
    {
        $details = [];
        $original = is_string($input['original_invoice_id'] ?? null) ? $this->fake->invoice($input['original_invoice_id'], $org) : null;

        if (!isset($input['original_invoice_id'])) {
            $details[] = ['field' => 'original_invoice_id', 'message' => 'Povinné pole pre dobropis.'];
        } elseif ($original === null || !in_array($original['type'], ['invoice', 'final_invoice'], true) || $original['status'] === 'cancelled') {
            $details[] = ['field' => 'original_invoice_id', 'message' => 'Pôvodná faktúra neexistuje alebo je stornovaná.'];
        }

        $negative = $this->fake->switchValue('credit_note_sign') === 'negative';

        $items = is_array($input['items'] ?? null) ? array_values($input['items']) : [];
        [$base, $vat] = $this->totals($items, ($input['prices_include_vat'] ?? false) === true, self::exponent((string) ($input['currency'] ?? 'EUR')));
        $signed = $base + $vat !== 0 && ($base + $vat < 0) === $negative;

        foreach ($items as $i => $item) {
            $price = is_array($item) ? ($item['unit_price_gross'] ?? $item['unit_price'] ?? null) : null;

            if (!$signed && is_numeric($price) && (float) $price !== 0.0 && ((float) $price < 0) !== $negative) {
                $details[] = ['field' => "items[{$i}]." . (isset($item['unit_price_gross']) ? 'unit_price_gross' : 'unit_price'),
                    'message' => $negative ? 'Suma dobropisu musí byť záporná.' : 'Suma dobropisu musí byť kladná.'];
            }
        }

        return $details;
    }

    /** Whether a value passes a list switch: any non-empty string while it is null, else one of its values. */
    private function accepts(string $switch, mixed $value): bool
    {
        $list = $this->fake->switchValue($switch);

        if (!is_string($value) || trim($value) === '') {
            return false;
        }

        return !is_string($list) || in_array($value, array_map('trim', explode(',', $list)), true);
    }

    /**
     * Numbers, stores and answers an invoice record.
     *
     * @internal also used by FakeEfaktura::seedInvoices()
     */
    public function store(string $org, array $input): array
    {
        $state = &$this->fake->state()->organizations[$org];
        $year = substr((string) ($input['issue_date'] ?? $this->fake->today()), 0, 4);
        $number = $input['invoice_number'] ?? null;

        if ($number === null) {
            $state['numbers'][$year] = ($state['numbers'][$year] ?? 0) + 1;
            $number = $year . str_pad((string) $state['numbers'][$year], 4, '0', STR_PAD_LEFT);
        }

        $invoice = $this->build($org, $input, (string) $number);
        $state['invoices'][$invoice['id']] = $invoice;

        return $invoice;
    }

    private function build(string $org, array $input, ?string $number): array
    {
        $grossMode = ($input['prices_include_vat'] ?? false) === true;
        $currency = (string) ($input['currency'] ?? 'EUR');
        $exp = self::exponent($currency);
        [$base, $vat] = $this->totals(is_array($input['items'] ?? null) ? $input['items'] : [], $grossMode, $exp);

        $id = $number === null ? null : sprintf('5e1c0d2a-0000-4000-b000-%012d', $this->fake->nextSequence());
        $issueDate = (string) ($input['issue_date'] ?? $this->fake->today());

        return [
            'id' => $id,
            'organization_id' => $org,
            'type' => (string) ($input['type'] ?? 'invoice'),
            'status' => $number === null ? 'preview' : (($input['already_paid'] ?? false) === true ? 'paid' : 'issued'),
            'number' => $number,
            'number_prefix' => $this->fake->state()->organizations[$org]['number_prefix'],
            'variable_symbol' => $number === null ? null : substr((string) preg_replace('~\D~', '', $number), -10),
            'issue_date' => $issueDate,
            'delivery_date' => (string) ($input['delivery_date'] ?? $issueDate),
            'due_date' => (string) ($input['due_date'] ?? (new \DateTimeImmutable($issueDate))->modify('+' . (int) ($input['due_days'] ?? 14) . ' days')->format('Y-m-d')),
            'currency' => $currency,
            'order_number' => isset($input['order_number']) ? (string) $input['order_number'] : null,
            'original_invoice_id' => $input['original_invoice_id'] ?? null,
            'prices_include_vat' => $grossMode,
            'exchange_rate' => isset($input['exchange_rate']) ? (string) $input['exchange_rate'] : null,
            'exemption_reason' => isset($input['exemption_reason']) ? (string) $input['exemption_reason'] : null,
            'language' => $input['language'] ?? null,
            'payment_method' => $input['payment_method'] ?? null,
            'note' => $input['note'] ?? null,
            'total_without_vat' => round($base / 10 ** $exp, $exp),
            'vat_total' => round($vat / 10 ** $exp, $exp),
            'total' => round(($base + $vat) / 10 ** $exp, $exp),
            'customer' => is_array($input['customer'] ?? null) ? $input['customer'] : ['id' => $input['customer_id'] ?? null],
            'items' => array_values(is_array($input['items'] ?? null) ? $input['items'] : []),
            'peppol_status' => 'not_sent',
            'created_at' => $this->fake->now()->format('Y-m-d\TH:i:s\Z'),
            'payments' => [],
        ];
    }

    /**
     * The tax base and VAT of the items in cents, exactly (integers only, half away from zero): with prices without
     * VAT the base is round(quantity × price) and the VAT round(base × rate) per item (`vat_rounding = line`) or per
     * rate (`document`); with prices with VAT the gross is round(quantity × price) and the base is taken out of it.
     * How efaktura.sk really rounds is not published (docs/efaktura-api-notes.md).
     *
     * @param array<array-key, mixed> $items
     * @return array{0: int, 1: int}
     */
    private function totals(array $items, bool $grossMode, int $exp): array
    {
        $perRate = [];
        $base = 0;
        $vat = 0;
        $byLine = $this->fake->switchValue('vat_rounding') !== 'document';

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $rate = self::scaled((string) ($item['vat_rate'] ?? '0'), 4);
            $amount = self::round(self::scaled((string) ($item[$grossMode ? 'unit_price_gross' : 'unit_price'] ?? '0'), $exp) * self::scaled((string) ($item['quantity'] ?? '0'), 6), 1000000);

            if ($byLine) {
                [$lineBase, $lineVat] = self::split($amount, $rate, $grossMode);
                $base += $lineBase;
                $vat += $lineVat;
            } else {
                $perRate[$rate] = ($perRate[$rate] ?? 0) + $amount;
            }
        }

        foreach ($perRate as $rate => $amount) {
            [$rateBase, $rateVat] = self::split($amount, (int) $rate, $grossMode);
            $base += $rateBase;
            $vat += $rateVat;
        }

        return [$base, $vat];
    }

    /**
     * @param int $rate percent × 10000
     * @return array{0: int, 1: int} base and VAT of an amount
     */
    private static function split(int $amount, int $rate, bool $gross): array
    {
        if ($gross) {
            $base = self::round($amount * 1000000, 1000000 + $rate);

            return [$base, $amount - $base];
        }

        return [$amount, self::round($amount * $rate, 1000000)];
    }

    /**
     * The minor-unit digits of a currency (ISO 4217), two for the rest. Its own list: the fake also runs standalone
     * (fake-efaktura-router.php), without the kernel's CurrencyTable.
     */
    private static function exponent(string $currency): int
    {
        return match (true) {
            in_array($currency, ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) => 0,
            in_array($currency, ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'], true) => 3,
            default => 2,
        };
    }

    /** A decimal string (or number) × 10^$places as an integer, rounded half away from zero. */
    private static function scaled(string $decimal, int $places): int
    {
        if (preg_match('~^(-?)(\d+)(?:\.(\d+))?$~', trim($decimal), $m) !== 1) {
            return 0;
        }

        $fraction = str_pad($m[3] ?? '', $places + 1, '0');
        $value = (int) ($m[2] . substr($fraction, 0, $places));
        $value += (int) $fraction[$places] >= 5 ? 1 : 0;

        return $m[1] === '-' ? -$value : $value;
    }

    /** $numerator / $denominator (> 0), half away from zero. */
    private static function round(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);

        if (2 * abs($numerator % $denominator) >= $denominator) {
            $quotient += $numerator < 0 ? -1 : 1;
        }

        return $quotient;
    }

    /** `GET /v1/agent/invoices` with `limit` (≤ 1000, default 100) and `offset`; `order_number` per its switch. */
    private function listInvoices(FakeRequest $request): FakeResponse
    {
        $rows = $this->fake->invoices((string) $request->organization);
        $q = $request->query;

        if (isset($q['type'])) {
            $rows = array_values(array_filter($rows, static fn (array $r) => $r['type'] === $q['type']));
        }

        if (isset($q['order_number']) && $this->fake->switchValue('list_filter_order_number')) {
            $rows = array_values(array_filter($rows, static fn (array $r) => $r['order_number'] === (string) $q['order_number']));
        }

        $limit = max(1, min(1000, (int) ($q['limit'] ?? 100)));
        $offset = max(0, (int) ($q['offset'] ?? 0));
        $page = array_map(fn (array $r) => $this->present($r), array_slice($rows, $offset, $limit));

        return $this->fake->switchValue('data_envelope')
            ? FakeResponse::json(200, ['data' => $page, 'total' => count($rows), 'limit' => $limit, 'offset' => $offset])
            : FakeResponse::json(200, $page);
    }

    /** `GET …/pdf`: 10 a minute per organisation (A.24). */
    private function pdf(FakeRequest $request): FakeResponse
    {
        $invoice = $this->find($request);
        $window = 'org:' . $request->organization . ':pdf';

        if (!$this->fake->countWindow($window, FakeEfaktura::PDFS_PER_MINUTE)) {
            return $this->fake->windowExceeded($window, 'PDF');
        }

        $name = $invoice['number_prefix'] . $invoice['number'];

        return new FakeResponse(200, "%PDF-1.4\n% FakeEfaktura invoice {$name}\n%%EOF\n", [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $name . '.pdf"',
        ]);
    }

    /** `GET …/xml`: the UBL, `preview` until the Peppol send and `archive` after (A.12). */
    private function xml(FakeRequest $request): FakeResponse
    {
        $invoice = $this->find($request);

        if ($invoice['peppol_status'] !== 'SENT' && $this->fake->switchValue('unsent_ubl_download') === 'none') {
            return FakeResponse::error(404, 'NOT_FOUND', 'UBL nie je k dispozícii.');
        }

        $name = $invoice['number_prefix'] . $invoice['number'];
        $xml = strtr((string) file_get_contents(FakeEfaktura::fixturePath('ubl-invoice.xml')), [
            '{{ID}}' => htmlspecialchars($name, ENT_XML1),
            '{{ISSUE_DATE}}' => $invoice['issue_date'],
            '{{DUE_DATE}}' => $invoice['due_date'],
            '{{CURRENCY}}' => $invoice['currency'],
            '{{TAX_EXCLUSIVE}}' => number_format($invoice['total_without_vat'], 2, '.', ''),
            '{{TAX}}' => number_format($invoice['vat_total'], 2, '.', ''),
            '{{PAYABLE}}' => number_format($invoice['total'], 2, '.', ''),
        ]);

        return new FakeResponse(200, $xml, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="' . $name . '.xml"',
            'X-Efaktura-Ubl-Source' => $invoice['peppol_status'] === 'SENT' ? 'archive' : 'preview',
        ]);
    }

    // ---- Peppol send and payments (EF05) ---------------------------------------------------------------------

    /**
     * `POST invoices/{id}/preflight` (A.14): `send_ready` and the `repair` codes the fake was told to answer
     * (preflightRepair()). The answer's shape is not published; the fields are the spec's names.
     */
    private function preflight(FakeRequest $request): FakeResponse
    {
        $invoice = $this->find($request);
        $repair = array_values(array_map('strval', (array) ($invoice['preflight_repair'] ?? [])));

        return $this->wrapped(200, ['send_ready' => $repair === [], 'repair' => $repair]);
    }

    /**
     * `POST peppol/send/{id}` (A.13): 202 `QUEUED`. Refusals in the order the fake assumes: an invoice already sent
     * (409 `ALREADY_SENT`), an inactive Peppol account and the other Peppol network (the messages of the
     * owner-supplied docs, status by switch), the send-day rule (A.26), credits (402 flat, A.27) and, by
     * `receiver_not_registered_on`, a recipient outside Peppol.
     */
    private function send(FakeRequest $request): FakeResponse
    {
        $invoice = $this->find($request);
        $org = (string) $request->organization;
        $record = $this->fake->organization($org);
        $peppol = is_array($record['peppol_status'] ?? null) ? $record['peppol_status'] : ['status' => (string) ($record['peppol_status'] ?? '')];

        if ($invoice['peppol_status'] !== 'not_sent') {
            return FakeResponse::error(409, 'ALREADY_SENT', 'Faktúra už bola odoslaná cez Peppol.');
        }

        if ($invoice['status'] === 'cancelled') {
            return FakeResponse::error(422, 'INVOICE_CANCELLED', 'Faktúra je stornovaná.');
        }

        if (!in_array($peppol['status'] ?? null, ['enrolled', 'send_only'], true)) {
            return FakeResponse::error((int) $this->fake->switchValue('peppol_inactive_status'), 'PEPPOL_NOT_ACTIVE', 'Peppol účet nie je aktívny.');
        }

        if (isset($peppol['network']) && $peppol['network'] !== $request->environment()) {
            return FakeResponse::error((int) $this->fake->switchValue('peppol_network_status'), 'PEPPOL_NETWORK',
                'Organizácia je registrovaná v inej Peppol sieti, ako zodpovedá API kľúču.');
        }

        if (($refusal = $this->fake->sendDayRefusal($invoice, $request->environment())) !== null) {
            return $refusal;
        }

        $credits = $record['credits'] ?? null;

        if ($credits !== null && (int) $credits <= 0) {
            return FakeResponse::flat(402, 'INSUFFICIENT_CREDIT', 'Nedostatok kreditov na odoslanie cez Peppol.');
        }

        $registered = $this->receiverRegistered($invoice, $request->environment() === 'test');

        if (!$registered && $this->fake->switchValue('receiver_not_registered_on') === 'send') {
            return FakeResponse::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.');
        }

        if ($credits !== null) {
            $this->fake->state()->organizations[$org]['credits'] = (int) $credits - 1;
        }

        $stored = &$this->fake->state()->organizations[$org]['invoices'][$invoice['id']];
        $stored['peppol_status'] = 'QUEUED';
        $stored['peppol_sent_at'] = $this->fake->now()->getTimestamp();

        if (!$registered) {
            $stored['peppol_error'] ??= 'RECEIVER_NOT_REGISTERED: Príjemca nie je registrovaný v sieti Peppol.';
        }

        return $this->wrapped(202, ['id' => $invoice['id'], 'status' => 'QUEUED']);
    }

    /**
     * `GET peppol/status/{id}` (A.15): `not_sent`, `QUEUED`, then `SENT` (or `ERROR` with `error_message`)
     * `peppol_settle_seconds` after the send. DELIVERED is never answered (A.15).
     */
    private function status(FakeRequest $request): FakeResponse
    {
        $invoice = $this->find($request);

        return $this->wrapped(200, array_filter([
            'id' => $invoice['id'],
            'status' => $invoice['peppol_status'],
            'error_message' => $invoice['peppol_status'] === 'ERROR' ? (string) ($invoice['peppol_error'] ?? '') : null,
            'updated_at' => isset($invoice['peppol_sent_at']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $invoice['peppol_sent_at']) : null,
        ], static fn ($v) => $v !== null));
    }

    /**
     * `POST invoices/{id}/payments` (A.36; fields unpublished): `amount` (decimal) and the date field named by
     * `payment_date_field`. A fully paid invoice answers 422 `ALREADY_PAID` (code assumed). With
     * `payment_idempotency` on, an `Idempotency-Key` answers the stored answer again.
     */
    private function payment(FakeRequest $request): FakeResponse
    {
        $invoice = $this->find($request);
        $org = (string) $request->organization;
        $input = $request->input();
        $field = (string) $this->fake->switchValue('payment_date_field');
        $key = $this->fake->switchValue('payment_idempotency') ? ($request->headers['idempotency-key'] ?? null) : null;
        $hash = hash('sha256', (string) json_encode(self::canonical($input)));

        if ($key !== null && ($replay = $this->replay($org, 'payment:' . $key, $hash)) !== null) {
            return $replay;
        }

        $exp = self::exponent((string) ($invoice['currency'] ?? 'EUR'));
        $amount = is_numeric($input['amount'] ?? null) ? self::scaled((string) $input['amount'], $exp) : 0;
        $date = is_string($input[$field] ?? null) && preg_match('~^\d{4}-\d{2}-\d{2}$~', $input[$field]) === 1 ? $input[$field] : null;

        if ($amount <= 0 || $date === null) {
            return FakeResponse::error(422, 'VALIDATION_ERROR', 'Neplatná platba.', array_values(array_filter([
                $amount <= 0 ? ['field' => 'amount', 'message' => 'Suma musí byť kladná.'] : null,
                $date === null ? ['field' => $field, 'message' => 'Dátum je povinný.'] : null,
            ])));
        }

        if ($invoice['status'] === 'cancelled') {
            return FakeResponse::error(422, 'INVOICE_CANCELLED', 'Faktúra je stornovaná.');
        }

        $total = self::scaled(number_format((float) $invoice['total'], $exp, '.', ''), $exp);
        $paid = array_sum(array_column($invoice['payments'] ?? [], 'amount_minor'));

        if ($paid >= $total) {
            return FakeResponse::error(422, 'ALREADY_PAID', 'Faktúra je už uhradená.');
        }

        $payment = ['id' => sprintf('9a7b0c1d-0000-4000-a000-%012d', $this->fake->nextSequence()), 'amount' => round($amount / 10 ** $exp, $exp),
            $field => $date, 'created_at' => $this->fake->now()->format('Y-m-d\TH:i:s\Z'), 'amount_minor' => $amount];
        $stored = &$this->fake->state()->organizations[$org]['invoices'][$invoice['id']];
        $stored['payments'][] = $payment;
        $stored['status'] = $paid + $amount >= $total ? 'paid' : 'partially_paid';
        $response = $this->wrapped(201, array_diff_key($payment, ['amount_minor' => true]));

        if ($key !== null) {
            $this->fake->state()->idempotency[$org]['payment:' . $key] = ['hash' => $hash, 'status' => $response->status, 'body' => $response->body, 'at' => $this->fake->now()->getTimestamp()];
        }

        return $response;
    }

    /**
     * `PATCH invoices/{id}/status` (A.10): only `{"status": "cancelled"}` (storno), refused for a draft, a paid or
     * partially paid invoice and, as every PATCH, after the Peppol send. Codes assumed (docs/efaktura-api-notes.md);
     * an invoice already cancelled answers its record again.
     */
    private function changeStatus(FakeRequest $request): FakeResponse
    {
        $invoice = $this->find($request);
        $org = (string) $request->organization;

        if (($request->input()['status'] ?? null) !== 'cancelled') {
            return FakeResponse::error(400, 'VALIDATION_ERROR', 'Neplatné údaje.', [['field' => 'status', 'message' => 'Povolená hodnota: cancelled.']]);
        }

        if ($invoice['status'] === 'cancelled') {
            return $this->wrapped(200, $this->present($invoice));
        }

        $refusal = match (true) {
            in_array($invoice['status'], ['draft', 'preview'], true) => ['INVOICE_DRAFT', 'Koncept nemožno stornovať.'],
            in_array($invoice['status'], ['paid', 'partially_paid'], true) => ['INVOICE_PAID', 'Uhradenú alebo čiastočne uhradenú faktúru nemožno stornovať.'],
            $invoice['peppol_status'] !== 'not_sent' => ['ALREADY_SENT', 'Faktúru odoslanú cez Peppol nemožno meniť.'],
            default => null,
        };

        if ($refusal !== null) {
            return FakeResponse::error(422, $refusal[0], $refusal[1]);
        }

        $stored = &$this->fake->state()->organizations[$org]['invoices'][$invoice['id']];
        $stored['status'] = 'cancelled';
        $stored['cancelled_at'] = $this->fake->now()->format('Y-m-d\TH:i:s\Z');

        return $this->wrapped(200, $this->present($stored));
    }

    /** The buyer's `0245:<DIČ>` participant is registered (A.66: `9915:` in the sandbox). */
    private function receiverRegistered(array $invoice, bool $test): bool
    {
        $dic = (string) ($invoice['customer']['dic'] ?? '');

        return $dic !== '' && $this->participant('0245:' . $dic, $test)[0];
    }

    /**
     * Moves a queued send on to `SENT` or `ERROR` once `peppol_settle_seconds` passed, and returns the record.
     *
     * @internal also used by FakeEfaktura::settleSends()
     */
    public function settle(string $org, string $id): ?array
    {
        if (!isset($this->fake->state()->organizations[$org]['invoices'][$id])) {
            return null;
        }

        $stored = &$this->fake->state()->organizations[$org]['invoices'][$id];

        if ($stored['peppol_status'] === 'QUEUED'
            && (int) ($stored['peppol_sent_at'] ?? 0) + (int) $this->fake->switchValue('peppol_settle_seconds') <= $this->fake->now()->getTimestamp()) {
            $stored['peppol_status'] = isset($stored['peppol_error']) ? 'ERROR' : 'SENT';
            $this->fake->webhooks()->settled($org, $stored);
        }

        return $this->fake->state()->organizations[$org]['invoices'][$id];
    }

    // ---- Helpers --------------------------------------------------------------------------------------------

    /** A minimal valid invoice body with invented, sandbox-flagged buyer details. */
    public static function sampleInvoice(): array
    {
        return [
            'type' => 'invoice',
            'customer' => ['name' => 'Example Buyer s.r.o.', 'ico' => '99000001', 'dic' => '2099000001', 'ic_dph' => 'SK2099000001',
                'address' => ['street' => 'Testová 1', 'city' => 'Bratislava', 'postalCode' => '81101', 'country' => 'SK'], 'email' => 'buyer@example.test'],
            'made_up_details' => true,
            'items' => [['description' => 'Water filter', 'quantity' => 1, 'unit' => 'ks', 'unit_price' => 100, 'vat_rate' => 23]],
            'currency' => 'EUR',
            'order_number' => 'R-813',
        ];
    }

    private function find(FakeRequest $request): array
    {
        $org = (string) $request->organization;

        if ($this->fake->invoice($request->params['id'], $org) === null) {
            throw new FakeRejection(FakeResponse::error(404, 'NOT_FOUND', 'Faktúra neexistuje.'));
        }

        return $this->settle($org, $request->params['id']) ?? throw new FakeRejection(FakeResponse::error(404, 'NOT_FOUND', 'Faktúra neexistuje.'));
    }

    /** The record as the API shows it (without the fake's own fields). */
    private function present(array $invoice): array
    {
        if (isset($invoice['id'], $invoice['organization_id'])) {
            $invoice = $this->settle((string) $invoice['organization_id'], (string) $invoice['id']) ?? $invoice;
        }

        unset($invoice['organization_id'], $invoice['peppol_sent_at'], $invoice['peppol_error'], $invoice['preflight_repair']);
        $invoice['payments'] = array_map(static fn (array $p) => array_diff_key($p, ['amount_minor' => true]), $invoice['payments'] ?? []);

        if (!$this->fake->switchValue('invoice_payments_listed')) {
            unset($invoice['payments']);
        }

        return $invoice;
    }

    /** An invoice answer, inside `{"data": ...}` while the `data_envelope` switch is on. */
    private function wrapped(int $status, array $body): FakeResponse
    {
        return FakeResponse::json($status, $this->fake->switchValue('data_envelope') ? ['data' => $body] : $body);
    }

    private function numberTaken(string $org, string $number): bool
    {
        foreach ($this->fake->invoices($org) as $invoice) {
            if ($invoice['number'] === $number) {
                return true;
            }
        }

        return false;
    }

    /** Key order does not matter when two bodies are compared. */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
