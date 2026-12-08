<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The fake's invoice totals and the EF04 switches for behaviour efaktura.sk does not publish (docs/efaktura-api-notes.md),
 * each in both positions, plus the Peppol participants over its HTTP mode.
 */

use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeHttpServer;

/** An invoice body with these items and header fields. */
function efakturaItemsBody(array $items, array $header = []): array
{
    return efakturaInvoiceBody(['items' => $items] + $header);
}

beforeEach(function () {
    $this->fake = FakeEfaktura::seeded();
    $this->post = fn (array $body, bool $dryRun = false) => efakturaFake($this->fake, 'POST', 'invoices' . ($dryRun ? '?dry_run=true' : ''), $body,
        ['Idempotency-Key' => 'k-' . md5(json_encode($body))]);
    $this->item = static fn (string $price, string $rate = '23', array $o = []) => ['description' => 'x', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => $price, 'vat_rate' => $rate] + $o;
});

it('totals exactly in cents, per item by default and per rate with vat_rounding document', function () {
    $body = efakturaItemsBody([($this->item)('0.10'), ($this->item)('0.10')]);
    $line = ($this->post)($body)->data()['data'];
    $this->fake->switch('vat_rounding', 'document');
    $document = ($this->post)($body + ['note' => 'second'])->data()['data'];

    expect([$line['total_without_vat'], $line['vat_total'], $line['total']])->toBe([0.2, 0.04, 0.24])
        ->and([$document['vat_total'], $document['total']])->toBe([0.05, 0.25]);
});

it('takes the gross out of prices with VAT and needs the price key of the mode', function () {
    $gross = ($this->post)(efakturaItemsBody([['description' => 'x', 'quantity' => '3', 'unit' => 'ks', 'unit_price_gross' => '41.00', 'vat_rate' => '23']], ['prices_include_vat' => true]));
    $wrongKey = ($this->post)(efakturaItemsBody([($this->item)('100.00')], ['prices_include_vat' => true]));
    $bothKeys = ($this->post)(efakturaItemsBody([($this->item)('100.00', '23', ['unit_price_gross' => '123.00'])]));

    expect($gross->status)->toBe(201)
        ->and([$gross->data()['data']['total_without_vat'], $gross->data()['data']['total']])->toBe([100.0, 123.0])
        ->and([$wrongKey->status, $wrongKey->data()['error']['details'][0]['field']])->toBe([400, 'items[0].unit_price_gross'])
        ->and([$bothKeys->status, $bothKeys->data()['error']['details'][0]['field']])->toBe([400, 'items[0].unit_price']);
});

it('previews totals with dry_run without a number or a record', function () {
    $preview = ($this->post)(efakturaItemsBody([($this->item)('100.00'), ($this->item)('-10.00')]), true);

    expect($preview->status)->toBe(200)
        ->and($preview->data()['data'])->toMatchArray(['dry_run' => true, 'number' => null, 'total' => 110.7])
        ->and($this->fake->invoices())->toBe([]);
});

it('takes negative items unless negative_lines is off', function () {
    $body = efakturaItemsBody([($this->item)('100.00'), ($this->item)('-10.00')]);
    $on = ($this->post)($body);
    $this->fake->switch('negative_lines', false);
    $off = ($this->post)($body + ['note' => 'again']);

    expect($on->status)->toBe(201)
        ->and([$off->status, $off->data()['error']['details'][0]['field']])->toBe([400, 'items[1].unit_price']);
});

it('refuses prices with VAT when prices_include_vat_supported is off', function () {
    $body = efakturaItemsBody([['description' => 'x', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '123.00', 'vat_rate' => '23']], ['prices_include_vat' => true]);
    $on = ($this->post)($body);
    $this->fake->switch('prices_include_vat_supported', false);
    $off = ($this->post)($body + ['note' => 'again']);

    expect($on->status)->toBe(201)
        ->and([$off->status, $off->data()['error']['code']])->toBe([400, 'PRICES_INCLUDE_VAT_UNSUPPORTED']);
});

it('needs exemption_reason for a 0 % item with a treatment unless exemption_reason_required is off, and keeps it', function () {
    $item = ($this->item)('100.00', '0', ['tax_treatment' => 'exempt']);
    $missing = ($this->post)(efakturaItemsBody([$item]));
    $reverse = ($this->post)(efakturaItemsBody([($this->item)('100.00', '0', ['tax_treatment' => 'reverse_charge'])]));
    $standard = ($this->post)(efakturaItemsBody([($this->item)('100.00', '0', ['tax_treatment' => 'standard'])]));
    $given = ($this->post)(efakturaItemsBody([$item], ['exemption_reason' => '§ 38', 'exchange_rate' => '1']));
    $this->fake->switch('exemption_reason_required', false);
    $off = ($this->post)(efakturaItemsBody([$item], ['note' => 'again']));

    expect([$missing->status, $missing->data()['error']['details'][0]['field']])->toBe([400, 'exemption_reason'])
        ->and($reverse->status)->toBe(400)
        ->and($standard->status)->toBe(201)
        ->and($given->data()['data'])->toMatchArray(['exemption_reason' => '§ 38', 'exchange_rate' => '1', 'total' => 100.0])
        ->and($given->data()['data']['items'][0]['tax_treatment'])->toBe('exempt')
        ->and($off->status)->toBe(201);
});

it('asks no scope for the recipient lookup unless recipient_scope names one', function () {
    $ask = fn () => efakturaFake($this->fake, 'GET', 'peppol/recipient?peppolId=9915:' . EFAKTURA_BUYER_DIC);
    $open = $ask();
    $this->fake->switch('recipient_scope', 'invoice:read');
    $granted = $ask();
    $this->fake->switch('recipient_scope', 'peppol:lookup');
    $refused = $ask();

    expect([$open->status, $granted->status, $refused->status])->toBe([200, 200, 403]);
});

it('registers participants and makes the lookup unavailable over HTTP, and loads a state file from before them', function () {
    $stateFile = EFAKTURA_TEST_ROOT . '/fake-efaktura-' . bin2hex(random_bytes(4)) . '.json';
    $old = FakeEfaktura::seeded()->toArray();
    unset($old['participants'], $old['recipientUnavailable']);
    file_put_contents($stateFile, json_encode($old));
    $server = new FakeHttpServer($stateFile);
    $ask = fn (string $id) => json_decode($server->respond('GET', '/v1/agent/peppol/recipient?peppolId=' . $id, efakturaFakeHeaders(), '')->body, true)['data'];

    try {
        $before = $ask('9915:2099000777');
        $control = json_decode($server->respond('POST', '/__fake/participants', [], json_encode(['register' => ['9915:2099000777']]))->body, true);
        $after = $ask('9915:2099000777');
        $server->respond('POST', '/__fake/participants', [], json_encode(['unregister' => ['9915:2099000777'], 'unavailable' => true]));
        $unavailable = $ask('9915:2099000777');

        expect($before['found'])->toBeFalse()
            ->and($control['participants'])->toBe(['9915:2099000777'])
            ->and($after['found'])->toBeTrue()
            ->and($unavailable)->toMatchArray(['found' => false, 'lookup_unavailable' => true])
            ->and($server->respond('GET', '/__fake/journal', [], '')->body)->not->toContain('__fake');
    } finally {
        @unlink($stateFile);
        @unlink($stateFile . '.lock');
    }
});
