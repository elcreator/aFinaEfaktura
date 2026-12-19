<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * docs/configuration.md names every option of the package, so a new option cannot ship undocumented.
 */

/** Keys whose value is a map the site replaces or extends as a whole: one row, not one per entry. */
const EFAKTURA_MAP_OPTIONS = [
    'buyers.send_contact', 'items.discount_line_name', 'tax.treatments', 'rounding.line_name', 'refunds.line_name',
    'shipping.line_name', 'invoice.note', 'currency.fixed', 'buyers.country_map', 'orders.cancelled_statuses', 'orders.paid_statuses',
];

function efakturaFlatKeys(array $config, string $prefix = ''): array
{
    $keys = [];

    foreach ($config as $name => $value) {
        $key = $prefix . $name;

        if (is_array($value) && $value !== [] && !array_is_list($value) && !in_array($key, EFAKTURA_MAP_OPTIONS, true)) {
            array_push($keys, ...efakturaFlatKeys($value, $key . '.'));
        } else {
            $keys[] = $key;
        }
    }

    return $keys;
}

function efakturaConfigurationDoc(): string
{
    $path = efakturaPath('docs/configuration.md');

    return is_file($path) ? (string) file_get_contents($path) : '';
}

it('documents every key of config/aFinaEfaktura.php', function () {
    $doc = efakturaConfigurationDoc();
    $missing = array_values(array_filter(
        efakturaFlatKeys(require efakturaPath('config/aFinaEfaktura.php')),
        static fn (string $key): bool => !str_contains($doc, '`' . $key . '`'),
    ));

    expect($doc)->not->toBe('')
        ->and($missing)->toBe([]);
});

it('documents every environment variable and site constant the package reads', function () {
    $names = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(efakturaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $code = (string) file_get_contents($file->getPathname());
        preg_match_all('~(?:getenv\(\s*|\$_ENV\[\s*)\'([A-Z][A-Z0-9_]+)\'~', $code, $env);
        preg_match_all('~\'((?:EVO|MODX)_[A-Z_]+)\'~', $code, $constants);
        array_push($names, ...$env[1], ...$constants[1]);
    }

    $doc = efakturaConfigurationDoc();
    $missing = array_values(array_filter(
        array_unique($names),
        static fn (string $name): bool => !str_contains($doc, '`' . $name . '`'),
    ));

    expect($names)->not->toBe([])
        ->and($missing)->toBe([]);
});

it('documents every connection form field', function () {
    $code = (string) file_get_contents(efakturaPath('src/Connections/EfakturaConnectionSource.php'));
    preg_match_all("~new ConnectionField\\('([a-z_]+)'~", $code, $fields);
    $doc = efakturaConfigurationDoc();
    $missing = array_values(array_filter($fields[1], static fn (string $name): bool => !str_contains($doc, '`' . $name . '`')));

    expect($fields[1])->not->toBe([])
        ->and($missing)->toBe([]);
});

it('is linked from the README', function () {
    expect((string) file_get_contents(efakturaPath('README.md')))->toContain('docs/configuration.md');
});
