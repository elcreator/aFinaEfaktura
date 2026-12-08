<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/**
 * Webhooks, the Peppol event list and delivery evidence of FakeEfaktura (EF06; A.16, A.17, A.22, A.45, A.51, A.65):
 *
 * - `POST /webhooks {url, events, test?}` (scope `settings:update`): https only, at most 20 per organisation; the
 *   answer carries the signing secret, once. `DELETE /webhooks/{id}`. The list (FakeApi) never shows secrets;
 * - signed deliveries into an outbox (`deliveries()`): `X-Webhook-Signature: t=<unix>,v1=<HMAC-SHA256 of
 *   "t.body">`, `X-Webhook-Id`, a body `{event, timestamp, data{invoiceId, orgId, mode, …}}`. Only to active
 *   endpoints subscribed to the event and, while `webhook_test_flag_required` is on, to those whose `test` flag
 *   matches the organisation's environment. Nothing without an endpoint;
 * - what emits: a send settling (`peppol.document.sent` / `.failed`), the buyer's access point receiving it
 *   (`peppol.document.delivered` `peppol_deliver_seconds` after `SENT`, or deliverInvoice()), the tax authority's
 *   report (`fs_report_seconds` after `SENT`, or fsReport()), and enrolment (`participant.failed` for the tokens
 *   `…dead` and `…beef`, `participant.activated` otherwise). tick() moves the clock-driven ones on;
 * - `GET /peppol/events?from&to&limit` (from 2027): the report events of the window, oldest first, cut at `limit`
 *   with `X-Events-Truncated: true`; `GET /peppol/sent/{id}/evidence` after `SENT` while `evidence_available`.
 */
final class FakeWebhooks
{
    public const MAX_ENDPOINTS = 20;
    public const SIGNATURE = 'X-Webhook-Signature';

    public function __construct(private readonly FakeEfaktura $fake)
    {
    }

    public function register(): void
    {
        $this->fake
            ->route('POST', '/webhooks', $this->create(...), true, 'settings:update')
            ->route('DELETE', '/webhooks/{id}', $this->delete(...), true, 'settings:update')
            ->route('GET', '/peppol/events', $this->events(...), true, 'invoice:read')
            ->route('GET', '/peppol/sent/{id}/evidence', $this->evidence(...), true, 'invoice:read');
    }

    private function create(FakeRequest $request): FakeResponse
    {
        $input = $request->input();
        $org = (string) $request->organization;
        $url = is_string($input['url'] ?? null) ? $input['url'] : '';
        $events = is_array($input['events'] ?? null) ? array_values(array_filter($input['events'], 'is_string')) : [];

        if (!str_starts_with(strtolower($url), 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return FakeResponse::error(400, 'VALIDATION_ERROR', 'URL musí používať HTTPS.', [['field' => 'url', 'message' => 'Must be https.']]);
        }

        if ($events === []) {
            return FakeResponse::error(400, 'VALIDATION_ERROR', 'Zoznam udalostí je prázdny.', [['field' => 'events', 'message' => 'Required.']]);
        }

        if (count($this->fake->organization($org)['webhooks'] ?? []) >= self::MAX_ENDPOINTS) {
            return FakeResponse::error(422, 'WEBHOOK_LIMIT', 'Dosiahli ste maximálny počet webhookov.');
        }

        $sequence = $this->fake->nextSequence();
        $hook = ['id' => sprintf('wh-%04d', $sequence), 'url' => $url, 'events' => $events, 'active' => true, 'test' => ($input['test'] ?? false) === true,
            'secret' => 'whsec_' . hash('sha256', 'fake-webhook-' . $org . '-' . $sequence)];
        $this->fake->state()->organizations[$org]['webhooks'][] = $hook;

        return FakeResponse::json(201, ['data' => $hook]);
    }

    private function delete(FakeRequest $request): FakeResponse
    {
        $org = (string) $request->organization;
        $hooks = $this->fake->organization($org)['webhooks'] ?? [];
        $left = array_values(array_filter($hooks, static fn (array $h) => $h['id'] !== $request->params['id']));

        if (count($left) === count($hooks)) {
            return FakeResponse::error(404, 'NOT_FOUND', 'Webhook neexistuje.');
        }

        $this->fake->state()->organizations[$org]['webhooks'] = $left;

        return new FakeResponse(204, '');
    }

    private function events(FakeRequest $request): FakeResponse
    {
        $org = (string) $request->organization;
        $from = self::time($request->query['from'] ?? null);
        $to = self::time($request->query['to'] ?? null);
        $limit = max(1, min(1000, (int) ($request->query['limit'] ?? 1000)));

        if ($from === null || $to === null) {
            return FakeResponse::error(400, 'VALIDATION_ERROR', 'Parametre from a to sú povinné.');
        }

        $field = (string) $this->fake->switchValue('events_invoice_field');
        $param = $this->fake->switchValue('events_continuation');
        $after = is_string($param) && is_string($request->query[$param] ?? null) ? $request->query[$param] : null;
        $rows = array_values(array_filter($this->fake->organization($org)['events'] ?? [], static fn (array $e) => $e['at'] >= $from && $e['at'] <= $to
            && ($after === null || $e['at'] > $from || strcmp((string) $e['id'], $after) > 0)));
        usort($rows, static fn (array $a, array $b) => [$a['at'], $a['id']] <=> [$b['at'], $b['id']]);
        $truncated = count($rows) > $limit;
        // What was served, for a test to tell that paging skipped nothing.
        array_push($this->fake->state()->servedEvents, ...array_column(array_slice($rows, 0, $limit), 'id'));
        $rows = array_map(static fn (array $e) => ['id' => $e['id'], 'type' => $e['type'], $field => $e['invoice_id'], 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $e['at'])],
            array_slice($rows, 0, $limit));

        return FakeResponse::json(200, ['data' => $rows], $truncated ? ['X-Events-Truncated' => 'true'] : []);
    }

    private function evidence(FakeRequest $request): FakeResponse
    {
        $org = (string) $request->organization;
        $invoice = $this->fake->invoice($request->params['id'], $org);

        if ($invoice === null || ($invoice['peppol_status'] ?? null) !== 'SENT' || !$this->fake->switchValue('evidence_available')) {
            return FakeResponse::error(404, 'NOT_FOUND', 'Doklad o doručení neexistuje.');
        }

        return FakeResponse::json(200, ['data' => array_filter([
            'invoice_id' => $invoice['id'],
            'as4_receipt' => ['message_id' => self::messageId($invoice['id']), 'received_at' => gmdate('Y-m-d\TH:i:s\Z', (int) ($invoice['peppol_sent_at'] ?? 0))],
            'delivered_at' => isset($invoice['peppol_delivered']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $invoice['peppol_delivered']) : null,
        ], static fn ($v) => $v !== null)]);
    }

    // ---- Emitting -------------------------------------------------------------------------------------------

    /**
     * A send that settled (FakeApi::settle()): `peppol.document.sent` or `.failed`, and the clock-driven delivery
     * and report scheduled.
     *
     * @param array<string, mixed> $invoice
     */
    public function settled(string $org, array $invoice): void
    {
        $stored = &$this->fake->state()->organizations[$org]['invoices'][$invoice['id']];
        $now = $this->fake->now()->getTimestamp();

        if ($invoice['peppol_status'] === 'SENT') {
            // A null switch: it never comes by itself.
            foreach (['peppol_deliver_due' => 'peppol_deliver_seconds', 'fs_report_due' => 'fs_report_seconds'] as $due => $switch) {
                $seconds = $this->fake->switchValue($switch);

                if ($seconds !== null) {
                    $stored[$due] = $now + (int) $seconds;
                }
            }
            $this->emit($org, 'peppol.document.sent', ['invoiceId' => $invoice['id'], 'state' => 'SENT']);

            return;
        }

        $error = (string) ($invoice['peppol_error'] ?? '');
        $code = str_contains($error, 'RECEIVER_NOT_REGISTERED') ? 'RECEIVER_NOT_REGISTERED' : 'DELIVERY_FAILED';
        $this->emit($org, 'peppol.document.failed', ['invoiceId' => $invoice['id'], 'state' => 'ERROR', 'error' => ['code' => $code, 'message' => $error]]);
    }

    /** The buyer's access point received the invoice: `peppol.document.delivered` with the AS4 message id. */
    public function delivered(string $org, string $id): void
    {
        $this->known($org, $id);
        $stored = &$this->fake->state()->organizations[$org]['invoices'][$id];

        if (isset($stored['peppol_delivered'])) {
            return;
        }

        $stored['peppol_delivered'] = $this->fake->now()->getTimestamp();
        $this->emit($org, 'peppol.document.delivered', ['invoiceId' => $id, 'state' => 'DELIVERED', 'messageId' => self::messageId($id),
            'transactionId' => 'tx-' . substr(hash('sha256', $id), 0, 16)]);
    }

    /** The tax authority's report of the invoice: an event in the list, and the webhook in the switch's spelling. */
    public function reported(string $org, string $id, string $status = 'accepted'): void
    {
        $this->known($org, $id);

        if (!in_array($status, ['submitted', 'accepted', 'rejected', 'failed'], true)) {
            throw new \InvalidArgumentException('Unknown report status.');
        }
        $now = $this->fake->now()->getTimestamp();
        $sequence = $this->fake->nextSequence();
        $this->fake->state()->organizations[$org]['events'][] = ['id' => sprintf('ev-%06d', $sequence), 'type' => 'fs_report.' . $status, 'invoice_id' => $id, 'at' => $now];
        $this->fake->state()->organizations[$org]['invoices'][$id]['fs_report'] = $status;
        $event = $this->fake->switchValue('fs_report_event_style') === 'events' ? 'fs_report.' . $status : 'peppol.document.fs_report_' . $status;
        $this->emit($org, $event, ['invoiceId' => $id, 'state' => strtoupper($status)]);
    }

    /** A participant event of the organisation (enrolment, reception moved). */
    public function participant(string $org, string $event, ?string $code = null): void
    {
        $this->emit($org, $event, array_filter(['participantId' => $this->fake->organization($org)['peppol_status']['participant_id'] ?? null, 'code' => $code]));
    }

    /** Moves the clock-driven events on: settles sends, then delivers and reports what is due. */
    public function tick(string $org): void
    {
        $this->fake->settleSends($org);
        $now = $this->fake->now()->getTimestamp();

        foreach ($this->fake->organization($org)['invoices'] ?? [] as $id => $invoice) {
            if (($invoice['peppol_status'] ?? null) !== 'SENT') {
                continue;
            }

            if (!isset($invoice['peppol_delivered']) && isset($invoice['peppol_deliver_due']) && $invoice['peppol_deliver_due'] <= $now) {
                $this->delivered($org, (string) $id);
            }

            if (!isset($invoice['fs_report']) && isset($invoice['fs_report_due']) && $invoice['fs_report_due'] <= $now) {
                $this->reported($org, (string) $id, (string) $this->fake->switchValue('fs_report_outcome'));
            }
        }
    }

    /**
     * Signs and queues one delivery per matching endpoint.
     *
     * @param array<string, mixed> $data
     */
    public function emit(string $org, string $event, array $data): void
    {
        $record = $this->fake->organization($org);
        $test = $record['environment'] === 'test';
        $mode = $test ? 'test' : $this->fake->switchValue('webhook_live_mode');
        $data = ['orgId' => $org] + $data + array_filter(['mode' => $mode], static fn ($v) => $v !== null && $v !== '');
        $now = $this->fake->now();

        foreach ($record['webhooks'] ?? [] as $hook) {
            if (!($hook['active'] ?? true) || !self::subscribed($hook['events'] ?? [], $event)
                || ($this->fake->switchValue('webhook_test_flag_required') && (bool) ($hook['test'] ?? false) !== $test) || !isset($hook['secret'])) {
                continue;
            }

            $id = sprintf('whd-%06d', $this->fake->nextSequence());
            $body = (string) json_encode(['event' => $event, 'timestamp' => $now->format('Y-m-d\TH:i:s.v\Z'), 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->fake->state()->deliveries[] = ['id' => $id, 'org' => $org, 'webhook_id' => $hook['id'], 'url' => $hook['url'], 'event' => $event, 'body' => $body,
                'headers' => self::headers($id, $event, $body, (string) $hook['secret'], $now->getTimestamp()), 'attempts' => 1];
        }
    }

    /**
     * Delivers again: with `webhook_resign_retries` signed at the current time, else with the first signature.
     *
     * @return array<string, mixed>|null the delivery
     */
    public function redeliver(string $id): ?array
    {
        foreach ($this->fake->state()->deliveries as $i => $delivery) {
            if ($delivery['id'] !== $id) {
                continue;
            }

            $secret = null;

            foreach ($this->fake->state()->organizations[$delivery['org']]['webhooks'] ?? [] as $hook) {
                $secret = $hook['id'] === $delivery['webhook_id'] ? (string) $hook['secret'] : $secret;
            }

            if ($this->fake->switchValue('webhook_resign_retries') && $secret !== null) {
                $delivery['headers'] = self::headers($id, $delivery['event'], $delivery['body'], $secret, $this->fake->now()->getTimestamp());
            }

            $delivery['attempts']++;
            $this->fake->state()->deliveries[$i] = $delivery;

            return $delivery;
        }

        return null;
    }

    /** @return list<array<string, mixed>> the deliveries not taken before, in order; they stay listed in deliveries() */
    public function take(): array
    {
        $taken = [];

        foreach ($this->fake->state()->deliveries as $i => $delivery) {
            if (!($delivery['taken'] ?? false)) {
                $this->fake->state()->deliveries[$i]['taken'] = true;
                $taken[] = $delivery;
            }
        }

        return $taken;
    }

    /** @return array<string, string> */
    public static function headers(string $id, string $event, string $body, string $secret, int $t): array
    {
        return [
            'Content-Type' => 'application/json',
            self::SIGNATURE => 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, $secret),
            'X-Webhook-Id' => $id,
            'X-Webhook-Event' => $event,
        ];
    }

    public static function messageId(string $invoiceId): string
    {
        return 'as4-' . substr(hash('sha256', 'message-' . $invoiceId), 0, 24) . '@ap.efaktura.example.test';
    }

    private function known(string $org, string $id): void
    {
        if ($this->fake->invoice($id, $org) === null) {
            throw new \InvalidArgumentException('Unknown invoice.');
        }
    }

    /** @param list<string> $patterns `invoice.*`-style globs */
    private static function subscribed(array $patterns, string $event): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '*' || $pattern === $event || (str_ends_with($pattern, '.*') && str_starts_with($event, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    private static function time(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$~D', $value) !== 1) {
            return null;
        }

        return (new \DateTimeImmutable($value))->getTimestamp();
    }
}
