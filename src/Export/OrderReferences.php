<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Export;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;

/**
 * The invoice of an order in one connection, as a kernel reference (`efaktura/invoice`, role `invoice`; spec §4.2
 * rule 4: one per order and connection). K44 documents keep no free metadata (EKR-42), so the reference also holds:
 *
 * - `invoice`: the issued invoice (IssuedInvoice, no buyer data);
 * - `document_id`: its K44 document, once recorded;
 * - `peppol`: the eligibility decision made when it was issued (expected, reasons, time, rules version);
 * - `sent`: true once efaktura.sk accepted the Peppol send;
 * - `original`: `given_up` once the job stopped waiting for the legal original (ORIGINAL_MISSING); kept when the
 *   operator closes the review, so payments never wait for it again.
 */
final class OrderReferences
{
    public const ENTITY = 'invoice';
    public const ROLE_INVOICE = 'invoice';
    public const GIVEN_UP = 'given_up';

    public function __construct(private readonly ExternalReferenceRepository $references)
    {
    }

    public function find(Connection $connection, OrderSnapshot $order): ?ExternalReference
    {
        return $this->references->find($this->query($connection, $order));
    }

    /** The order's invoice in the connection, null before it is issued. */
    public function invoice(Connection $connection, OrderSnapshot $order): ?IssuedInvoice
    {
        $reference = $this->find($connection, $order);

        if ($reference === null) {
            return null;
        }

        $invoice = IssuedInvoice::fromArray((array) ($reference->metadata['invoice'] ?? []));

        return $invoice->id === $reference->externalId ? $invoice : IssuedInvoice::fromArray(['id' => $reference->externalId, 'currency' => $order->currency] + $invoice->toArray());
    }

    /** Whether the order has its invoice reference in the connection, by source and id (the order unread). */
    public function existsFor(Connection $connection, string $commerceSource, string $orderLocalId): bool
    {
        return $this->references->find($this->queryFor($connection, $commerceSource, $orderLocalId)) !== null;
    }

    /** @return array<string, mixed> the reference's metadata, empty before the invoice is issued */
    public function metadata(Connection $connection, OrderSnapshot $order): array
    {
        return (array) ($this->find($connection, $order)?->metadata ?? []);
    }

    public function documentId(Connection $connection, OrderSnapshot $order): ?string
    {
        $id = $this->metadata($connection, $order)['document_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Whether the invoice goes through Peppol, as decided when it was issued. */
    public function peppolExpected(Connection $connection, OrderSnapshot $order): bool
    {
        return ($this->metadata($connection, $order)['peppol']['expected'] ?? false) === true;
    }

    /**
     * Binds the invoice to the order, or changes its metadata: `$changes` are merged into what is stored.
     *
     * @param array<string, mixed> $changes
     */
    public function attach(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, array $changes = []): ExternalReference
    {
        $current = $this->find($connection, $order);
        $metadata = array_replace((array) ($current?->metadata ?? []), ['invoice' => $invoice->toArray()], $changes);

        return $this->references->attach(new ReferenceBinding($this->query($connection, $order), $invoice->id, array_filter($metadata, static fn ($v) => $v !== null)));
    }

    /**
     * Merges `$changes` into the metadata of an order's invoice known by the order's ids only (the job); false when
     * the order has no invoice reference.
     *
     * @param array<string, mixed> $changes
     */
    public function update(Connection $connection, string $commerceSource, string $orderLocalId, array $changes): bool
    {
        $query = $this->queryFor($connection, $commerceSource, $orderLocalId);
        $current = $this->references->find($query);

        if ($current === null) {
            return false;
        }

        $this->references->attach(new ReferenceBinding($query, $current->externalId, array_replace((array) $current->metadata, $changes)));

        return true;
    }

    public function query(Connection $connection, OrderSnapshot $order): ReferenceQuery
    {
        return $this->queryFor($connection, $order->source, $order->localId);
    }

    private function queryFor(Connection $connection, string $commerceSource, string $orderLocalId): ReferenceQuery
    {
        return new ReferenceQuery(aFinaEfakturaServiceProvider::PROVIDER, self::ENTITY, 'order', $orderLocalId, $connection->id(), $connection->environment(), $commerceSource, self::ROLE_INVOICE);
    }
}
