<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Documents;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Http\Redactor;
use Elcreator\aFinaEfaktura\Support\Actor;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Support\Facades\DB;

/**
 * A delivery state or the buyer's answer recorded by the operator (`efaktura.peppol.record`, spec §14.5, §25):
 * efaktura.sk's API gives no buyer response (A.46), and a delivery may be known from efaktura.sk's UI only.
 *
 * - Only `delivery: delivered|failed` and `response: accepted|rejected`: a hand-made submission state would open the
 *   payment gate, and the alternative path's `delivery: sent` needs the buyer's consent (NoRecipientActions).
 * - `source: operator`, the actor and the reason (redacted, at most 191 characters) go to K44. The reason is
 *   required except for an `mcp:` actor, whose missing reason is kept as NULL.
 * - `$at` is the time efaktura.sk shows, now by default, never in the future. K44 keeps a record older than the
 *   dimension's current state in its history only (`stale`); a provider event older than this record is history
 *   too, so give the real time.
 * - A buyer's rejection changes nothing on the invoice: a correction is a credit note, the seller's decision.
 */
final class ManualStatus
{
    public const OPERATION = 'efaktura.peppol.record';

    /** What may be recorded by hand, per K44 dimension. */
    public const ALLOWED = [
        DocumentStatus::DELIVERY => [DocumentStatus::DELIVERED, DocumentStatus::FAILED],
        DocumentStatus::RESPONSE => [DocumentStatus::ACCEPTED, DocumentStatus::REJECTED],
    ];

    public function __construct(
        private readonly DocumentQueries $queries,
        private readonly DocumentRegistry $registry,
        private readonly Clock $clock,
    ) {
    }

    /** @return array{document_id: string, dimension: string, status: string, at: string, applied: bool} */
    public function record(Connection $connection, string $documentId, string $dimension, string $status, string $actor, string $reason, ?\DateTimeImmutable $at = null): array
    {
        $actor = Actor::check($actor);
        $reason = trim($reason);

        // Only an agent (the MCP channel) may leave the reason out: it is stored as NULL, never as filler text.
        if ($reason === '' && !str_starts_with($actor, 'mcp:')) {
            throw new \InvalidArgumentException(Lang::get('operator_reason_missing'));
        }

        if (!in_array($status, self::ALLOWED[$dimension] ?? [], true)) {
            throw new \InvalidArgumentException(Lang::get('record_status_refused', ['allowed' => 'delivery: delivered|failed, response: accepted|rejected']));
        }

        $now = $this->clock->now();
        $at ??= $now;

        if ($at->getTimestamp() > $now->getTimestamp()) {
            throw new \InvalidArgumentException(Lang::get('record_time_future'));
        }

        $known = $this->queries->find($documentId);

        if ($known === null || $known->provider !== aFinaEfakturaServiceProvider::PROVIDER || $known->connectionId !== $connection->id()
            || $known->environment !== $connection->environment()) {
            throw new \InvalidArgumentException(Lang::get('record_document_unknown', ['id' => $documentId]));
        }

        // Staleness is decided on the row read under the invoice lock, so a concurrent update cannot skew the outcome.
        $stale = false;
        $document = $known;

        DB::connection()->transaction(function () use ($connection, $known, $dimension, $status, $actor, $reason, $at, &$stale, &$document): void {
            DocumentRecorder::lock($connection->id(), $known->externalId);
            $document = $this->queries->find($known->id) ?? $known;
            $stale = DocumentRecorder::stale($document, $dimension, $at);
            $this->registry->transition($document->id, new StatusReport($dimension, $status, $at, $reason === '' ? null : Redactor::text($reason, [], 191), 'operator', $actor));
        });

        return ['document_id' => $document->id, 'dimension' => $dimension, 'status' => $status, 'at' => Timestamp::format($at), 'applied' => !$stale];
    }
}
