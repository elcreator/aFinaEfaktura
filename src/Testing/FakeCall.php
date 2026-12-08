<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/** One journal entry: what reached the fake, what it answered and when (fake clock). Secrets are masked. */
final class FakeCall
{
    /**
     * @param array<string, string> $query
     * @param array<array-key, mixed>|string $body decoded JSON body; the raw string (masked) otherwise
     * @param string|null $auth `api_key`, `bearer` or null: the kind only, never the credential
     * @param string|null $idempotencyKey the first 8 hex characters of the key's SHA-256
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array|string $body,
        public readonly int $status,
        public readonly string $at,
        public readonly ?string $auth = null,
        public readonly ?string $organization = null,
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $fault = null,
    ) {
    }

    public function isWrite(): bool
    {
        return $this->method !== 'GET';
    }

    /** The fake applied the request (the client may still not have seen the answer). */
    public function applied(): bool
    {
        return ($this->fault === null || in_array($this->fault, Fault::APPLYING, true)) && $this->status >= 200 && $this->status < 300;
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['method'],
            (string) $data['path'],
            (array) ($data['query'] ?? []),
            is_array($data['body'] ?? null) ? $data['body'] : (string) ($data['body'] ?? ''),
            (int) $data['status'],
            (string) $data['at'],
            isset($data['auth']) ? (string) $data['auth'] : null,
            isset($data['organization']) ? (string) $data['organization'] : null,
            isset($data['idempotencyKey']) ? (string) $data['idempotencyKey'] : null,
            isset($data['fault']) ? (string) $data['fault'] : null,
        );
    }
}
