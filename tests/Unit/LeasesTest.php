<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Leases;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->now = new DateTimeImmutable('2026-12-08T10:00:00Z');
    $this->leases = new Leases(new Clock(fn () => $this->now));
});

it('grants a lease to one run at a time, lets an expired one be taken over, and lets only its owner confirm or release it', function () {
    $first = $this->leases->acquire('webhooks:c1', 600);
    $refused = $this->leases->acquire('webhooks:c1', 600);
    $other = $this->leases->acquire('webhooks:c2', 600);
    $this->now = $this->now->modify('+300 seconds');
    // Confirmed, the lease holds 600 seconds from now.
    $confirmed = $this->leases->confirm('webhooks:c1', $first, 600);
    $this->now = $this->now->modify('+301 seconds');
    $stillHeld = $this->leases->acquire('webhooks:c1', 600);
    $this->now = $this->now->modify('+600 seconds');
    $taken = $this->leases->acquire('webhooks:c1', 600);
    $stale = $this->leases->confirm('webhooks:c1', $first, 600);
    $this->leases->release('webhooks:c1', $first);
    $kept = DB::table(Leases::TABLE)->where('name', 'webhooks:c1')->value('owner');
    $this->leases->release('webhooks:c1', $taken);

    expect($first)->toBeString()->not->toBe('')
        ->and($refused)->toBeNull()
        ->and($other)->toBeString()
        ->and($confirmed)->toBeTrue()
        ->and($stillHeld)->toBeNull()
        ->and($taken)->toBeString()->not->toBe($first)
        ->and($stale)->toBeFalse()
        ->and($kept)->toBe($taken)
        ->and(DB::table(Leases::TABLE)->where('name', 'webhooks:c1')->exists())->toBeFalse()
        ->and($this->leases->confirm('webhooks:c1', $taken, 600))->toBeFalse();
});
