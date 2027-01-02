<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Issuer;

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Peppol\Eligibility;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Tax\SellerFacts;

/**
 * Tells aFina when what EfakturaIssuer::accepts() answers from has changed, so undecided orders are decided again: the
 * settings and connections, the tax mappings, and the start of the legal duty. Settings live in config files that
 * tell nobody, so efaktura:poll compares them every minute with what it saw last.
 */
final class AnswerWatch
{
    /** The settings accepts() reads, with a connection's overrides. */
    private const SETTINGS = ['invoice.scope', 'peppol.supplier_sk_vat_payer', 'peppol.excluded_scenarios', 'peppol.block_on_unknown', 'buyers.country_map',
        'buyers.derive_dic_from_vat', 'orders.commerce_source', 'tax.treatments', 'tax.allowed_rates', 'timezone'];

    public function __construct(
        private readonly DocumentIssuers $issuers,
        private readonly EfakturaConnections $connections,
        private readonly Eligibility $eligibility,
        private readonly MappingRepository $mappings,
        private readonly CheckpointRepository $checkpoints,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /** @return list<string> the environments whose answers changed since the last call */
    public function refresh(): array
    {
        $changed = [];

        foreach (array_unique(array_map(static fn (Connection $c) => $c->environment(), $this->connections->all())) as $environment) {
            $state = $this->state($environment);
            $scope = new CheckpointScope(aFinaEfakturaServiceProvider::SOURCE . '/issuer', 'answers', environment: $environment);

            if (($this->checkpoints->get($scope)?->cursor['state'] ?? null) === $state) {
                continue;
            }

            // Woken before it is remembered: a crash in between wakes once more instead of never.
            $this->issuers->rulesChanged($environment);
            $this->checkpoints->locked($scope, static fn () => ['state' => $state]);
            $changed[] = $environment;
        }

        return $changed;
    }

    private function state(string $environment): string
    {
        $now = $this->clock->now();
        $state = [$this->settings->get(null, 'routing.rules', [])];

        foreach ($this->connections->all() as $connection) {
            if ($connection->environment() !== $environment) {
                continue;
            }

            $seller = SellerFacts::of($connection);
            $state[$connection->id()] = [
                $connection->status() === 'disabled', EfakturaConnections::organizationId($connection), $seller->vatPayer, $seller->country, $this->eligibility->dutyActive($connection, $now),
                array_map(fn (string $key) => $this->settings->get($connection, $key), self::SETTINGS)
                    // Only while on, so an update alone changes no state.
                    + ($this->settings->get($connection, 'buyers.assume_delivery_slovakia', false) === true ? ['assume_delivery' => true] : []),
                $this->mapped($connection->id(), $environment),
            ];
        }

        ksort($state);

        return hash('sha256', json_encode([Eligibility::RULES_VERSION, $state], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');
    }

    /** @return list<array{string, string, string, mixed}> every mapping the answers depend on */
    private function mapped(string $connectionId, string $environment): array
    {
        $all = [];
        $cursor = null;

        do {
            $page = $this->mappings->page($connectionId, $environment, MappingRepository::MAX_PAGE, [MappingDomains::TAX_TREATMENT, MappingDomains::VAT_RATE], $cursor);
            array_push($all, ...array_map(static fn (MappingValue $m) => [$m->domain, $m->sourceKey, $m->source, $m->value], $page->items));
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $all;
    }
}
