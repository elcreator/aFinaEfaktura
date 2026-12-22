<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Payments;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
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
 * The origin is recorded under the Finance payment's uuid when the capture is the whole payment; a payment split over
 * several orders (one efaktura.sk payment each) and a capture without a Finance payment use the capture's ref, because
 * the kernel keeps one export per local movement.
 */
final class PaymentOrigins
{
    public const LOCAL_KIND = 'payment';
    public const REMOTE_KIND = 'payment';

    public function available(): bool
    {
        return class_exists(ExternalOrigins::class) && Schema::hasTable(ExternalOrigins::TABLE);
    }

    /** False when the capture's Finance payment was adopted from this connection. */
    public function mayExport(Connection $connection, Capture $capture): bool
    {
        return $capture->financePaymentId === null || !$this->available() || $this->origins()->mayExport($connection->id(), $capture->financePaymentId);
    }

    public function exporting(Connection $connection, OrderSnapshot $order, Capture $capture, Money $money): void
    {
        if ($this->available()) {
            $this->origins()->exporting($connection->environment(), $connection->id(), self::organization($connection), self::LOCAL_KIND, self::localRef($capture),
                self::REMOTE_KIND, OrderIdentity::of($order), $money);
        }
    }

    public function exported(Connection $connection, Capture $capture, string $paymentId): void
    {
        if ($this->available()) {
            $this->origins()->exported($connection->environment(), $connection->id(), self::organization($connection), self::LOCAL_KIND, self::localRef($capture), self::REMOTE_KIND, $paymentId);
        }
    }

    /** efaktura.sk made nothing for the attempt. */
    public function failed(Connection $connection, Capture $capture): void
    {
        if ($this->available()) {
            $this->origins()->failed($connection->environment(), $connection->id(), self::LOCAL_KIND, self::localRef($capture));
        }
    }

    public static function localRef(Capture $capture): string
    {
        return $capture->financePaymentId !== null && !$capture->split ? $capture->financePaymentId : Keys::bounded('capture/' . $capture->factRef);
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
