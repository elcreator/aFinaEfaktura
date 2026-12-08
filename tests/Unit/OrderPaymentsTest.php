<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaEfaktura\Export\OrderPayments;

beforeEach(function () {
    $this->records = fn (int $n) => array_map(fn (int $i) => efakturaFinancePayment(100, sprintf('0192a4f0-7c1e-7d3a-9b1e-%012d', $i)), range(1, $n));
    $this->pager = function (array $records, int $size, int $pages) {
        $this->calls = [];

        return new OrderPayments(function ($order, int $limit, int $offset) use ($records) {
            $this->calls[] = [$limit, $offset];

            return array_slice($records, $offset, $limit);
        }, $size, $pages);
    };
});

it('reads every page of an order\'s Finance payments', function () {
    $all = (($this->pager)(($this->records)(23), 10, 5))(efakturaOrder());

    expect($all)->toHaveCount(23)
        ->and(array_sum(array_map(fn ($p) => $p->capturedMinor, $all)))->toBe(2300)
        ->and($this->calls)->toBe([[10, 0], [10, 10], [10, 20]]);
});

it('reads exactly the bound in full pages, and gives null past it instead of a partial sum', function () {
    $exact = (($this->pager)(($this->records)(20), 10, 2))(efakturaOrder());
    $over = (($this->pager)(($this->records)(21), 10, 2))(efakturaOrder());

    expect($exact)->toHaveCount(20)
        ->and($over)->toBeNull();
});

it('counts a payment repeated across pages once', function () {
    $records = ($this->records)(12);
    $shifted = new OrderPayments(fn ($order, int $limit, int $offset) => array_slice([$records[0], ...$records], $offset, $limit), 10, 5);

    expect($shifted(efakturaOrder()))->toHaveCount(12);
});

it('reads Finance records of the order port\'s type only, never another type with the same local id', function () {
    efakturaBoot();
    $row = fn (string $uuid, string $type) => [
        'uuid' => $uuid, 'connection_id' => '0192a4f0-0000-7000-8000-00000000aaaa', 'provider' => 'card', 'environment' => 'test',
        'commerce_source' => EFAKTURA_TEST_SOURCE, 'order_local_type' => $type, 'order_local_id' => '1001', 'context' => '{}', 'amount_minor' => 12300,
        'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300, 'create_operation_key' => 'op-' . $uuid,
    ];
    \Illuminate\Support\Facades\DB::table('afina_payments')->insert([$row('0192a4f0-7c1e-7d3a-9b1e-0000000000a1', 'order'), $row('0192a4f0-7c1e-7d3a-9b1e-0000000000a2', 'subscription')]);

    $records = OrderPayments::fromQueries(fn () => new \Elcreator\aFina\Finance\Payments\PaymentQueries())(efakturaOrder());

    expect(array_map(fn ($p) => [$p->id, $p->orderLocalType], $records))->toBe([['0192a4f0-7c1e-7d3a-9b1e-0000000000a1', 'order']]);
});
