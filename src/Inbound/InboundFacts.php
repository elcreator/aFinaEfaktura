<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * What a verified webhook or the Peppol event list said that efaktura.sk's API does not answer again
 * (`efaktura_inbound_facts`): the buyer's access point received the invoice (only a webhook tells, A.15), the
 * delivery failed, the tax authority's report state, and the organisation's Peppol participant. Written by the
 * webhook processor and the poller, applied by the job `efaktura.inbound` in the order of the provider's times, and
 * marked applied. The same fact twice is one row, so a redelivery changes nothing (identity()); two deliveries under
 * different message ids are two rows, so the conflict between them is seen.
 */
final class InboundFacts
{
    public const TABLE = 'efaktura_inbound_facts';

    public const DELIVERED = 'delivered';
    public const DELIVERY_FAILED = 'delivery_failed';
    public const REPORTING = 'reporting';
    public const PARTICIPANT = 'participant';

    public const OUTCOME_APPLIED = 'applied';
    // Older than the state K44 held: recorded, without effect.
    public const OUTCOME_STALE = 'stale';

    public const SOURCE_WEBHOOK = 'webhook';
    public const SOURCE_EVENTS = 'events';

    /** The organisation's own facts carry no invoice. */
    public const ORGANIZATION = '';

    /** @param bool $eventIdentity `webhooks.event_identity` (U): the provider's event id names a fact */
    public function __construct(private readonly ?string $db = null, private readonly bool $eventIdentity = false)
    {
    }

    /**
     * What makes two facts one. By default the invoice, kind, state, provider time and message id: a webhook and the
     * event list telling the same report give one row, as their event ids differ. With `$eventIdentity` the provider's
     * event id alone, when the fact has one.
     */
    public function identity(string $invoiceId, string $kind, string $status, string $occurredAt, ?string $messageId, ?string $eventId): string
    {
        $parts = $this->eventIdentity && $eventId !== null && $eventId !== '' ? ['event', $eventId] : ['fact', $invoiceId, $kind, $status, $occurredAt, (string) $messageId];

        return hash('sha256', (string) json_encode($parts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return bool whether the fact is new */
    public function record(Connection $connection, string $invoiceId, string $kind, string $status, \DateTimeImmutable $at, string $source,
        ?string $eventId = null, ?string $messageId = null, ?string $transactionId = null, ?string $code = null): bool
    {
        $occurredAt = Timestamp::format($at);
        $messageId = self::bounded($messageId);
        $eventId = self::bounded($eventId);

        return $this->table()->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'invoice_id' => $invoiceId,
            'kind' => $kind,
            'status' => $status,
            'occurred_at' => $occurredAt,
            'message_id' => $messageId,
            'transaction_id' => self::bounded($transactionId),
            'code' => $code !== null && preg_match('~^[A-Za-z][A-Za-z0-9_.\-]{0,63}$~', $code) === 1 ? $code : null,
            'source' => $source,
            'event_id' => $eventId,
            'identity' => $this->identity($invoiceId, $kind, $status, $occurredAt, $messageId, $eventId),
            'created_at' => gmdate(SentDocuments::FORMAT),
        ]) === 1;
    }

    /**
     * Facts not applied yet, oldest provider time first.
     *
     * @return list<object>
     */
    public function pending(string $connectionId, string $invoiceId): array
    {
        return $this->table()->where(['connection_id' => $connectionId, 'invoice_id' => $invoiceId])->whereNull('applied_at')
            ->orderBy('occurred_at')->orderBy('id')->get()->all();
    }

    /** The latest fact of a kind by provider time, applied or not. */
    public function latest(string $connectionId, string $invoiceId, string $kind): ?object
    {
        return $this->table()->where(['connection_id' => $connectionId, 'invoice_id' => $invoiceId, 'kind' => $kind])
            ->orderByDesc('occurred_at')->orderByDesc('id')->first();
    }

    /** @param list<int> $ids */
    public function applied(array $ids, string $outcome = self::OUTCOME_APPLIED): void
    {
        if ($ids !== []) {
            $this->table()->whereIn('id', $ids)->whereNull('applied_at')->update(['applied_at' => gmdate(SentDocuments::FORMAT), 'outcome' => $outcome]);
        }
    }

    /** An id as given, or null: one that does not fit is never cut into another id. */
    public static function bounded(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === null || $value === '' || strlen($value) > 191 || preg_match('~[\x00-\x1F\x7F]~', $value) === 1 ? null : $value;
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table(self::TABLE);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
