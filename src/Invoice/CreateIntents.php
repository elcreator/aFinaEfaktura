<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * An invoice create recorded before it is sent (spec §18.2, table `efaktura_create_intents`): the issue date, the
 * order revision and the payload's hash of the current attempt, never the payload. The status says what is known:
 *
 * - `pending`: the attempt may have reached efaktura.sk; it is sent again only with the same body and key;
 * - `failed`: proven not sent (refused, or failed before sending, or proven absent): the next attempt is built anew
 *   (today's date) under a new key (`/a<attempt>`), as efaktura.sk refuses a key with another body (A.8);
 * - `created`: answered, with efaktura.sk's invoice id.
 */
final class CreateIntents
{
    public const TABLE = 'efaktura_create_intents';

    public const PENDING = 'pending';
    public const CREATED = 'created';
    public const FAILED = 'failed';

    public function __construct(private readonly ?string $db = null)
    {
    }

    public function find(Connection $connection, string $operationKey): ?CreateIntent
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('operation_key', $operationKey)->first();

        return $row === null ? null : CreateIntent::fromRow($row);
    }

    /** Records the first attempt unless one exists, and answers the stored intent. */
    public function open(Connection $connection, string $operationKey, OrderSnapshot $order, string $documentType, string $issueDate, string $payloadHash, \DateTimeImmutable $at,
        ?string $orderNumber = null, ?bool $peppolExpected = null): CreateIntent
    {
        $now = Carbon::instance($at);
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'operation_key' => $operationKey,
            'order_local_id' => mb_strcut($order->localId, 0, 64, 'UTF-8'),
            'commerce_source' => mb_strcut($order->source, 0, 64, 'UTF-8'),
            'document_type' => $documentType,
            'issue_date' => $issueDate,
            'order_revision' => (string) $order->revision,
            'payload_hash' => $payloadHash,
            'order_number' => $orderNumber,
            'peppol_expected' => $peppolExpected,
            'status' => self::PENDING,
            'attempt' => 1,
            'attempt_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($connection, $operationKey) ?? throw new \RuntimeException('The create intent was not stored.');
    }

    /** A new attempt after a proven unsent one: another date, revision and hash, under the next key. */
    public function redate(CreateIntent $intent, OrderSnapshot $order, string $issueDate, string $payloadHash, \DateTimeImmutable $at, ?string $orderNumber = null,
        ?bool $peppolExpected = null): CreateIntent
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::FAILED)->update([
            'issue_date' => $issueDate,
            'order_revision' => (string) $order->revision,
            'payload_hash' => $payloadHash,
            'order_number' => $orderNumber,
            'peppol_expected' => $peppolExpected,
            'status' => self::PENDING,
            'attempt' => $intent->attempt + 1,
            'attempt_at' => Carbon::instance($at),
            'updated_at' => Carbon::instance($at),
        ]);

        return $this->reload($intent);
    }

    /** The attempt was proven not to have been sent. */
    public function unsent(CreateIntent $intent): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)->update(['status' => self::FAILED, 'updated_at' => Carbon::now()]);
    }

    /** @param list<string> $changedFields what changed in the order since the attempt, when recovery adopted its invoice */
    public function created(CreateIntent $intent, string $invoiceId, array $changedFields = []): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['status' => self::CREATED, 'invoice_id' => $invoiceId, 'updated_at' => Carbon::now()]
            + ($changedFields === [] ? [] : ['changed_fields' => implode(',', $changedFields)]));
    }

    /** @param list<string> $fields more reasons to hold the adopted invoice, such as `cancelled` */
    public function addChanged(CreateIntent $intent, array $fields): CreateIntent
    {
        $merged = array_values(array_unique([...$this->reload($intent)->changedFields, ...$fields]));
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['changed_fields' => implode(',', $merged), 'updated_at' => Carbon::now()]);

        return $this->reload($intent);
    }

    public function reload(CreateIntent $intent): CreateIntent
    {
        $row = $this->db()->table(self::TABLE)->where('id', $intent->id)->first();

        return $row === null ? $intent : CreateIntent::fromRow($row);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
