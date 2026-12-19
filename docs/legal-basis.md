# Legal basis

Rules and constants this package takes from law, so that a change in the law can be traced to every place that
depends on it: grep the entry ID.

- An entry without a mark rests on the official text, quoted below from the consolidated version.
- **unverified** marks an entry, or a part of one, that was not checked against the official text. No paragraph is
  given for it rather than a guessed one, and it is listed under the owner questions.
- **guidance** marks the tax authority's published interpretation, which is not the text of the law.

Constants that are the package's own policy (the status read schedule, the 14 days after which a send's state is
read no more, the 30 days a report is awaited, the evidence retry window, `deadlines.alert_days_before`,
`peppol.status_alert_hours`, the hourly deadline watch) are not law and are not listed here.

## Sources

- **SK-222-2004:** zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, consolidated text in force from 2027-01-01,
  Slov-Lex: https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html
- **SK-385-2025:** zákon č. 385/2025 Z. z., „ktorým sa mení a dopĺňa zákon č. 222/2004 Z. z. o dani z pridanej
  hodnoty v znení neskorších predpisov a ktorým sa menia a dopĺňajú niektoré zákony“, as published, Slov-Lex:
  https://static.slov-lex.sk/static/SK/ZZ/2025/385/vyhlasene_znenie.print.html
- **FS-FAQ-EFAKT:** Finančná správa, eFaktúra FAQ (Informácia, 2026-11-20):
  https://www.financnasprava.sk/_img/pfsedit/Dokumenty_PFS/Zverejnovanie_dok/Aktualne/DPH/2026/2026.11.20_009_DPH_2026_IM_FAQ_eFakt.pdf
- **FS-FAQ-9-2025:** Finančná správa, FAQ 9/DPH/2025/IM on e-invoicing, file dated 2026-11-04 (the example numbers
  below are from it):
  https://www.financnasprava.sk/_img/pfsedit/Dokumenty_PFS/Zverejnovanie_dok/Aktualne/DPH/2026/2026.11.04_009_DPH_IM_FaQ__eFakt.pdf
- **NRSR-1454:** a government bill, parliamentary print 1454 (delivered 2026-08-27), NR SR:
  https://www.nrsr.sk/web/Page.aspx?CPT=1454&CisObdobia=9&ZakZborID=13&sid=zakony%2Fzakon
- **EU-2025-516:** Council Directive (EU) 2025/516 (VAT in the digital age), EUR-Lex:
  https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=OJ%3AL_202500516

All entries were checked on 2026-12-08 against these sources unless they name another date. The research was done by the owner's legal check
(Codex), and the quotes are taken from it.

## LB-SK-EINV-START: mandatory e-invoicing from 2027-01-01

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:**
  - § 85o ods. 1: the transitional regime from 2027-01-01 to 2030-06-30;
  - § 85o ods. 2–3: who must issue the e-invoice, and to whom;
  - § 85o ods. 4–5: what an e-invoice is, and what an amending document is;
  - § 71 ods. 5: the delivery service (doručovacia služba).
- **Quote:**
  - § 85o ods. 2: „je povinný vyhotoviť elektronickú faktúru podľa odseku 4“;
  - § 85o ods. 4: „vyhotovené, zaslané a prijaté … v dátovej štruktúre v súlade s technickou normou“.
- **Summary:**
  - A VAT payer (§ 4, 4b, 4c) with a domestic supply to a person under ods. 3 issues a structured e-invoice. Ods. 3
    covers a taxable person present in Slovakia and some non-taxable legal persons.
  - § 71 ods. 5: such issuers must be able to send and receive through a delivery service, and such recipients must
    be able to receive through one.
  - Issuing needs no consent from the recipient. Sending other than through a delivery service needs the recipient's
    consent (§ 85o ods. 2).
  - A PDF alone is not an e-invoice.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Used in:**
  - `poll.events_from` (config `aFinaEfaktura.php`, default `2027-01-01`);
  - `Inbound\Poller`: the event-list backup starts on that date. efaktura.sk's own docs (A.17) also date the
    `fs_report.*` events from then.

## LB-SK-EINV-DUTY: for which orders the e-invoice is mandatory

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025, read on 2026-12-19 in the consolidated text from 2027-01-01.
- **Provision and quote:**
  - § 85o ods. 2, the seller: „Platiteľ podľa § 4, 4b alebo § 4c, ktorý počnúc 1. januárom 2027 dodal osobe podľa odseku 3
    tovar s miestom dodania podľa § 13 v tuzemsku alebo ktorý dodal osobe podľa odseku 3 službu s miestom dodania podľa
    § 15, § 16 alebo § 65 ods. 1 v tuzemsku alebo prijal platbu pred týmto dodaním tovaru alebo služby, je povinný
    vyhotoviť elektronickú faktúru podľa odseku 4“;
  - § 85o ods. 2, the exceptions: „to neplatí, ak je dodanie tovaru alebo služby oslobodené od dane podľa § 28 až 43 a 47
    alebo ak platiteľ vyhotovil pri dodaní tovaru alebo služby zjednodušenú faktúru podľa § 74 ods. 3 písm. a) alebo
    písm. b)“;
  - § 85o ods. 3, the buyer: „a) zdaniteľná osoba, ktorá má v tuzemsku sídlo, miesto podnikania, prevádzkareň, bydlisko
    alebo sa v tuzemsku obvykle zdržiava, …“, „b) nezdaniteľná právnická osoba, ktorá má v tuzemsku sídlo alebo miesto
    charakterizované dostatočným stupňom stálosti …“;
  - § 85o ods. 8: the deadline is kept when the invoice is issued within 15 days „odo dňa dodatočného oznámenia
    odberateľa, že je osobou, ktorej bol tento platiteľ povinný vyhotoviť faktúru“;
  - § 85o ods. 9 písm. c): the data reported of an e-invoice „ak je osobou povinnou platiť daň v tuzemsku príjemca
    plnenia podľa § 69 ods. 10 až 12“, so domestic reverse charge is among the mandatory e-invoices;
  - § 4 ods. 1: a person with „sídlo, miesto podnikania alebo prevádzkareň v tuzemsku“ becomes a payer under § 4;
    § 5 ods. 1: one that has none of them („zahraničná osoba“);
  - § 13 ods. 1 písm. a): goods that are sent are supplied where the dispatch begins; § 15 ods. 1: a service to a business
    is supplied at its seat, or at the establishment it is supplied to;
  - § 43 ods. 1: goods sent from Slovakia to another member state are exempt when the buyer is identified for VAT there.
- **What the package makes of it** (`Peppol\Eligibility`, `Issuer\EfakturaIssuer`):
  - **Holds:** a Slovak VAT payer, a company billed in Slovakia with a DIČ of 10 digits, goods that stay in Slovakia or are
    mapped as taxed there (`delivery:<ISO>`), VAT on at least one line, no reverse charge, no exemption.
  - **May hold, a person decides:** a company billed in Slovakia without a valid DIČ; a company without a country; a person
    with a DIČ or IČ DPH; a payer billed abroad with Slovak signs (a Slovak IČ DPH, DIČ or IČO, or goods delivered to
    Slovakia), as it may have its seat or an establishment there; goods of a Slovak company delivered abroad, as the supply
    is still Slovak under § 13 and only an exemption (§ 43, § 47) ends the duty; goods that are shipped without a known
    delivery country, for either buyer; reverse charge with a Slovak buyer; a seller with
    its seat abroad, as with an establishment in Slovakia it is registered under § 4; a supply without VAT on any line and
    without a mapped exemption; facts that contradict each other, such as a foreign VAT id at a Slovak address.
  - **Does not hold:** the seller is no VAT payer, or is registered only under § 5 (`peppol.supplier_sk_vat_payer = false`);
    a consumer without a DIČ or IČ DPH (one who turns out to be a business is ods. 8); a company billed abroad without
    Slovak signs; an exempt supply; a treatment the seller lists in `peppol.excluded_scenarios`.
- **What the order does not say, so the package cannot see it:**
  - the day of supply. The package takes the day it is asked, in Bratislava. An order invoiced in December 2026 and supplied in
    January 2027 is treated as before the duty: **unverified** whether a payment taken in 2026 for a supply in 2027 needs the
    e-invoice;
  - whether the seller also made out a simplified invoice (§ 74 ods. 3 písm. a): a price of at most 100 EUR with VAT;
    písm. b): e-kasa, at most 400 EUR). Small orders are treated as covered;
  - the recipients that must not get an e-invoice (§ 85o ods. 2, last sentence: intelligence services, defence, classified
    matters) and the landlord's tenant of § 71 ods. 5: the operator gives such an order to another service;
  - whether an IČO is Slovak or Czech: both have 8 digits. At a Czech address it is taken for a Czech one.
- **Unverified:** § 65 ods. 1 (travel services) and the texts of §§ 28 to 42 and 47 were not read; the package relies on the
  operator's mapping to say that a supply is exempt. Exemptions outside §§ 28 to 43 and 47 (such as § 48) do not end
  the duty: do not map them as `exempt` without your accountant.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01; checked on 2026-12-19 on the official text.
- **Used in:** `Peppol\Eligibility::DUTY_FROM` and its reasons, `Issuer\EfakturaIssuer::accepts()`, the mapping key
  `delivery:<ISO>` (`Mappings\MappingDomains`, `Tax\TaxResolver`).

## LB-SK-EINV-REPORT: reporting the invoice data to the Finančná správa

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:**
  - § 85o ods. 9: the supplier;
  - § 85o ods. 10: the recipient;
  - § 85o ods. 11: reporting through the delivery service;
  - § 85o ods. 12–14: penalties and exceptions.
- **Quote:**
  - § 85o ods. 10: „do piatich dní odo dňa jej prijatia“;
  - § 85o ods. 11: „táto povinnosť sa považuje za splnenú odovzdaním elektronickej faktúry doručovacej službe“.
- **Summary:**
  - **Supplier (ods. 9):** a supplier who must issue the e-invoice and sends it through a delivery service reports its
    data on issue or within five days of issue. For an invoice the customer issues in the supplier's name, the five
    days run from the end of the issue deadline.
  - **Recipient (ods. 10):** a VAT-paying recipient under ods. 3 písm. a) reports within five days of receipt.
  - **What is reported:**
    - the VAT ids;
    - the particulars of § 74 ods. 1 písm. c)–k), m) and n);
    - for a domestic reverse charge, not the rate and the tax;
    - for an amending invoice, the original's number and what changed.
  - **Deemed fulfilled (ods. 11):** the duty counts as met when the e-invoice is handed to the delivery service.
    This concerns the report only: § 85o deems no delivery to the buyer on that handover.
  - **Exceptions (ods. 14):** narrow ones, such as an obvious mistake corrected, or a proven technical failure of the
    provider followed by prompt reporting.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Used in:**
  - the K44 dimension `reporting` (`pending`, `reported`, `rejected`, `failed`), set by
    `Inbound\WebhookEvents::REPORTS` and `Inbound\InboundJob`: efaktura.sk as the delivery service files the report
    and tells its state (A.45, A.17), and the package files nothing itself;
  - the review `REPORT_REJECTED` (`Exceptions\ReviewRequired`, `lang/en/global.php`);
  - `Deadlines\DeadlineWatcher`: a `report_by` row is met on `reported` and closed on `rejected` (no second review);
    see LB-SK-EINV-DEADLINE for `REPORT_STATUS_UNKNOWN`;
  - `Inbound\Poller`, for the report events from the event list.

## LB-SK-EINV-DEADLINE: the report deadline and the delivery service

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:** § 85o ods. 9 (five days from issue) and ods. 11 (deemed fulfilled on handover to the delivery
  service), quoted under LB-SK-EINV-REPORT.
- **Summary:**
  - A seller who sends through efaktura.sk meets the duty on handover (ods. 11). So a fixed `report_by = issue + 5
    days` is not the seller's own deadline in every case.
  - The package applies no legal report deadline. It records the report states efaktura.sk tells.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Used in:**
  - `deadlines.report_days` (config, `null` on purpose). When the seller sets it, `Documents\DocumentRecorder`
    writes a `report_by` row and a K44 deadline with the basis `DocumentRecorder::BASIS_REPORT`, which names the
    seller's setting, not the law;
  - `Deadlines\DeadlineWatcher`: the review `REPORT_STATUS_UNKNOWN` once such a day ended without a reported state;
  - the review texts of `REPORT_REJECTED`, `REPORT_STATUS_UNKNOWN` and `PEPPOL_STATUS_UNKNOWN`, which name no legal
    deadline.

## LB-SK-EINV-ISSUE: the issue deadline of an e-invoice

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:**
  - § 85o ods. 6: 15 days;
  - § 85o ods. 7: summary invoices;
  - § 73 ods. 1: the general rule.
- **Quote:** § 73 ods. 1: „Faktúra podľa § 72 musí byť vyhotovená do 15 dní“.
- **Summary:**
  - For the covered domestic e-invoices of 2027–2030, § 85o ods. 6 applies:
    - 15 days from the supply, or from receipt of an advance;
    - for a correction of the tax base, 15 days from the end of the month in which the correcting event occurred.
  - Ods. 7 has its own rule for summary invoices.
  - SK-385-2025 čl. I body 36–40 change § 73 (among others, „15“ becomes ten days) only from **2030-07-01**. Nothing
    changes in 2027.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01. The 2030 change is from SK-385-2025 as published.
- **Used in:**
  - `deadlines.issue_days` (config, 15). Review it before 2030-07-01;
  - `Export\InvoiceExporter::hold()`: the due date of a held invoice (`issue_by` in `efaktura_deadlines`, written by
    `Documents\HoldDeadlines`) and its review text;
  - `Deadlines\DeadlineWatcher`: the reviews `ISSUE_DEADLINE_NEAR` and `ISSUE_DEADLINE_MISSED`;
  - the basis `DocumentRecorder::BASIS_ISSUE` of the K44 `issue_by` deadline.
- **Buyer outside the delivery service:** no provision gives a fresh deadline for it. Ods. 6 písm. a) counts 15
  days from the supply and písm. b) from receipt of an advance.
  - § 85o ods. 8 is a different exception: the deadline of ods. 6 or 7 counts as met if the invoice is issued within
    15 days after the buyer later notifies that it is a person to whom an invoice was due. It is no restart when an
    identified buyer joins Peppol.
  - Guidance (FS-FAQ-9-2025, example 74): creating the file is not enough; the invoice must be made available for
    delivery within the period.
  - The package therefore keeps the held invoice's `issue_by` at 15 days from the supply and never moves it.
  - Checked on 2026-12-08 (owner's legal check).

## LB-SK-EINV-SENDFAIL: a send refused for an unregistered buyer (guidance)

- **Jurisdiction:** Slovakia.
- **Source:** FS-FAQ-9-2025, example 42 and Part II technical example 9 (**guidance**).
- **Summary:**
  - When the supplier sends through the delivery service and delivery fails because the recipient is not
    registered, the supplier's sending obligation is considered fulfilled despite the error.
  - This is the authority's interpretation. It does not make the failed transmission a delivery to the buyer.
- **Checked:** 2026-12-08.
- **Used in:**
  - `Peppol\NoRecipientActions::sendAnyway()` and `send_anyway` in docs/invoicing.md: the refusal is kept as K44
    `delivery: failed` with the discovery check, as evidence of the attempt, never as a delivery.

## LB-SK-EINV-CONSENT: another channel needs the recipient's consent (2027-01-01 to 2030-06-30)

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:**
  - § 85o ods. 2: issuing needs no consent, sending other than through a delivery service needs it;
  - § 85o ods. 1: the transitional regime from 2027-01-01 to 2030-06-30.
- **Quote:** § 85o ods. 2, second and third sentences: „Vyhotovenie elektronickej faktúry nepodlieha súhlasu
  príjemcu plnenia. Zaslanie elektronickej faktúry iným spôsobom než doručovacou službou podlieha súhlasu príjemcu
  plnenia.“
- **Guidance:**
  - FS-FAQ-EFAKT, examples 61–62: the structured invoice may go by another channel the parties agreed.
  - FS-FAQ-9-2025, example 75: consent may be written, in a contract, by electronic communication, or implied
    (konkludentne). A second sending after an attempted Peppol delivery is treated as making the same invoice
    available again, not as a new invoice; the FAQ gives no clear exemption from consent for it.
- **Summary:**
  - The e-invoice is still issued in the structured format. Only the way it reaches the recipient changes.
  - Sending it by e-mail, post or a portal needs the recipient's consent. The law prescribes no form for it, so
    the package records the channel, the kind of consent (`implied` included), the date and who recorded it.
  - What is sent must still be the structured e-invoice (§ 85o ods. 4 písm. a), b)): a plain PDF or paper invoice
    is no substitute, so the package keeps the format and the UBL.
  - § 85o deems no delivery for another channel. The K44 `delivery: sent` of this path records the operator's
    decision to hand the invoice over; a later manual `delivered` records its receipt.
  - Whether the same holds after 2030-06-30 is not known; the package refuses the path from 2030-07-01.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01; checked on 2026-12-08.
- **Used in:**
  - `peppol.alternative_until` (config, `2030-06-30`);
  - `Peppol\NoRecipientActions::alternative()` (`efaktura:hold … alternative`, the Reviews tab and
    `afina.review.act`): the consent fields (channel, basis, day) and the refusal after the regime ended;
  - `Documents\DocumentRecorder::alternativeDelivery()`: the K44 `delivery: sent` by the operator and the reference
    metadata `alternative`;
  - `remedy_peppol_no_recipient` and `hold_alternative_ended` (`lang/en/global.php`).

## LB-SK-VAT-RATES: VAT rates

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004.
- **Provision:**
  - § 27 ods. 1: basic rate, 23 %;
  - § 27 ods. 2: reduced rate, 19 %;
  - § 27 ods. 3: reduced rate, 5 %.
- **Summary:** the reduced rates apply to the goods and services the act and its annexes list. 0 % in the package is
  for exempt and reverse-charge lines, not a rate of § 27.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Used in:** `tax.allowed_rates` (config).

## LB-SK-EINV-SENDDAY: issue date equals the send day (guidance)

- **Jurisdiction:** Slovakia.
- **Source:** FS-FAQ-EFAKT, example 74. This is the tax authority's interpretation of § 85o ods. 4 and 6, not a
  sentence of the act.
- **Quote:** „dátum vyhotovenia faktúry … musí byť rovnaký ako dátum, kedy došlo skutočne k odoslaniu“.
- **Summary:**
  - Through a delivery service, the issue date is the day the invoice is handed to it for sending.
  - Creating and storing the invoice in the accounting software is not issuing it.
  - efaktura.sk enforces the same rule (A.26).
- **Version relied on:** FS-FAQ-EFAKT of 2026-11-20.
- **Used in:**
  - `send.cutoff_local` (config);
  - the review `SEND_DAY_MISSED` and `remedy_peppol_no_credit` (`lang/en/global.php`).

## LB-SK-EINV-1454: proposed relief from 2027 (pending, unverified)

- **Jurisdiction:** Slovakia.
- **Source:** NRSR-1454, a bill, not an act.
- **Summary:**
  - The bill proposes to remove the recipient's reporting (§ 85o ods. 10). It also proposes a tolerance period from
    2027-01-01 to 2027-06-30 for some e-invoicing breaches.
  - The bill passed to a second reading on 2026-10-06. Its final adoption and publication are **not confirmed**.
  - The consolidated text for 2027-01-01 still has § 85o ods. 10 and ods. 12–14.
- **Used in:** nothing. The package reports nothing as a recipient. If the bill is enacted, check the review texts
  that mention penalties.

## LB-SK-VAT-CREDIT: credit notes for refunds and cancelled orders

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 (consolidated text in force from 2026-01-01; § 85o as amended by SK-385-2025).
- **Provision and summary** (the same texts the sibling package aFinaFakturoid quotes; this package relies on its
  check of 2026-12-08 and did not read them again):
  - § 25 ods. 1 písm. a) and b): the tax base is corrected „pri úplnom alebo čiastočnom zrušení dodávky tovaru alebo
    služby a pri úplnom alebo čiastočnom vrátení dodávky tovaru,“ and „pri znížení ceny tovaru alebo služby po vzniku
    daňovej povinnosti,“. A refund therefore corrects the invoice; the package issues a credit note
    (`type=credit_note`, A.11), never a cancellation of an issued and sent invoice.
  - § 71 ods. 2, first sentence: „Za faktúru sa považuje aj každý doklad alebo oznámenie, ktoré mení pôvodnú faktúru
    a osobitne a jednoznačne sa na ňu vzťahuje.“ The credit note is an e-invoice of its own: it names the original
    (`original_invoice_id`, UBL BillingReference), is sent through Peppol when the original was, and is issued on
    the day it is sent (LB-SK-EINV-SENDDAY).
  - § 74 ods. 3 písm. c) (LB-SK-VAT-74-3C in aFinaFakturoid): a corrective invoice names the original and „údaje,
    ktoré sa menia“. The package keeps the original's supply date as the credit note's `delivery_date` and dates it
    by its actual issue. **Unverified:** whether efaktura.sk or the tax authority expect the correction's own date
    (the refund's day) as the delivery date instead.
  - Deadline, § 73 ods. 1 písm. e): 15 days „od konca kalendárneho mesiaca, v ktorom nastala skutočnosť rozhodná pre
    vykonanie opravy základu dane podľa § 25 ods. 1.“ From 2027-01-01 to 2030-06-30 § 85o ods. 6 písm. c) governs
    corrections of the mandatory e-invoices — **unverified** for its exact text (reported as running from the end
    of the month of the corrective event).
- **Effect in the package:** the credit note is issued when the refund arrives, so no deadline is stamped on it in
  K44; a refund held on a review (`REFUND_MIXED_RATES`, `REFUND_EXCEEDS_INVOICE`, `REFUND_CURRENCY_MISMATCH`) is
  for a person to credit within that period. The automatic storno of a cancelled order's invoice (`orders.cancel_mode =
  auto`) is an owner decision (2026-12-19) within what efaktura.sk allows (A.10: unpaid and not sent through Peppol), not a
  rule derived from the provisions above; **unverified** with an accountant. An invoice whose buyer may have it (sent, refused
  for the buyer, the alternative way) is never cancelled automatically. The unpaid invoice Peppol delivered (`SENT`) is
  credited in full instead (owner decision 2026-12-19): a new document that names the original, with the original's supply
  date and its own issue date, issued as soon as the cancellation is processed, so well within the 15 days of § 73 ods. 1
  písm. e); no deadline is stamped. A cancellation held on the review `CANCEL_SENT_INVOICE` is for a person to correct
  within that period; with the reason `cancelled_before_update` the order may be older and the period over already. **Unverified** with an accountant: that the cancellation of the order is the decisive fact of § 25
  ods. 1 also when nothing was supplied, and the supply date of such a credit note.
- **Version relied on:** consolidated texts from 2026-01-01 and 2027-01-01.
- **Checked:** 2026-12-08, by aFinaFakturoid's entries LB-SK-VAT-25-1, LB-SK-VAT-71-2, LB-SK-VAT-73-1E,
  LB-SK-VAT-74-3C and LB-SK-VAT-85O-6C; the quotes are from the version in force from 2026-01-01 and were not read
  again for this package.
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf;
  https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html#paragraf-85o
- **Used in:** `Refunds\CreditNoteIssuer` (one credit note per refund, `delivery_date`, issue date),
  `Refunds\SentInvoiceCredits` (the full credit note of a cancelled order's sent invoice),
  `DocumentRecorder::recordCreditNote()` (no deadline), the reviews `REFUND_*` and `CANCEL_SENT_INVOICE`
  (`lang/en/global.php`).

## Owner questions

1. Bill NRSR-1454: was it adopted and published? If so, under which number, and does it change § 85o ods. 10 or the
   penalties from 2027-01-01 (LB-SK-EINV-1454)?
2. `deadlines.issue_days` follows § 85o ods. 6 (15 days) until 2030-06-30. Should the package already plan the
   ten days of § 73 from 2030-07-01 (LB-SK-EINV-ISSUE)?
3. Does another channel stay open after 2030-06-30, or should `peppol.alternative_until` move
   (LB-SK-EINV-CONSENT)? The package closes it then, pending confirmation.
4. Credit notes (LB-SK-VAT-CREDIT): the exact text of § 85o ods. 6 písm. c) for corrections from 2027-01-01, and
   whether the credit note's `delivery_date` should be the original's supply date (as now) or the day of the refund or cancellation.
