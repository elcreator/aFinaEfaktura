<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The efaktura.sk items in aFina's Reviews tab (kernel ReviewSource): listing, filters, counting and closing.
 */

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;

beforeEach(function () {
    efakturaBoot();
    $this->queue = new ReviewQueue();
    $this->source = new EfakturaReviewSource($this->queue);
    $this->connection = efakturaBareConnection(FakeEfaktura::ORG);
    $this->raise = fn (string $code, string $subject, array $details = []) => $this->queue->raise($this->connection->id(), 'test', $code, $subject, $details);
});

it('is a kernel review source with a stable key', function () {
    expect($this->source)->toBeInstanceOf(ReviewSource::class)->and($this->source->key())->toBe('efaktura');
});

it('lists a refund without an invoice with its amount, refund subject and remedy', function () {
    ($this->raise)('REFUND_NO_INVOICE', 'order:demo-shop:1001:refund:r7', ['order_id' => '1001', 'reason' => 'awaiting_invoice', 'amount_minor' => 1250]);

    $items = $this->source->open(1);

    expect($items)->toHaveCount(1)
        ->and($items[0]->code)->toBe('REFUND_NO_INVOICE')
        ->and($items[0]->subject)->toBe('order:demo-shop:1001:refund:r7')
        ->and($items[0]->title)->toContain('1250')->toContain('1001')
        ->and($items[0]->remedy)->toContain('credit note in efaktura.sk by hand')
        ->and($items[0]->details)->toMatchArray(['amount_minor' => 1250, 'order_id' => '1001', 'count' => 1]);
});

it('lists list-valued details as text, filters by code, counts and pages', function () {
    ($this->raise)('BUYER_IDS_MISMATCH', 'order:demo-shop:1', ['fields' => ['dic', 'ic_dph']]);
    ($this->raise)('REFUND_NO_INVOICE', 'order:demo-shop:2');

    expect($this->source->open(1, ['code' => 'BUYER_IDS_MISMATCH'])[0]->details['fields'])->toBe('dic,ic_dph')
        ->and($this->source->open(1, ['code' => 'REFUND_NO_INVOICE']))->toHaveCount(1)
        ->and($this->source->open(2))->toBe([])
        ->and($this->source->openCount())->toBe(2)
        ->and($this->source->openCount(new DateTimeImmutable('+1 day')))->toBe(0)
        ->and($this->source->openCount(new DateTimeImmutable('-1 day')))->toBe(2);
});

it('resolves and dismisses by id, recording the actor, and refuses unknown or closed items', function () {
    $a = ($this->raise)('REFUND_NO_INVOICE', 'order:demo-shop:1');
    $b = ($this->raise)('REFUND_NO_INVOICE', 'order:demo-shop:2');

    $this->source->resolve((string) $a->id, 'manager:3', 'credited by hand');
    $this->source->dismiss((string) $b->id, 'manager:3', 'harmless');

    expect($this->queue->find($a->id)->status)->toBe('resolved')
        ->and($this->queue->find($a->id)->resolvedBy)->toBe('manager:3')
        ->and($this->queue->find($b->id)->status)->toBe('dismissed')
        ->and($this->source->openCount())->toBe(0)
        ->and(fn () => $this->source->resolve((string) $a->id, 'manager:3', 'again'))->toThrow(ReviewException::class)
        ->and(fn () => $this->source->dismiss('999', 'manager:3', 'x'))->toThrow(ReviewException::class)
        ->and(fn () => $this->source->resolve('abc', 'manager:3', 'x'))->toThrow(ReviewException::class);
});

it('finds the reviewed refunds of an order by a hashed long subject when its invoice appears', function () {
    $order = ReviewQueue::subject('order:demo-shop:' . str_repeat('9', 60));
    $long = ReviewQueue::subject($order . ':refund:' . str_repeat('r', 80));
    ($this->raise)('REFUND_NO_INVOICE', $long, ['order_id' => str_repeat('9', 60), 'order_hash' => hash('sha256', $order), 'amount_minor' => 5]);
    ($this->raise)('REFUND_NO_INVOICE', ReviewQueue::subject('order:demo-shop:' . str_repeat('9', 61) . ':refund:' . str_repeat('r', 80)), ['order_id' => str_repeat('9', 61), 'order_hash' => hash('sha256', 'order:demo-shop:' . str_repeat('9', 61))]);
    // Same prefix and same local order id, but another source: must not match.
    ($this->raise)('REFUND_NO_INVOICE', ReviewQueue::subject($order . 'x:refund:' . str_repeat('s', 80)), ['order_id' => str_repeat('9', 60), 'order_hash' => hash('sha256', $order . 'x')]);

    expect($long)->toContain('#')
        ->and($this->queue->invoiceAppeared($this->connection->id(), 'test', $order, str_repeat('9', 60), 'inv-1'))->toBe(1)
        ->and($this->queue->invoiceAppeared($this->connection->id(), 'test', $order, str_repeat('9', 60), 'inv-1'))->toBe(0)
        ->and($this->queue->findOpen($this->connection->id(), 'REFUND_INVOICE_APPEARED', $long)?->details)->toBe(['order_id' => str_repeat('9', 60), 'invoice_id' => 'inv-1', 'amount_minor' => 5]);
});

it('still finds a hashed refund review raised without an order hash by its local order id', function () {
    $order = ReviewQueue::subject('order:demo-shop:' . str_repeat('9', 60));
    $legacy = ReviewQueue::subject($order . ':refund:' . str_repeat('r', 80));
    ($this->raise)('REFUND_NO_INVOICE', $legacy, ['order_id' => str_repeat('9', 60), 'amount_minor' => 5]);
    // A row with an order hash is matched by it alone, even with the same local order id.
    ($this->raise)('REFUND_NO_INVOICE', ReviewQueue::subject($order . 'x:refund:' . str_repeat('s', 80)), ['order_id' => str_repeat('9', 60), 'order_hash' => hash('sha256', $order . 'x')]);

    expect($this->queue->invoiceAppeared($this->connection->id(), 'test', $order, str_repeat('9', 60), 'inv-1'))->toBe(1)
        ->and($this->queue->findOpen($this->connection->id(), 'REFUND_INVOICE_APPEARED', $legacy))->not->toBeNull();
});

it('refuses to resolve or dismiss a PEPPOL_NO_RECIPIENT hold, which only efaktura:hold closes', function () {
    $hold = ($this->raise)('PEPPOL_NO_RECIPIENT', 'order:demo-shop:1', ['order_id' => '1']);

    expect(fn () => $this->source->resolve((string) $hold->id, 'manager:3', 'x'))->toThrow(ReviewException::class, 'efaktura:hold')
        ->and(fn () => $this->source->dismiss((string) $hold->id, 'manager:3', 'x'))->toThrow(ReviewException::class, 'efaktura:hold')
        ->and($this->queue->find($hold->id)->status)->toBe('open');

    $this->queue->dismiss($hold->id, 'manager:3', 'closed by efaktura:hold');

    expect(fn () => $this->source->resolve((string) $hold->id, 'manager:3', 'x'))->toThrow(ReviewException::class, 'closed already');
});
