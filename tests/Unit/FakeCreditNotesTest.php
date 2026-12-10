<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * EF08: the fake's credit notes (A.11, switch `credit_note_sign`) and the storno `PATCH invoices/{id}/status` (A.10).
 */

use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;

beforeEach(function () {
    $this->fake = FakeEfaktura::seeded();
    $this->post = fn (array $body) => efakturaFake($this->fake, 'POST', 'invoices', $body, ['Idempotency-Key' => 'k-' . md5(json_encode($body))]);
    $this->invoice = ($this->post)(efakturaInvoiceBody())->data()['data'];
    $this->credit = fn (array $o = []) => efakturaInvoiceBody($o + ['type' => 'credit_note', 'original_invoice_id' => $this->invoice['id'],
        'items' => [['description' => 'Refund', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '10.00', 'vat_rate' => '23']]]);
    $this->cancel = fn (string $id, array $body = ['status' => 'cancelled']) => efakturaFake($this->fake, 'PATCH', "invoices/{$id}/status", $body);
});

it('issues a credit note of an issued invoice and keeps its original', function () {
    $credit = ($this->post)(($this->credit)());

    expect($credit->status)->toBe(201)
        ->and($credit->data()['data'])->toMatchArray(['type' => 'credit_note', 'original_invoice_id' => $this->invoice['id'], 'status' => 'issued', 'total' => 12.3]);
});

it('refuses a credit note without an original, of an unknown one or of a cancelled one', function () {
    $body = ($this->credit)();
    unset($body['original_invoice_id']);
    $missing = ($this->post)($body);
    $unknown = ($this->post)(($this->credit)(['original_invoice_id' => '5e1c0d2a-0000-4000-b000-999999999999']));
    ($this->cancel)($this->invoice['id']);
    $cancelled = ($this->post)(($this->credit)(['note' => 'after storno']));

    expect([$missing->status, $missing->data()['error']['details'][0]['field']])->toBe([400, 'original_invoice_id'])
        ->and([$unknown->status, $unknown->data()['error']['details'][0]['field']])->toBe([400, 'original_invoice_id'])
        ->and([$cancelled->status, $cancelled->data()['error']['details'][0]['field']])->toBe([400, 'original_invoice_id']);
});

it('refuses the price sign credit_note_sign does not take', function () {
    $negative = ['items' => [['description' => 'Refund', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '-10.00', 'vat_rate' => '23']]];
    $refusedNegative = ($this->post)(($this->credit)($negative));
    $this->fake->switch('credit_note_sign', 'negative');
    $acceptedNegative = ($this->post)(($this->credit)($negative));
    $refusedPositive = ($this->post)(($this->credit)(['note' => 'positive']));

    expect([$refusedNegative->status, $refusedNegative->data()['error']['details'][0]['field']])->toBe([400, 'items[0].unit_price'])
        ->and($acceptedNegative->status)->toBe(201)
        ->and($acceptedNegative->data()['data']['total'])->toBe(-12.3)
        ->and($refusedPositive->status)->toBe(400);
});

it('cancels an unpaid unsent invoice, answers a repeat unchanged and then refuses payments and sends', function () {
    $first = ($this->cancel)($this->invoice['id']);
    $again = ($this->cancel)($this->invoice['id']);
    $payment = efakturaFake($this->fake, 'POST', "invoices/{$this->invoice['id']}/payments", ['amount' => '1.00', 'payment_date' => '2026-12-08']);

    expect($first->status)->toBe(200)
        ->and($first->data()['data']['status'])->toBe('cancelled')
        ->and($again->status)->toBe(200)
        ->and($again->data()['data']['cancelled_at'])->toBe($first->data()['data']['cancelled_at'])
        ->and([$payment->status, $payment->data()['error']['code']])->toBe([422, 'INVOICE_CANCELLED'])
        ->and($this->fake->invoice($this->invoice['id'])['status'])->toBe('cancelled');
});

it('refuses the storno of a draft, a paid, a partially paid or a sent invoice and any other status', function () {
    $id = $this->invoice['id'];
    $refused = static fn ($r) => [$r->status, $r->data()['error']['code']];
    $other = ($this->cancel)($id, ['status' => 'paid']);
    $this->fake->state()->organizations[FakeEfaktura::ORG]['invoices'][$id]['status'] = 'draft';
    $draft = ($this->cancel)($id);
    $this->fake->state()->organizations[FakeEfaktura::ORG]['invoices'][$id]['status'] = 'issued';
    efakturaFake($this->fake, 'POST', "invoices/{$id}/payments", ['amount' => '1.00', 'payment_date' => '2026-12-08']);
    $partial = ($this->cancel)($id);
    efakturaFake($this->fake, 'POST', "invoices/{$id}/payments", ['amount' => '122.00', 'payment_date' => '2026-12-08']);
    $paid = ($this->cancel)($id);
    $sentId = ($this->post)(efakturaInvoiceBody(['note' => 'sent']))->data()['data']['id'];
    $this->fake->markSent($sentId);
    $sent = ($this->cancel)($sentId);

    expect([$other->status, $other->data()['error']['details'][0]['field']])->toBe([400, 'status'])
        ->and($refused($draft))->toBe([422, 'INVOICE_DRAFT'])
        ->and($refused($partial))->toBe([422, 'INVOICE_PAID'])
        ->and($refused($paid))->toBe([422, 'INVOICE_PAID'])
        ->and($refused($sent))->toBe([422, 'ALREADY_SENT']);
});
