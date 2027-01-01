<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Every locale folder matches lang/en: the same files, the same keys in the same order, the same placeholders.
 */

/** @return array<string, mixed> file name => strings */
function efakturaLocale(string $locale): array
{
    $files = [];

    foreach (glob(efakturaPath('lang/' . $locale . '/*.php')) as $path) {
        $files[basename($path)] = require $path;
    }

    return $files;
}

/** @return array<string, list<string>> dotted key => sorted placeholders */
function efakturaPlaceholders(array $strings, string $prefix = ''): array
{
    $found = [];

    foreach ($strings as $key => $value) {
        if (is_array($value)) {
            $found += efakturaPlaceholders($value, $prefix . $key . '.');

            continue;
        }

        preg_match_all('/(?<!:):[a-zA-Z_]+|%[sd]|\{[a-zA-Z0-9_]*\}/', (string) $value, $matches);
        sort($matches[0]);
        $found[$prefix . $key] = $matches[0];
    }

    return $found;
}

it('keeps every locale in step with English', function () {
    $english = efakturaLocale('en');
    $locales = array_diff(array_map('basename', glob(efakturaPath('lang/*'), GLOB_ONLYDIR)), ['en']);

    expect($locales)->not->toBeEmpty();

    foreach ($locales as $locale) {
        $translated = efakturaLocale($locale);

        expect(array_keys($translated))->toBe(array_keys($english));

        foreach ($english as $file => $strings) {
            // toBe also compares the key order.
            expect(efakturaPlaceholders($translated[$file]))->toBe(efakturaPlaceholders($strings));
        }
    }
});
