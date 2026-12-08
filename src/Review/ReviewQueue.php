<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Review;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Items for the owner to look at (`efaktura_reviews`, spec §20.3). One open item per connection, code and subject:
 * the same finding again raises its count. EF02 opens QUOTA_EXHAUSTED; EF03 adds the listing and the actions.
 */
final class ReviewQueue
{
    public const TABLE = 'efaktura_reviews';

    public const QUOTA_EXHAUSTED = 'QUOTA_EXHAUSTED';

    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /**
     * Opens the item, or counts it again while it is open.
     *
     * @param array<string, scalar|null> $details no personal data
     */
    public function open(string $connectionId, string $environment, string $code, string $subjectKey, array $details = []): void
    {
        $now = gmdate(self::FORMAT);
        $key = ['connection_id' => $connectionId, 'code' => $code, 'subject_key' => $subjectKey, 'open_marker' => true];
        $counted = fn () => $this->table()->where($key)->update(['count' => DB::raw('count + 1'), 'updated_at' => $now]);

        if ($counted() > 0) {
            return;
        }

        $inserted = $this->table()->insertOrIgnore($key + [
            'environment' => $environment,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'count' => 1,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted === 0) {
            // Another process opened it in between.
            $counted();
        }
    }

    /** @return list<array<string, mixed>> open items of a connection, newest first */
    public function openItems(string $connectionId): array
    {
        return array_map(static fn ($row) => (array) $row, $this->table()->where(['connection_id' => $connectionId, 'open_marker' => true])
            ->orderByDesc('updated_at')->get()->all());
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
