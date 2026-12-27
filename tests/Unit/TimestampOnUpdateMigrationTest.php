<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    efakturaBoot();
});

it('creates the first required time of a table with a default', function (string $table, string $column) {
    $found = collect(Schema::getColumns($table))->firstWhere('name', $column);

    // MariaDB would otherwise add ON UPDATE CURRENT_TIMESTAMP and rewrite the time on every update.
    expect($found['nullable'])->toBeFalse()
        ->and(strtolower((string) $found['default']))->toContain('current_timestamp');
})->with([
    ['efaktura_connection_flags', 'set_at'], ['efaktura_first_tries', 'first_tried_at'],
    ['efaktura_sent_documents', 'sent_at'],
]);

it('changes nothing on SQLite when it takes ON UPDATE away', function () {
    $before = Schema::getColumns('efaktura_sent_documents');

    (require efakturaPath('database/migrations/2026_12_27_200018_remove_efaktura_timestamp_on_update.php'))->up();

    expect(Schema::getColumns('efaktura_sent_documents'))->toBe($before);
});

it('names every index within the 64 characters MySQL allows', function () {
    foreach (Schema::getTables() as $table) {
        foreach (Schema::getIndexes($table['name']) as $index) {
            expect(strlen($index['name']))->toBeLessThanOrEqual(64, $index['name']);
        }
    }
});
