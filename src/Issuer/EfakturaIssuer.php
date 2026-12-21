<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Issuer;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Invoice\CreateIntents;
use Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Peppol\Eligibility;
use Elcreator\aFinaEfaktura\Peppol\PeppolDecision;
use Elcreator\aFinaEfaktura\Routing\Router;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * efaktura.sk among the services that issue order documents (aFina's docs/integration/document-issuer.md): who the
 * order goes to is aFina's choice, whether the Slovak e-invoice duty applies to it is answered here, from local data
 * only (Peppol\Eligibility, LB-SK-EINV-DUTY):
 *
 * | Eligibility | from 2027-01-01 | before |
 * |---|---|---|
 * | expected | required; yes when the supply is exempt | yes |
 * | not known | may be required | unclear while `peppol.block_on_unknown`, else as "not expected" |
 * | not expected | no under `invoice.scope = peppol_only`, yes under `all` | the same |
 *
 * An order that has an owner is never asked again, so a duty that may hold is never a "no".
 */
final class EfakturaIssuer implements DocumentIssuer
{
    private const DUTY = 'Slovak e-invoice duty (§ 85o of the VAT act, from 2027-01-01): ';

    /** What the operator reads for a reason of Eligibility, without buyer data. */
    private const WHY = [
        'seller_vat_status_unknown' => 'the connection does not say whether the seller is a VAT payer',
        'seller_country_unknown' => 'the country of the efaktura.sk organisation is not known yet, test the connection',
        'seller_registration_unknown' => 'the seller has its seat abroad, set peppol.supplier_sk_vat_payer',
        'buyer_country_unknown' => 'the order has no billing country',
        'buyer_dic_missing' => 'the order has no DIČ of the company',
        'buyer_dic_invalid' => 'the DIČ on the order has no 10 digits',
        'buyer_type_unclear' => 'a person with a DIČ or IČ DPH, or a buyer the shop says nothing about, may be a business',
        'buyer_foreign_sk_signs' => 'the buyer is billed abroad but has a Slovak id or a delivery in Slovakia',
        'delivery_foreign' => 'the goods of a Slovak company go abroad, map delivery:<country> in efaktura.tax_treatment',
        'delivery_country_unknown' => 'the order has no delivery country for its goods, or one that buyers.country_map does not explain',
        'reverse_charge_domestic' => 'reverse charge with a Slovak buyer',
        'seller_vat_status_unclear' => 'peppol.supplier_sk_vat_payer says the seller is a VAT payer, the connection says it is not',
        'buyer_country_unclear' => 'the code and the name of the billing country differ',
        'buyer_vat_id_unclear' => 'the VAT id of a Slovak company is not the IČ DPH of its DIČ',
        'supply_vat_unknown' => 'no line of the order has VAT, map the exemption in efaktura.tax_treatment',
        'seller_not_vat_payer' => 'the seller is no Slovak VAT payer',
        'seller_not_sk' => 'the seller is not in Slovakia',
        'buyer_person' => 'a consumer buys',
        'buyer_foreign' => 'the buyer is abroad',
        'reverse_charge' => 'reverse charge',
        'oss' => 'an OSS sale',
        'excluded_scenario' => 'the tax treatment is in peppol.excluded_scenarios',
        // Refusals of the order or its settings.
        'buyer_name_missing' => 'the order does not say who buys',
        'country_unknown' => 'the billing country is not readable, add it to buyers.country_map',
        'buyer_ids_mismatch' => 'the DIČ and the IČ DPH on the order disagree',
    ];

    public function __construct(
        private readonly EfakturaConnections $connections,
        private readonly Router $router,
        private readonly Eligibility $eligibility,
        private readonly OrderReferences $references,
        private readonly InvoiceIssuer $invoices,
        private readonly DocumentQueries $documents,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    public function provider(): string
    {
        return aFinaEfakturaServiceProvider::PROVIDER;
    }

    public function label(): string
    {
        return 'efaktura.sk';
    }

    public function issuesIn(string $environment): bool
    {
        return $this->issuing($environment) !== [];
    }

    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        try {
            $routed = $this->connections->get($this->router->route($order)->connectionId);
        } catch (EfakturaException) {
            $routed = null; // not routed now: every connection that may get it answers
        }

        $answers = [];

        foreach ($routed !== null ? [$routed] : $this->issuing($order->environment) as $connection) {
            $answer = $this->answer($connection, $order);
            $answers[$answer->answer] ??= $answer;
        }

        $first = reset($answers);

        return match (true) {
            $first === false => IssuerAnswer::unclear('no efaktura.sk connection is routed for the order'),
            count($answers) === 1 => $first,
            isset($answers[IssuerAnswer::REQUIRED]) || isset($answers[IssuerAnswer::MAY_BE_REQUIRED]) => IssuerAnswer::mayBeRequired(
                self::DUTY . 'routing.rules does not say which efaktura.sk organisation sells, and it applies to at least one'),
            default => IssuerAnswer::unclear('routing.rules does not say which efaktura.sk organisation sells'),
        };
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        if ($order->localType !== OrderReader::TYPE) {
            return null;
        }

        $unfinished = null;

        foreach ($this->connections->all() as $connection) {
            if ($connection->environment() !== $order->environment) {
                continue;
            }

            if ($this->references->existsFor($connection, $order->source, $order->localId)) {
                if ($this->stands($connection, $order)) {
                    return IssuerHolding::document($connection->id());
                }

                continue;
            }

            $intent = $this->invoices->unsettledFor($connection, $order->source, $order->localId);

            if ($intent?->status === CreateIntents::CREATED) {
                return IssuerHolding::document($connection->id());
            }

            $unfinished ??= $intent === null ? null : IssuerHolding::unfinished($connection->id());
        }

        return $unfinished;
    }

    /** Whether the order's invoice is not cancelled. One credited in full still stands. */
    private function stands(Connection $connection, OrderIdentity $order): bool
    {
        $metadata = $this->references->metadataFor($connection, $order->source, $order->localId);

        if (($metadata['void']['state'] ?? null) === OrderReferences::VOID_DONE && !OrderReferences::byCreditNote($metadata)) {
            return false;
        }

        $document = is_string($metadata['document_id'] ?? null) ? $this->documents->find($metadata['document_id']) : null;

        return $document?->status(DocumentStatus::LIFECYCLE) !== DocumentStatus::CANCELLED;
    }

    private function answer(Connection $connection, OrderSnapshot $order): IssuerAnswer
    {
        $now = $this->clock->now();
        $decision = $this->decision($connection, $order, $now);
        $duty = $this->eligibility->dutyActive($connection, $now);
        $source = trim((string) $this->settings->get($connection, 'orders.commerce_source', ''));

        if ($source !== '' && $source !== $order->source) {
            return $duty && $decision->expected !== false && $decision->reasons !== [Eligibility::DOMESTIC_B2B_EXEMPT]
                ? IssuerAnswer::mayBeRequired(self::DUTY . 'it may apply, but orders.commerce_source leaves out the orders of this shop')
                : IssuerAnswer::no('orders.commerce_source leaves out the orders of this shop');
        }

        if ($duty && $decision->unknown()) {
            return IssuerAnswer::mayBeRequired(self::DUTY . 'it may apply: ' . self::why($decision));
        }

        if ($this->eligibility->held($decision, $connection)) {
            return IssuerAnswer::unclear('whether the invoice goes through Peppol is not known: ' . self::why($decision));
        }

        if ($decision->expected()) {
            return $duty && $decision->reasons === [Eligibility::DOMESTIC_B2B]
                ? IssuerAnswer::required(self::DUTY . 'a Slovak VAT payer sells to a company in Slovakia') : IssuerAnswer::yes();
        }

        return (string) $this->settings->get($connection, 'invoice.scope', 'peppol_only') === 'all' ? IssuerAnswer::yes()
            : IssuerAnswer::no('only invoices that go through Peppol are issued here: ' . self::why($decision));
    }

    private function decision(Connection $connection, OrderSnapshot $order, \DateTimeImmutable $now): PeppolDecision
    {
        try {
            return $this->eligibility->forOrder($connection, $order, $now);
        } catch (EfakturaException $e) {
            // Refused when it is issued; whether the duty applies is still to be answered.
            return $this->eligibility->certainNo($connection, $order, $now) ?? new PeppolDecision(null, [strtolower($e->errorCode)], $now);
        }
    }

    private static function why(PeppolDecision $decision): string
    {
        return implode('; ', array_map(static fn (string $reason) => self::WHY[$reason] ?? 'the settings of the connection (' . $reason . ')', $decision->reasons));
    }

    /** @return list<Connection> */
    private function issuing(string $environment): array
    {
        return array_values(array_filter($this->connections->all(),
            static fn (Connection $c) => $c->environment() === $environment && $c->status() !== 'disabled'));
    }
}
