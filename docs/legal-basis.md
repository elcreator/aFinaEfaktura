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

- **SK-222-2004:** zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, consolidated text in force from 2027-01-01 (to
  2028-06-30, amended by SK-385-2025 and SK-335-2026), Slov-Lex:
  https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html. Slov-Lex calls this page informative; the
  binding text is the PDF of the collection. § 85o and § 85q are the same in the text from 2028-07-01; from 2030-07-01
  only ods. 16 and 23 join § 85o.
- **SK-385-2025:** zákon č. 385/2025 Z. z., „ktorým sa mení a dopĺňa zákon č. 222/2004 Z. z. o dani z pridanej
  hodnoty v znení neskorších predpisov a ktorým sa menia a dopĺňajú niektoré zákony“, as published, Slov-Lex:
  https://static.slov-lex.sk/static/SK/ZZ/2025/385/vyhlasene_znenie.print.html
- **SK-335-2026:** zákon č. 335/2026 Z. z. z 8. decembra 2026, „ktorým sa mení a dopĺňa zákon č. 222/2004 Z. z. o dani
  z pridanej hodnoty v znení neskorších predpisov a ktorým sa menia a dopĺňajú niektoré zákony“, published on
  2026-12-19, Slov-Lex: https://static.slov-lex.sk/static/SK/ZZ/2026/335/vyhlasene_znenie.print.html. Its čl. I body
  93–102 and 104 change § 85o and add § 85q from 2027-01-01
- **FS-FAQ-EFAKT:** Finančná správa, eFaktúra FAQ (Informácia, 2026-11-20):
  https://www.financnasprava.sk/_img/pfsedit/Dokumenty_PFS/Zverejnovanie_dok/Aktualne/DPH/2026/2026.11.20_009_DPH_2026_IM_FAQ_eFakt.pdf
- **FS-FAQ-9-2025:** Finančná správa, FAQ 9/DPH/2025/IM on e-invoicing, file dated 2026-11-04 (the example numbers
  below are from it):
  https://www.financnasprava.sk/_img/pfsedit/Dokumenty_PFS/Zverejnovanie_dok/Aktualne/DPH/2026/2026.11.04_009_DPH_IM_FaQ__eFakt.pdf
- **NRSR-1454:** a government bill, parliamentary print 1454 (delivered 2026-08-27), NR SR:
  https://www.nrsr.sk/web/Page.aspx?CPT=1454&CisObdobia=9&ZakZborID=13&sid=zakony%2Fzakon. See LB-SK-EINV-1454
- **EU-2025-516:** Council Directive (EU) 2025/516 (VAT in the digital age), EUR-Lex:
  https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=OJ%3AL_202500516

All entries were checked on 2026-12-08 against these sources unless they name another date. That research was done by the
owner's legal check (Codex), and its quotes are taken from it. What names 2026-12-19 was read on that day in the text at
the address given; footnote marks are left out of the quotes.

The guidance (FS-FAQ-EFAKT, FS-FAQ-9-2025) is older than SK-335-2026 and was not read again: where it names § 85o ods. 10
or higher, it uses the numbers before that act.

## LB-SK-EINV-START: mandatory e-invoicing from 2027-01-01

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025 and SK-335-2026.
- **Provision:**
  - § 85o ods. 1: the transitional regime from 2027-01-01 to 2030-06-30;
  - § 85o ods. 2–3: who must issue the e-invoice, and to whom;
  - § 85o ods. 4–5: what an e-invoice is, and what an amending document is;
  - § 71 ods. 5: the delivery service (doručovacia služba).
- **Quote:**
  - § 85o ods. 1: „V období od 1. januára 2027 do 30. júna 2030 sa postupuje podľa § 71 až 76 v znení účinnom do 30. júna
    2030, ak odseky 2 až 8 a 14 alebo odsek 25 neustanovujú inak.“;
  - § 85o ods. 2: „je povinný vyhotoviť elektronickú faktúru podľa odseku 4“;
  - § 85o ods. 4: „vyhotovené, zaslané a prijaté … v dátovej štruktúre v súlade s technickou normou“.
- **Summary:**
  - A VAT payer (§ 4, 4b, 4c) with a domestic supply to a person under ods. 3 issues a structured e-invoice. Ods. 3
    covers a taxable person present in Slovakia and some non-taxable legal persons.
  - § 71 ods. 5: such issuers must be able to send and receive through a delivery service, and such recipients must
    be able to receive through one, except a non-payer for invoices on property it lets (LB-SK-EINV-DUTY).
  - Issuing needs no consent from the recipient. Sending other than through a delivery service needs the recipient's
    consent (§ 85o ods. 2).
  - A PDF alone is not an e-invoice.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Checked:** 2026-12-19, read at https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html#paragraf-85o.
- **Used in:**
  - `poll.events_from` (config `aFinaEfaktura.php`, default `2027-01-01`);
  - `Inbound\Poller`: the event-list backup starts on that date. efaktura.sk's own docs (A.17) also date the
    `fs_report.*` events from then.

## LB-SK-EINV-DUTY: for which orders the e-invoice is mandatory

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025 and SK-335-2026, read on 2026-12-19 in the consolidated text from 2027-01-01.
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
  - **Not a rule of law:** `buyers.assume_delivery_slovakia` (off by default) takes an order without a delivery country for
    one delivered in Slovakia. The law knows no such presumption. The seller who switches it on states that this is so for
    the shop's orders and answers for it, also for an invoice made out wrongly because the goods went abroad.
- **What the order does not say, so the package cannot see it:**
  - the day of supply. The package takes the day it is asked, in Bratislava. An order invoiced in December 2026 and supplied in
    January 2027 is treated as before the duty: **unverified** whether a payment taken in 2026 for a supply in 2027 needs the
    e-invoice;
  - whether the seller also made out a simplified invoice (§ 74 ods. 3 písm. a): a price of at most 100 EUR with VAT;
    písm. b): e-kasa, at most 400 EUR). Small orders are treated as covered;
  - the recipients that must not get an e-invoice (§ 85o ods. 2, last sentence: intelligence services, defence, classified
    matters), and a landlord who is no payer and buys for a property let out of its private assets (§ 85o ods. 3 písm. a)
    with § 71 ods. 5: „zdaniteľnú osobu, ktorá nie je platiteľom, ak ide o faktúru o dodaní tovaru alebo služby, ktorú má
    prijať vo vzťahu k poskytovaniu nájmu nehnuteľnosti“): the operator gives such an order to another service;
  - goods or services a manager of a block of flats procures for the owners of its flats (§ 85o ods. 25: „Ustanovenie §
    72 ods. 1 písm. a) sa neuplatní“): no invoice duty towards the owners for these;
  - whether an IČO is Slovak or Czech: both have 8 digits. At a Czech address it is taken for a Czech one.
- **Unverified:** § 65 ods. 1 (travel services) and the texts of §§ 28 to 42 and 47 were not read; the package relies on the
  operator's mapping to say that a supply is exempt. Exemptions outside §§ 28 to 43 and 47 (such as § 48) do not end
  the duty: do not map them as `exempt` without your accountant.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Checked:** 2026-12-19, read at https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html.
- **Used in:** `Peppol\Eligibility::DUTY_FROM` and its reasons, the setting `buyers.assume_delivery_slovakia`, `Issuer\EfakturaIssuer::accepts()`, the mapping key
  `delivery:<ISO>` (`Mappings\MappingDomains`, `Tax\TaxResolver`).

## LB-SK-EINV-REPORT: reporting the invoice data to the Finančná správa

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025 and SK-335-2026.
- **Provision** (the numbers from 2027-01-01; SK-335-2026 čl. I bod 97 dropped the old ods. 10 and moved ods. 11–24
  up by one):
  - § 85o ods. 9: the supplier's report;
  - § 85o ods. 10: reporting through the delivery service (was ods. 11);
  - § 85o ods. 11–12: fines (was ods. 12–13);
  - § 85o ods. 13: how a fine is set, and when there is none (was ods. 14).
- **Quote:**
  - § 85o ods. 9: „Ak je platiteľ podľa odseku 2 povinný vyhotoviť elektronickú faktúru, ktorú zasiela príjemcovi
    plnenia doručovacou službou, je v čase jej vyhotovenia alebo najneskôr do piatich dní odo dňa vyhotovenia
    elektronickej faktúry alebo odo dňa uplynutia lehoty na vyhotovenie elektronickej faktúry, ak elektronickú faktúru
    vyhotovuje odberateľ v mene a na účet platiteľa podľa odseku 2, povinný oznámiť“ the data of písm. a) to c);
  - § 85o ods. 9 písm. c), for an amending invoice: „platiteľ, ktorý je povinný vyhotoviť elektronickú faktúru podľa
    odseku 5, oznámi z tejto elektronickej faktúry údaje v časti pred bodkočiarkou a poradové číslo pôvodnej
    elektronickej faktúry.“;
  - § 85o ods. 10: „Údaje podľa odseku 9 sa oznamujú finančnému riaditeľstvu prostredníctvom doručovacej služby; táto
    povinnosť sa považuje za splnenú odovzdaním elektronickej faktúry doručovacej službe.“;
  - § 85o ods. 11: „Daňový úrad uloží pokutu do výšky 10 000 eur platiteľovi podľa odseku 2, ktorý a) neoznámil údaje
    podľa odseku 9 alebo oznámil tieto údaje po uplynutí lehoty uvedenej v odseku 9, b) neoznámil všetky údaje, ktoré
    bol povinný oznámiť podľa odseku 9, alebo oznámil údaje, ktoré bol povinný oznámiť podľa odseku 9, nesprávne.“;
  - § 85o ods. 12: „Daňový úrad uloží pokutu do výšky 100 000 eur platiteľovi podľa odseku 2, ak sa dopustí konania
    podľa odseku 11 opakovane.“;
  - § 85o ods. 13: „pokutu podľa odsekov 11 a 12 neuloží, ak a) platiteľ podľa odseku 2 opraví nesprávne uvedené údaje,
    ktoré bol povinný oznámiť podľa odseku 9, a z povahy veci vyplýva, že tieto údaje boli uvedené nesprávne z dôvodu
    zrejmého omylu, alebo b) platiteľ podľa odseku 2 neoznámil údaje v lehote podľa odseku 9 z dôvodov preukázateľnej
    technickej poruchy na strane certifikovaného poskytovateľa doručovacej služby a údaje oznámil bezodkladne po
    odstránení tejto poruchy.“;
  - SK-335-2026 čl. I bod 97: „V § 85o sa vypúšťa odsek 10. Doterajšie odseky 11 až 24 sa označujú ako odseky 10 až
    23.“
- **Summary:**
  - **Supplier (ods. 9):** a supplier who must issue the e-invoice and sends it through a delivery service reports its
    data on issue or within five days of issue. For an invoice the customer issues in the supplier's name, the five
    days run from the end of the issue deadline. An e-invoice sent another way is not reported.
  - **Recipient:** has nothing to report from 2027-01-01 to 2030-06-30. The old ods. 10 (five days from receipt) was
    dropped before it took effect.
  - **What is reported:**
    - the VAT ids;
    - the particulars of § 74 ods. 1 písm. c)–k), m) and n), and of § 68d ods. 4;
    - for a domestic reverse charge, not the rate and the tax;
    - for an amending invoice, the same data from that invoice and the original's number.
  - **Deemed fulfilled (ods. 10):** the duty counts as met when the e-invoice is handed to the delivery service.
    This concerns the report only: § 85o deems no delivery to the buyer on that handover.
  - **No fine (ods. 13):** an obvious mistake corrected, or a proven technical failure of the provider followed by
    prompt reporting. For 2027-01-01 to 2027-06-30 see LB-SK-EINV-1454.
  - **From 2030-07-01** (the consolidated text from that day, § 80a) both the supplier (ods. 1 and 6) and a recipient
    who is a payer (ods. 2 and 7: „najneskôr do piatich dní odo dňa prijatia elektronickej faktúry“) report domestic
    supplies, also without a delivery service (ods. 8). Nothing in the package covers that yet.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01; § 80a from the one of 2030-07-01.
- **Checked:** 2026-12-19, read at https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html#paragraf-85o,
  https://static.slov-lex.sk/static/SK/ZZ/2026/335/vyhlasene_znenie.print.html and
  https://static.slov-lex.sk/static/SK/ZZ/2004/222/20300701.print.html.
- **Used in:**
  - the K44 dimension `reporting` (`pending`, `reported`, `rejected`, `failed`), set by
    `Inbound\WebhookEvents::REPORTS` and `Inbound\InboundJob`: efaktura.sk as the delivery service files the report
    and tells its state (A.45, A.17), and the package files nothing itself;
  - the review `REPORT_REJECTED` (`Exceptions\ReviewRequired`, `lang/en/global.php`);
  - `Deadlines\DeadlineWatcher` and `Documents\DocumentRecorder`: `report_by` only for an invoice sent through Peppol,
    void for one without Peppol or on the alternative path (`DeadlineWatcher::reportable()`). A row is met on
    `reported` and closed on `rejected` (no second review); see LB-SK-EINV-DEADLINE for `REPORT_STATUS_UNKNOWN`;
  - `Inbound\Poller`, for the report events from the event list.

## LB-SK-EINV-DEADLINE: the report deadline and the delivery service

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025 and SK-335-2026.
- **Provision:** § 85o ods. 9 (five days from issue) and ods. 10 (deemed fulfilled on handover to the delivery
  service), quoted under LB-SK-EINV-REPORT.
- **Summary:**
  - A seller who sends through efaktura.sk meets the duty on handover (ods. 10). So a fixed `report_by = issue + 5
    days` is not the seller's own deadline in every case.
  - The package applies no legal report deadline. It records the report states efaktura.sk tells.
  - No report is due for a supply before 2027-01-01 (ods. 9 with ods. 2), so `deadlines.report_days` set earlier asks
    for reports that do not come.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Checked:** 2026-12-19, read at https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html#paragraf-85o.
- **Used in:**
  - `deadlines.report_days` (config, `null` on purpose). When the seller sets it, `Documents\DocumentRecorder`
    writes, for a Peppol invoice, a `report_by` row and a K44 deadline with the basis `DocumentRecorder::BASIS_REPORT`, which names the
    seller's setting, not the law;
  - `Deadlines\DeadlineWatcher`: the review `REPORT_STATUS_UNKNOWN` once such a day ended without a reported state;
  - the review texts of `REPORT_REJECTED`, `REPORT_STATUS_UNKNOWN` and `PEPPOL_STATUS_UNKNOWN`, which name no legal
    deadline.

## LB-SK-EINV-ISSUE: the issue deadline of an e-invoice

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025 and SK-335-2026.
- **Provision:**
  - § 85o ods. 6: 15 days;
  - § 85o ods. 7: summary invoices;
  - § 73 ods. 1: the general rule.
- **Quote:**
  - § 85o ods. 6: „Platiteľ podľa odseku 2 je povinný vyhotoviť elektronickú faktúru do pätnástich dní a) odo dňa dodania
    tovaru alebo služby podľa odseku 2, b) odo dňa prijatia platby pred dodaním tovaru alebo služby podľa písmena a), c)
    od konca kalendárneho mesiaca, v ktorom nastala skutočnosť rozhodná pre vykonanie opravy základu dane podľa § 25
    ods. 1.“;
  - § 73 ods. 1: „Faktúra podľa § 72 musí byť vyhotovená do 15 dní“; in the text from 2030-07-01: „Faktúra podľa § 72
    musí byť vyhotovená do desiatich dní“.
- **Summary:**
  - For the covered domestic e-invoices of 2027–2030, § 85o ods. 6 applies:
    - 15 days from the supply, or from receipt of an advance;
    - for a correction of the tax base, 15 days from the end of the month in which the correcting event occurred.
  - Ods. 7 has its own rule for summary invoices.
  - SK-385-2025 čl. I body 36–40 change § 73 only from **2030-07-01**: ten days, and for a correction of the tax base ten
    days from the event itself, no more from the end of its month. Nothing changes in 2027.
  - No fine for a late e-invoice until 2027-06-30 (§ 85q ods. 2, LB-SK-EINV-1454); the deadline itself stands.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01 and, for § 73, also from 2030-07-01.
- **Checked:** 2026-12-19, read at https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html and
  https://static.slov-lex.sk/static/SK/ZZ/2004/222/20300701.print.html; the body of SK-385-2025 on 2026-12-08.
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
  - Checked on 2026-12-08 (owner's legal check); ods. 6 and 8 read again on 2026-12-19, the guidance not.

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
- **Act:** SK-222-2004 as amended by SK-385-2025 and SK-335-2026.
- **Provision:**
  - § 85o ods. 2: issuing needs no consent, sending other than through a delivery service needs it;
  - § 85o ods. 1: the transitional regime from 2027-01-01 to 2030-06-30;
  - § 71 ods. 4 in the text from 2030-07-01: the same consent after the regime.
- **Quote:**
  - § 85o ods. 2, second and third sentences: „Vyhotovenie elektronickej faktúry nepodlieha súhlasu príjemcu plnenia.
    Zaslanie elektronickej faktúry iným spôsobom než doručovacou službou podlieha súhlasu príjemcu plnenia.“;
  - § 71 ods. 4 from 2030-07-01, last sentence: „Zaslanie elektronickej faktúry iným spôsobom než doručovacou službou
    podlieha súhlasu príjemcu plnenia.“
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
  - Such an invoice is not reported to the Finančná správa (§ 85o ods. 9, LB-SK-EINV-REPORT).
  - The text in force from 2030-07-01, as published on 2026-12-19, keeps the path open after 2030-06-30 (§ 71 ods. 4), but the seller then reports the invoice
    itself (§ 80a ods. 1 and 8). The package refuses the path from 2030-07-01 (owner question 3).
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01 and, for § 71 ods. 4 and § 80a, from 2030-07-01.
- **Checked:** 2026-12-19, read at https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html#paragraf-85o and
  https://static.slov-lex.sk/static/SK/ZZ/2004/222/20300701.print.html#paragraf-71; the guidance on 2026-12-08.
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

## LB-SK-EINV-1454: relief from fines in the first half of 2027

The entry keeps its id from the time it was bill NRSR-1454.

- **Jurisdiction:** Slovakia.
- **Act:** SK-335-2026, čl. I bod 104 (§ 85q, in force from 2027-01-01 by čl. V), adopted on 2026-12-08 and published
  on 2026-12-19.
- **Quote:**
  - § 85q ods. 2: „Ak platiteľ podľa § 85o ods. 2 v období od 1. januára 2027 do 30. júna 2027 nevyhotoví elektronickú
    faktúru podľa § 85o ods. 4 v lehote podľa § 85o ods. 6, daňový úrad mu pokutu podľa osobitného predpisu neuloží.“
    Its footnote 41e names „§ 155 ods. 1 písm. e) zákona č. 563/2009 Z. z.“;
  - § 85q ods. 3: „Ak u platiteľa podľa § 85o ods. 2 v období od 1. januára 2027 do 30. júna 2027 nastanú dôvody na
    uloženie pokuty podľa § 85o ods. 11 alebo ods. 12 v znení účinnom od 1. januára 2027, daňový úrad mu pokutu podľa
    § 85o ods. 11 alebo ods. 12 v znení účinnom od 1. januára 2027 neuloží.“;
  - § 85q ods. 5, on being able to send and receive (§ 71 ods. 5): „daňový úrad pokutu neuloží, ak táto osoba preukáže,
    že pred 1. januárom 2027 vykonala úkon smerujúci k uzavretiu zmluvy o poskytovaní doručovacej služby s
    certifikovaným poskytovateľom doručovacej služby a povinnosť podľa § 71 ods. 5 prvej vety alebo druhej vety splní
    najneskôr do 28. februára 2027.“
- **Summary:**
  - From 2027-01-01 to 2027-06-30 there is no fine for an e-invoice issued late or not at all (ods. 2), nor for a
    missing, late or wrong report (ods. 3).
  - Only the fines are lifted. The duties and their deadlines (§ 85o ods. 2, 6 and 9) hold from 2027-01-01, so the
    package relaxes nothing in that time.
  - The same act dropped the recipient's report (LB-SK-EINV-REPORT).
- **Unverified:** that SK-335-2026 is the bill of print 1454. The page of NR SR could not be read on 2026-12-19, and
  Slov-Lex names only the legislative process LP/2026/282. The content is what the bill proposed.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01 and SK-335-2026 as published.
- **Checked:** 2026-12-19, read at https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html#paragraf-85q and
  https://static.slov-lex.sk/static/SK/ZZ/2026/335/vyhlasene_znenie.print.html.
- **Used in:** nothing. No review text names a fine.

## LB-SK-VAT-CREDIT: credit notes for refunds and cancelled orders

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025 and SK-335-2026.
- **Provision and summary** (the sibling package aFinaFakturoid quotes the same texts in the version from 2026-01-01;
  they read the same in the one from 2027-01-01):
  - § 25 ods. 1 písm. a) and b): the tax base is corrected „pri úplnom alebo čiastočnom zrušení dodávky tovaru alebo
    služby a pri úplnom alebo čiastočnom vrátení dodávky tovaru,“ and „pri znížení ceny tovaru alebo služby po vzniku
    daňovej povinnosti,“. A refund therefore corrects the invoice; the package issues a credit note
    (`type=credit_note`, A.11), never a cancellation of an issued and sent invoice.
  - § 71 ods. 2, first sentence: „Za faktúru sa považuje aj každý doklad alebo oznámenie, ktoré mení pôvodnú faktúru
    a osobitne a jednoznačne sa na ňu vzťahuje.“ The credit note is an e-invoice of its own: it names the original
    (`original_invoice_id`, UBL BillingReference), is sent through Peppol when the original was, and is issued on
    the day it is sent (LB-SK-EINV-SENDDAY).
  - § 85o ods. 5: an e-invoice sent through the delivery service is corrected the same way: „aj doklad alebo oznámenie,
    ktoré túto elektronickú faktúru mení, musí spĺňať rovnaké podmienky a byť zaslané doručovacou službou.“
  - § 85o ods. 22: the correction in 2027–2030 of an invoice for a supply until 2026-12-31 may follow the rules of the
    original: „na jeho vyhotovenie sa môžu uplatniť rovnaké podmienky podľa § 71 až 76 v znení účinnom do 30. júna 2030
    ako na vyhotovenie pôvodnej faktúry, ktorú mení“. The law allows this and does not
    require it; the package uses it: the credit note of an invoice not sent through Peppol is not sent through it either.
  - § 74 ods. 3 písm. c) (LB-SK-VAT-74-3C in aFinaFakturoid): a corrective invoice names the original and „údaje,
    ktoré sa menia“. The package keeps the original's supply date as the credit note's `delivery_date` and dates it
    by its actual issue. **Unverified:** whether efaktura.sk or the tax authority expect the correction's own date
    (the refund's day) as the delivery date instead.
  - Deadline, § 73 ods. 1 písm. e): 15 days „od konca kalendárneho mesiaca, v ktorom nastala skutočnosť rozhodná pre
    vykonanie opravy základu dane podľa § 25 ods. 1.“ From 2027-01-01 to 2030-06-30 § 85o ods. 6 písm. c) says the same
    for corrections of the mandatory e-invoices: „do pätnástich dní … od konca kalendárneho mesiaca, v ktorom nastala
    skutočnosť rozhodná pre vykonanie opravy základu dane podľa § 25 ods. 1.“
- **Effect in the package:** the credit note is issued when the refund arrives, so no deadline is stamped on it in
  K44; a refund held on a review (`REFUND_MIXED_RATES`, `REFUND_EXCEEDS_INVOICE`, `REFUND_CURRENCY_MISMATCH`) is
  for a person to credit within that period. A refund being allocated to an invoice's lines (`REFUND_MIXED_RATES`, ACC-13)
  shows that period's last day as the review's deadline, counted from the month of the refund (the day it is dated in
  the shop's time zone); its credit note lines keep the VAT rate and treatment of the invoice lines they correct, as the
  correction changes the tax base of that supply (§ 25 ods. 1). **Unverified** with an accountant: that the refund is
  the decisive fact when the goods came back earlier. The automatic storno of a cancelled order's invoice (`orders.cancel_mode =
  auto`) is an owner decision (2026-12-19) within what efaktura.sk allows (A.10: unpaid and not sent through Peppol), not a
  rule derived from the provisions above; **unverified** with an accountant. An invoice whose buyer may have it (sent, refused
  for the buyer, the alternative way) is never cancelled automatically. The unpaid invoice Peppol delivered (`SENT`) is
  credited in full instead (owner decision 2026-12-19): a new document that names the original, with the original's supply
  date and its own issue date, issued as soon as the cancellation is processed, so well within the 15 days of § 73 ods. 1
  písm. e) and § 85o ods. 6 písm. c); no deadline is stamped. A cancellation held on the review `CANCEL_SENT_INVOICE` is for a person to correct
  within that period; with the reason `cancelled_before_update` the order may be older and the period over already. **Unverified** with an accountant: that the cancellation of the order is the decisive fact of § 25
  ods. 1 also when nothing was supplied, and the supply date of such a credit note.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01. For corrections issued in 2026, aFinaFakturoid's
  entries LB-SK-VAT-25-1, LB-SK-VAT-71-2, LB-SK-VAT-73-1E and LB-SK-VAT-74-3C (the version from 2026-01-01,
  https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf, checked there on 2026-12-08).
- **Checked:** 2026-12-19, every provision above read at
  https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html.
- **Used in:** `Refunds\CreditNoteIssuer` (one credit note per refund, `delivery_date`, issue date),
  `Refunds\SentInvoiceCredits` (the full credit note of a cancelled order's sent invoice),
  `DocumentRecorder::recordCreditNote()` (no deadline), the reviews `REFUND_*` and `CANCEL_SENT_INVOICE`
  (`lang/en/global.php`).

## Owner questions

1. Answered on 2026-12-19: SK-335-2026 dropped the recipient's report and lifts the fines of the first half of 2027
   (LB-SK-EINV-1454). Open only: that it is the bill of print 1454.
2. `deadlines.issue_days` follows § 85o ods. 6 (15 days) until 2030-06-30. Should the package already plan the
   ten days of § 73 from 2030-07-01 (LB-SK-EINV-ISSUE)?
3. The text from 2030-07-01 keeps another channel open with the recipient's consent, but then the seller reports such an
   invoice itself (LB-SK-EINV-CONSENT). Should `peppol.alternative_until` move? The package closes the path then, pending
   your decision.
4. Credit notes (LB-SK-VAT-CREDIT): whether the credit note's `delivery_date` should be the original's supply date (as now) or the day of the refund or cancellation.
