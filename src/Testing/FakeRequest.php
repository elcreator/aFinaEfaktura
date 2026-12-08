<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/**
 * A request as a fake handler sees it: the path below `/v1/agent`, route parameters, the decoded body, the caller
 * (`principal`: environment, scopes, organisations) and the organisation it acts for.
 */
final class FakeRequest
{
    /**
     * @param array<string, mixed> $query
     * @param array<array-key, mixed>|string $body
     * @param array<string, string> $headers lower-case names
     * @param array<string, string> $params route parameters such as `id`
     * @param array<string, mixed> $principal
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array|string $body,
        public readonly array $headers,
        public readonly array $params = [],
        public readonly array $principal = [],
        public readonly ?string $organization = null,
    ) {
    }

    public function with(array $params, array $principal, ?string $organization): self
    {
        return new self($this->method, $this->path, $this->query, $this->body, $this->headers, $params, $principal, $organization);
    }

    /** @return array<array-key, mixed> */
    public function input(): array
    {
        return is_array($this->body) ? $this->body : [];
    }

    public function environment(): string
    {
        return (string) ($this->principal['environment'] ?? 'test');
    }
}
