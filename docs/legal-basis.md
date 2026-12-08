# Legal basis

Rules and constants this package takes from law, so that a change in the law can be traced to every place that
depends on it: grep the entry ID. An entry marked **unverified** has not been checked against the official text; its
paragraph is not given rather than guessed, and it is listed under the owner questions.

Constants that are the package's own policy (the status read schedule, the 14 days after which a send's state is
read no more, the 30 days a report is awaited, the evidence retry window, `deadlines.alert_days_before`) are not law
and are not listed here.

## Sources

- **SK-385-2025:** zákon č. 385/2025 Z. z. „ktorým sa mení a dopĺňa zákon č. 222/2004 Z. z. o dani z pridanej
  hodnoty v znení neskorších predpisov a ktorým sa menia a dopĺňajú niektoré zákony“. The title was read on Slov-Lex
  on 2026-12-08: https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2025/385/. Its provisions and effective dates
  were not read there; that the amendment brings e-invoicing comes from secondary sources (tax advisers' alerts).
- **SK-222-2004:** zákon č. 222/2004 Z. z. o dani z pridanej hodnoty (the VAT act), Slov-Lex:
  https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2004/222/ (link by the same pattern, not opened).
- **EU-2025-516:** Council Directive (EU) 2025/516 (VAT in the digital age), EUR-Lex:
  https://eur-lex.europa.eu/eli/dir/2025/516/oj (the fetch returned an empty page; not read).

## LB-SK-EINV-START: mandatory e-invoicing and reporting from 2027-01-01 (unverified)

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025 (the amending act's number and title are verified; its link to
  e-invoicing comes from secondary sources). It is said to transpose EU-2025-516.
- **Provision:** unverified (the § and odsek of the amended VAT act are not checked).
- **Summary:** from 1 January 2027 a domestic VAT payer issues invoices for domestic B2B supplies as structured
  electronic invoices, and their data are reported to the Finančná správa. This is a precise summary from secondary
  sources, with no quote from the original yet.
- **Version relied on:** SK-385-2025 as published in December 2025, effective 2027-01-01 (the date is unverified). A
  2026 draft amendment is reported to defer parts of the reporting and to propose a penalty-free grace period from
  2027-01-01; whether it was adopted is not checked.
- **Checked:** 2026-12-08.
- **Used in:**
  - `poll.events_from` (config `aFinaEfaktura.php`, default `2027-01-01`);
  - `Inbound\Poller` (the event-list backup starts on that date).
  efaktura.sk's own docs (A.17) also date the `fs_report.*` events from then.

## LB-SK-EINV-REPORT: the invoice report to the Finančná správa (unverified)

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:** unverified.
- **Summary:** the data of an issued e-invoice are reported to the Finančná správa, and the report can be accepted or
  rejected. efaktura.sk files the report as the seller's provider and tells its state by webhook (A.45) and in its
  event list (A.17). The package records that state and files nothing itself.
- **Version relied on:** as LB-SK-EINV-START.
- **Checked:** 2026-12-08.
- **Used in:**
  - the K44 dimension `reporting` (`pending`, `reported`, `rejected`, `failed`), set by
    `Inbound\WebhookEvents::REPORTS` and `Inbound\InboundJob`;
  - the review `REPORT_REJECTED` (`Exceptions\ReviewRequired`, `lang/en/global.php`);
  - `Inbound\Poller` (report events from the event list).

## LB-SK-EINV-DEADLINE: the report deadline and the provider's role (unverified)

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004 as amended by SK-385-2025.
- **Provision:** § 85o ods. 9, as cited by the package spec. Unverified against the text.
- **Summary (from the spec):** handing the invoice to a delivery provider fulfils the seller's reporting duty, so a
  fixed `report_by = issue + 5 days` does not apply to every seller. The package applies no legal report deadline of
  its own. Whether the law sets one for the buyer's receipt is not checked.
- **Version relied on:** as LB-SK-EINV-START.
- **Checked:** 2026-12-08, against the spec only.
- **Used in:**
  - `deadlines.report_days` (config, `null` on purpose);
  - the review texts of `REPORT_REJECTED` and `PEPPOL_STATUS_UNKNOWN`, which name no deadline.

## LB-SK-EINV-SENDDAY: issue date equals the send day from 2027 (unverified)

- **Jurisdiction:** Slovakia.
- **Act:** unverified. efaktura.sk enforces the rule (A.26: from 2027 the issue date must be the send day, Bratislava
  time). Whether it is a legal rule or the provider's own is not checked.
- **Provision:** unverified.
- **Checked:** 2026-12-08, against the provider notes only.
- **Used in:**
  - `send.cutoff_local` (config);
  - the review `SEND_DAY_MISSED` and `remedy_peppol_no_credit` (`lang/en/global.php`).

## LB-SK-VAT-ISSUE: the invoice issue deadline (unverified)

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004.
- **Provision:** unverified.
- **Summary:** an invoice is issued within 15 days of the supply or the payment (the package's `deadlines.issue_days`,
  15).
- **Checked:** not yet (earlier constant, listed because its config file changed in EF06).
- **Used in:** `deadlines.issue_days` (config).

## LB-SK-VAT-RATES: VAT rates (unverified)

- **Jurisdiction:** Slovakia.
- **Act:** SK-222-2004, as amended.
- **Provision:** unverified.
- **Summary:** the rates 23 %, 19 % and 5 %, and 0 % for exempt or reverse-charge lines, as efaktura.sk accepts them.
- **Checked:** not yet (earlier constant, listed because its config file changed in EF06).
- **Used in:** `tax.allowed_rates` (config).

## Owner questions

1. Which § and odsek of zákon č. 222/2004 Z. z., as amended by zákon č. 385/2025 Z. z., set the e-invoicing
   obligation, its effective date and the report to the Finančná správa (LB-SK-EINV-START, LB-SK-EINV-REPORT)? A short
   quote in Slovak for each would complete the entries.
2. Was the 2026 draft adopted (deferred reporting of purchase invoices, a penalty-free period from 2027-01-01), and
   does it move the 2027-01-01 date the package uses?
3. Is § 85o ods. 9 the right citation for "a delivery provider fulfils the reporting duty", and does the law set a
   report or receipt deadline a review should name (LB-SK-EINV-DEADLINE)?
4. Is "issue date = send day" from 2027 a legal rule or efaktura.sk's own (LB-SK-EINV-SENDDAY)?
5. The § for the 15-day issue deadline and for the VAT rates, with their effective versions (LB-SK-VAT-ISSUE,
   LB-SK-VAT-RATES).
