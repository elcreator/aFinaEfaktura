<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Buyers\Buyer;
use Elcreator\aFinaEfaktura\Buyers\BuyerFinding;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Tax\SellerFacts;
use Elcreator\aFinaEfaktura\Tax\TaxResolver;
use Elcreator\aFinaEfaktura\Tax\TaxTreatment;

/**
 * Whether the Slovak eFaktúra mandate covers a document, from the seller's side only (spec §14.1). It decides per
 * document before anything is issued; nothing here asks efaktura.sk.
 *
 * Expected only when all hold:
 * - the seller is a Slovak VAT payer: `peppol.supplier_sk_vat_payer`, else `vat_payer=yes` and the organisation in SK;
 * - the buyer is a company in SK with a DIČ of 10 digits;
 * - the supply is domestic and taxable: no reverse charge, no OSS, nothing the seller lists in
 *   `peppol.excluded_scenarios` (by treatment kind or token);
 * - the document kind is covered: invoice, credit note, debit note (never a proforma).
 *
 * Any definite "no" wins over a missing fact, which wins over "yes". The IČO never decides anything, and a company
 * type is a hint, not proof: a person with a DIČ is left to a person (`buyer_type_unclear`).
 */
final class Eligibility
{
    /** Bumped whenever a rule changes; stored with every decision. */
    public const RULES_VERSION = 'sk-2026-12-08';

    public const COVERED_TYPES = ['invoice', 'credit_note', 'debit_note'];

    public const NOT_EXPECTED = ['seller_not_vat_payer', 'seller_not_sk', 'buyer_person', 'buyer_foreign', 'reverse_charge', 'oss', 'excluded_scenario', 'proforma'];
    public const UNKNOWN = ['seller_vat_status_unknown', 'seller_country_unknown', 'buyer_country_unknown', 'buyer_dic_missing', 'buyer_dic_invalid', 'buyer_type_unclear', 'document_type_unknown'];

    public const DOMESTIC_B2B = 'domestic_b2b';

    public function __construct(
        private readonly Settings $settings,
        private readonly ?BuyerPayload $buyers = null,
        private readonly ?TaxResolver $tax = null,
    ) {
    }

    /** The decision for an order, from its snapshot alone (buyer, treatment, seller facts). */
    public function forOrder(Connection $connection, OrderSnapshot $order, \DateTimeImmutable $at, string $documentType = 'invoice'): PeppolDecision
    {
        if ($this->buyers === null || $this->tax === null) {
            throw new \LogicException('Eligibility::forOrder() needs the buyer payload and the tax resolver.');
        }

        $seller = SellerFacts::of($connection);
        $buyer = $this->buyers->build($connection, $order);
        $plain = $this->decide($connection, $seller, $buyer, new TaxTreatment(), $documentType, $at);

        // A definite "no" (a person, a foreign buyer) stands even where the treatment mapping would refuse the order.
        if ($plain->expected === false) {
            return $plain;
        }

        return $this->decide($connection, $seller, $buyer, $this->tax->treatment($connection, $order, $buyer, $seller), $documentType, $at);
    }

    public function decide(Connection $connection, SellerFacts $seller, Buyer $buyer, TaxTreatment $treatment, string $documentType, \DateTimeImmutable $at): PeppolDecision
    {
        $reasons = [...$this->seller($connection, $seller), ...self::buyer($buyer), ...$this->supply($connection, $treatment), ...self::document($documentType)];
        $no = array_values(array_intersect($reasons, self::NOT_EXPECTED));
        $missing = array_values(array_intersect($reasons, self::UNKNOWN));

        return match (true) {
            $no !== [] => new PeppolDecision(false, $no, $at),
            $missing !== [] => new PeppolDecision(null, $missing, $at),
            default => new PeppolDecision(true, [self::DOMESTIC_B2B], $at),
        };
    }

    /**
     * Stops the order for a person while the decision is unknown and `peppol.block_on_unknown` is on (the default).
     *
     * @throws ReviewRequired PEPPOL_ELIGIBILITY_UNKNOWN
     */
    public function guard(PeppolDecision $decision, Connection $connection, string $subjectKey): void
    {
        if ($decision->unknown() && (bool) $this->settings->get($connection, 'peppol.block_on_unknown', true)) {
            throw new ReviewRequired(ReviewRequired::PEPPOL_ELIGIBILITY_UNKNOWN, 'Whether the invoice must go through Peppol is not known (' . implode(', ', $decision->reasons) . '); nothing is issued until a person decides.',
                $subjectKey, ['reasons' => $decision->reasons, 'rules_version' => $decision->rulesVersion]);
        }
    }

    /**
     * The buyer findings to raise as reviews: every finding, and those that matter only for Peppol only when
     * Peppol is expected.
     *
     * @return list<BuyerFinding>
     */
    public static function findings(Buyer $buyer, PeppolDecision $decision): array
    {
        return array_values(array_filter($buyer->findings, static fn (BuyerFinding $f) => !$f->peppolOnly || $decision->expected()));
    }

    /** @return list<string> */
    private function seller(Connection $connection, SellerFacts $seller): array
    {
        $override = $this->settings->get($connection, 'peppol.supplier_sk_vat_payer');

        if (is_bool($override)) {
            return $override ? [] : ['seller_not_vat_payer'];
        }

        // Every fact that applies; decide() lets a definite "no" win over a missing fact.
        return array_values(array_filter([
            $seller->vatPayer === false ? 'seller_not_vat_payer' : null,
            $seller->country !== null && $seller->country !== 'SK' ? 'seller_not_sk' : null,
            $seller->vatPayer === null ? 'seller_vat_status_unknown' : null,
            $seller->country === null ? 'seller_country_unknown' : null,
        ]));
    }

    /** @return list<string> */
    private static function buyer(Buyer $buyer): array
    {
        $dic = $buyer->ids->dic;
        $reasons = [];

        if ($buyer->country !== null && $buyer->country !== 'SK') {
            $reasons[] = 'buyer_foreign';
        }

        if (!$buyer->isCompany) {
            $reasons[] = $dic === null ? 'buyer_person' : 'buyer_type_unclear';

            return $reasons;
        }

        if ($buyer->country === null) {
            $reasons[] = 'buyer_country_unknown';
        }

        if ($dic === null) {
            $reasons[] = 'buyer_dic_missing';
        } elseif (preg_match(ParticipantId::DIC, $dic) !== 1) {
            $reasons[] = 'buyer_dic_invalid';
        }

        return $reasons;
    }

    /** @return list<string> */
    private function supply(Connection $connection, TaxTreatment $treatment): array
    {
        $excluded = array_map('strval', (array) $this->settings->get($connection, 'peppol.excluded_scenarios', []));

        return array_values(array_filter([
            $treatment->kind === TaxTreatment::REVERSE_CHARGE ? 'reverse_charge' : null,
            $treatment->kind === TaxTreatment::OSS ? 'oss' : null,
            in_array($treatment->kind, $excluded, true) || ($treatment->token !== null && in_array($treatment->token, $excluded, true)) ? 'excluded_scenario' : null,
        ]));
    }

    /** @return list<string> */
    private static function document(string $type): array
    {
        return match (true) {
            $type === 'proforma' => ['proforma'],
            in_array($type, self::COVERED_TYPES, true) => [],
            default => ['document_type_unknown'],
        };
    }
}
