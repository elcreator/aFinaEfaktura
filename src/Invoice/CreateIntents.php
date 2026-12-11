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

    /**
     * The invoice create intents of an order id, pending or created, in any connection and of any source.
     *
     * @return list<CreateIntent>
     */
    public function unsettledForLocalId(string $localId): array
    {
        return $this->db()->table(self::TABLE)->where('order_local_id', mb_strcut($localId, 0, 64, 'UTF-8'))->where('document_type', 'invoice')
            ->where('status', '!=', self::FAILED)->orderBy('id')->get()->map(static fn (object $row) => CreateIntent::fromRow($row))->values()->all();
    }

    public function find(Connection $connection, string $operationKey): ?CreateIntent
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('operation_key', $operationKey)->first();

        return $row === null ? null : CreateIntent::fromRow($row);
    }

    /** Records the first attempt unless one exists, and answers the stored intent. */
    public function open(Connection $connection, string $operationKey, OrderSnapshot $order, string $documentType, string $issueDate, string $payloadHash, \DateTimeImmutable $at,
        ?string $orderNumber = null, ?bool $peppolExpected = null, array $context = [], ?array $recipient = null): CreateIntent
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
            'build_context' => self::context($context),
            'recipient' => self::recipient($recipient),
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
        ?bool $peppolExpected = null, array $context = [], ?array $recipient = null): CreateIntent
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::FAILED)->update([
            'issue_date' => $issueDate,
            'order_revision' => (string) $order->revision,
            'payload_hash' => $payloadHash,
            'order_number' => $orderNumber,
            'peppol_expected' => $peppolExpected,
            'build_context' => self::context($context),
            'recipient' => self::recipient($recipient),
            'status' => self::PENDING,
            'attempt' => $intent->attempt + 1,
            'attempt_at' => Carbon::instance($at),
            'create_sent_at' => null,
            'updated_at' => Carbon::instance($at),
        ]);

        return $this->reload($intent);
    }

    /** The attempt's create is about to be sent: committed first, so a stop before its answer reads as maybe landed. */
    public function sending(CreateIntent $intent, \DateTimeImmutable $at): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)->whereNull('create_sent_at')
            ->update(['create_sent_at' => Carbon::instance($at), 'updated_at' => Carbon::instance($at)]);
    }

    /** The attempt was proven not to have been sent. */
    public function unsent(CreateIntent $intent): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)->update(['status' => self::FAILED, 'recipient' => null, 'updated_at' => Carbon::now()]);
    }

    /** The recipient snapshot is dropped once K44 holds the issued document: it is kept no longer than that. */
    public function forgetRecipient(Connection $connection, string $operationKey): void
    {
        $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('operation_key', $operationKey)->whereNotNull('recipient')
            ->update(['recipient' => null, 'updated_at' => Carbon::now()]);
    }

    public function created(CreateIntent $intent, string $invoiceId): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['status' => self::CREATED, 'invoice_id' => $invoiceId, 'updated_at' => Carbon::now()]);
    }

    /** @param list<string> $fields the difference held (for people), `$fingerprint` its identity, under review `$reviewId` */
    public function hold(CreateIntent $intent, array $fields, string $fingerprint, int $reviewId): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['changed_fields' => mb_strcut(implode(',', $fields), 0, 191, 'UTF-8'),
            'held_fingerprint' => $fingerprint, 'hold_review_id' => $reviewId, 'updated_at' => Carbon::now()]);
    }

    /** A closed review accepted the difference `$fingerprint`: the gate does not raise it again. */
    public function accept(CreateIntent $intent, string $fingerprint): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['accepted_fingerprint' => $fingerprint, 'updated_at' => Carbon::now()]);
    }

    /** @param array<string, ?string>|null $recipient */
    private static function recipient(?array $recipient): ?string
    {
        return $recipient === null ? null : json_encode($recipient, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, ?string> $context */
    private static function context(array $context): ?string
    {
        return $context === [] ? null : json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
