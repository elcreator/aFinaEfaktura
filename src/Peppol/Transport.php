<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Http\Download;

/**
 * The access point an issued invoice leaves through (spec §31): efaktura.sk's Agent API today (EfakturaTransport),
 * another access point (such as SAPI-SK) later, without changing the delivery. Every method throws the package's
 * errors (EfakturaException), never a transport's own.
 */
interface Transport
{
    /** Whether the invoice may be sent, and what to repair first (A.14). */
    public function preflight(Connection $connection, string $invoiceId): PreflightResult;

    /**
     * Hands the invoice to Peppol (A.13). Answering means it was queued; it is not delivered yet.
     *
     * @throws EfakturaException
     */
    public function send(Connection $connection, string $invoiceId, string $idempotencyKey): void;

    /** The state of the send (A.15). */
    public function status(Connection $connection, string $invoiceId): PeppolStatus;

    /** The UBL: `preview` before the send is confirmed, `archive` (the legal original) after (A.12). */
    public function ubl(Connection $connection, string $invoiceId): Download;

    /** The PDF rendering. */
    public function pdf(Connection $connection, string $invoiceId): Download;

    /**
     * The delivery evidence of a sent invoice (A.16; its shape is not published): the answer's data, or null when the
     * access point has none (yet).
     *
     * @return array<array-key, mixed>|null
     * @throws EfakturaException
     */
    public function evidence(Connection $connection, string $invoiceId): ?array;
}
