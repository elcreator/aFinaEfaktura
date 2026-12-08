<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;

/**
 * Turns a verified efaktura.sk webhook `{event, timestamp, data{invoiceId, state, messageId, transactionId, orgId,
 * mode, …}}` into a recorded fact and the job `efaktura.inbound` (spec §16.1). Fast: one insert and one enqueue, no
 * call to efaktura.sk.
 *
 * - An invoice event of one of the package's invoices (its K44 document): `delivered` with its `messageId` (the only
 *   source of the buyer's receipt, A.15), a failed delivery, a report state; then the job of the invoice, which reads
 *   the send status again and applies the facts. `peppol.document.sent`, `invoice.paid` and `invoice.updated` only
 *   wake the job. A time is never made up: a fact without the event's `timestamp` is not recorded.
 * - A `participant.*` event: the participant fact and the organisation job (health).
 * - Anything else, and invoices that are not the package's, are acknowledged and ignored. A body that is not such
 *   an envelope is quarantined.
 */
final class WebhookProcessor implements ConnectorWebhookProcessorInterface
{
    public function __construct(private readonly DocumentQueries $documents, private readonly InboundFacts $facts, private readonly InboundQueue $queue)
    {
    }

    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $envelope = json_decode($rawBody, true);
        $event = is_array($envelope) && is_string($envelope['event'] ?? null) ? trim($envelope['event']) : '';

        if ($event === '' || !is_array($envelope['data'] ?? null)) {
            throw new UnprocessableWebhookException('The webhook is not an efaktura.sk event.');
        }

        $data = $envelope['data'];
        $at = ProviderTime::parse($envelope['timestamp'] ?? null);
        $eventId = $webhook->eventId;

        if (WebhookEvents::participant($event)) {
            $code = self::text($data['code'] ?? ($data['error']['code'] ?? null));
            $state = WebhookEvents::participantState($event, $code);

            if ($state !== null && $at !== null) {
                $this->facts->record($connection, InboundFacts::ORGANIZATION, InboundFacts::PARTICIPANT, $state, $at, InboundFacts::SOURCE_WEBHOOK, $eventId, null, null, $code);
                $this->queue->organization($connection);
            }

            return;
        }

        $invoiceId = self::text($data['invoiceId'] ?? null);

        if (!WebhookEvents::document($event) || $invoiceId === null || preg_match('~^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,63}$~D', $invoiceId) !== 1
            || $this->documents->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $invoiceId) === null) {
            return;
        }

        if ($at !== null) {
            $this->record($connection, $invoiceId, $event, $data, $at, $eventId);
        }

        $this->queue->document($connection, $invoiceId);
    }

    /** @param array<string, mixed> $data */
    private function record(Connection $connection, string $invoiceId, string $event, array $data, \DateTimeImmutable $at, ?string $eventId): void
    {
        if (isset(WebhookEvents::REPORTS[$event])) {
            $this->facts->record($connection, $invoiceId, InboundFacts::REPORTING, WebhookEvents::REPORTS[$event], $at, InboundFacts::SOURCE_WEBHOOK, $eventId);

            return;
        }

        if ($event === WebhookEvents::DELIVERED) {
            // The receipt counts only with the access point's message id: it is the evidence kept in K44.
            $messageId = InboundFacts::bounded(self::text($data['messageId'] ?? null));

            if ($messageId !== null) {
                $this->facts->record($connection, $invoiceId, InboundFacts::DELIVERED, 'delivered', $at, InboundFacts::SOURCE_WEBHOOK, $eventId, $messageId,
                    self::text($data['transactionId'] ?? null));
            }

            return;
        }

        if ($event === WebhookEvents::FAILED) {
            $code = self::text($data['code'] ?? ($data['error']['code'] ?? null));
            $text = self::text($data['state'] ?? null) . ' ' . self::text($data['error']['message'] ?? ($data['message'] ?? null));
            $this->facts->record($connection, $invoiceId, InboundFacts::DELIVERY_FAILED, WebhookEvents::notRegistered($code, $text) ? 'not_registered' : 'failed', $at,
                InboundFacts::SOURCE_WEBHOOK, $eventId, self::text($data['messageId'] ?? null), null, $code);
        }
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : (is_int($value) ? (string) $value : null);
    }
}
