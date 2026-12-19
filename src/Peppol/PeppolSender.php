<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Exceptions\CreditExhausted;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\SendDateRefused;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Quota\QuotaBudget;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Keys;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * `peppol.send` (spec §10.3 step 7, §18.1): hands an issued invoice to Peppol once, through the Transport.
 *
 * - Before the send: the same-day rule (SendWindow; SEND_DAY_MISSED without a request) and, with `peppol.preflight`,
 *   the preflight (`send_ready` false is the review PEPPOL_PREFLIGHT_FAILED with efaktura.sk's repair codes).
 * - An answer lost after sending leaves the operation unknown; its recovery reads `peppol/status` once the send
 *   window has passed: anything but `not_sent` is the send, `not_sent` is absent.
 * - Refusals: the send day (422, A.26) is the review SEND_DAY_MISSED or ISSUE_DATE_TOO_OLD; no credit (402, A.27)
 *   raises PEPPOL_NO_CREDIT and waits while the connection is degraded; a buyer outside Peppol (A.19) marks the K44
 *   document `delivery: failed` and is the review PEPPOL_NO_RECIPIENT; an inactive Peppol account or the other
 *   network are permanent with their remedy. Nothing is cancelled, issued again or sent twice.
 * - Right before the send the order's reference gets the claim `sending`, refused while the invoice is being cancelled
 *   with its order (Refunds\InvoiceVoider), so the two never go at once. It is given back when nothing was sent and
 *   stays while the outcome is not known.
 * - Accepted: the monthly send counter, `submission: pending` and the job that confirms the send.
 */
final class PeppolSender
{
    public const SCOPE = 'efaktura.peppol.send';

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly Transport $transport,
        private readonly SendWindow $window,
        private readonly DocumentRecorder $documents,
        private readonly QuotaBudget $quota,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly OrderReferences $references,
    ) {
    }

    public static function key(Connection $connection, string $invoiceId): string
    {
        return Keys::bounded('afinaefaktura/' . $connection->id() . '/peppol.send/' . rawurlencode($invoiceId));
    }

    /**
     * @param (\Closure(): void)|null $submitted what is recorded once efaktura.sk took the send, instead of the order's
     *        invoice (a credit note keeps out of the invoice's reference and watches)
     * @return array{status: string} `queued`, `already_sent` or efaktura.sk's state found by recovery
     * @throws EfakturaException
     */
    public function send(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId, ?\Closure $submitted = null): array
    {
        // Without its issue date the same-day rule cannot be checked: nothing is sent.
        if ($invoice->issueDate === null) {
            throw ReviewRequired::invoiceDateUnknown(BuyerPayload::subjectKey($order), InvoiceExporter::orderSubject($order), $invoice->id, $invoice->label(), ['issue_date']);
        }

        $issueDate = $invoice->issueDate;
        $key = self::key($connection, $invoice->id);
        $subjectKey = BuyerPayload::subjectKey($order);
        $request = new OperationRequest(
            idempotencyKey: $key,
            class: OperationClass::FINANCIAL_WRITE,
            body: ['invoice_id' => $invoice->id],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'invoice:' . $invoice->id,
            recovery: RecoveryStrategy::QUERY,
        );

        $refused = null;
        $counted = false;
        $claims = $submitted === null; // a credit note is not what the claims are about
        $result = $this->runner->run(
            $request,
            function () use ($connection, $order, $invoice, $issueDate, $key, $subjectKey, $claims, &$refused, &$counted): array {
                // Nothing was sent: the claim is given back, also one an earlier attempt left that recovery proved absent.
                $unsent = function (EfakturaException $e) use ($connection, $order, $claims, &$refused): never {
                    if ($claims && isset($this->references->metadataFor($connection, $order->source, $order->localId)['sending'])) {
                        $this->references->update($connection, $order->source, $order->localId, ['sending' => null]);
                    }

                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                };

                if ($this->window->dayMissed($connection, $issueDate)) {
                    $unsent(new SendDateRefused(SendDateRefused::SEND_DAY_MISSED, "Invoice {$invoice->label()} was issued on {$invoice->issueDate} and can be sent through Peppol only on its issue day (from 2027)."));
                }

                if ((bool) $this->settings->get($connection, 'peppol.preflight', true)) {
                    try {
                        $check = $this->transport->preflight($connection, $invoice->id);
                    } catch (EfakturaException $e) {
                        $unsent($e); // nothing was sent to Peppol
                    }

                    if (!$check->ready) {
                        $unsent(new ReviewRequired(ReviewRequired::PEPPOL_PREFLIGHT_FAILED, "efaktura.sk's preflight says invoice {$invoice->label()} cannot be sent through Peppol yet ("
                            . (implode(', ', $check->repair) ?: 'no reason given') . '); nothing was sent.', $subjectKey, ['invoice_id' => $invoice->id, 'codes' => $check->repair], true,
                            [InvoiceExporter::orderSubject($order)]));
                    }
                }

                if ($claims) {
                    try {
                        $this->references->updateUnlessVoided($connection, $order->source, $order->localId, ['sending' => $this->clock->now()->format(DATE_ATOM)]);
                    } catch (Transient $e) {
                        $unsent($e);
                    }
                }

                try {
                    $this->transport->send($connection, $invoice->id, $key);
                } catch (PolicyRefused $e) {
                    if ($e->errorCode === 'ALREADY_SENT') {
                        return ['status' => 'already_sent'];
                    }

                    $unsent($e);
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e;
                    }

                    $unsent($e);
                } catch (EfakturaException $e) {
                    $unsent($e);
                }

                $counted = true;

                return ['status' => 'queued'];
            },
            function (OperationContext $context) use ($connection, $invoice, &$counted): Recovery {
                return $this->recover($connection, $invoice, $context, $counted);
            },
        );

        if ($result->succeeded()) {
            if ($counted) {
                $this->quota->countSend($connection);
            }

            $submitted === null ? $this->documents->submitted($connection, $order, $invoice, $documentId) : $submitted();

            return ['status' => (string) ($result->result['status'] ?? 'queued')];
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            throw $this->refusal($connection, $refused, $invoice, $documentId, $subjectKey, $order);
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is sending this invoice right now.', null, false);
        }

        throw new InDoubt('Whether efaktura.sk accepted the Peppol send is not known yet; its status is read before anything is sent again.');
    }

    private function refusal(Connection $connection, EfakturaException $error, IssuedInvoice $invoice, string $documentId, string $subjectKey, OrderSnapshot $order): EfakturaException
    {
        if ($error instanceof SendDateRefused) {
            return new ReviewRequired($error->errorCode, "Invoice {$invoice->label()} cannot be sent through Peppol any more: {$error->getMessage()} It was not cancelled or issued again; a person decides.",
                $subjectKey, ['invoice_id' => $invoice->id, 'document_id' => $documentId]);
        }

        if ($error instanceof CreditExhausted) {
            // The connection is degraded by the client already; the delivery waits until credits are bought.
            $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::PEPPOL_NO_CREDIT, $subjectKey, ['invoice_id' => $invoice->id, 'order_id' => $order->localId]);

            return $error;
        }

        if ($error instanceof PolicyRefused && $error->errorCode === 'RECEIVER_NOT_REGISTERED') {
            return $this->documents->notRegistered($connection, $documentId, $invoice, $subjectKey, [InvoiceExporter::orderSubject($order)]);
        }

        return $error;
    }

    private function recover(Connection $connection, IssuedInvoice $invoice, OperationContext $context, bool &$counted): Recovery
    {
        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $window = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        if ($sent !== null && $this->clock->now()->getTimestamp() - $sent->getTimestamp() <= $window) {
            return Recovery::inconclusive('the send may still be in flight');
        }

        try {
            $status = $this->transport->status($connection, $invoice->id);
        } catch (EfakturaException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        if ($status->dispatched()) {
            $counted = true;

            return Recovery::found(['status' => $status->state]);
        }

        return $status->state === PeppolStatus::NOT_SENT ? Recovery::absent() : Recovery::inconclusive('the send status is not known');
    }
}
