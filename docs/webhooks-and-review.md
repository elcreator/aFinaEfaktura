# Webhooks, statuses and the review queue
## Webhooks and statuses

What happens to a sent invoice reaches aFina two ways, and either is enough:

- **Webhooks.** `php artisan efaktura:webhooks:install {connection} [--url=https://shop.example]` creates the
  connection's endpoint at efaktura.sk (https only, the sandbox's marked as a test endpoint). efaktura.sk shows the
  signing secret once, in its answer: the package stores it with the connection at once and never prints it. Endpoints
  of the same URL whose secret the site does not hold are removed. OAuth connections need the scope
  `settings:update`, so connect again after updating. `efaktura:webhooks:rotate {connection}` replaces the secret by
  replacing the endpoint, in phases stored with the connection (`creating`, `created_next`, `promoted`, `old_deleted`,
  `done`): both secrets are accepted until the rotation is done. A rotation that stopped goes on from its phase when
  run again, or on install, and never creates a second new endpoint. Install replaces an endpoint for another URL the
  same way. The secret and the endpoint it belongs to are stored in one write. Install, rotation and cleanup of a
  connection run one at a time (a lease of 10 minutes, taken over once expired); a second run is refused with "webhook
  change in progress" and changes nothing. Install also removes other endpoints of its URL; one it cannot remove yet
  is reported and retried by the next install, rotation or poll (hourly).
  Deliveries come to aFina's route `afina/webhooks/{publicId}` (listed for the edge bypass). The package checks the
  HMAC-SHA256 signature over `t.body` against the current and the next secret, its age (`webhooks.max_age_hours`, 72,
  because efaktura.sk may not sign a retry again; `webhooks.future_seconds`), and in the body the organisation
  (`data.orgId`) and the environment (`data.mode`: `test`, anything else live). A refused delivery fires
  `aFinaEfaktura.WebhookRejected` with the reason and the request's IP, never the body or the secret.
- **Polling.** Every sent invoice is read by its age: every `poll.minutes` for 2 hours, then hourly up to 48 hours,
  then daily. After 14 days without `SENT` or `ERROR` a review (`PEPPOL_STATUS_UNKNOWN`) is opened and the invoice is
  read no more. `efaktura:poll` runs every minute from the CMS scheduler and queues the job `efaktura.poll` only when
  something is due; `--now` polls at once. From `poll.events_from` (2027-01-01, see [legal basis](legal-basis.md))
  the Peppol event list also backs up the tax authority's report webhooks. It is read every `poll.events_minutes` while
  an invoice waits for its report, else daily; a send or a `SENT` brings a later read forward. The first read looks a
  day back from its first attempt, and keeps that start through failures. Its cursor is the last event read (time,
  id): a truncated page goes on from there, a complete one starts 15 minutes back. A page of more than 1,000 events within one second can be paged only
  with `poll.events_continuation` (the query parameter that pages after an event id, if efaktura.sk offers one);
  without it the review `PEPPOL_EVENTS_STUCK` is opened once and the cursor stays. After an upgrade, the poll also
  finds invoices sent before the watch existed: the package's create intents whose K44 submission is still pending.
  They are watched from the time K44 recorded that pending state, which is the send, never the invoice's creation.
  Without that time they are watched from the discovery, with a fresh 14 days.

The job `efaktura.inbound` brings what came in into the K44 document, under the invoice's lock and in the order of
efaktura.sk's own times, so late, repeated or reordered events change nothing twice:

- `SENT` → `submission: accepted` with the archived UBL as the original (also after the original job gave up);
  `ERROR` → `submission: failed` and `PEPPOL_SEND_FAILED`, or a buyer outside Peppol;
- `peppol.document.delivered` → `delivery: delivered` with the Peppol message and transaction ids. Only a webhook
  tells this, and only with the access point's message id; a delivery under another message id than the one kept
  opens `DOCUMENT_CHANGED_AFTER_ISSUE`. A failed delivery → `delivery: failed` and `PEPPOL_DELIVERY_FAILED`;
- the report to the tax authority → `reporting: pending | reported | rejected | failed`; a rejection opens
  `REPORT_REJECTED`;
- the delivery evidence (`evidence.fetch`) is kept with the document after `SENT` and after the delivery ended, as
  K44 holds them once the facts were applied (a stale or conflicting delivery ends nothing); a
  missing one is read again with backoff (5 minutes doubling, at most 6 hours) for `evidence.max_wait_hours` (24),
  then recorded as given up.

The facts applied, the K44 changes and the reviews they open commit together: a review that cannot be stored leaves
the facts to the job's retry. A fact older than the state K44 holds in its dimension (a failure reported before a
delivery already recorded) changes nothing, opens no review and adds no recipient check; it is kept as `stale`. A
failed delivery and the recipient check carry efaktura.sk's time, not the time they were applied.

A participant event (activation failed, reception held by another provider, deactivated) sets the connection's
health (`participant_failed`, `peppol_send_only`, `peppol_inactive`) and runs the connection check again.

## Review queue

When a person has to decide (the buyer's DIČ and IČ DPH disagree, the month's calls are used up), the package opens
an item in its review queue. There is one open item per connection, problem and order; the same problem again raises
its count. An item holds only listed keys with ids, codes, counts and field names, never the buyer's data or free
text. It is closed as resolved or dismissed, with
who closed it and why. Closing an item wakes the deliveries parked on it.

With an aFina that has review sources, the open items are listed in the aFina module's Reviews tab (source
`efaktura`), counted in its daily digest and health, and closed there with the operator and a reason. Each item shows
its code, the order (for a refund also the refund), a title, the remedy and its safe details. A refund that waited
for an invoice in vain (`REFUND_NO_INVOICE`) shows the amount in minor units; issue the credit note in efaktura.sk by
hand and resolve the item. If the order is invoiced later, no credit note is issued automatically; a review
`REFUND_INVOICE_APPEARED` is raised once for that refund when the invoice is recorded in aFina, so that it is not
missed, also when the first review is closed.
`PAYMENT_LANDED_TWICE` names two payments of one invoice that stand for one payment in aFina. Compare them with the bank
statement and delete the extra one in efaktura.sk if the money came once. The item closes by itself the next time the
package reads the invoice for another reason (a payment in doubt, a refund, a cancelled order) and exactly one of the
two is listed; it makes no request of its own for that, so resolve it by hand if you do not want to wait. A pair
is reported once: closed by a person or by itself, it is not opened again.
`PEPPOL_NO_RECIPIENT` holds are never resolved or dismissed: they close only through an action, which records the
decision on the order. The Reviews tab (and an agent through aFina's MCP tools) offers the same
actions as `efaktura:hold`, with the operator and the reason:

- before the invoice is issued: `recheck` (resolves the hold when the buyer is found; otherwise it stays open),
  `send_anyway` (asks for a confirmation: efaktura.sk will likely refuse the send) and `alternative`;
- after it is issued: `alternative`, and `recheck`, which just tells whether the buyer is registered now, except for an invoice whose
  alternative decision ended unsent (see `NoRecipientActions`).

A recheck that leaves the review open records its outcome in the item's details: `recheck` (`found`,
`not_registered` or `unknown`), `recheck_at` (UTC) and `recheck_by` (the actor), shown in the Reviews tab and to an
agent and kept when the parked delivery meets the hold again. The operator's free-text reason may name the buyer, so it
is never put in the details: it is kept only in the review's audit column `recheck_reason` (secrets and e-mail
addresses masked; NULL when an agent gave none), like the reason given when an item is closed.

`alternative` records that the buyer consented to another channel ([legal basis](legal-basis.md), LB-SK-EINV-CONSENT).
It asks for a confirmation and three required fields:

| Field | Value |
|---|---|
| `channel` | `email`, `post`, `portal`, `in_person` or `other`: how you hand the invoice over |
| `basis` | `written`, `email`, `contract`, `terms`, `implied` or `other`: how the buyer consented |
| `consent_on` | the day of the consent, `YYYY-MM-DD`, not in the future |

The buyer must have consented before you press the button; the correspondence is not stored. The invoice is issued if it
is not yet, and is not sent through Peppol: handing it over is yours. A wrong value, or a decision after
`peppol.alternative_until`, is refused and nothing is recorded.

An agent passes the fields as `inputs` of `afina.review.act`, with `confirm=true`. It takes each value from the owner
and never makes one up or fills in today's date. The reason is optional for an agent (none is kept as NULL) and
required in the Reviews tab. `efaktura:hold <review> alternative --channel= --basis= --consent-on= --reason=` on the
console records the same decision.

A refund's credit note has actions of its own ([Refunds and cancelled orders](invoicing.md#refunds-and-cancelled-orders)),
which need aFina's refund permission (`afina_refund`) besides managing aFina:

| Review | Action | Fields |
|---|---|---|
| `REFUND_MIXED_RATES` | `allocate` | `lines`: `line=amount` pairs, such as `1=40.00; 3=-4.00` |
| `REFUND_MIXED_RATES` | `confirm_credit` (asks for a confirmation) | `proposal`: the code shown before the proposed lines |
| `REFUND_MIXED_RATES`, another refund confirmed on lines edited since, each with a single line alike now | `remap_lines` (asks for a confirmation; the review stays open) | `remap_code`: the code shown before the mapped lines (`remap`); empty, nothing is stored and the refusal repeats the mapping |
| `REFUND_MIXED_RATES`, an invoice of more than 7 lines | `show_lines` (no refund permission; changes nothing else) | `from`: the first line the details show |
| `REFUND_MIXED_RATES`, more than 20 credit notes made in efaktura.sk | `show_credits` (no refund permission; changes nothing else) | `first_credit`: the first of them `invoice_ids` shows |
| `CREDIT_NOTE_BLOCKED`, `CANCEL_SENT_INVOICE` (`blocked`) | `adopt` (asks for a confirmation; for people only; reads the credit note from efaktura.sk, stores it with its document and settles it as `record_external` does; nothing is sent) | `credit_note`: the id of the credit note in efaktura.sk, not its number |
| `CREDIT_NOTE_BLOCKED`, `CANCEL_SENT_INVOICE` (`blocked`) | `record_external` (asks for a confirmation; settles the correction by the refund the details name, `refund_id` and `refunded_on`, when they do) | `evidence`: the credit note's number; `issued_on`: `YYYY-MM-DD` |
| `CREDIT_NOTE_BLOCKED`, `CANCEL_SENT_INVOICE` (`blocked`) | `check_again` | none |

A `CREDIT_NOTE_BLOCKED` is about one refund (subject `order:<source>:<order>:refund:<ref>`, shortened with a hash over 128
bytes); its details name the order (`order_id`; `order_hash`, the SHA-256 of the order's subject). `efaktura:poll` moves
one raised on the whole order by an earlier version to the refund it names, with its id, and raises one for each other
refund still awaited ([details](invoicing.md#refunds-and-cancelled-orders)). A shared review whose refund already has one
of its own is closed with the action `superseded`.

The details of a refund being allocated show `line_<n>` for each line of the invoice (up to what aFina shows of the
details; `lines_more` counts the rest, and `show_lines` shows them from another line, kept as `lines_from`), `invoice_ids` (the invoice's credit notes the package did not issue, 20 at a time: `credits_more`
counts the rest, and `show_credits` shows them from another one, kept as `credits_from`; a confirmation counts all of
them as seen), `remap` (the mapping of another refund's lines after an edit of the invoice, under its code, or why
none is offered; shown instead of a proposal, which cannot be confirmed before it), and `proposal` (the code, then each credit note line) with `proposal_vat` (tax
base and VAT per rate) while one waits for its confirmation. These are the goods' own
descriptions, never the buyer's. A blocked credit note is never resolved or dismissed: it closes through
`adopt`, `record_external`, or `check_again` once its correction has an outcome in aFina. An agent passes the fields as `inputs`
and takes each value from the owner.
