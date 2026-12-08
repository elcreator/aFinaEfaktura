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
use Elcreator\aFinaEfaktura\Support\Locks;
use Illuminate\Support\Facades\DB;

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
    private const WRITE_ATTEMPTS = 5;

    private ?\Closure $interleave = null;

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

    /** @return array<string, mixed> the metadata of an order's invoice known by the order's ids only (inbound jobs) */
    public function metadataFor(Connection $connection, string $commerceSource, string $orderLocalId): array
    {
        return (array) ($this->references->find($this->queryFor($connection, $commerceSource, $orderLocalId))?->metadata ?? []);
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
        return $this->updateMeta($this->query($connection, $order), $invoice->id,
            static fn (array $metadata): array => array_replace($metadata, ['invoice' => $invoice->toArray()], $changes))
            ?? throw new \LogicException('The invoice reference was not stored.');
    }

    /**
     * Merges `$changes` into the metadata of an order's invoice known by the order's ids only (the job); false when
     * the order has no invoice reference.
     *
     * @param array<string, mixed> $changes
     */
    public function update(Connection $connection, string $commerceSource, string $orderLocalId, array $changes): bool
    {
        return $this->updateMeta($this->queryFor($connection, $commerceSource, $orderLocalId), null,
            static fn (array $metadata): array => array_replace($metadata, $changes)) !== null;
    }

    /** @internal a test seam: runs once between the locked read and the write of the next metadata change */
    public function interleave(?\Closure $hook): void
    {
        $this->interleave = $hook;
    }

    /**
     * Every metadata write: read under the reference's named lock in a transaction (the package's lock row: kernel
     * tables are not the package's to lock), merged by `$change` onto that fresh copy, and written only while the
     * reference's revision is still the one read (else read again), so a marker another writer set between (`sent`,
     * `original: given_up`) is never lost. `$externalId` null changes only an existing reference.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private function updateMeta(ReferenceQuery $query, ?string $externalId, \Closure $change): ?ExternalReference
    {
        $db = DB::connection();

        for ($attempt = 1; $attempt <= self::WRITE_ATTEMPTS; $attempt++) {
            $written = $db->transaction(function () use ($db, $query, $externalId, $change) {
                Locks::hold($db, 'invoice-reference/' . $query->connectionId . '/' . rawurlencode($query->source) . '/' . rawurlencode($query->localId));
                $current = $this->references->find($query);

                if ($current === null) {
                    return $externalId === null ? false : $this->references->attach(new ReferenceBinding($query, $externalId, self::clean($change([]))));
                }

                $hook = $this->interleave;
                $this->interleave = null;
                $hook?->__invoke();
                $next = self::clean($change((array) ($current->metadata ?? [])));

                // Under the lock nothing else writes through here; a writer that went around it shows in the revision.
                if ($this->references->find($query)?->revision !== $current->revision) {
                    return null;
                }

                return $this->references->attach(new ReferenceBinding($query, $externalId ?? $current->externalId, $next));
            });

            if ($written !== null) {
                return $written === false ? null : $written;
            }
        }

        throw new \RuntimeException('The invoice reference kept changing while its metadata was written.');
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private static function clean(array $metadata): array
    {
        return array_filter($metadata, static fn ($v) => $v !== null);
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
