<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * EF08: efaktura.sk's webhooks and the poller about a credit note's Peppol send leave the order's invoice alone
 * (watching credit notes is EF08b).
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaInbound($this->fake);
    efakturaInstallWebhook($this->s);
    $this->settle = function (int $seconds = 0): void {
        efakturaTravel($this->fake, $seconds);
        $this->fake->tick();
        efakturaPump($this->fake, $this->s);
        efakturaWork($this->s);
    };
});

it('keeps the invoice reference and document unchanged while the credit note is sent and delivered', function () {
    $this->s['orders']->put(efakturaOrder());
    $deliver = fn () => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $deliver();
    ($this->settle)(120);
    efakturaRunOriginalJob($this->s);
    $deliver();
    ($this->settle)(3600); // the invoice's own delivery and report arrive first
    $refs = fn () => $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001');
    $before = $refs();
    $invoiceDocument = $this->s['queries']->find($before['document_id']);

    $refund = $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded());
    ($this->settle)(120);
    ($this->settle)(3600);
    $after = $refs();
    $credit = $this->s['queries']->find($refund->receipt['document_id']);
    $invoiceAfter = $this->s['queries']->find($before['document_id']);

    expect($refund->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($refund->receipt['sent'])->toBe('queued')
        ->and($after)->toBe($before)
        ->and(DB::table('efaktura_reviews')->pluck('code')->all())->toBe([])
        ->and([$invoiceAfter->status(DocumentStatus::SUBMISSION), $invoiceAfter->status(DocumentStatus::DELIVERY), $invoiceAfter->status(DocumentStatus::REPORTING)])
        ->toBe([$invoiceDocument->status(DocumentStatus::SUBMISSION), $invoiceDocument->status(DocumentStatus::DELIVERY), $invoiceDocument->status(DocumentStatus::REPORTING)])
        ->and($credit->status(DocumentStatus::SUBMISSION))->not->toBeNull();
});
