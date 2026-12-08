<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Http\Download;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;

/** The Transport of efaktura.sk's Agent API (A.12–A.16). */
final class EfakturaTransport implements Transport
{
    public function __construct(private readonly EfakturaClients $clients)
    {
    }

    public function preflight(Connection $connection, string $invoiceId): PreflightResult
    {
        return PreflightResult::fromApi($this->clients->forConnection($connection)->post('invoices/' . rawurlencode($invoiceId) . '/preflight')->data);
    }

    public function send(Connection $connection, string $invoiceId, string $idempotencyKey): void
    {
        $this->clients->forConnection($connection)->post('peppol/send/' . rawurlencode($invoiceId), null, [], $idempotencyKey);
    }

    public function status(Connection $connection, string $invoiceId): PeppolStatus
    {
        return PeppolStatus::fromApi($this->clients->forConnection($connection)->get('peppol/status/' . rawurlencode($invoiceId))->data);
    }

    public function ubl(Connection $connection, string $invoiceId): Download
    {
        return $this->clients->forConnection($connection)->download('invoices/' . rawurlencode($invoiceId) . '/xml', 'application/xml');
    }

    public function pdf(Connection $connection, string $invoiceId): Download
    {
        return $this->clients->forConnection($connection)->download('invoices/' . rawurlencode($invoiceId) . '/pdf', 'application/pdf');
    }

    public function evidence(Connection $connection, string $invoiceId): ?array
    {
        try {
            $data = $this->clients->forConnection($connection)->get('peppol/sent/' . rawurlencode($invoiceId) . '/evidence')->data;
        } catch (NotFound) {
            return null;
        }

        return is_array($data) && $data !== [] ? $data : null;
    }
}
