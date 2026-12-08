<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;

/**
 * The hook `aFinaEfaktura.InvoicePayload` (spec §10.2): a listener may add fields to `$payload`, for example the
 * references a public buyer asks for. The builder checks the result again (InvoiceBuilder::PROTECTED and FORBIDDEN,
 * each item's rate, treatment and price key, no item removed, an added item only at a rate and treatment the invoice
 * has, and items that still add up to the order total, with the same tax base and VAT per rate).
 *
 *     $events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) {
 *         $event->payload['note'] = 'Contract 2026/15';
 *     });
 */
final class InvoicePayloadEvent
{
    public const NAME = 'aFinaEfaktura.InvoicePayload';

    /** @param array<string, mixed> $payload */
    public function __construct(public array $payload, public readonly OrderSnapshot $order, public readonly Connection $connection)
    {
    }
}
