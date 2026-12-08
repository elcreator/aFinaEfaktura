<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

/**
 * efaktura.sk's per-minute limit as its headers state it (A.24, confirmed on the sandbox 2026-12-08), never
 * assumed: `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset` (Unix time) and, on a 429,
 * `Retry-After` (seconds).
 */
final class RateLimitHeaders
{
    public function __construct(
        public readonly ?int $limit = null,
        public readonly ?int $remaining = null,
        public readonly ?int $reset = null,
        public readonly ?int $retryAfter = null,
    ) {
    }

    public static function parse(?string $limit, ?string $remaining, ?string $reset, ?string $retryAfter = null): self
    {
        return new self(self::int($limit), self::int($remaining), self::int($reset), self::int($retryAfter));
    }

    /** Whether the answer said how many requests are left and when the window resets. */
    public function known(): bool
    {
        return $this->remaining !== null && $this->reset !== null;
    }

    /** Seconds from `$now` until the window resets; null when the answer did not say. */
    public function secondsUntilReset(\DateTimeInterface $now): ?int
    {
        return $this->reset === null ? null : max(0, $this->reset - $now->getTimestamp());
    }

    private static function int(?string $value): ?int
    {
        $value = $value === null ? '' : trim($value);

        return preg_match('~^\d{1,12}$~', $value) === 1 ? (int) $value : null;
    }
}
