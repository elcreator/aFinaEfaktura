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
- **NRSR-1454:** a government bill, parliamentary print 1454 (delivered 2026-08-27), NR SR:
  https://www.nrsr.sk/web/Page.aspx?CPT=1454&CisObdobia=9&ZakZborID=13&sid=zakony%2Fzakon
- **EU-2025-516:** Council Directive (EU) 2025/516 (VAT in the digital age), EUR-Lex:
  https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=OJ%3AL_202500516

All entries were checked on 2026-12-08 against these sources. The research was done by the owner's legal check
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
- **unverified:** § 85o ods. 8, and the FAQ example on the issue deadline of an invoice held for a recipient outside
  the delivery service, were not checked. The package counts the 15 days of ods. 6 from the delivery date in either
  case.

## LB-SK-EINV-CONSENT: another channel needs the recipient's consent (2027-01-01 to 2030-06-30)

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:**
  - § 85o ods. 2: issuing needs no consent, sending other than through a delivery service needs it;
  - § 85o ods. 1: the transitional regime from 2027-01-01 to 2030-06-30.
- **Quote:** not given, **unverified**. The summary below is from the owner's legal check; the exact words of ods. 2
  on the consent were not checked.
- **Guidance:** FS-FAQ-EFAKT, examples 61–62: the structured invoice may go by another channel the parties agreed.
- **Summary:**
  - The e-invoice is still issued in the structured format. Only the way it reaches the recipient changes.
  - Sending it by e-mail, post or a portal needs the recipient's consent. The law names no form for it, so the
    package records the channel, the kind of evidence, the date and who recorded it.
  - Whether the same holds after 2030-06-30 is not known; the package refuses the path from 2030-07-01.
- **Version relied on:** SK-222-2004 consolidated from 2027-01-01.
- **Used in:**
  - `peppol.alternative_until` (config, `2030-06-30`);
  - `Peppol\NoRecipientActions::alternative()` and `efaktura:hold … alternative`: the consent fields
    (`--channel`, `--basis`, `--consent-on`) and the refusal after the regime ended;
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

## Owner questions

1. Bill NRSR-1454: was it adopted and published? If so, under which number, and does it change § 85o ods. 10 or the
   penalties from 2027-01-01 (LB-SK-EINV-1454)?
2. `deadlines.issue_days` follows § 85o ods. 6 (15 days) until 2030-06-30. Should the package already plan the
   ten days of § 73 from 2030-07-01 (LB-SK-EINV-ISSUE)?
3. The exact words of § 85o ods. 2 on the recipient's consent, and whether a form is required for it
   (LB-SK-EINV-CONSENT).
4. Does § 85o ods. 8, or an FAQ example, set another issue deadline for an invoice held because the recipient is
   outside the delivery service (LB-SK-EINV-ISSUE)?
5. Does another channel stay open after 2030-06-30, or should `peppol.alternative_until` move
   (LB-SK-EINV-CONSENT)?
