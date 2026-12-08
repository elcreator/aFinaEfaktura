<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Routing;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Quota\ConnectionGuard;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Routes an order to at most one efaktura.sk connection of its environment (spec §6). Every connection's consumer
 * asks the same question and gets the same answer; only the chosen connection's consumer handles the order.
 *
 * - The connections considered are the order's environment's, except disabled ones. A connection that is merely
 *   unusable for now (waiting for Connect, needing new credentials, paused, failing) still counts, so its orders
 *   wait for it instead of going to another organisation.
 * - `routing.rules`, first match wins: `['match' => ['currency' => 'EUR', 'country' => ['SK']], 'connection' =>
 *   '<organisation id>']` on `currency`, `lang`, `domain` and `country` (the billing country), case-insensitive.
 *   `connection` is `id:<connection id>`, `org:<organisation id>`, `key:<account key>` or `config:<config key>`, or
 *   a plain name matched against all four; a name that fits several connections stops routing
 *   (ROUTING_RULES_INVALID). A matching rule whose connection cannot take the order now parks it: falling through to
 *   the next rule would invoice it from another legal entity.
 * - Without a matching rule, the connections no rule targets are the candidates: one takes it, none parks it
 *   (ROUTING_NO_CONNECTION), several are ROUTING_AMBIGUOUS.
 * - pin() stores the decision once a document is issued; from then on route() answers it whatever the rules say.
 *
 * route() reads only: no efaktura.sk request, no write.
 */
final class Router
{
    public const ENTITY = 'order_route';

    public const MATCH_FIELDS = ['currency', 'lang', 'domain', 'country'];

    public function __construct(
        private readonly EfakturaConnections $connections,
        private readonly ExternalReferenceRepository $references,
        private readonly Settings $settings,
    ) {
    }

    /**
     * @throws WaitingFor ROUTING_NO_CONNECTION: no connection can take the order now; ROUTING_RULES_INVALID
     * @throws OrderRefused ROUTING_AMBIGUOUS: several connections fit and no rule picks one
     */
    public function route(OrderSnapshot $order): RouteDecision
    {
        $pinned = $this->references->find($this->pinQuery($order));

        if ($pinned !== null) {
            return new RouteDecision($pinned->externalId, (string) ($pinned->metadata['rule'] ?? 'pinned'), true);
        }

        $universe = array_values(array_filter(
            $this->connections->all(),
            static fn (Connection $c) => $c->environment() === $order->environment && $c->status() !== 'disabled',
        ));
        $rules = $this->rules();
        $targets = [];
        $targeted = [];

        // Every target first: an ambiguous rule stops routing wherever it stands in the list.
        foreach ($rules as $index => $rule) {
            $targets[$index] = self::target($universe, $rule['connection'], $index);

            if ($targets[$index] !== null) {
                $targeted[$targets[$index]->id()] = true;
            }
        }

        foreach ($rules as $index => $rule) {
            $target = $targets[$index];

            if (!self::matches($rule['match'], $order)) {
                continue;
            }

            if ($target === null) {
                throw new WaitingFor(WaitingFor::ROUTING_NO_CONNECTION, "Routing rule {$index} names the connection {$rule['connection']}, which is no efaktura.sk connection of the environment {$order->environment}; the order waits.");
            }

            return self::usable($target, "rule:{$index}", "Routing rule {$index} sends the order to the efaktura.sk connection " . self::name($target));
        }

        $candidates = array_values(array_filter($universe, static fn (Connection $c) => !isset($targeted[$c->id()])));

        return match (count($candidates)) {
            0 => throw new WaitingFor(WaitingFor::ROUTING_NO_CONNECTION, "No efaktura.sk connection of the environment {$order->environment} can take the order"
                . ($rules === [] ? '' : ' (no routing rule matches it)') . '; it waits for a connection or a rule.'),
            1 => self::usable($candidates[0], $rules === [] ? 'single' : 'fallback', 'The only efaktura.sk connection for the order, ' . self::name($candidates[0]) . ','),
            default => throw new OrderRefused(OrderRefused::ROUTING_AMBIGUOUS, count($candidates) . " efaktura.sk connections of the environment {$order->environment} can take the order ("
                . implode(', ', array_map(self::name(...), $candidates)) . ') and no routing rule picks one.'),
        };
    }

    /**
     * Fixes the decision for the order once its first document is issued (spec §6: it never changes for documents
     * already issued). Pinning again answers the stored decision; the kernel never replaces it.
     */
    public function pin(OrderSnapshot $order, RouteDecision $decision): RouteDecision
    {
        $stored = $this->references->attach(new ReferenceBinding($this->pinQuery($order), $decision->connectionId,
            ['connection_id' => $decision->connectionId, 'rule' => $decision->rule]));

        return new RouteDecision($stored->externalId, (string) ($stored->metadata['rule'] ?? $decision->rule), true);
    }

    /**
     * A malformed rule stops all routing: skipping it, or a field of it, would send the orders it was meant to hold
     * back to another connection, possibly another legal entity. A rule with an empty `match` takes every order.
     *
     * @return list<array{match: array<string, list<string>>, connection: string}>
     * @throws WaitingFor ROUTING_RULES_INVALID
     */
    private function rules(): array
    {
        $rules = [];
        $configured = $this->settings->get(null, 'routing.rules', []);

        if (!is_array($configured)) {
            throw self::invalid('routing.rules is not a list of rules');
        }

        foreach (array_values($configured) as $index => $rule) {
            if (!is_array($rule)) {
                throw self::invalid("rule {$index} is not a rule (an array with match and connection)");
            }

            $connection = $rule['connection'] ?? null;
            $match = $rule['match'] ?? [];

            if (!is_string($connection) || trim($connection) === '') {
                throw self::invalid("rule {$index} names no connection");
            }

            if (!is_array($match) || ($match !== [] && array_is_list($match))) {
                throw self::invalid("rule {$index}: match is not a map of fields (" . implode(', ', self::MATCH_FIELDS) . ')');
            }

            if (($unknown = array_diff(array_map('strval', array_keys($rule)), ['match', 'connection'])) !== []) {
                throw self::invalid("rule {$index} has unknown keys: " . implode(', ', $unknown));
            }

            $normalized = [];

            foreach ($match as $field => $values) {
                if (!in_array($field, self::MATCH_FIELDS, true)) {
                    throw self::invalid("rule {$index} matches on the unknown field {$field}; known: " . implode(', ', self::MATCH_FIELDS));
                }

                $values = is_array($values) ? $values : [$values];

                if ($values === [] || array_filter($values, static fn ($v) => !is_string($v) && !is_int($v)) !== []) {
                    throw self::invalid("rule {$index}: {$field} is not a value or a list of values");
                }

                $normalized[$field] = array_map(static fn ($v) => strtolower(trim((string) $v)), array_values($values));
            }

            $rules[] = ['match' => $normalized, 'connection' => trim($connection)];
        }

        return $rules;
    }

    private static function invalid(string $why): WaitingFor
    {
        return new WaitingFor(WaitingFor::ROUTING_RULES_INVALID, "routing.rules: {$why}. No order is routed until it is fixed.");
    }

    /** @param array<string, list<string>> $match */
    private static function matches(array $match, OrderSnapshot $order): bool
    {
        $values = [
            'currency' => $order->currency,
            'lang' => $order->lang,
            'domain' => $order->domain,
            'country' => $order->billingAddress?->country,
        ];

        foreach ($match as $field => $allowed) {
            $value = $values[$field] === null ? '' : strtolower(trim($values[$field]));

            if ($value === '' || !in_array($value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /** Reference prefixes of a rule's `connection`, each naming one kind of id. */
    public const REFERENCES = ['id', 'org', 'key', 'config'];

    /**
     * The connection a rule names. A plain name is matched as every kind of reference (an OAuth connection's account
     * key is any name given at create time, EKR-33), so it may fit several connections: then the rule is refused
     * rather than the first one winning, which could invoice from the wrong legal entity.
     *
     * @param list<Connection> $universe
     * @throws WaitingFor ROUTING_RULES_INVALID when the name fits several connections
     */
    private static function target(array $universe, string $name, int $index): ?Connection
    {
        [$kind, $value] = preg_match('~^(' . implode('|', self::REFERENCES) . '):(.+)$~', $name, $m) === 1 ? [$m[1], $m[2]] : [null, $name];
        $found = array_values(array_filter($universe, static fn (Connection $c) => array_filter(
            $kind === null ? self::REFERENCES : [$kind],
            static fn (string $k) => self::reference($c, $k) === $value,
        ) !== []));

        if (count($found) > 1) {
            throw self::invalid("rule {$index}: connection {$name} fits several connections ("
                . implode(', ', array_map(static fn (Connection $c) => $c->id() . ' ' . self::name($c), $found)) . '); name one with id:, org:, key: or config:');
        }

        return $found[0] ?? null;
    }

    private static function reference(Connection $connection, string $kind): ?string
    {
        return match ($kind) {
            'id' => $connection->id(),
            'org' => EfakturaConnections::organizationId($connection),
            'key' => $connection->accountKey() !== '' ? $connection->accountKey() : null,
            default => $connection->configKey(),
        };
    }

    private static function name(Connection $connection): string
    {
        return EfakturaConnections::organizationId($connection) ?? ($connection->accountKey() !== '' ? $connection->accountKey() : $connection->id());
    }

    private static function usable(Connection $connection, string $rule, string $why): RouteDecision
    {
        if (!in_array($connection->status(), ConnectionGuard::USABLE, true)) {
            throw new WaitingFor(WaitingFor::ROUTING_NO_CONNECTION, "{$why} is {$connection->status()}; the order waits until it is fixed.");
        }

        return new RouteDecision($connection->id(), $rule);
    }

    private function pinQuery(OrderSnapshot $order): ReferenceQuery
    {
        return new ReferenceQuery(EfakturaConnections::PROVIDER, self::ENTITY, 'order', $order->localId, '', $order->environment, $order->source);
    }
}
