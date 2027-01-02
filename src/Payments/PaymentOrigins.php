<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Payments;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Support\Keys;
use Illuminate\Support\Facades\Schema;

/**
 * The export origins of the payments the package posts to efaktura.sk (aFina's ExternalOrigins, docs/external-money.md
 * "Origins"), so aFina's money ledger never adopts them back, and the check that a Finance payment adopted from this
 * connection is not posted there again. With an aFina that has no ledger (no class or no table) every call does nothing
 * and every payment may be posted, as before.
 *
 * The kernel keeps one export per local movement, while one Finance payment may fund several efaktura.sk payments (one
 * per capture and order). The first intent of the connection that exports the payment is recorded under the payment's
 * uuid, so aFina's `crossed()` sees it; every other one, and a capture without a Finance payment, under its capture's
 * ref and invoice (an intent is one capture on one invoice). An intent voided before it was sent takes no ref. The ref is stored on the intent, so its retries keep it.
 */
final class PaymentOrigins
{
    /** @param (\Closure(): ?ExternalMoneyLedger)|null $ledger aFina's money ledger, null when it has none; asked only for linkedTo() */
    public function __construct(private readonly PaymentIntents $intents, private readonly ?\Closure $ledger = null)
    {
    }

    public const LOCAL_KIND = 'payment';
    public const REMOTE_KIND = 'payment';

    /** notFor() */
    public const NOT_PROVEN = 'order_not_proven';
    public const OTHER_ORDER = 'not_for_this_order';

    public function available(): bool
    {
        return class_exists(ExternalOrigins::class) && Schema::hasTable(ExternalOrigins::TABLE);
    }

    /** False when the capture's Finance payment was adopted from this connection. */
    public function mayExport(Connection $connection, Capture $capture): bool
    {
        return $capture->financePaymentId === null || !$this->available() || $this->origins()->mayExport($connection->id(), $capture->financePaymentId);
    }

    public function exporting(Connection $connection, OrderSnapshot $order, Capture $capture, PaymentIntent $intent, Money $money): void
    {
        if ($this->available()) {
            $this->origins()->exporting($connection->environment(), $connection->id(), self::organization($connection), self::LOCAL_KIND, $this->localRef($capture, $intent),
                self::REMOTE_KIND, OrderIdentity::of($order), $money);
        }
    }

    public function exported(Connection $connection, Capture $capture, PaymentIntent $intent, string $paymentId): void
    {
        if ($this->available()) {
            $this->origins()->exported($connection->environment(), $connection->id(), self::organization($connection), self::LOCAL_KIND, $this->localRef($capture, $intent),
                self::REMOTE_KIND, $paymentId);
        }
    }

    /** efaktura.sk made nothing for the attempt. */
    public function failed(Connection $connection, Capture $capture, PaymentIntent $intent): void
    {
        $ref = $this->available() ? $this->intents->originRef($intent, self::captureRef($capture, $intent), false) : null;

        if ($ref !== null) {
            $this->origins()->failed($connection->environment(), $connection->id(), self::LOCAL_KIND, $ref);
        }
    }

    /**
     * The efaktura.sk payment other than `$paymentId` that aFina adopted as, or linked to, the capture's Finance payment.
     * aFina tells the Finance payment of a remote id but not the reverse, so only the payments a reading of the invoice
     * listed can be found; null for any other, and with an aFina whose ledger cannot be asked.
     *
     * @param array<array-key, mixed> $listed the invoice's `payments` as efaktura.sk lists them
     */
    public function linkedTo(Connection $connection, Capture $capture, string $paymentId, array $listed): ?string
    {
        $ledger = $this->ledger === null || $this->mayExport($connection, $capture) ? null : ($this->ledger)();

        if ($ledger === null || !method_exists($ledger, 'find')) {
            return null;
        }

        foreach ($listed as $payment) {
            $id = is_array($payment) && is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : '';

            if ($id === '' || $id === $paymentId) {
                continue;
            }

            $movement = $ledger->find($connection->environment(), $connection->id(), self::organization($connection), self::REMOTE_KIND, $id);

            if ($movement?->state === ExternalMoneyLedger::ADOPTED && $movement->paymentId === $capture->financePaymentId) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Whether the capture's Finance payment, adopted from this connection, counts for the capture's order, so it paid that
     * order's invoice. Null when it does; else why nothing is linked: NOT_PROVEN when aFina cannot tell (before 0.1.97, or
     * without its ledger), OTHER_ORDER when it counts for another order or for none, such as withdrawn money or money whose
     * invoice was unlinked from the order.
     */
    public function notFor(Connection $connection, OrderSnapshot $order, Capture $capture): ?string
    {
        $origins = $this->origins();
        $ledger = $this->ledger === null ? null : ($this->ledger)();
        $known = false;

        if ($capture->financePaymentId === null || $ledger === null || !method_exists($ledger, 'find') || !method_exists($origins, 'remotesOf')) {
            return self::NOT_PROVEN;
        }

        foreach ($origins->remotesOf($capture->financePaymentId) as $remote) {
            if ($remote->environment !== $connection->environment() || $remote->connectionId !== $connection->id()) {
                continue;
            }

            $movement = $ledger->find($remote->environment, $remote->connectionId, $remote->organization, $remote->kind, $remote->remoteId, $remote->allocationId ?? '');
            $known = $known || $movement !== null;

            if ($movement?->state === ExternalMoneyLedger::ADOPTED && $movement->paymentId === $capture->financePaymentId
                && $movement->code !== 'EXTERNAL_MONEY_UNBOUND' && $movement->order?->source === $order->source && $movement->order->localId === $order->localId) {
                return null;
            }
        }

        return $known ? self::OTHER_ORDER : self::NOT_PROVEN;
    }

    /** Reserves the intent's ref on its first export (PaymentIntents::originRef()). */
    public function localRef(Capture $capture, PaymentIntent $intent): string
    {
        return (string) $this->intents->originRef($intent, self::captureRef($capture, $intent), true);
    }

    private static function captureRef(Capture $capture, PaymentIntent $intent): string
    {
        return Keys::bounded('capture/' . $capture->factRef . '/invoice/' . rawurlencode($intent->invoiceId));
    }

    private static function organization(Connection $connection): string
    {
        return EfakturaConnections::organizationId($connection) ?? '';
    }

    private function origins(): ExternalOrigins
    {
        return new ExternalOrigins();
    }
}
