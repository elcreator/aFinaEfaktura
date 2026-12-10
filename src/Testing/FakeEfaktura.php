<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * A stateful fake of the efaktura.sk Agent API, for tests, the demo stand (`efaktura:demo --fake`, EF10) and videos.
 * No request ever leaves the process (or the HTTP stub): there are no real efaktura.sk calls.
 *
 * - In-process: `install($http)` answers every request to api.efaktura.sk made through a Laravel HTTP client
 *   factory; requests to other hosts fall through to the factory's other fakes.
 * - HTTP: FakeHttpServer serves the same engine behind `php -S`, keeping its state in a file.
 *
 * The engine authenticates the API key (`X-API-Key`, with `X-Organization-Id` for an organisation's data) or an
 * OAuth bearer token issued by its own OAuth endpoints (FakeOAuth: registration, consent, token), checks the scope a
 * route needs, counts the per-minute limit of the key (`X-RateLimit-*`
 * headers, 429 with `Retry-After`), the per-organisation limits (30 invoice creates and 10 PDFs a minute) and the
 * monthly calls of each organisation. Every request is journaled (method, path, query, body with secrets and email
 * addresses masked, status, fake-clock time, the hash of an `Idempotency-Key`); faults can be injected per method and
 * path. Routes are a table (see route()), so later cards add endpoints the same way.
 *
 * The engine depends on plain PHP only, so the HTTP stub runs without the CMS autoloader. Anything not verified in
 * the spec's Appendix A is a named switch or listed in docs/efaktura-api-notes.md. Fixtures are invented
 * (`example.test`, fictitious IČO and DIČ).
 */
final class FakeEfaktura
{
    public const HOST = 'api.efaktura.sk';
    public const PREFIX = '/v1/agent';

    /** Seeded credentials, obviously fake. Their shape never matches a real key. */
    public const KEY_TEST = 'efk_pk_test_fake-key-0001';
    public const KEY_TEST_READ_ONLY = 'efk_pk_test_fake-key-read';
    public const KEY_LIVE = 'efk_live_fake-key-0001';
    public const TOKEN = 'fake-oauth-access-0001';

    /** Seeded organisations: the demo shop (Peppol enrolled), a second one of the same key, one the keys cannot use. */
    public const ORG = '7d0f3c1e-0000-4000-8000-000000000001';
    public const ORG_NEW = '7d0f3c1e-0000-4000-8000-000000000002';
    public const ORG_FOREIGN = '7d0f3c1e-0000-4000-8000-000000000003';
    public const ORG_LIVE = '7d0f3c1e-0000-4000-8000-000000000004';

    /** Sandbox enrolment test tokens (owner-supplied docs, 2026-12-08). */
    public const ENROLL_INVALID = '000000000000dead';
    public const ENROLL_HELD_ELSEWHERE = '000000000000beef';

    public const DOCUMENT_TYPES = ['invoice', 'proforma', 'self_invoice', 'final_invoice', 'credit_note', 'debit_note'];
    public const VAT_RATES = ['0', '5', '19', '23'];

    /** Per organisation and minute (A.24). */
    public const INVOICE_CREATES_PER_MINUTE = 30;
    public const PDFS_PER_MINUTE = 10;

    public const TIME_ZONE = 'Europe/Bratislava';
    public const MASK = '********';

    /**
     * Unverified behaviour (Appendix A, U), with the value the fake assumes until the sandbox gate (G4) checks it.
     *
     * - `idempotency_ttl_hours` (A.8): how long efaktura.sk keeps an `Idempotency-Key`; null keeps it forever.
     * - `list_filter_order_number` (A.42): whether `GET invoices?order_number=` filters; off ignores the parameter.
     * - `data_envelope` (A.38): whether invoice answers come inside `{"data": ...}`. The organisation list does
     *   (sandbox, 2026-12-08); `organizations/{id}` never does (owner-supplied docs).
     * - `organization_fields` (A.38): which organisation fields the answers carry: `none` (id and name), `basic`
     *   (plus IČO and DIČ) or `full` (plus IČ DPH, country and plan).
     * - `peppol_status_field` (A.64): whether `organizations/{id}` carries `peppol_status`.
     * - `webhooks_list` (A.22): whether `GET /v1/agent/webhooks` is served (off answers 404).
     * - `vat_rounding` (A.6): `line` rounds VAT per item, `document` per rate summary.
     * - `negative_lines` (A.6): whether an item may have a negative price (discounts); off answers 400.
     * - `prices_include_vat_supported` (A.6): off answers `PRICES_INCLUDE_VAT_UNSUPPORTED` to gross prices.
     * - `exemption_reason_required` (A.6): whether a 0 % item with a treatment of `exemption_reason_treatments`
     *   (comma-separated, the package's default tokens for exempt and reverse charge) needs `exemption_reason`.
     * - `recipient_scope` (A.18): the scope `GET /peppol/recipient` needs; null asks none.
     * - `peppol_settle_seconds` (A.15): seconds from a send until `peppol/status` answers `SENT` (or `ERROR`).
     * - `peppol_inactive_status`, `peppol_network_status` (A.63): the HTTP status of the send refused for an
     *   inactive Peppol account or the other Peppol network (known only by their messages).
     * - `receiver_not_registered_on` (A.19): where a recipient outside Peppol shows: `send` (422
     *   `RECEIVER_NOT_REGISTERED`) or `status` (`ERROR` with that message).
     * - `payment_date_field` (A.36): the name of the payment's date field.
     * - `payment_idempotency` (A.36): whether `POST invoices/{id}/payments` honours `Idempotency-Key`.
     * - `invoice_payments_listed` (A.36): whether `GET invoices/{id}` lists the invoice's `payments`.
     * - EF06 (FakeWebhooks): `webhook_resign_retries` (A.22: a retry signed again at its own time, or with the first
     *   signature), `webhook_live_mode` (A.51: `data.mode` of live events; null leaves it out),
     *   `webhook_test_flag_required` (A.51: sandbox events only to endpoints marked `test`), `fs_report_event_style`
     *   (A.45: `partner` names `peppol.document.fs_report_*`, `events` names `fs_report.*`), `fs_report_outcome`,
     *   `events_invoice_field` (A.17: the invoice id's field in the event list), `evidence_available` (A.16),
     *   `peppol_deliver_seconds` and `fs_report_seconds` (A.15, A.45: from `SENT` to the delivery and the report),
     *   `events_continuation` (A.17: a query parameter that pages after an event id; null: paging by time only).
     */
    public const SWITCHES = [
        'idempotency_ttl_hours' => 24,
        'list_filter_order_number' => false,
        'data_envelope' => true,
        'organization_fields' => 'full',
        'peppol_status_field' => true,
        'webhooks_list' => true,
        // EF03: what efaktura.sk accepts in `customer` and `items` (A.6 names the fields, not their limits or values).
        'customer_address_strict' => true,
        'item_description_max' => 255,
        // Comma-separated accepted values; null accepts any non-empty value.
        'payment_method_values' => null,
        'language_values' => null,
        'tax_treatment_values' => null,
        // EF04: how efaktura.sk totals an invoice and what it takes in `items` (A.6 names the fields only).
        // `line`: VAT rounded per item; `document`: per rate summary.
        'vat_rounding' => 'line',
        'negative_lines' => true,
        // EF08: the sign of a credit note's prices (A.11 does not say): positive or negative.
        'credit_note_sign' => 'positive',
        'prices_include_vat_supported' => true,
        'exemption_reason_required' => true,
        'exemption_reason_treatments' => 'exempt,reverse_charge',
        // The scope `GET /peppol/recipient` needs (not published); null asks none.
        'recipient_scope' => null,
        // EF05: the Peppol send, its status and payments (A.13–A.15, A.19, A.36, A.63).
        'peppol_settle_seconds' => 0,
        'peppol_inactive_status' => 422,
        'peppol_network_status' => 422,
        'receiver_not_registered_on' => 'send',
        'payment_date_field' => 'payment_date',
        'payment_idempotency' => false,
        'invoice_payments_listed' => true,
        // EF06: webhooks, the event list and evidence (A.16, A.17, A.22, A.45, A.51).
        'webhook_resign_retries' => false,
        'webhook_live_mode' => 'live',
        'webhook_test_flag_required' => true,
        'fs_report_event_style' => 'partner',
        'fs_report_outcome' => 'accepted',
        'events_invoice_field' => 'invoice_id',
        'evidence_available' => true,
        'peppol_deliver_seconds' => 60,
        'fs_report_seconds' => 3600,
        'events_continuation' => null,
        // EF07: what `GET invoices/{id}/xml` gives for an invoice never sent through Peppol (U): `preview` (the UBL
        // as a preview) or `none` (404).
        'unsent_ubl_download' => 'preview',
    ];

    /** Keys of `customer` and of its address the fake accepts while `customer_address_strict` is on. */
    public const CUSTOMER_KEYS = ['name', 'ico', 'dic', 'ic_dph', 'address', 'email', 'phone', 'made_up_details'];
    public const ADDRESS_KEYS = ['street', 'city', 'postalCode', 'country'];

    /** Request keys the journal masks at any depth. */
    private const SECRET_KEYS = ['api_key', 'x-api-key', 'authorization', 'token', 'access_token', 'refresh_token', 'id_token', 'client_secret', 'webhook_secret', 'webhook_secret_next', 'secret', 'signature', 'x-webhook-signature', 'password', 'code_verifier', 'verificationtokenhex', 'migrationcode'];

    /** Also masked on the OAuth endpoints, where they are one-time secrets rather than data. */
    private const OAUTH_SECRET_KEYS = ['code', 'state', 'code_challenge'];

    private const EMAIL = '~[\w.+\-]+(?:@|%40)[\w\-]+(?:\.[\w\-]+)+~i';

    private FakeState $state;

    /** @var list<array{method: string, regex: string, handler: callable, organization: bool, scope: ?string}> */
    private array $routes = [];

    /** HTTP mode: serve any host. */
    private bool $anyHost = false;

    public function __construct(?FakeState $state = null)
    {
        $this->state = $state ?? self::seededState();
        (new FakeApi($this))->register();
        (new FakeWebhooks($this))->register();
    }

    public static function seeded(): self
    {
        return new self();
    }

    public static function fromArray(array $data): self
    {
        return new self(FakeState::fromArray($data));
    }

    public function toArray(): array
    {
        return $this->state->toArray();
    }

    /** Forgets everything (documents, journal, faults) and starts from `$state`. */
    public function resetTo(FakeState $state): self
    {
        $this->state = $state;

        return $this;
    }

    /** @internal for the engine's own handlers */
    public function state(): FakeState
    {
        return $this->state;
    }

    /** HTTP mode: answer whatever host the request names. */
    public function serveAnyHost(): self
    {
        $this->anyHost = true;

        return $this;
    }

    /**
     * Adds an endpoint. `$pattern` is a path below /v1/agent with `{id}` placeholders, e.g. `/invoices/{id}/pdf`.
     * `$organization` routes act for an organisation: an API key must send `X-Organization-Id` for one it may use; a
     * token acts for its `org_id` unless the header names another consented one. `$scope` is checked first.
     *
     * @param callable(FakeRequest): FakeResponse $handler
     */
    public function route(string $method, string $pattern, callable $handler, bool $organization = true, ?string $scope = null): self
    {
        $regex = strtr(preg_quote($pattern, '~'), ['\{id\}' => '(?P<id>[A-Za-z0-9-]{1,64})']);
        // A later route of the same method and path wins: a test may override one.
        array_unshift($this->routes, ['method' => strtoupper($method), 'regex' => '~^' . $regex . '$~', 'handler' => $handler, 'organization' => $organization, 'scope' => $scope]);

        return $this;
    }

    // ---- In-process adapter ---------------------------------------------------------------------------------

    /** Answers api.efaktura.sk on `$http`; other hosts fall through to its other fakes. */
    public function install(Factory $http): Factory
    {
        return $http->fake(function (Request $request) {
            if (!$this->recognises($request->url())) {
                return null;
            }

            $headers = [];

            foreach ($request->headers() as $name => $values) {
                $headers[$name] = implode(', ', (array) $values);
            }

            $response = $this->handle($request->method(), $request->url(), $headers, $request->body());

            if ($response->timeout !== null) {
                return Factory::failedConnection($response->timeout->kind === Fault::TIMEOUT
                    ? 'cURL error 28: Connection timed out after 10001 milliseconds (FakeEfaktura timeout)'
                    : 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received (FakeEfaktura timeout_after_write)');
            }

            return Factory::response($response->body, $response->status, $response->headers);
        });
    }

    public function recognises(string $url): bool
    {
        return $this->anyHost || strtolower((string) parse_url($url, PHP_URL_HOST)) === self::HOST;
    }

    // ---- Engine ---------------------------------------------------------------------------------------------

    /** @param array<string, string|list<string>> $headers */
    public function handle(string $method, string $url, array $headers = [], string $body = ''): FakeResponse
    {
        $method = strtoupper($method);
        $parts = parse_url($url) ?: [];
        $fullPath = '/' . ltrim(rawurldecode((string) ($parts['path'] ?? '/')), '/');
        parse_str((string) ($parts['query'] ?? ''), $query);
        $headers = self::normalizeHeaders($headers);
        $params = self::parseBody($body, $headers['content-type'] ?? '');
        $fault = null;
        $requestId = $this->nextRequestId();

        if (FakeOAuth::handles($fullPath)) {
            // The OAuth endpoints authenticate the client themselves and have no faults, limits or quota.
            $response = $this->oauth()->handle($method, $fullPath, $query, $params, $headers);
        } elseif (!str_starts_with($fullPath, self::PREFIX . '/')) {
            $response = FakeResponse::error(404, 'NOT_FOUND', 'FakeEfaktura serves only /v1/agent and its OAuth endpoints.');
        } else {
            $fault = $this->takeFault($method, $fullPath);
            $request = new FakeRequest($method, substr($fullPath, strlen(self::PREFIX)), $query, $params, $headers);
            $response = $fault !== null && !$fault->appliesRequest()
                ? $this->faultResponse($fault)
                : $this->dispatch($request, $fault);

            if ($fault !== null && $fault->isTimeout()) {
                $response = $response->withTimeout($fault);
            }
        }

        $response = $this->stamp($response, $requestId);
        $idempotencyKey = $headers['idempotency-key'] ?? null;

        $oauth = FakeOAuth::handles($fullPath) ? self::OAUTH_SECRET_KEYS : [];
        $this->state->journal[] = (new FakeCall(
            $method,
            $fullPath,
            $this->journalSafe(array_map(static fn ($v) => is_array($v) ? (string) json_encode($v) : (string) $v, $query), $oauth),
            is_array($params) ? $this->journalSafe($params, $oauth) : self::MASK,
            $response->status,
            $this->now()->format('Y-m-d\TH:i:s.vP'),
            isset($headers['x-api-key']) ? 'api_key' : match (strtolower(strtok($headers['authorization'] ?? '', ' ') ?: '')) {
                'bearer' => 'bearer',
                'basic' => 'basic',
                default => null,
            },
            isset($headers['x-organization-id']) ? substr($headers['x-organization-id'], 0, 64) : null,
            $idempotencyKey !== null ? substr(hash('sha256', $idempotencyKey), 0, 8) : null,
            $fault?->kind,
        ))->toArray();

        return $response;
    }

    private function dispatch(FakeRequest $request, ?Fault $fault): FakeResponse
    {
        $principal = null;

        try {
            $principal = $this->authenticate($request);
            $limited = $this->countKey($principal);

            if ($limited !== null) {
                return $limited;
            }

            return $this->routeTo($request, $principal, $fault)->withHeaders($this->rateHeaders($principal));
        } catch (FakeRejection $e) {
            return $principal === null ? $e->response : $e->response->withHeaders($this->rateHeaders($principal));
        }
    }

    private function routeTo(FakeRequest $request, array $principal, ?Fault $fault): FakeResponse
    {
        $pathKnown = false;

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $request->path, $m) !== 1) {
                continue;
            }

            $pathKnown = true;

            if ($route['method'] !== $request->method) {
                continue;
            }

            if ($route['scope'] !== null && !in_array($route['scope'], $principal['scopes'], true)) {
                throw new FakeRejection(FakeResponse::error(403, 'FORBIDDEN', ($principal['kind'] === 'bearer' ? 'Token' : 'API key') . ' does not have scope: ' . $route['scope']));
            }

            $organization = $route['organization'] ? $this->organizationFor($request, $principal) : null;

            if ($organization !== null) {
                $this->countMonthly($organization);
            }

            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            $response = ($route['handler'])($request->with($params, $principal, $organization));

            return $fault?->kind === Fault::PREVIEW_UBL && isset($response->headers['X-Efaktura-Ubl-Source'])
                ? $response->withHeaders(['X-Efaktura-Ubl-Source' => 'preview'])
                : $response;
        }

        return $pathKnown
            ? FakeResponse::error(405, 'METHOD_NOT_ALLOWED', 'FakeEfaktura does not serve this method here.')
            : FakeResponse::error(404, 'NOT_FOUND', 'FakeEfaktura does not serve this path.');
    }

    /**
     * The caller: an API key (texts of the 401 answers as the sandbox gave them on 2026-12-08) or a bearer token
     * (WWW-Authenticate as the owner-supplied OAuth docs describe).
     *
     * @return array{kind: string, id: string, environment: string, organizations: list<string>, scopes: list<string>, per_minute: int}
     */
    private function authenticate(FakeRequest $request): array
    {
        $key = $request->headers['x-api-key'] ?? null;
        $bearer = preg_match('~^Bearer\s+(\S+)$~i', $request->headers['authorization'] ?? '', $m) === 1 ? $m[1] : null;

        if ($key !== null && $bearer !== null) {
            throw new FakeRejection(FakeResponse::error(400, 'BAD_REQUEST', 'Send either X-API-Key or a bearer token, not both.'));
        }

        if ($key === null && $bearer !== null) {
            $row = $this->state->tokens[$bearer] ?? null;
            $challenge = 'Bearer error="invalid_token"';

            if ($row !== null && ($row['resource'] ?? FakeOAuth::RESOURCE) !== FakeOAuth::RESOURCE) {
                // Issued for efaktura.sk's MCP only (a client registered without the Agent API resource, A.56).
                throw new FakeRejection(FakeResponse::error(401, 'UNAUTHORIZED', 'invalid_token')->withHeaders(['WWW-Authenticate' => $challenge . ', error_description="invalid_audience"']));
            }

            if ($row !== null && ($row['revoked'] ?? false)) {
                throw new FakeRejection(FakeResponse::error(401, 'UNAUTHORIZED', 'connection_revoked')
                    ->withHeaders(['WWW-Authenticate' => $challenge . ', error_description="connection_revoked"']));
            }

            if ($row === null || (int) $row['expires_at'] <= $this->now()->getTimestamp()) {
                throw new FakeRejection(FakeResponse::error(401, 'UNAUTHORIZED', 'invalid_token')->withHeaders(['WWW-Authenticate' => $challenge]));
            }

            return ['kind' => 'bearer', 'id' => 'token:' . substr(hash('sha256', $bearer), 0, 16)] + $row;
        }

        if ($key === null || $key === '') {
            throw new FakeRejection(FakeResponse::error(401, 'UNAUTHORIZED', 'Chýba hlavička X-API-Key.'));
        }

        $row = $this->state->keys[$key] ?? null;

        if ($row === null) {
            throw new FakeRejection(FakeResponse::error(401, 'UNAUTHORIZED', 'Neplatný API kľúč. Testovacie kľúče vydáva portál pre vývojárov.'));
        }

        return ['kind' => 'api_key', 'id' => 'key:' . substr(hash('sha256', $key), 0, 16)] + $row;
    }

    /** The organisation a request acts for, or a 403 as efaktura.sk answers it. */
    private function organizationFor(FakeRequest $request, array $principal): string
    {
        $header = $request->headers['x-organization-id'] ?? null;

        if ($principal['kind'] === 'bearer') {
            $org = $header ?? ($principal['organizations'][0] ?? null);

            if ($org === null || !in_array($org, $principal['organizations'], true)) {
                throw new FakeRejection(FakeResponse::error(403, 'FORBIDDEN', 'Token je viazaný na inú organizáciu.'));
            }

            return $org;
        }

        if ($header === null || $header === '') {
            throw new FakeRejection(FakeResponse::error(403, 'FORBIDDEN', 'X-Organization-Id header is required for this endpoint'));
        }

        if (!in_array($header, $principal['organizations'], true) || !isset($this->state->organizations[$header])) {
            // The wording for a foreign organisation is not verified (docs/efaktura-api-notes.md).
            throw new FakeRejection(FakeResponse::error(403, 'FORBIDDEN', 'The API key has no access to this organization.'));
        }

        return $header;
    }

    /** Counts one request in the key's minute window; answers 429 `RATE_LIMITED` when it is spent. */
    private function countKey(array $principal): ?FakeResponse
    {
        if ($this->countWindow($principal['id'], (int) $principal['per_minute'])) {
            return null;
        }

        return FakeResponse::error(429, 'RATE_LIMITED', 'Príliš veľa požiadaviek. Skúste to znova neskôr.')
            ->withHeaders(['Retry-After' => (string) $this->windowRemaining($principal['id'])] + $this->rateHeaders($principal));
    }

    /**
     * Counts one request in a minute window: true while within `$limit`.
     *
     * @internal also used by FakeApi for the per-organisation limits
     */
    public function countWindow(string $name, int $limit): bool
    {
        $now = $this->now()->getTimestamp();
        $window = &$this->state->windows[$name];

        if ($window === null || $now - (int) $window['started'] >= 60) {
            $window = ['started' => $now, 'count' => 0];
        }

        $window['count']++;

        return $window['count'] <= $limit;
    }

    /** @internal seconds until a window resets */
    public function windowRemaining(string $name): int
    {
        $window = $this->state->windows[$name] ?? null;

        return $window === null ? 0 : max(1, (int) $window['started'] + 60 - $this->now()->getTimestamp());
    }

    /** @internal a 429 for a per-organisation window */
    public function windowExceeded(string $name, string $what): FakeResponse
    {
        return FakeResponse::error(429, 'RATE_LIMITED', "Limit {$what} za minútu bol prekročený.")->withHeaders(['Retry-After' => (string) $this->windowRemaining($name)]);
    }

    /** @return array<string, string> */
    private function rateHeaders(array $principal): array
    {
        $window = $this->state->windows[$principal['id']] ?? ['started' => $this->now()->getTimestamp(), 'count' => 0];

        return [
            'X-RateLimit-Limit' => (string) $principal['per_minute'],
            'X-RateLimit-Remaining' => (string) max(0, (int) $principal['per_minute'] - (int) $window['count']),
            'X-RateLimit-Reset' => (string) ((int) $window['started'] + 60),
        ];
    }

    /** The organisation's monthly call counter (A.24), restarted in a new Bratislava month; 429 past its limit. */
    private function countMonthly(string $org): void
    {
        $record = &$this->state->organizations[$org];
        $month = $this->now()->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m');

        if (($record['calls_month'] ?? null) !== $month) {
            $record['calls_month'] = $month;
            $record['calls'] = 0;
        }

        $record['calls']++;

        if (($record['monthly_limit'] ?? null) !== null && $record['calls'] > (int) $record['monthly_limit']) {
            throw new FakeRejection(FakeResponse::error(429, 'API_LIMIT_EXCEEDED', 'Mesačný limit API volaní bol prekročený.'));
        }
    }

    private function faultResponse(Fault $fault): FakeResponse
    {
        return match ($fault->kind) {
            Fault::RATE_LIMITED => FakeResponse::error(429, 'RATE_LIMITED', $fault->message)->withHeaders(['Retry-After' => (string) $fault->retryAfter]),
            Fault::API_LIMIT_EXCEEDED, Fault::SERVER_ERROR => FakeResponse::error($fault->status, $fault->code, $fault->message),
            Fault::ERROR => $fault->flat ? FakeResponse::flat($fault->status, $fault->code, $fault->message) : FakeResponse::error($fault->status, $fault->code, $fault->message),
            default => new FakeResponse(0, '', [], $fault),
        };
    }

    /** Adds `X-Request-Id`, and the same id as `error.request_id` in a nested error body (sandbox, 2026-12-08). */
    private function stamp(FakeResponse $response, string $requestId): FakeResponse
    {
        if ($response->status === 0) {
            return $response;
        }

        $data = $response->status >= 400 ? $response->data() : [];

        if (is_array($data['error'] ?? null)) {
            $data['error']['request_id'] = $requestId;
            $response = $response->withBody((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        }

        return $response->withHeaders(['X-Request-Id' => $requestId]);
    }

    private function nextRequestId(): string
    {
        return sprintf('00000000-0000-4000-a000-%012d', ++$this->state->sequence);
    }

    // ---- Faults ---------------------------------------------------------------------------------------------

    /**
     * Answers the next `$times` matching requests with `$fault`. `$path` is a glob over the request path: `*` is
     * one segment, `**` anything. A pattern without a leading slash is relative to `/v1/agent/`, e.g. `invoices` or
     * `invoices/*\/pdf`.
     */
    public function inject(Fault $fault, string $method = '*', string $path = '**', int $times = 1): self
    {
        $this->state->faults[] = ['fault' => $fault->toArray(), 'method' => strtoupper($method), 'path' => $path, 'remaining' => max(1, $times)];

        return $this;
    }

    public function clearFaults(): self
    {
        $this->state->faults = [];

        return $this;
    }

    private function takeFault(string $method, string $path): ?Fault
    {
        foreach ($this->state->faults as $i => $entry) {
            if (($entry['method'] === '*' || $entry['method'] === $method) && self::pathMatches($entry['path'], $path)) {
                if (--$this->state->faults[$i]['remaining'] <= 0) {
                    array_splice($this->state->faults, $i, 1);
                }

                return Fault::fromArray($entry['fault']);
            }
        }

        return null;
    }

    public static function pathMatches(string $pattern, string $path): bool
    {
        if (!str_starts_with($pattern, '/')) {
            $pattern = self::PREFIX . '/' . $pattern;
        }

        $regex = strtr(preg_quote($pattern, '~'), ['\*\*' => '.*', '\*' => '[^/]*']);

        return preg_match('~^' . $regex . '$~', $path) === 1;
    }

    // ---- Switches and limits --------------------------------------------------------------------------------

    public function switch(string $name, int|bool|string|null $value = true): self
    {
        if (!array_key_exists($name, self::SWITCHES)) {
            throw new \InvalidArgumentException("Unknown switch {$name}.");
        }

        $this->state->switches[$name] = $value;

        return $this;
    }

    public function switchValue(string $name): int|bool|string|null
    {
        return array_key_exists($name, $this->state->switches) ? $this->state->switches[$name] : (self::SWITCHES[$name] ?? null);
    }

    /** Sets a key's per-minute limit (Pro 40, Ultra 80, Max 200, partner 100, A.24). */
    public function keyLimit(string $key, int $perMinute): self
    {
        if (!isset($this->state->keys[$key]) || $perMinute < 1) {
            throw new \InvalidArgumentException('Unknown key or a limit below 1.');
        }

        $this->state->keys[$key]['per_minute'] = $perMinute;

        return $this;
    }

    /** Sets an organisation's monthly call limit; null removes it. */
    public function monthlyLimit(string $org, ?int $limit): self
    {
        $this->organization($org);
        $this->state->organizations[$org]['monthly_limit'] = $limit;

        return $this;
    }

    /** Calls the organisation made this month. */
    public function callsThisMonth(string $org = self::ORG): int
    {
        return (int) ($this->state->organizations[$org]['calls'] ?? 0);
    }

    /** Adds or replaces an API key. */
    public function addKey(string $key, string $environment, array $organizations, ?array $scopes = null, int $perMinute = 40): self
    {
        $this->state->keys[$key] = ['environment' => $environment, 'organizations' => array_values($organizations), 'scopes' => $scopes ?? FakeApi::ALL_SCOPES, 'per_minute' => $perMinute];

        return $this;
    }

    /** Adds an OAuth access token (EF02 issues them through the fake's token endpoint); the first organisation is its `org_id`. */
    public function addToken(string $token, array $organizations, string $environment = 'test', ?array $scopes = null, int $ttl = 3600): self
    {
        $this->state->tokens[$token] = ['environment' => $environment, 'organizations' => array_values($organizations), 'scopes' => $scopes ?? FakeApi::ALL_SCOPES,
            'per_minute' => 40, 'expires_at' => $this->now()->getTimestamp() + $ttl, 'revoked' => false];

        return $this;
    }

    /** The fake's OAuth endpoints: approve() and deny() play the user on efaktura.sk's consent screen. */
    public function oauth(): FakeOAuth
    {
        return new FakeOAuth($this);
    }

    /** The user revokes the OAuth connection in efaktura.sk: every token of its grants answers `connection_revoked`. */
    public function revokeConnection(?string $organization = null): self
    {
        $this->oauth()->revokeConnection($organization);

        return $this;
    }

    /** Adds an organisation (invented data only) that keys or a Connect can then be given. */
    public function addOrganization(string $id, string $environment, array $record, array|string|null $peppolStatus = null, string $numberPrefix = 'FA'): self
    {
        $this->state->organizations[$id] = [
            'organization' => ['id' => $id] + $record,
            'environment' => $environment,
            'peppol_status' => $peppolStatus,
            'number_prefix' => $numberPrefix,
            'numbers' => [],
            'invoices' => [],
            'monthly_limit' => null,
            'calls_month' => null,
            'calls' => 0,
        ];

        return $this;
    }

    /** Registers a webhook endpoint of the organisation (EF06 installs them through the API). */
    public function addWebhook(string $org, string $url, array $events = ['invoice.*']): self
    {
        $this->organization($org);
        $this->state->organizations[$org]['webhooks'][] = ['id' => sprintf('wh-%04d', $this->nextSequence()), 'url' => $url, 'events' => array_values($events), 'active' => true];

        return $this;
    }

    /**
     * Registers Peppol participants (`9915:<DIČ>`, `0245:<DIČ>`) the recipient lookup then finds. The organisations'
     * own participants (their `peppol_status`) are found without this.
     */
    public function registerParticipant(string ...$ids): self
    {
        $this->state->participants = array_values(array_unique([...$this->state->participants, ...$ids]));

        return $this;
    }

    public function unregisterParticipant(string ...$ids): self
    {
        $this->state->participants = array_values(array_diff($this->state->participants, $ids));

        return $this;
    }

    /** While on, the recipient lookup answers `lookup_unavailable: true` (the directory cannot be asked). */
    public function recipientLookupUnavailable(bool $unavailable = true): self
    {
        $this->state->recipientUnavailable = $unavailable;

        return $this;
    }

    /** Sets the organisation's Peppol state (the record `organizations/{id}` answers). */
    public function peppolStatus(string $org, array|string|null $status): self
    {
        $this->organization($org);
        $this->state->organizations[$org]['peppol_status'] = $status;

        return $this;
    }

    /** The user revokes the connection in efaktura.sk (Settings → Integrations): its tokens answer `connection_revoked`. */
    public function revokeToken(string $token): self
    {
        if (isset($this->state->tokens[$token])) {
            $this->state->tokens[$token]['revoked'] = true;
        }

        return $this;
    }

    // ---- Journal --------------------------------------------------------------------------------------------

    /** @return list<FakeCall> in order, optionally filtered by method and path glob */
    public function calls(?string $method = null, ?string $path = null): array
    {
        $calls = array_map(static fn (array $row) => FakeCall::fromArray($row), $this->state->journal);

        return array_values(array_filter($calls, static fn (FakeCall $call) => ($method === null || $call->method === strtoupper($method))
            && ($path === null || self::pathMatches($path, $call->path))));
    }

    /** Writes efaktura.sk applied, including those whose answer was lost. */
    public function writes(?string $path = null): array
    {
        return array_values(array_filter($this->calls(null, $path), static fn (FakeCall $call) => $call->isWrite() && $call->applied()));
    }

    public function clearJournal(): self
    {
        $this->state->journal = [];

        return $this;
    }

    /**
     * Secret keys masked at any depth, the fake's own keys and tokens masked wherever they appear, and email
     * addresses masked.
     *
     * @param array<array-key, mixed> $values
     * @param list<string> $extra more keys to mask
     */
    private function journalSafe(array $values, array $extra = []): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && (in_array(strtolower($key), self::SECRET_KEYS, true) || in_array(strtolower($key), $extra, true))) {
                $values[$key] = $value === '' || $value === null ? '' : self::MASK;
            } elseif (is_array($value)) {
                $values[$key] = $this->journalSafe($value, $extra);
            } elseif (is_string($value) && $value !== '') {
                $values[$key] = (string) preg_replace(self::EMAIL, self::MASK, str_replace($this->knownSecrets(), self::MASK, $value));
            }
        }

        return $values;
    }

    /** @return list<string> every credential the fake knows (keys, tokens, client secrets), to prove none leaks */
    public function knownSecrets(): array
    {
        return array_values(array_filter([
            ...array_map('strval', array_keys($this->state->keys)),
            ...array_map('strval', array_keys($this->state->tokens)),
            ...array_map('strval', array_keys($this->state->refreshTokens)),
            ...array_map(static fn (array $c) => (string) $c['secret'], $this->state->clients),
            ...array_merge([], ...array_map(static fn (array $o) => array_map(static fn (array $h) => (string) ($h['secret'] ?? ''), $o['webhooks'] ?? []),
                array_values($this->state->organizations))),
        ], static fn (string $s) => $s !== ''));
    }

    // ---- Webhooks (EF06) ------------------------------------------------------------------------------------

    public function webhooks(): FakeWebhooks
    {
        return new FakeWebhooks($this);
    }

    /** @return list<array<string, mixed>> signed deliveries in order, optionally of one URL */
    public function deliveries(?string $url = null): array
    {
        return array_values(array_filter($this->state->deliveries, static fn (array $d) => $url === null || $d['url'] === $url));
    }

    /** Settles sends, then delivers and reports what the clock made due (FakeWebhooks::tick()). */
    public function tick(string $org = self::ORG): self
    {
        $this->webhooks()->tick($org);

        return $this;
    }

    // ---- Clock ----------------------------------------------------------------------------------------------

    public function now(): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        if ($this->state->frozenAt !== null) {
            return (new \DateTimeImmutable($this->state->frozenAt))->setTimezone($utc);
        }

        return (new \DateTimeImmutable('now', $utc))->modify(sprintf('%+d seconds', $this->state->offset));
    }

    /** Today in Bratislava, the date efaktura.sk's issue and send rules use. */
    public function today(): string
    {
        return $this->now()->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d');
    }

    public function freeze(\DateTimeInterface|string $at): self
    {
        $at = is_string($at) ? new \DateTimeImmutable($at, new \DateTimeZone('UTC')) : \DateTimeImmutable::createFromInterface($at);
        $this->state->frozenAt = $at->format('Y-m-d\TH:i:s.uP');

        return $this;
    }

    public function advance(int $seconds): self
    {
        if ($this->state->frozenAt !== null) {
            $this->state->frozenAt = $this->now()->modify(sprintf('%+d seconds', $seconds))->format('Y-m-d\TH:i:s.uP');
        } else {
            $this->state->offset += $seconds;
        }

        return $this;
    }

    // ---- Records --------------------------------------------------------------------------------------------

    /** @return array<string, mixed> the organisation's state; a FakeRejection (404) for an unknown id */
    public function organization(string $org): array
    {
        return $this->state->organizations[$org] ?? throw new FakeRejection(FakeResponse::error(404, 'NOT_FOUND', 'Organizácia neexistuje.'));
    }

    /** @return list<array<string, mixed>> the organisation's invoices in creation order */
    public function invoices(string $org = self::ORG): array
    {
        return array_values($this->state->organizations[$org]['invoices'] ?? []);
    }

    public function invoice(string $id, string $org = self::ORG): ?array
    {
        return $this->state->organizations[$org]['invoices'][$id] ?? null;
    }

    /** Marks an invoice as sent through Peppol (`SENT`, the AS4 receipt) without a send call. */
    public function markSent(string $id, string $org = self::ORG): self
    {
        $this->changeInvoice($id, $org, ['peppol_status' => 'SENT', 'peppol_sent_at' => $this->now()->getTimestamp()]);

        return $this;
    }

    /** The organisation's Peppol credits; each send takes one, none left answers 402. Null: no limit (the default). */
    public function credits(string $org, ?int $credits): self
    {
        $this->organization($org);
        $this->state->organizations[$org]['credits'] = $credits;

        return $this;
    }

    /** Overrides dates of the invoice as efaktura.sk gives them; null leaves a date out (a test of missing legal dates). */
    public function invoiceDates(string $id, array $dates, string $org = self::ORG): self
    {
        return $this->changeInvoice($id, $org, array_intersect_key($dates, array_flip(['issue_date', 'delivery_date', 'due_date'])));
    }

    /** The `repair` codes `POST invoices/{id}/preflight` answers (`send_ready` is false while there are any). */
    public function preflightRepair(string $id, array $codes, string $org = self::ORG): self
    {
        return $this->changeInvoice($id, $org, ['preflight_repair' => array_values($codes)]);
    }

    /** The send of the invoice ends in `ERROR` with this message (a queued one at its next status read). */
    public function peppolError(string $id, string $message, string $org = self::ORG): self
    {
        return $this->changeInvoice($id, $org, ['peppol_error' => $message]);
    }

    /** Moves every queued send whose `peppol_settle_seconds` passed on to `SENT` or `ERROR`. */
    public function settleSends(string $org = self::ORG): self
    {
        $api = new FakeApi($this);

        foreach (array_keys($this->state->organizations[$org]['invoices'] ?? []) as $id) {
            $api->settle($org, (string) $id);
        }

        return $this;
    }

    private function changeInvoice(string $id, string $org, array $fields): self
    {
        if (!isset($this->state->organizations[$org]['invoices'][$id])) {
            throw new \InvalidArgumentException('Unknown invoice.');
        }

        $this->state->organizations[$org]['invoices'][$id] = array_replace($this->state->organizations[$org]['invoices'][$id], $fields);

        return $this;
    }

    /** Adds `$count` invoices directly (for list and paging tests), numbered like created ones. */
    public function seedInvoices(int $count, string $org = self::ORG, array $override = []): self
    {
        $api = new FakeApi($this);

        for ($i = 0; $i < $count; $i++) {
            $api->store($org, $override + FakeApi::sampleInvoice());
        }

        return $this;
    }

    /**
     * The Peppol send-day rule (A.26), checked by the send endpoint EF05 adds: from 2027-01-01 the issue date must be
     * today in Bratislava (422 `INVOICE_ISSUE_DATE_NOT_SEND_DATE`); until 2026-12-31 a live invoice older than 10
     * days is refused (422 `INVOICE_ISSUE_DATE_TOO_OLD`). Both with the flat body.
     */
    public function sendDayRefusal(array $invoice, string $environment): ?FakeResponse
    {
        $today = $this->today();
        $issued = (string) ($invoice['issue_date'] ?? '');

        if ($today >= '2027-01-01') {
            return $issued === $today ? null : FakeResponse::flat(422, 'INVOICE_ISSUE_DATE_NOT_SEND_DATE',
                'Dátum vyhotovenia faktúry (BT-2) sa nezhoduje s dnešným dňom v Europe/Bratislava (od 1.1.2027). Vystavte doklad znova s dnešným dátumom.');
        }

        $oldest = (new \DateTimeImmutable($today))->modify('-10 days')->format('Y-m-d');

        return $environment === 'live' && $issued < $oldest
            ? FakeResponse::flat(422, 'INVOICE_ISSUE_DATE_TOO_OLD', 'Faktúra je staršia ako 10 dní (interný bezpečnostný limit, nie zákonná lehota).')
            : null;
    }

    /** @internal */
    public function nextSequence(): int
    {
        return ++$this->state->sequence;
    }

    // ---- Seed -----------------------------------------------------------------------------------------------

    public static function fixturePath(string $relative): string
    {
        return __DIR__ . '/fixtures/' . ltrim($relative, '/');
    }

    public static function seededState(): FakeState
    {
        $seed = json_decode((string) file_get_contents(self::fixturePath('seed.json')), true, 512, JSON_THROW_ON_ERROR);
        $state = new FakeState();
        $state->switches = self::SWITCHES;
        $state->registry = $seed['registry'];
        $state->participants = $seed['participants'] ?? [];

        foreach ($seed['keys'] as $key => $row) {
            $state->keys[$key] = $row + ['scopes' => FakeApi::ALL_SCOPES];
        }

        foreach ($seed['organizations'] as $id => $row) {
            $state->organizations[$id] = [
                'organization' => ['id' => $id] + $row['organization'],
                'environment' => $row['environment'],
                'peppol_status' => $row['peppol_status'],
                'number_prefix' => $row['number_prefix'],
                'numbers' => [],
                'invoices' => [],
                'monthly_limit' => null,
                'calls_month' => null,
                'calls' => 0,
                'credits' => null,
            ];
        }

        return $state;
    }

    // ---- Parsing --------------------------------------------------------------------------------------------

    /** @return array<string, string> */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return $normalized;
    }

    /** JSON, or a form for the OAuth token endpoint; anything else stays the raw string. */
    private static function parseBody(string $body, string $contentType = ''): array|string
    {
        if ($body === '') {
            return [];
        }

        if (str_contains(strtolower($contentType), 'application/x-www-form-urlencoded')) {
            parse_str($body, $form);

            return $form;
        }

        $data = json_decode($body, true);

        return is_array($data) ? $data : $body;
    }
}
