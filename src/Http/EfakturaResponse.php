<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

/**
 * A successful JSON answer. `data` is the payload: the `data` envelope unwrapped when efaktura.sk sent one, else the
 * whole body (A.38: `GET /v1/agent/organizations/{id}` has no envelope). `meta` holds the envelope's other keys.
 */
final class EfakturaResponse
{
    /**
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public readonly int $status,
        public readonly array $data,
        public readonly RateLimitHeaders $rateLimit,
        public readonly ?string $requestId = null,
        public readonly int $durationMs = 0,
        public readonly array $meta = [],
    ) {
    }

    /**
     * Unwraps a decoded body softly: `{"data": ...}` gives its `data`, anything else stays as it is.
     *
     * @param array<array-key, mixed> $body
     * @return array{0: array<array-key, mixed>, 1: array<string, mixed>}
     */
    public static function unwrap(array $body): array
    {
        if (!array_is_list($body) && array_key_exists('data', $body) && is_array($body['data'])) {
            $meta = $body;
            unset($meta['data']);

            return [$body['data'], $meta];
        }

        return [$body, []];
    }
}
