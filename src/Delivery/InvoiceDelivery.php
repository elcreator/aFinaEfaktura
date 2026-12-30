<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotTheIssuer;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteIssuer;
use Elcreator\aFinaEfaktura\Refunds\OrderCancellations;
use Elcreator\aFinaEfaktura\Refunds\RefundPart;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * What the consumers of a connection do with an event (spec §4.1, §4.2, §10.3):
 *
 * - rule 1: an event the package published itself is acknowledged and nothing else;
 * - rule 2: a capture efaktura.sk is the provider of (an incoming payment efaktura.sk recorded, a later card) issues
 *   nothing and posts nothing back;
 * - the order is read through the order port, never from the event, and only an order of the configured
 *   `orders.commerce_source` (when set) is handled;
 * - an order aFina gave to another service, or to none yet, ends with aFina's own outcome (NotTheIssuer);
 * - a review is raised and the delivery acknowledged; every other error goes through OutcomeMapper.
 */
final class InvoiceDelivery
{
    private const MIGRATION_RETRY_SECONDS = 300;

    public const SOURCE = 'afinaefaktura';

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly EfakturaClients $clients,
        private readonly OrderReader $orders,
        private readonly InvoiceExporter $exporter,
        private readonly OutcomeMapper $mapper,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly ?CreditNoteIssuer $credits = null,
        private readonly ?OrderCancellations $cancellations = null,
    ) {
    }

    /**
     * `refunds.v1` (spec §13.1): each order part of a refund becomes a credit note on that order's invoice. Several
     * orders are each taken on their own, as the captures of several orders are (several()): a part that waits or
     * needs a person holds back none of the others, and a part done is found by its ref when the event runs again.
     */
    public function refund(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        // Between the update of aFina and its migrations nobody can tell such a refund, and a correction cannot be taken back.
        if ($event->source === 'afina' && class_exists(MirroredRefunds::class) && !MirroredRefunds::installed(DB::connection())) {
            return $this->mapper->map(new WaitingFor(WaitingFor::AWAITING_AFINA_MIGRATION, "aFina's migrations have not run, so it cannot tell whether the refund needs a correction.",
                [['source' => 'afina', 'entity_type' => 'payment', 'entity_id' => $event->source_entity_id]], wakeAt: Carbon::now()->addSeconds(self::MIGRATION_RETRY_SECONDS)));
        }

        // Money an accounting service took away, taken out of aFina too: nothing was sold back. An aFina before 0.1.96 cannot tell.
        if (class_exists(MirroredRefunds::class) && (new MirroredRefunds())->follows($event)) {
            return DeliveryOutcome::succeeded(['skipped' => 'follows_accounting_service']);
        }

        $connection = $this->connections->get($connectionId);

        try {
            if ($this->credits === null) {
                return DeliveryOutcome::succeeded(['skipped' => 'not_wired']);
            }

            $parts = RefundPart::fromEvent($event);
            $credit = fn (RefundPart $part): array => $this->ourSource($connection, $part->commerceSource)
                ? $this->credits->refund($connection, $part, $this->clients->forConnection($connection))
                : ['skipped' => 'other_source', 'order_local_id' => $part->orderLocalId];

            if (count($parts) === 1) {
                return DeliveryOutcome::succeeded($credit($parts[0]));
            }

            return $this->several($connection, array_map(static fn (RefundPart $p) => [$p->commerceSource, $p->orderLocalId, static fn () => $credit($p)], $parts));
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /** `payments.v1`: a capture issues the invoice (`on_payment`) and is posted as a payment on it. */
    public function payment(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);

        try {
            $captures = Capture::fromEvent($event);

            if (($captures[0] ?? null)?->provider === 'efaktura') {
                return DeliveryOutcome::succeeded(['skipped' => 'efaktura_capture']);
            }

            if ($captures === []) {
                return DeliveryOutcome::succeeded(['skipped' => 'no_order']);
            }

            if (count($captures) === 1) {
                return DeliveryOutcome::succeeded($this->capture($connection, $captures[0]));
            }

            return $this->several($connection, array_map(fn (Capture $c): array => [$c->commerceSource, $c->orderLocalId, fn (): array => $this->capture($connection, $c)], $captures));
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /**
     * A payment or a refund of several orders: each order on its own, so one that waits or fails holds back none of the others.
     * An order that fails permanently gets a review on its own subject with the failure's code (durable and visible),
     * and the event still parks on the subjects of the waiting orders, including those parked on a review (held for
     * Peppol), so resolving that review resumes them; it fails permanently only when none is left waiting. A failure
     * that may pass retries the whole event. When it runs again, the orders already done are found by their references
     * and payments, without a write to efaktura.sk.
     *
     * @param list<array{0: string, 1: string, 2: \Closure(): array<string, mixed>}> $orders each order's source, id and delivery
     */
    private function several(Connection $connection, array $orders): DeliveryOutcome
    {
        $receipts = [];
        $waits = [];
        $retry = null;
        $permanent = null;

        foreach ($orders as [$source, $localId, $deliver]) {
            try {
                $receipts[] = $deliver();
            } catch (WaitingFor $e) {
                $waits[] = $e;
                $receipts[] = ['order_local_id' => $localId, 'waiting' => $e->errorCode];
            } catch (NotTheIssuer $e) {
                if ($e->other()) {
                    $receipts[] = ['order_local_id' => $localId] + (array) $e->outcome()->receipt;

                    continue;
                }

                $waits[] = new WaitingFor($e->errorCode, $e->getMessage(), $e->decision->wakeOn(), $e->remedy());
                $receipts[] = ['order_local_id' => $localId, 'waiting' => $e->errorCode];
            } catch (ReviewRequired $e) {
                $settled = $this->reviews->settle($e, $connection);

                if ($settled->kind === DeliveryOutcome::PARKED) {
                    $order = ['source' => $source, 'entity_type' => 'order', 'entity_id' => $localId];
                    $waits[] = new WaitingFor($e->errorCode, $e->getMessage(),
                        [$order, ...array_map(static fn ($w) => is_array($w) ? $w : $w->toArray(), $settled->wakeOn)]);
                    $receipts[] = ['order_local_id' => $localId, 'waiting' => $e->errorCode];

                    continue;
                }

                $receipts[] = ['order_local_id' => $localId] + (array) $settled->receipt;
            } catch (\Throwable $e) {
                $outcome = $this->fail($connection, $e);

                if ($outcome->kind !== DeliveryOutcome::PERMANENT) {
                    $retry ??= $outcome;

                    continue;
                }

                $permanent ??= $outcome;
                $code = strtoupper((string) $outcome->code);
                $code = preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) === 1 ? $code : 'DELIVERY_FAILED';
                $item = $this->reviews->raise($connection->id(), $connection->environment(), $code,
                    ReviewQueue::subject('order:' . rawurlencode($source) . ':' . rawurlencode($localId)), ['order_id' => $localId]);
                $receipts[] = ['order_local_id' => $localId, 'failed' => $code, 'review_id' => $item->id];
            }
        }

        if ($retry !== null) {
            return $retry;
        }

        if ($waits !== []) {
            $wakeOn = array_values(array_unique(array_merge(...array_map(static fn (WaitingFor $w) => $w->wakeOn, $waits)), SORT_REGULAR));

            return $this->mapper->map(new WaitingFor($waits[0]->errorCode, implode(' ', array_map(static fn (WaitingFor $w) => $w->getMessage(), $waits)), $wakeOn, $waits[0]->remedy()));
        }

        return $permanent ?? DeliveryOutcome::succeeded(['orders' => $receipts]);
    }

    /**
     * `orders.v1`: a cancelled or deleted order with an invoice goes to the table of §13.3 (any trigger); under
     * `on_status` an order reaching one of `invoice.supply_statuses` issues its invoice.
     */
    public function order(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);
        $onStatus = (string) $this->settings->get($connection, 'invoice.trigger', InvoiceExporter::ON_PAYMENT) === InvoiceExporter::ON_STATUS;

        if (!$onStatus && $this->cancellations === null) {
            return DeliveryOutcome::succeeded(['skipped' => 'trigger']);
        }

        if ($event->source_entity_type !== 'order' || !$this->ourSource($connection, $event->source)) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
        }

        try {
            $cancelled = $this->cancelled($connection, $event->source, $event->source_entity_id);

            if ($cancelled !== null) {
                return DeliveryOutcome::succeeded($cancelled);
            }
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }

        if (!$onStatus) {
            return DeliveryOutcome::succeeded(['skipped' => 'trigger']);
        }

        try {
            try {
                $triggerAt = Timestamp::parse($event->occurred_at);
                $triggerAt = $triggerAt === null ? null : \DateTimeImmutable::createFromInterface($triggerAt);
                if ($this->exporter->invoiced($connection, $event->source, $event->source_entity_id)) {
                    return DeliveryOutcome::succeeded($this->invoicedOrder($connection, $event->source, $event->source_entity_id, InvoiceExporter::ON_STATUS, null, $triggerAt));
                }

                $order = $this->orders->read($connection, $event->source_entity_id);
            } catch (OrderRefused $e) {
                // Most updates of a cancelled, deleted or unknown order are no invoice trigger at all.
                if (in_array($e->errorCode, [OrderRefused::ORDER_CANCELLED, OrderRefused::ORDER_DELETED, OrderRefused::ORDER_NOT_FOUND], true)) {
                    return DeliveryOutcome::succeeded(['skipped' => strtolower($e->errorCode)]);
                }

                throw $e;
            }

            if ($order->source !== $event->source) {
                return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
            }

            if (!$this->orders->supplied($connection, $order)) {
                return DeliveryOutcome::succeeded(['skipped' => 'status']);
            }

            return DeliveryOutcome::succeeded($this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_STATUS, null, $triggerAt));
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /**
     * The §13.3 receipt of a cancelled, deleted or vanished order that has its invoice reference, or of one whose
     * invoice was cancelled before it became active again; null for any other.
     *
     * @return array<string, mixed>|null
     */
    private function cancelled(Connection $connection, string $source, string $localId): ?array
    {
        $state = ['deleted'];

        if ($this->cancellations === null || !$this->exporter->invoiced($connection, $source, $localId)) {
            return null;
        }

        try {
            $order = $this->orders->readAny($connection, $localId);

            if ($order->source !== $source) {
                return null;
            }

            $state = $this->orders->state($connection, $order);
        } catch (OrderRefused $e) {
            // Gone from the shop: deleted, and the invoice reference (kept by source and id) still names its invoice.
            if ($e->errorCode !== OrderRefused::ORDER_NOT_FOUND) {
                return null; // the order's own refusal is handled as before
            }
        }

        $client = $this->clients->forConnection($connection);

        if ($state === []) {
            return $this->cancellations->active($connection, $order, $client);
        }

        if ($state !== ['cancelled']) {
            return $this->cancellations->cancelled($connection, $source, $localId, $client);
        }

        if ($this->cancellations->auto($connection) && !$this->cancellations->recorded($connection, $source, $localId)) {
            $this->settleCreate($connection, $source, $localId, $client);
        }

        return $this->cancellations->cancelled($connection, $source, $localId, $client, true);
    }

    /**
     * An invoice whose create lost its answer, or was not recorded yet, is found and recorded first, under any trigger:
     * the hold gate stops it before a send. One issued by a capture is left to that capture's delivery: it is paid.
     *
     * @throws EfakturaException while it is not known
     */
    private function settleCreate(Connection $connection, string $source, string $localId, EfakturaClient $client): void
    {
        $earlier = $this->exporter->earlierCreate($connection, $source, $localId);

        if ($earlier === null || ($earlier->buildContext['trigger'] ?? InvoiceExporter::ON_PAYMENT) === InvoiceExporter::ON_PAYMENT) {
            return;
        }

        try {
            $this->exporter->exportInvoiced($connection, $this->orders, $source, $localId, $client, InvoiceExporter::ON_STATUS);
        } catch (ReviewRequired $e) {
            if ($e->errorCode !== ReviewRequired::ORDER_CHANGED_AFTER_ISSUE) {
                throw $e;
            }
        }
    }

    /** @return array<string, mixed> */
    private function capture(Connection $connection, Capture $capture): array
    {
        if (!$this->ourSource($connection, $capture->commerceSource)) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        if ($this->exporter->invoiced($connection, $capture->commerceSource, $capture->orderLocalId)) {
            $receipt = $this->invoicedOrder($connection, $capture->commerceSource, $capture->orderLocalId, InvoiceExporter::ON_PAYMENT, $capture, null);

            return in_array($receipt['skipped'] ?? null, ['invoice_cancelled', 'invoice_credited'], true) && $this->cancellations !== null
                ? $this->cancellations->paidAfter($connection, $capture->commerceSource, $capture->orderLocalId, $receipt, $capture->money->amount_minor) : $receipt;
        }

        $order = $this->orders->read($connection, $capture->orderLocalId);

        // The order port takes no source: an order of another shop with the same id is not this order.
        if ($order->source !== $capture->commerceSource) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        return $this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_PAYMENT, $capture);
    }

    /**
     * @return array<string, mixed>
     * @throws OrderRefused
     */
    private function invoicedOrder(Connection $connection, string $source, string $localId, string $trigger, ?Capture $capture, ?\DateTimeImmutable $triggerAt): array
    {
        return $this->exporter->exportInvoiced($connection, $this->orders, $source, $localId, $this->clients->forConnection($connection), $trigger, $capture, $triggerAt);
    }

    private function ourSource(Connection $connection, string $source): bool
    {
        $configured = trim((string) $this->settings->get($connection, 'orders.commerce_source', ''));

        return $configured === '' || $configured === $source;
    }

    private function fail(Connection $connection, \Throwable $e): DeliveryOutcome
    {
        if ($e instanceof NotTheIssuer) {
            return $e->outcome();
        }

        if ($e instanceof ReviewRequired) {
            return $this->reviews->settle($e, $connection);
        }

        return $this->mapper->map($e, fn (): bool => $this->clients->forConnection($connection)->ping());
    }
}
