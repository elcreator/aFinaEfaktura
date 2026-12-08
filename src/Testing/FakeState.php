<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/**
 * Everything the fake remembers, as plain arrays so the HTTP mode can keep it in a JSON file between requests.
 */
final class FakeState
{
    /**
     * API keys: environment (`live`|`test`), organisation ids the key may use, scopes, per-minute limit.
     *
     * @var array<string, array{environment: string, organizations: list<string>, scopes: list<string>, per_minute: int}>
     */
    public array $keys = [];

    /**
     * OAuth access tokens (EF02 issues them through the fake's token endpoint): environment, the consented
     * organisations (the first is the token's `org_id`), scopes, per-minute limit, expiry and revocation.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $tokens = [];

    /**
     * OAuth clients registered through DCR: secret, redirect URIs, resources, name.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $clients = [];

    /** Authorization codes waiting for their exchange: client, redirect URI, PKCE challenge, resource, scopes, organisations, expiry. */
    public array $codes = [];

    /** Refresh tokens: grant, client, used (rotated away). */
    public array $refreshTokens = [];

    /** Grants (one per consent): client, organisations, scopes, resource, environment, revoked. */
    public array $grants = [];

    /**
     * Per organisation id: `organization` (the record the API shows), `peppol_status`, `environment`,
     * `number_prefix`, `numbers` (last number per year), `invoices` by id, `monthly_limit`, `calls_month`, `calls`.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $organizations = [];

    /** Company ids (IČO, DIČ) the fake's "business register" knows; others need `made_up_details` in the sandbox. */
    public array $registry = [];

    /** Peppol participants registered besides the organisations' own (`9915:<DIČ>`, `0245:<DIČ>`). */
    public array $participants = [];

    /** The recipient lookup answers `lookup_unavailable: true`. */
    public bool $recipientUnavailable = false;

    /** @var array<string, array<string, array{hash: string, status: int, body: string, at: int}>> by org, then key */
    public array $idempotency = [];

    /** Minute windows: `key:<hash>`, `org:<id>:invoices`, `org:<id>:pdf` → start and count. */
    public array $windows = [];

    /** Named switches for unverified API behaviour (docs/efaktura-api-notes.md). */
    public array $switches = [];

    /** @var list<array{fault: array, method: string, path: string, remaining: int}> */
    public array $faults = [];

    /** @var list<array<string, mixed>> */
    public array $journal = [];

    /** Signed webhook deliveries (FakeWebhooks): id, org, webhook_id, url, event, body, headers, attempts. */
    public array $deliveries = [];

    /** @var list<string> ids of the Peppol events served by `GET peppol/events`, repeats included */
    public array $servedEvents = [];

    public int $sequence = 0;

    /** ISO time the clock is frozen at, or null for the real time plus `$offset`. */
    public ?string $frozenAt = null;

    public int $offset = 0;

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $data): self
    {
        $state = new self();

        foreach (get_object_vars($state) as $name => $default) {
            if (array_key_exists($name, $data)) {
                $state->{$name} = $data[$name];
            }
        }

        return $state;
    }
}
