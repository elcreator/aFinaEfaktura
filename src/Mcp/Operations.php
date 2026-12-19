<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mcp;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\WriteGate;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Documents\HoldDeadlines;
use Elcreator\aFinaEfaktura\Documents\ManualStatus;
use Elcreator\aFinaEfaktura\Export\ManualInvoice;
use Elcreator\aFinaEfaktura\Http\Redactor;
use Elcreator\aFinaEfaktura\Inbound\PollRequests;
use Elcreator\aFinaEfaktura\Inbound\SentDocuments;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Quota\QuotaBudget;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * What every aFinaEfaktura MCP tool does, as plain methods over aFina's shared admin layer: free of Laravel MCP and
 * eMCP, so permissions, arguments and the shape of every answer run in the ordinary test suite (spec §25).
 *
 * The manager is aFina's Access (its channel names the actor `mcp:<id>` in the audit trail). Reading needs
 * `afina_view`, actions `afina_manage`. An action's reason is optional: the tool asks the agent for a real one, and a
 * missing reason is kept as NULL, never as filler text. Actions run through the services of the console commands, so
 * they share their idempotency keys. Answers carry ids, counts and statuses only: no keys, secrets, raw bodies,
 * names, e-mails or addresses.
 */
final class Operations
{
    private const REASON_MAX = 500;

    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /** Changes with the package version, so connected clients re-read the tool definitions after an update. */
    public static function revision(): string
    {
        return 'afinaefaktura-' . aFinaEfakturaServiceProvider::VERSION;
    }

    /**
     * Connections with plan, quota and readiness, open reviews and deadlines, and the Peppol statuses of the
     * sent invoices. `connection` limits it to one (id or organisation id).
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    public function status(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $connections = $this->app->make(EfakturaConnections::class);
        $name = $this->text($a, 'connection', 64);

        if ($name !== '') {
            $one = $connections->resolve($name);

            if (is_string($one)) {
                throw AdminFailure::notFound($one);
            }

            $list = [$one];
        } else {
            $list = $connections->all();
        }

        $quota = $this->app->make(QuotaBudget::class);
        $reviews = $this->counts('efaktura_reviews', 'connection_id', fn ($q) => $q->where('open_marker', true));
        $deadlines = $this->counts(HoldDeadlines::TABLE, 'connection_id', fn ($q) => $q->where('status', HoldDeadlines::OPEN));
        $out = [];

        foreach ($list as $connection) {
            $usage = $quota->usage($connection);
            $credit = $quota->flags()->at($connection->id(), ConnectionFlags::INSUFFICIENT_CREDIT);
            $until = $connection->isThrottled($quota->clock()->now()) ? $connection->throttledUntil() : null;
            $out[] = [
                'connection' => $connection->id(),
                'environment' => $connection->environment(),
                'status' => $connection->status(),
                'auth_mode' => EfakturaConnections::authMode($connection),
                'organization_id' => EfakturaConnections::organizationId($connection),
                'peppol' => OrganizationSnapshots::peppolState(OrganizationSnapshots::stored($connection)),
                'plan' => $usage['plan'],
                'plan_assumed' => $usage['plan_assumed'],
                'quota' => [
                    'month' => $usage['month'],
                    'calls' => $usage['calls'],
                    'limit' => $usage['limit'],
                    'exhausted' => $quota->exhausted($connection),
                    'orders_left' => $usage['orders_left'],
                    'sends' => $usage['sends'],
                    'sends_included' => $usage['sends_included'],
                ],
                'credit_refused_at' => $credit === null ? null : Timestamp::format($credit),
                'throttled_until' => $until === null ? null : Timestamp::format($until),
                'open_reviews' => $reviews[$connection->id()] ?? 0,
                'open_deadlines' => $deadlines[$connection->id()] ?? 0,
                'peppol_statuses' => $this->peppolStatuses($connection),
            ];
        }

        return ['connections' => $out, 'open_reviews_total' => array_sum($reviews)];
    }

    /**
     * Issues the invoice of one order now (the manual trigger of `efaktura:invoice`). Issues a legal document and sends
     * it through Peppol when Peppol is expected, so it needs `confirm`.
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    public function invoiceIssue(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $order = $this->required($a, 'order', 64);
        $reason = $this->reason($a);
        $this->confirmed($a, Lang::get('mcp_invoice_confirm'));

        $result = $this->app->make(ManualInvoice::class)->issue($order, $this->access->actorId(), $reason);

        return match ($result['status']) {
            ManualInvoice::ISSUED => ['order' => $order, 'status' => ManualInvoice::ISSUED, 'number' => $result['number'], 'invoice_id' => $result['invoice_id'], 'document' => $result['document_id']],
            ManualInvoice::AMBIGUOUS => throw AdminFailure::conflict(Lang::get('console_invoice_ambiguous', ['order' => $order, 'count' => $result['count']])),
            ManualInvoice::REVIEW => throw AdminFailure::conflict(Lang::get('console_invoice_review', ['code' => $result['code'], 'message' => $result['message']]), ['review_code' => $result['code']]),
            ManualInvoice::SKIPPED => throw AdminFailure::refused(Lang::get('console_invoice_skipped', ['reason' => $result['reason']])),
            default => throw AdminFailure::refused($result['message'] . (is_string($result['remedy'] ?? null) ? ' ' . Lang::get($result['remedy']) : '')),
        };
    }

    /**
     * Queues the status poll of the connections (`efaktura:poll`). `now` (default true) polls even when nothing is due.
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    public function poll(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $name = $this->text($a, 'connection', 64);
        $reason = $this->reason($a);
        $now = !array_key_exists('now', $a) || filter_var($a['now'], FILTER_VALIDATE_BOOLEAN);

        try {
            $queued = $this->app->make(PollRequests::class)->queue($name === '' ? null : $name, $now);
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::notFound($e->getMessage());
        }

        $this->log('poll queued', ['connection' => $name === '' ? null : $name, 'now' => $now, 'queued' => $queued, 'reason' => $reason]);

        return ['queued' => $queued, 'now' => $now];
    }

    /**
     * Records a Peppol delivery state or the buyer's answer the operator knows (`efaktura:peppol:record`). The actor
     * and the reason, when there is one, go to the document's history.
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    public function peppolRecord(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $documentId = strtolower($this->required($a, 'document', 36));
        $dimension = $this->required($a, 'dimension', 16);
        $status = $this->required($a, 'status', 16);
        $reason = $this->reason($a);
        $at = $this->text($a, 'at', 40);

        if (!in_array($status, ManualStatus::ALLOWED[$dimension] ?? [], true)) {
            throw AdminFailure::invalid('status', Lang::get('record_status_refused', ['allowed' => 'delivery: delivered|failed, response: accepted|rejected']));
        }

        try {
            $time = $at === '' ? null : (strtotime($at) !== false ? new \DateTimeImmutable($at) : throw AdminFailure::invalid('at', Lang::get('record_time_invalid')));
            $document = $this->app->make(DocumentQueries::class)->find($documentId);

            if ($document === null || $document->provider !== aFinaEfakturaServiceProvider::PROVIDER) {
                throw AdminFailure::notFound(Lang::get('record_document_unknown', ['id' => $documentId]));
            }

            $done = $this->app->make(ManualStatus::class)->record($this->app->make(ConnectionRepository::class)->get($document->connectionId), $documentId,
                $dimension, $status, $this->access->actorId(), $reason ?? '', $time);
        } catch (ConnectionException) {
            throw AdminFailure::notFound(Lang::get('record_document_unknown', ['id' => $documentId]));
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid('status', $e->getMessage());
        }

        return ['document' => $done['document_id'], 'dimension' => $done['dimension'], 'status' => $done['status'], 'at' => $done['at'], 'applied' => $done['applied']];
    }

    /**
     * The sent invoices of the connection by the Peppol send state and the report state last read, and how many still
     * await a final send state (kept in the package's own table), plus the registry's current submission, delivery and
     * response states of the newest STATUS_SAMPLE sent documents (read one by one through aFina's public read API:
     * it has no count of documents by status, see tmp/kernel-gaps.md).
     *
     * @return array{send_state: array<string, int>, reporting: array<string, int>, awaiting_status: int, document_states: array<string, array<string, int>>, documents_sampled: int, documents_total: int}
     */
    /** Newest sent documents whose registry states the status tool reads. */
    private const STATUS_SAMPLE = 200;

    private function peppolStatuses(Connection $connection): array
    {
        $table = fn () => DB::table(SentDocuments::TABLE)->where('connection_id', $connection->id())->where('environment', $connection->environment());
        $group = static fn (string $column): array => $table()->whereNotNull($column)->selectRaw($column . ' as status, count(*) as n')->groupBy($column)->get()
            ->mapWithKeys(static fn (object $row) => [(string) $row->status => (int) $row->n])->all();

        $queries = $this->app->make(DocumentQueries::class);
        $ids = $table()->whereNotNull('document_id')->orderByDesc('id')->limit(self::STATUS_SAMPLE)->pluck('document_id')->all();
        $states = [DocumentStatus::SUBMISSION => [], DocumentStatus::DELIVERY => [], DocumentStatus::RESPONSE => []];

        foreach ($ids as $id) {
            foreach ($queries->find((string) $id)?->statuses ?? [] as $dimension => $status) {
                if ($status !== null && isset($states[$dimension])) {
                    $states[$dimension][(string) $status] = ($states[$dimension][(string) $status] ?? 0) + 1;
                }
            }
        }

        return [
            'send_state' => $group('state'),
            'reporting' => $group('reporting'),
            'awaiting_status' => $table()->whereNull('settled_at')->count(),
            'document_states' => $states,
            'documents_sampled' => count($ids),
            'documents_total' => $table()->whereNotNull('document_id')->count(),
        ];
    }

    /** @return array<string, int> rows per connection id */
    private function counts(string $table, string $column, callable $where): array
    {
        $query = DB::table($table);
        $where($query);

        return $query->selectRaw($column . ' as id, count(*) as n')->groupBy($column)->get()
            ->mapWithKeys(static fn (object $row) => [(string) $row->id => (int) $row->n])->all();
    }

    private function writeGate(): void
    {
        $this->gate?->check(false);
    }

    private function confirmed(array $a, string $what): void
    {
        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', $what);
        }
    }

    /** The reason as the person gave it, redacted; null when there is none (never a filler text). */
    private function reason(array $a): ?string
    {
        $reason = $this->text($a, 'reason', self::REASON_MAX);

        return $reason === '' ? null : Redactor::text($reason, [], self::REASON_MAX);
    }

    private function text(array $a, string $key, int $max): string
    {
        $value = $a[$key] ?? '';
        $value = is_scalar($value) ? trim((string) $value) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }

    private function required(array $a, string $key, int $max): string
    {
        $value = $this->text($a, $key, $max);

        if ($value === '') {
            throw AdminFailure::invalid($key, "{$key} is required.");
        }

        return $value;
    }

    /** @param array<string, mixed> $context */
    private function log(string $message, array $context): void
    {
        if ($this->app->bound('log')) {
            $this->app->make('log')->info('aFinaEfaktura: ' . $message, ['actor_id' => $this->access->actorId()] + $context);
        }
    }
}
