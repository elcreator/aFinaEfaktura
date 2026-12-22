<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

/**
 * Earlier confirmed allocations of an invoice read against its lines now (ACC-13ef-remap). An allocated line counts on
 * the line at its own place while that line is the same there (its fingerprint), else on the line a person mapped it
 * to while that one is still the same at its place (table `efaktura_refund_line_maps`); otherwise it is stale and what
 * is left of the lines is not known.
 *
 * A mapping is proposed only from the allocation's own stored lines, never through an older mapping, and only when the
 * line's content (LineAllocation::content(), without its place) is unique among the lines the allocation was made on
 * and among the lines now. Zero or several lines alike leave the refund to a person; the first match is never taken.
 */
final class LineMappings
{
    public const NONE = 'none';
    public const MANY = 'many';
    public const OLD_ALIKE = 'old_alike';

    /**
     * @param list<object> $earlier confirmed allocations: id, lines, allocation, prices_include_vat
     * @param list<object> $maps confirmed mappings of them: allocation_id, old_line, new_line, old_fingerprint, new_fingerprint; newest first
     * @param list<array<string, mixed>> $lines the invoice's lines now, as LineAllocation::lines() gives them
     * @return array{consumed: array<int, int>, stale: list<array{allocation: object, old: int, amount: int}>}
     */
    public static function resolve(array $earlier, array $maps, array $lines): array
    {
        $now = array_column($lines, 'fingerprint', 'line');
        $mapped = [];
        $consumed = [];
        $stale = [];

        foreach ($maps as $map) {
            $mapped[$map->allocation_id . '/' . $map->old_line . '/' . $map->old_fingerprint][] = $map;
        }

        foreach ($earlier as $row) {
            $then = array_column((array) $row->lines, 'fingerprint', 'line');
            $targets = [];

            foreach ((array) $row->allocation as $old => $amount) {
                $old = (int) $old;
                $target = null;

                if (isset($then[$old]) && $then[$old] === ($now[$old] ?? null)) {
                    $target = $old;
                } elseif (isset($then[$old])) {
                    foreach ($mapped[$row->id . '/' . $old . '/' . $then[$old]] ?? [] as $map) {
                        if (($now[(int) $map->new_line] ?? null) === $map->new_fingerprint) {
                            $target = (int) $map->new_line;

                            break;
                        }
                    }
                }

                // Two lines of one allocation on one line now would count one of them twice: neither is known then.
                if ($target === null || isset($targets[$target])) {
                    $stale[] = ['allocation' => $row, 'old' => $old, 'amount' => (int) $amount];

                    continue;
                }

                $targets[$target] = true;
                $consumed[$target] = ($consumed[$target] ?? 0) + (int) $amount;
            }
        }

        return ['consumed' => $consumed, 'stale' => $stale];
    }

    /**
     * The mapping of the stale lines to the lines now, all of them or none: `code` is null and `blocked` says why for
     * the first line that has no single line alike.
     *
     * @param list<array{allocation: object, old: int, amount: int}> $stale as resolve() gives them
     * @param list<array<string, mixed>> $lines the invoice's lines now
     * @return array{code: ?string, entries: list<array<string, mixed>>, blocked: ?array{why: string, line: int, order: string, description: string, count: int}}
     */
    public static function propose(array $stale, array $lines, bool $gross): array
    {
        $now = [];
        $entries = [];
        $taken = [];

        foreach ($lines as $line) {
            $now[LineAllocation::content($line, $gross)][] = $line;
        }

        foreach ($stale as ['allocation' => $row, 'old' => $old, 'amount' => $amount]) {
            $then = array_column((array) $row->lines, null, 'line');
            $line = $then[$old] ?? null;
            $content = $line === null ? null : LineAllocation::content($line, (bool) $row->prices_include_vat);
            $alike = $content === null ? 0 : count(array_filter($then, static fn (array $l) => LineAllocation::content($l, (bool) $row->prices_include_vat) === $content));
            $candidates = $content === null ? [] : $now[$content] ?? [];
            $why = match (true) {
                $alike > 1 => self::OLD_ALIKE,
                $candidates === [] => self::NONE,
                count($candidates) > 1 => self::MANY,
                isset($taken[$row->id][$candidates[0]['line']]) => self::OLD_ALIKE,
                default => null,
            };

            if ($why !== null) {
                return ['code' => null, 'entries' => [], 'blocked' => ['why' => $why, 'line' => $old, 'order' => (string) $row->order_local_id,
                    'description' => (string) ($line['description'] ?? ''), 'count' => match ($why) { self::MANY => count($candidates), self::OLD_ALIKE => $alike, default => 0 }]];
            }

            $new = $candidates[0];
            $taken[$row->id][$new['line']] = true;
            $entries[] = ['allocation_id' => (int) $row->id, 'refund_ref' => (string) $row->refund_ref, 'old_line' => $old, 'new_line' => (int) $new['line'],
                'old_fingerprint' => (string) $line['fingerprint'], 'new_fingerprint' => (string) $new['fingerprint'], 'content_fingerprint' => $content,
                'description' => (string) $new['description'], 'amount' => $amount];
        }

        return ['code' => self::code($entries, $lines), 'entries' => $entries, 'blocked' => null];
    }

    /**
     * The short code a person confirms a mapping by: it changes with any pair and with any line of the invoice now.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $lines
     */
    public static function code(array $entries, array $lines): string
    {
        $pairs = array_map(static fn (array $e) => [$e['allocation_id'], $e['old_line'], $e['old_fingerprint'], $e['new_line'], $e['new_fingerprint']], $entries);

        return strtoupper(substr(hash('sha256', json_encode([$pairs, array_column($lines, 'fingerprint')], JSON_THROW_ON_ERROR)), 0, 10));
    }
}
