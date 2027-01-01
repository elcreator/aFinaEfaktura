<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Buyers\Buyer;
use Elcreator\aFinaEfaktura\Buyers\BuyerFinding;
use Elcreator\aFinaEfaktura\Buyers\BuyerIds;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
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
 * Any definite "no" wins over a missing fact, which wins over "yes". The IČO never makes a buyer Slovak for a "yes", and a
 * company type is a hint, not proof: a person with a DIČ is left to a person (`buyer_type_unclear`).
 *
 * From DUTY_FROM (§ 85o ods. 2, LB-SK-EINV-DUTY) the decision says whether the law requires the e-invoice, so what only
 * looks like a "no" or a "yes" is unknown (JUDGED): a foreign payer with Slovak signs, a Slovak buyer's goods that go
 * abroad, goods that go nobody knows where, reverse charge with a Slovak buyer, a seller with its seat abroad, and facts
 * that contradict each other (doubts()).
 */
final class Eligibility
{
    /** Bumped whenever a rule changes; stored with every decision. */
    public const RULES_VERSION = 'sk-2026-12-19';

    /** The first day of mandatory e-invoicing, § 85o ods. 1 and 2 (LB-SK-EINV-START), in the connection's time zone. */
    public const DUTY_FROM = '2027-01-01';

    public const COVERED_TYPES = ['invoice', 'credit_note', 'debit_note'];

    public const NOT_EXPECTED = ['seller_not_vat_payer', 'seller_not_sk', 'buyer_person', 'buyer_foreign', 'reverse_charge', 'oss', 'excluded_scenario', 'proforma'];
    public const UNKNOWN = ['seller_vat_status_unknown', 'seller_country_unknown', 'buyer_country_unknown', 'buyer_dic_missing', 'buyer_dic_invalid', 'buyer_type_unclear', 'document_type_unknown', 'seller_vat_status_unclear', ...self::JUDGED];

    /** Unknown from DUTY_FROM on, and no missing data: a person who gives the order to efaktura.sk settles them. */
    public const JUDGED = ['buyer_foreign_sk_signs', 'delivery_foreign', 'delivery_country_unknown', 'reverse_charge_domestic', 'seller_registration_unknown',
        'buyer_country_unclear', 'buyer_vat_id_unclear', 'supply_vat_unknown'];

    public const DOMESTIC_B2B = 'domestic_b2b';
    /** From DUTY_FROM: sent through Peppol as before, but the law does not require it (§ 85o ods. 2: §§ 28 to 43 and 47). */
    public const DOMESTIC_B2B_EXEMPT = 'domestic_b2b_exempt';
    public const OPERATOR = 'operator';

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
        $delivery = $this->deliveryCountry($connection, $order);
        $plain = $this->decide($connection, $seller, $buyer, new TaxTreatment(), $documentType, $at, $delivery, $this->doubts($connection, $order, $buyer, new TaxTreatment(), $at));

        // A definite "no" (a person, a foreign buyer) stands even where the treatment mapping would refuse the order.
        if ($plain->expected === false) {
            return $plain;
        }

        $treatment = $this->tax->treatment($connection, $order, $buyer, $seller);

        return $this->decide($connection, $seller, $buyer, $treatment, $documentType, $at, $delivery, $this->doubts($connection, $order, $buyer, $treatment, $at));
    }

    /**
     * What from DUTY_FROM on keeps an order undecided and shows only in the order itself: no customer at all, a billing
     * country whose code and name differ, a supply to Slovakia taxed as usual of which no line has VAT.
     *
     * @return list<string>
     */
    public function doubts(Connection $connection, OrderSnapshot $order, Buyer $buyer, TaxTreatment $treatment, \DateTimeImmutable $at): array
    {
        if (!$this->dutyActive($connection, $at)) {
            return [];
        }

        return array_values(array_filter([
            $order->customer === null && !$buyer->isCompany ? 'buyer_type_unclear' : null,
            BuyerPayload::countryDisputed($order, (array) $this->settings->get($connection, 'buyers.country_map', [])) ? 'buyer_country_unclear' : null,
            $buyer->country === 'SK' && $treatment->kind === TaxTreatment::STANDARD && $this->tax?->chargesVat($connection, $order) === false ? 'supply_vat_unknown' : null,
        ]));
    }

    /** Whether the order's day counts under the mandatory regime. The order says no day of supply: the day asked counts. */
    public function dutyActive(?Connection $connection, \DateTimeImmutable $at): bool
    {
        return $at->setTimezone($this->settings->timeZone($connection))->format('Y-m-d') >= self::DUTY_FROM;
    }

    /**
     * A "no" that stands for an order forOrder() refuses (an unreadable country, ids that disagree, a broken mapping): the
     * seller is no Slovak VAT payer, or a consumer without any tax or VAT id buys. Null when there is none.
     */
    public function certainNo(Connection $connection, OrderSnapshot $order, \DateTimeImmutable $at): ?PeppolDecision
    {
        $ids = BuyerIds::of($order->customer);
        $duty = $this->dutyActive($connection, $at);
        $consumer = ($order->customer !== null || (!$duty && $order->billingAddress !== null)) && !BuyerPayload::isCompany($order)
            && $ids->dic === null && $ids->icDph === null;
        $reasons = array_values(array_intersect([...$this->seller($connection, SellerFacts::of($connection), $duty), ...($consumer ? ['buyer_person'] : [])],
            self::NOT_EXPECTED));

        return $reasons === [] ? null : new PeppolDecision(false, $reasons, $at);
    }

    /** An unknown decision once a person gave the order to efaktura.sk: expected, unless data is missing. */
    public static function byOperator(PeppolDecision $decision): PeppolDecision
    {
        return $decision->unknown() && array_diff($decision->reasons, self::JUDGED) === []
            ? new PeppolDecision(true, [self::OPERATOR, ...$decision->reasons], $decision->decidedAt) : $decision;
    }

    /** Where the goods go, as BuyerPayload::deliveryFor() reads it. */
    public function deliveryCountry(Connection $connection, OrderSnapshot $order): ?string
    {
        return BuyerPayload::deliveryFor($this->settings, $connection, $order);
    }

    /** SK when the order names no delivery country and the seller's setting stands in for it, else null. */
    public function assumedDelivery(Connection $connection, OrderSnapshot $order): ?string
    {
        return BuyerPayload::deliveryAssumed($this->settings, $connection, $order) ? 'SK' : null;
    }

    /**
     * @param string|null $delivery the country the goods go to; null: nothing is shipped, '' not known
     * @param list<string> $doubts doubts() of the order
     */
    public function decide(Connection $connection, SellerFacts $seller, Buyer $buyer, TaxTreatment $treatment, string $documentType, \DateTimeImmutable $at, ?string $delivery = null, array $doubts = []): PeppolDecision
    {
        $duty = $this->dutyActive($connection, $at);
        $signs = $duty && self::slovakSigns($buyer, $delivery);
        // Shipped, but not known where: a foreign buyer may get the goods in Slovakia, a Slovak one abroad.
        $unplaced = $duty && $delivery === '';
        $unsure = $unplaced || in_array('buyer_country_unclear', $doubts, true);
        $buyerReasons = self::buyer($buyer, $duty, $signs, $unsure);
        $reasons = [...$this->seller($connection, $seller, $duty),
            ...(in_array('buyer_type_unclear', $doubts, true) ? array_diff($buyerReasons, ['buyer_person']) : $buyerReasons),
            // Mapped by the countries, which are what is in doubt here.
            ...($signs || $unsure || ($duty && $buyer->country === null) ? [] : $this->supply($connection, $treatment, $buyer, $duty, $delivery)),
            ...($unplaced ? ['delivery_country_unknown'] : []), ...$doubts, ...self::document($documentType)];
        $no = array_values(array_intersect($reasons, self::NOT_EXPECTED));
        $missing = array_values(array_intersect($reasons, self::UNKNOWN));

        return match (true) {
            $no !== [] => new PeppolDecision(false, $no, $at),
            $missing !== [] => new PeppolDecision(null, $missing, $at),
            default => new PeppolDecision(true, [$duty && $treatment->kind === TaxTreatment::EXEMPT ? self::DOMESTIC_B2B_EXEMPT : self::DOMESTIC_B2B], $at),
        };
    }

    /** An unknown decision is a person's: always once the duty has started, before it while `peppol.block_on_unknown` is on (the default). */
    public function held(PeppolDecision $decision, Connection $connection): bool
    {
        return $decision->unknown() && ($this->dutyActive($connection, $decision->decidedAt) || (bool) $this->settings->get($connection, 'peppol.block_on_unknown', true));
    }

    /**
     * Stops the order for a person while the decision is held().
     *
     * @throws ReviewRequired PEPPOL_ELIGIBILITY_UNKNOWN
     */
    public function guard(PeppolDecision $decision, Connection $connection, string $subjectKey): void
    {
        if ($this->held($decision, $connection)) {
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
    private function seller(Connection $connection, SellerFacts $seller, bool $duty): array
    {
        $override = $this->settings->get($connection, 'peppol.supplier_sk_vat_payer');

        if (is_bool($override)) {
            return match (true) {
                !$override => ['seller_not_vat_payer'],
                $duty && $seller->vatPayer === false => ['seller_vat_status_unclear'],
                default => [],
            };
        }

        // With an establishment in Slovakia a foreign company is registered under § 4, like a Slovak one.
        $foreign = $duty && $seller->vatPayer !== false ? 'seller_registration_unknown' : 'seller_not_sk';

        // Every fact that applies; decide() lets a definite "no" win over a missing fact.
        return array_values(array_filter([
            $seller->vatPayer === false ? 'seller_not_vat_payer' : null,
            $seller->country !== null && $seller->country !== 'SK' ? $foreign : null,
            $seller->vatPayer === null ? 'seller_vat_status_unknown' : null,
            $seller->country === null ? 'seller_country_unknown' : null,
        ]));
    }

    /** @return list<string> */
    private static function buyer(Buyer $buyer, bool $duty, bool $signs, bool $unsure): array
    {
        $dic = $buyer->ids->dic;
        $reasons = [];

        if ($buyer->country !== null && $buyer->country !== 'SK' && ($signs || !$unsure)) {
            $reasons[] = $signs ? 'buyer_foreign_sk_signs' : 'buyer_foreign';
        }

        if (!$buyer->isCompany) {
            $reasons[] = $dic === null && (!$duty || $buyer->ids->icDph === null) ? 'buyer_person' : 'buyer_type_unclear';

            return $reasons;
        }

        if ($buyer->country === null) {
            $reasons[] = 'buyer_country_unknown';
        }

        if ($dic === null) {
            $reasons[] = 'buyer_dic_missing';
        } elseif (preg_match(ParticipantId::DIC, $dic) !== 1) {
            $reasons[] = 'buyer_dic_invalid';
        } elseif ($duty && $buyer->country === 'SK' && array_diff(self::vatIds($buyer), ['SK' . $dic, $dic]) !== []) {
            $reasons[] = 'buyer_vat_id_unclear'; // such as a foreign one: the buyer may be the foreign company
        }

        return $reasons;
    }

    /** @return list<string> */
    private static function vatIds(Buyer $buyer): array
    {
        return array_values(array_filter([BuyerIds::normalized($buyer->ids->icDph), BuyerIds::normalized($buyer->ids->taxIdAsVatId)]));
    }

    /**
     * Whether a buyer billed abroad may be established in Slovakia (§ 85o ods. 3): a Slovak IČ DPH (also without `SK`), a DIČ of 10 digits, an
     * IČO of 8 digits, or goods that go to Slovakia. An id that the buyer's foreign VAT id explains is none, nor is the IČO
     * of a Czech address: Czech and Slovak numbers look the same.
     */
    private static function slovakSigns(Buyer $buyer, ?string $delivery): bool
    {
        if ($buyer->country === null || $buyer->country === 'SK') {
            return false;
        }

        $ids = $buyer->ids;
        $vatIds = self::vatIds($buyer);
        $foreign = array_filter($vatIds, static fn (string $id) => preg_match('~^(?!SK)[A-Z]{2}~', $id) === 1);

        return $delivery === 'SK'
            || array_filter($vatIds, static fn (string $id) => preg_match('~^(?:SK|\d{10}$)~', $id) === 1) !== []
            || ($ids->dic !== null && preg_match(ParticipantId::DIC, $ids->dic) === 1 && array_filter($foreign, static fn (string $id) => substr($id, 2) === $ids->dic) === [])
            || ($ids->ico !== null && $foreign === [] && $buyer->country !== 'CZ');
    }

    /** @return list<string> */
    private function supply(Connection $connection, TaxTreatment $treatment, Buyer $buyer, bool $duty, ?string $delivery): array
    {
        $foreign = $buyer->country !== null && $buyer->country !== 'SK';

        // Taxed abroad or exported, or just shipped there: only a treatment mapped for that delivery says which, also when
        // the one of the billing country is exempt or excluded.
        if ($duty && $buyer->country === 'SK' && $delivery !== null && $delivery !== 'SK' && !str_starts_with((string) $treatment->mappedBy, MappingDomains::DELIVERY)) {
            return ['delivery_foreign'];
        }

        $excluded = array_map('strval', (array) $this->settings->get($connection, 'peppol.excluded_scenarios', []));

        return array_values(array_filter([
            // § 85o ods. 9 písm. c) has domestic reverse charge (§ 69 ods. 10 to 12) among the mandatory e-invoices.
            $treatment->kind === TaxTreatment::REVERSE_CHARGE ? ($duty && !$foreign ? 'reverse_charge_domestic' : 'reverse_charge') : null,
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
