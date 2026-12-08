<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The defaults of spec §21 and the owner decisions of 2026-12-08 they carry.
 */

it('carries the owner decisions as defaults', function () {
    $config = require efakturaPath('config/aFinaEfaktura.php');

    expect($config['invoice']['scope'])->toBe('peppol_only')
        ->and($config['invoice']['mark_paid'])->toBe('after_send')
        ->and($config['peppol']['on_not_registered'])->toBe('hold')
        ->and($config['buyers']['derive_dic_from_vat'])->toBeFalse()
        ->and($config['deadlines']['report_days'])->toBeNull()
        ->and($config['timezone'])->toBe('Europe/Bratislava');
});

it('ships the §21 keys with safe defaults and no secrets', function () {
    $config = require efakturaPath('config/aFinaEfaktura.php');

    expect(array_keys($config))->toBe([
        'enabled', 'timezone', 'http', 'oauth', 'routing', 'orders', 'buyers', 'items', 'tax', 'rounding', 'currency', 'shipping',
        'invoice', 'peppol', 'send', 'deadlines', 'original', 'refunds', 'poll', 'webhooks', 'evidence', 'quota', 'operations', 'mcp',
    ])
        ->and($config['http']['base_url'])->toBeNull()
        ->and($config['http']['allow_custom_base_url'])->toBeFalse()
        ->and($config['oauth'])->toBe([
            'base_url' => null,
            'client_name' => null,
            'scopes' => ['invoice:read', 'invoice:create', 'invoice:update', 'invoice:send', 'invoice:download', 'settings:update'],
        ])
        ->and($config['tax']['allowed_rates'])->toBe(['0', '5', '19', '23'])
        ->and($config['tax']['prices_include_tax_default'])->toBeNull()
        ->and($config['send']['cutoff_local'])->toBe('23:30')
        ->and(json_encode($config))->not->toMatch('~efk_|api_key|secret~i');
});

it('comments the owner decisions where they are set', function () {
    $source = (string) file_get_contents(efakturaPath('config/aFinaEfaktura.php'));

    expect($source)->toContain('Owner decision (Q3')
        ->and($source)->toContain('Owner decision (Q4')
        ->and($source)->toContain('Owner decision (Q5')
        ->and($source)->toContain('Owner decision (Q8')
        ->and($source)->toContain('§ 85o ods. 11')
        ->and($source)->toContain('LB-SK-EINV-DEADLINE');
});
