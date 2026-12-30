<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Review;

use Elcreator\aFina\Connections\ConnectionInterface as AfinaConnection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\Redactor;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Items for the owner to look at (`efaktura_reviews`, spec §20.3). One open item per connection, code and subject;
 * raising it again counts it and refreshes its details. Closing it (resolved or dismissed) keeps the row and frees
 * the slot, so the same problem coming back later opens a new item.
 *
 * Details hold ids, counts, codes and field names only: keys off DETAIL_KEYS, and values not of their key's kind,
 * are dropped on the way in, so no free text (a name, a phone, an address) can be stored.
 */
final class ReviewQueue
{
    public const TABLE = 'efaktura_reviews';

    public const QUOTA_EXHAUSTED = 'QUOTA_EXHAUSTED';

    /** The detail keys that may be stored, with the kind of their value. */
    public const DETAIL_KEYS = [
        'fields' => 'fields',
        'codes' => 'codes',
        'code' => 'code',
        'resume_at' => 'datetime',
        'month' => 'month',
        'count' => 'int',
        'attempts' => 'int',
        'connection_id' => 'id',
        'organization_id' => 'id',
        'order_id' => 'id',
        'order_hash' => 'id',
        'invoice_id' => 'id',
        'document_id' => 'id',
        'credit_note_id' => 'id',
        'delivery_id' => 'id',
        'review_id' => 'id',
        'peppol_id' => 'id',
        // EF05: the eligibility reasons, the lookup's scheme and reason, candidates of a doubt, a payment refused.
        'reasons' => 'tokens',
        'reason' => 'token',
        'scheme' => 'id',
        'rules_version' => 'id',
        'invoice_ids' => 'ids',
        'payment_ids' => 'ids',
        'amount_minor' => 'int',
        'paid_on' => 'date',
        // EF07: the deadline a notice names and the operator actions a hold offers.
        'due_on' => 'date',
        'actions' => 'tokens',
        // EF10: the outcome and time of the last recheck that left a hold open (resolveWith() cannot return it).
        'recheck' => 'token',
        'recheck_at' => 'datetime',
        'recheck_by' => 'id',
        // ACC-12: the correction in aFina a credit note stands for, and why aFina refused it.
        'correction_id' => 'id',
        'correction_reason' => 'token',
        // ACC-12ef-b: the aFina refund that settles a blocked credit note once it is recorded by hand, and its day.
        'refund_id' => 'id',
        'refunded_on' => 'date',
        // ACC-13b: the payment that refund returned money of, linked to a credit note adopted from efaktura.sk.
        'payment_id' => 'id',
        // ACC-13: the first invoice line a refund's review shows (RefundReviewActions::SHOW_LINES).
        'lines_from' => 'int',
        // ACC-13: the first external credit note a refund's review shows (RefundReviewActions::SHOW_CREDITS).
        'credits_from' => 'int',
    ];

    /** What a resolution may hold: the chosen action and, for a buyer outside Peppol, the path and basis of consent. */
    public const RESOLUTION_KEYS = [
        'action' => 'token',
        'path' => 'token',
        'basis' => 'token',
        'consent_at' => 'datetime',
        // EF07: the day the buyer consented to the alternative path (LB-SK-EINV-CONSENT).
        'consent_on' => 'date',
        'invoice_id' => 'id',
        'document_id' => 'id',
    ];

    /** Patterns of the string kinds; a list kind holds up to 20 of its item kind. */
    private const KINDS = [
        'field' => '~^[a-z][A-Za-z0-9_.\[\]]{0,63}$~',
        'code' => '~^[A-Z][A-Z0-9_]{2,63}$~',
        'datetime' => '~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+\-]\d{2}:\d{2})$~',
        'month' => '~^\d{4}-\d{2}$~',
        'date' => '~^\d{4}-\d{2}-\d{2}$~',
        'token' => '~^[a-z][a-z0-9_]{0,63}$~',
        'id' => '~^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,127}$~',
    ];

    private const FORMAT = 'Y-m-d H:i:s';

    /** Details a repeat raise() keeps on an open item: the last recheck that left it open. */
    private const KEPT_ON_RAISE = ['recheck', 'recheck_at', 'recheck_by', 'lines_from', 'credits_from'];

    /** Entity type of the subject a delivery parked on a review waits on (`afinaefaktura/review/<id>`). */
    public const SUBJECT_TYPE = 'review';

    /** Soft event fired once when an item opens (not when it is counted again): `{review_id, code, connection_id, environment, subject_key, at}`. */
    public const EVENT_RAISED = 'aFinaEfaktura.ReviewRaised';

    public function __construct(private readonly ?string $db = null, private readonly ?Parking $parking = null)
    {
    }

    /** The subject deliveries parked on review item $id wait on; closing the item wakes them. */
    public static function wakeSubject(int $id): Subject
    {
        return Subject::of(['source' => aFinaEfakturaServiceProvider::SOURCE, 'entity_type' => self::SUBJECT_TYPE, 'entity_id' => (string) $id]);
    }

    /**
     * Opens the item, or counts it again while it is open. Safe between processes: the update of the open row comes
     * first, the insert is ignored when another process opened it in between, and then the update runs again.
     *
     * @param array<string, mixed> $details ids and field names only (see the class comment)
     */
    /** Longest subject key the table takes. */
    public const SUBJECT_MAX = 128;

    /**
     * A subject key that fits: unchanged up to SUBJECT_MAX bytes, else its first bytes, `#` and the SHA-256 of the
     * whole key, so two long keys never share a subject.
     */
    public static function subject(string $subjectKey): string
    {
        if (strlen($subjectKey) <= self::SUBJECT_MAX) {
            return $subjectKey;
        }

        return mb_strcut($subjectKey, 0, self::SUBJECT_MAX - 65, 'UTF-8') . '#' . hash('sha256', $subjectKey);
    }

    public function raise(string $connectionId, string $environment, string $code, string $subjectKey, array $details = []): ReviewItem
    {
        if (preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) !== 1) {
            throw new \InvalidArgumentException('A review code is 3 to 64 upper-case letters, digits and underscores.');
        }

        if ($subjectKey === '' || strlen($subjectKey) > self::SUBJECT_MAX || $connectionId === '' || strlen($connectionId) > 36) {
            throw new \InvalidArgumentException('A review needs a connection id and a subject key of at most 128 bytes.');
        }

        $now = gmdate(self::FORMAT);
        $safe = self::safeDetails($details);
        $encode = static fn (array $d): ?string => $d === [] ? null : json_encode($d, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $json = $encode($safe);
        $key = ['connection_id' => $connectionId, 'code' => $code, 'subject_key' => $subjectKey, 'open_marker' => true];
        // Row-locked read-modify-write, so a concurrent note() is neither overwritten nor overwrites this one.
        $counted = fn (): int => $this->connection()->transaction(function () use ($key, $safe, $encode, $now): int {
            $open = $this->table()->where($key)->lockForUpdate()->first();

            if ($open === null) {
                return 0;
            }

            // Fresh details replace the old ones, except the last recheck the operator saw (note()).
            $kept = array_intersect_key(self::hydrate($open)->details, array_flip(self::KEPT_ON_RAISE));

            return $this->table()->where('id', $open->id)->where('open_marker', true)
                ->update(['count' => DB::raw('count + 1'), 'details' => $encode(self::safeDetails($safe + $kept)), 'updated_at' => $now]);
        });

        $opened = false;

        if ($counted() === 0) {
            $opened = $this->table()->insertOrIgnore($key + [
                'environment' => $environment,
                'details' => $json,
                'count' => 1,
                'status' => ReviewItem::OPEN,
                'created_at' => $now,
                'updated_at' => $now,
            ]) > 0;

            if (!$opened) {
                $counted();
            }
        }

        $item = $this->findOpen($connectionId, $code, $subjectKey)
            // Closed between the write and this read: the problem is still there, so it opens again.
            ?? $this->raise($connectionId, $environment, $code, $subjectKey, $details);

        if ($opened) {
            $this->announce($item);
        }

        return $item;
    }

    /**
     * The notice of a new item (spec §14.4: the operator is told), once its row is committed. A listener never changes
     * what happens here (SoftEvents); the payload holds ids and codes only.
     */
    private function announce(ReviewItem $item): void
    {
        $fire = static function () use ($item): void {
            if (!class_exists(SoftEvents::class)) {
                return;
            }

            SoftEvents::fire(self::EVENT_RAISED, ['review_id' => $item->id, 'code' => $item->code, 'connection_id' => $item->connectionId,
                'environment' => $item->environment, 'subject_key' => $item->subjectKey, 'at' => SoftEvents::now()]);
        };
        $connection = $this->connection();

        try {
            if ($connection->transactionLevel() > 0 && method_exists($connection, 'afterCommit')) {
                $connection->afterCommit($fire);

                return;
            }
        } catch (\RuntimeException) {
            // No transactions manager in this process: told now rather than never.
        }

        $fire();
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
            ? DeliveryOutcome::park($error->errorCode, $error->deliveryReason() . " (review {$item->id})",
                [...$error->wakeOn, self::wakeSubject($item->id)->toArray()], null, $error->remedy())
            : DeliveryOutcome::succeeded(['review' => $error->errorCode, 'review_id' => $item->id]);
    }

    /**
     * @param string|null $reason null only for an agent that gave none (stored as NULL); a blank string is refused
     * @param array<string, mixed>|null $resolution the chosen action; for a buyer outside Peppol the path and the basis of consent, never correspondence
     */
    public function resolve(int $id, string $actorId, ?string $reason, ?array $resolution = null): ReviewItem
    {
        return $this->close($id, ReviewItem::RESOLVED, $actorId, $reason, $resolution);
    }

    public function dismiss(int $id, string $actorId, string $reason): ReviewItem
    {
        return $this->close($id, ReviewItem::DISMISSED, $actorId, $reason, null);
    }

    /** Merges $details into an open item's details (the others are kept); false when it is not open. */
    public function note(int $id, array $details): bool
    {
        return $this->merge($id, $details, []);
    }

    /**
     * note() for a recheck that leaves the item open, with the operator's free-text reason kept in the audit column
     * `recheck_reason`, never in details (shown in the Reviews tab and to agents). NULL (an agent gave none) clears it.
     */
    public function noteRecheck(int $id, array $details, ?string $reason): bool
    {
        $reason = $reason === null ? null : trim($reason);

        return $this->merge($id, $details, ['recheck_reason' => $reason === null || $reason === '' ? null : Redactor::text($reason, [], 500)]);
    }

    /** The audit-only reason of the item's last recheck, if any. */
    public function recheckReason(int $id): ?string
    {
        $reason = $this->table()->where('id', $id)->value('recheck_reason');

        return $reason === null ? null : (string) $reason;
    }

    /** @param array<string, ?string> $columns */
    private function merge(int $id, array $details, array $columns): bool
    {
        // Row-locked like raise(), so a concurrent raise neither loses this merge nor has its details reverted.
        return $this->connection()->transaction(function () use ($id, $details, $columns): bool {
            $row = $this->table()->where('id', $id)->lockForUpdate()->first();
            $item = $row === null ? null : self::hydrate($row);

            if ($item === null || !$item->isOpen()) {
                return false;
            }

            $merged = self::safeDetails(array_replace($item->details, $details));

            return $this->table()->where('id', $id)->where('open_marker', true)->update($columns + [
                'details' => $merged === [] ? null : json_encode($merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => gmdate(self::FORMAT),
            ]) === 1;
        });
    }

    public function find(int $id): ?ReviewItem
    {
        $row = $this->table()->where('id', $id)->first();

        return $row === null ? null : self::hydrate($row);
    }

    /** Whether an item of the code and subject was ever raised, open or closed. */
    public function raised(string $connectionId, string $code, string $subjectKey): bool
    {
        return $this->table()->where(['connection_id' => $connectionId, 'code' => $code, 'subject_key' => $subjectKey])->exists();
    }

    /**
     * Items of the code, open or closed, raised on a whole order rather than on one of its refunds. An own subject of a
     * refund hashed for its length may be among them (subject()): the caller compares the subject.
     *
     * @return list<ReviewItem>
     */
    public function onOrders(string $code): array
    {
        return $this->table()->where('code', $code)->where('subject_key', 'not like', '%:refund:%')
            ->orderBy('id')->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /**
     * Items of the code and subject: the open one first, then the closed ones, newest first; locked until the caller's
     * transaction ends.
     *
     * @return list<ReviewItem>
     */
    public function history(string $connectionId, string $code, string $subjectKey): array
    {
        return $this->table()->where(['connection_id' => $connectionId, 'code' => $code, 'subject_key' => $subjectKey])
            ->orderByDesc('id')->lockForUpdate()->get()->map(static fn (object $row) => self::hydrate($row))
            ->sortByDesc(static fn (ReviewItem $item) => $item->isOpen())->values()->all();
    }

    /**
     * Moves an item to another subject; its id, state and details stay, so what points to it still works. Only one open
     * item of a code fits a subject: the caller looks first. False when it moved, or was raised again (which replaces
     * its details), since `$item` was read.
     */
    public function rekey(ReviewItem $item, string $to): bool
    {
        return $this->table()->where('id', $item->id)->where('subject_key', $item->subjectKey)->where('count', $item->count)->update(['subject_key' => $to]) === 1;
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

    /** Open items, only those created at or after `$since` when given. */
    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->table()->where('open_marker', true)
            ->when($since !== null, static fn ($q) => $q->where('created_at', '>=', \DateTimeImmutable::createFromInterface($since)->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT)))
            ->count();
    }

    /**
     * One page (from 1) of open items, oldest first.
     *
     * @return list<ReviewItem>
     */
    public function openPage(int $page, int $size, ?string $code = null): array
    {
        return $this->table()->where('open_marker', true)
            ->when($code !== null, static fn ($q) => $q->where('code', $code))
            ->orderBy('id')->offset(max(0, $page - 1) * $size)->limit($size)
            ->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /**
     * The invoice of an order was recorded: each of its refunds reviewed as REFUND_NO_INVOICE (open or closed) gets one
     * REFUND_INVOICE_APPEARED. Raised here because that review settled the refund's delivery, so nothing redelivers it.
     *
     * @return int the items raised
     */
    public function invoiceAppeared(string $connectionId, string $environment, string $orderSubjectKey, string $orderId, string $invoiceId): int
    {
        $prefix = $orderSubjectKey . ':refund:';
        // A long subject is hashed after its first bytes (subject()): those narrow the rows, then the details' hash of the full order subject decides.
        $like = strtr(mb_strcut($prefix, 0, self::SUBJECT_MAX - 65, 'UTF-8'), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $raised = 0;
        $rows = $this->table()->where(['connection_id' => $connectionId, 'code' => ReviewRequired::REFUND_NO_INVOICE])
            ->whereRaw("subject_key LIKE ? ESCAPE '!'", [$like])->orderBy('id')->get();

        foreach ($rows->map(static fn (object $row) => self::hydrate($row))->keyBy('subjectKey') as $subject => $item) {
            $subject = (string) $subject;

            // Reviews raised before order_hash was stored are matched by the local order id.
            $sameOrder = isset($item->details['order_hash']) ? $item->details['order_hash'] === hash('sha256', $orderSubjectKey) : ($item->details['order_id'] ?? null) === $orderId;

            if (!str_starts_with($subject, $prefix) && !$sameOrder) {
                continue;
            }

            if (!$this->raised($connectionId, ReviewRequired::REFUND_INVOICE_APPEARED, $subject)) {
                $this->raise($connectionId, $environment, ReviewRequired::REFUND_INVOICE_APPEARED, $subject,
                    ['order_id' => $orderId, 'invoice_id' => $invoiceId, 'amount_minor' => $item->details['amount_minor'] ?? null]);
                $raised++;
            }
        }

        return $raised;
    }

    /**
     * An invoice was read from efaktura.sk: closes its PAYMENT_LANDED_TWICE items of which it lists only one payment now.
     * A reading without `payments`, or with neither of the two, proves nothing and closes nothing.
     *
     * @param array<array-key, mixed> $invoice as efaktura.sk answered it
     */
    public function paymentsRead(string $connectionId, string $invoiceId, array $invoice): void
    {
        if (!is_array($invoice['payments'] ?? null) || $invoice['payments'] === []) {
            return;
        }

        $listed = array_map(static fn ($p) => is_array($p) && is_scalar($p['id'] ?? null) ? (string) $p['id'] : '', $invoice['payments']);
        $rows = $this->table()->where(['connection_id' => $connectionId, 'code' => ReviewRequired::PAYMENT_LANDED_TWICE, 'open_marker' => true])->get();

        foreach ($rows->map(static fn (object $row) => self::hydrate($row)) as $item) {
            if (($item->details['invoice_id'] ?? null) !== $invoiceId || count(array_intersect($item->details['payment_ids'] ?? [], $listed)) !== 1) {
                continue;
            }

            try {
                $this->resolve($item->id, aFinaEfakturaServiceProvider::SOURCE, 'efaktura.sk lists only one of the two payments now.', ['action' => 'payment_removed', 'invoice_id' => $invoiceId]);
            } catch (\RuntimeException) {
                // Closed by someone else meanwhile.
            }
        }
    }

    /** @return list<ReviewItem> open items about one subject, such as an order */
    public function openFor(string $connectionId, string $subjectKey): array
    {
        return $this->table()->where(['connection_id' => $connectionId, 'subject_key' => $subjectKey, 'open_marker' => true])
            ->orderBy('id')->get()->map(static fn (object $row) => self::hydrate($row))->all();
    }

    /**
     * What may be stored as details (or, with RESOLUTION_KEYS, as a resolution): the allowed keys whose value is of
     * their kind. Everything else is dropped.
     *
     * @param array<array-key, mixed> $details
     * @param array<string, string> $allowed key => kind
     * @return array<string, int|string|list<string>>
     */
    public static function safeDetails(array $details, array $allowed = self::DETAIL_KEYS): array
    {
        $safe = [];

        foreach ($allowed as $key => $kind) {
            if (!array_key_exists($key, $details)) {
                continue;
            }

            $value = $details[$key];
            $item = match ($kind) {
                'fields' => 'field',
                'codes' => 'code',
                'tokens' => 'token',
                'ids' => 'id',
                default => null,
            };

            if ($item !== null) {
                if (is_array($value) && array_is_list($value) && count($value) <= 20 && $value !== []
                    && array_filter($value, static fn ($v) => !self::is($item, $v)) === []) {
                    $safe[$key] = array_values($value);
                }
            } elseif ($kind === 'int' ? is_int($value) && $value >= 0 : self::is($kind, $value)) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }

    private static function is(string $kind, mixed $value): bool
    {
        return is_string($value) && preg_match(self::KINDS[$kind], $value) === 1;
    }

    /** @param array<string, mixed>|null $resolution */
    private function close(int $id, string $status, string $actorId, ?string $reason, ?array $resolution): ReviewItem
    {
        $actorId = trim($actorId);
        $reason = $reason === null ? null : trim($reason);

        if ($actorId === '' || strlen($actorId) > 64 || $reason === '') {
            throw new \InvalidArgumentException('Closing a review item needs an operator id (1 to 64 bytes) and a reason.');
        }

        $updated = $this->table()->where('id', $id)->where('open_marker', true)->update([
            'status' => $status,
            'open_marker' => null,
            'resolved_by' => $actorId,
            'reason' => $reason === null ? null : Redactor::text($reason, [], 500),
            'resolution' => $resolution === null ? null : json_encode(self::safeDetails($resolution, self::RESOLUTION_KEYS), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => gmdate(self::FORMAT),
        ]);

        if ($updated !== 1) {
            throw new \RuntimeException("Review item {$id} does not exist or is not open.");
        }

        $this->wakeAfterCommit($id);

        return $this->find($id) ?? throw new \RuntimeException("Review item {$id} disappeared.");
    }

    /**
     * Wakes the deliveries parked on the item once its close is committed (now, outside a transaction). The subject
     * is this package's own, so no other consumer's deliveries wait on it.
     */
    private function wakeAfterCommit(int $id): void
    {
        $wake = function () use ($id): void {
            try {
                ($this->parking ?? new Parking(connection: $this->db))->wake(self::wakeSubject($id));
            } catch (\Throwable) {
                // The close stands; parked deliveries are still rechecked by the kernel's safety timer.
            }
        };
        $connection = $this->connection();

        try {
            if ($connection->transactionLevel() > 0 && method_exists($connection, 'afterCommit')) {
                $connection->afterCommit($wake);

                return;
            }
        } catch (\RuntimeException) {
            // No transactions manager in this process: woken in the caller's transaction, which Parking allows.
        }

        $wake();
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
