<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Review;

use Elcreator\aFina\Connections\ConnectionInterface as AfinaConnection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\Redactor;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Items for the owner to look at (`efaktura_reviews`, spec §20.3). One open item per connection, code and subject;
 * raising it again counts it and refreshes its details. Closing it (resolved or dismissed) keeps the row and frees
 * the slot, so the same problem coming back later opens a new item.
 *
 * Details hold ids, counts and field names only. Anything else is dropped on the way in: keys that name personal
 * data, nested structures; strings are redacted (email addresses masked) and cut.
 */
final class ReviewQueue
{
    public const TABLE = 'efaktura_reviews';

    public const QUOTA_EXHAUSTED = 'QUOTA_EXHAUSTED';

    public const MAX_DETAILS = 20;

    /** Detail keys that name personal data, whatever the caller meant. */
    private const PERSONAL = '~(e-?mail|name|phone|street|address|city|zip|postcode|postal)~i';

    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /**
     * Opens the item, or counts it again while it is open. Safe between processes: the update of the open row comes
     * first, the insert is ignored when another process opened it in between, and then the update runs again.
     *
     * @param array<string, mixed> $details ids and field names only (see the class comment)
     */
    public function raise(string $connectionId, string $environment, string $code, string $subjectKey, array $details = []): ReviewItem
    {
        if (preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) !== 1) {
            throw new \InvalidArgumentException('A review code is 3 to 64 upper-case letters, digits and underscores.');
        }

        if ($subjectKey === '' || strlen($subjectKey) > 128 || $connectionId === '' || strlen($connectionId) > 36) {
            throw new \InvalidArgumentException('A review needs a connection id and a subject key of at most 128 bytes.');
        }

        $now = gmdate(self::FORMAT);
        $safe = self::safeDetails($details);
        $json = $safe === [] ? null : json_encode($safe, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $key = ['connection_id' => $connectionId, 'code' => $code, 'subject_key' => $subjectKey, 'open_marker' => true];
        $counted = fn () => $this->table()->where($key)->update(['count' => DB::raw('count + 1'), 'details' => $json, 'updated_at' => $now]);

        if ($counted() === 0 && $this->table()->insertOrIgnore($key + [
            'environment' => $environment,
            'details' => $json,
            'count' => 1,
            'status' => ReviewItem::OPEN,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 0) {
            $counted();
        }

        return $this->findOpen($connectionId, $code, $subjectKey)
            // Closed between the write and this read: the problem is still there, so it opens again.
            ?? $this->raise($connectionId, $environment, $code, $subjectKey, $details);
    }

    /**
     * Records the review a delivery met and ends the delivery: succeeded with `{review, review_id}`, as nothing more
     * happens automatically; or parked until one of its subjects has news when the error says it parks (spec §20.3,
     * a buyer outside Peppol on hold). Redelivering after the fix runs the delivery again.
     */
    public function settle(ReviewRequired $error, AfinaConnection $connection): DeliveryOutcome
    {
        $item = $this->raise($connection->id(), $connection->environment(), $error->errorCode, $error->subjectKey, $error->details);

        return $error->parks
            ? DeliveryOutcome::park($error->errorCode, $error->deliveryReason() . " (review {$item->id})", $error->wakeOn, null, $error->remedy())
            : DeliveryOutcome::succeeded(['review' => $error->errorCode, 'review_id' => $item->id]);
    }

    /** @param array<string, mixed>|null $resolution the chosen action; for a buyer outside Peppol the path and the basis of consent, never correspondence */
    public function resolve(int $id, string $actorId, string $reason, ?array $resolution = null): ReviewItem
    {
        return $this->close($id, ReviewItem::RESOLVED, $actorId, $reason, $resolution);
    }

    public function dismiss(int $id, string $actorId, string $reason): ReviewItem
    {
        return $this->close($id, ReviewItem::DISMISSED, $actorId, $reason, null);
    }

    public function find(int $id): ?ReviewItem
    {
        $row = $this->table()->where('id', $id)->first();

        return $row === null ? null : self::hydrate($row);
    }

    /** The open item of a connection, code and subject, if any. */
    public function findOpen(string $connectionId, string $code, string $subjectKey): ?ReviewItem
    {
        $row = $this->table()->where(['connection_id' => $connectionId, 'code' => $code, 'subject_key' => $subjectKey, 'open_marker' => true])->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Open items oldest first, one page after `$afterId`.
     *
     * @return list<ReviewItem>
     */
    public function pending(?string $connectionId = null, ?string $code = null, int $limit = 50, int $afterId = 0): array
    {
        return $this->table()
            ->where('open_marker', true)
            ->when($connectionId !== null, static fn ($q) => $q->where('connection_id', $connectionId))
            ->when($code !== null, static fn ($q) => $q->where('code', $code))
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(max(1, min(500, $limit)))
            ->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /** @return list<ReviewItem> open items about one subject, such as an order */
    public function openFor(string $connectionId, string $subjectKey): array
    {
        return $this->table()->where(['connection_id' => $connectionId, 'subject_key' => $subjectKey, 'open_marker' => true])
            ->orderBy('id')->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /**
     * What may be stored as details: scalars and short lists of scalars under keys that do not name personal data,
     * strings redacted and cut to 200 characters, at most MAX_DETAILS keys.
     *
     * @param array<array-key, mixed> $details
     * @return array<string, scalar|list<scalar|null>|null>
     */
    public static function safeDetails(array $details): array
    {
        $safe = [];

        foreach ($details as $key => $value) {
            if (!is_string($key) || preg_match(self::PERSONAL, $key) === 1 || count($safe) >= self::MAX_DETAILS) {
                continue;
            }

            if (is_array($value) && array_is_list($value) && array_filter($value, static fn ($v) => !is_scalar($v) && $v !== null) === []) {
                $safe[$key] = array_map(self::scalar(...), array_slice($value, 0, 20));
            } elseif (is_scalar($value) || $value === null) {
                $safe[$key] = self::scalar($value);
            }
        }

        return $safe;
    }

    private static function scalar(mixed $value): mixed
    {
        return is_string($value) ? Redactor::text($value, [], 200) : $value;
    }

    /** @param array<string, mixed>|null $resolution */
    private function close(int $id, string $status, string $actorId, string $reason, ?array $resolution): ReviewItem
    {
        $actorId = trim($actorId);
        $reason = trim($reason);

        if ($actorId === '' || strlen($actorId) > 64 || $reason === '') {
            throw new \InvalidArgumentException('Closing a review item needs an operator id (1 to 64 bytes) and a reason.');
        }

        $updated = $this->table()->where('id', $id)->where('open_marker', true)->update([
            'status' => $status,
            'open_marker' => null,
            'resolved_by' => $actorId,
            'reason' => Redactor::text($reason, [], 500),
            'resolution' => $resolution === null ? null : json_encode(self::safeDetails($resolution), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => gmdate(self::FORMAT),
        ]);

        if ($updated !== 1) {
            throw new \RuntimeException("Review item {$id} does not exist or is not open.");
        }

        return $this->find($id) ?? throw new \RuntimeException("Review item {$id} disappeared.");
    }

    private static function hydrate(object $row): ReviewItem
    {
        $details = is_string($row->details) ? json_decode($row->details, true) : null;
        $resolution = is_string($row->resolution) ? json_decode($row->resolution, true) : null;

        return new ReviewItem(
            (int) $row->id,
            (string) $row->connection_id,
            (string) $row->environment,
            (string) $row->code,
            (string) $row->subject_key,
            is_array($details) ? $details : [],
            (int) $row->count,
            (string) $row->status,
            $row->resolved_by === null ? null : (string) $row->resolved_by,
            $row->reason === null ? null : (string) $row->reason,
            is_array($resolution) ? $resolution : null,
            (string) $row->created_at,
            (string) $row->updated_at,
        );
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table(self::TABLE);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
