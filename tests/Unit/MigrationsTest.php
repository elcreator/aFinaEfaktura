<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const EFAKTURA_TABLES = ['efaktura_create_intents', 'efaktura_deadlines', 'efaktura_quota', 'efaktura_reviews'];
const EFAKTURA_CONNECTION = '0192a4f0-7c1e-7d3a-9b1e-000000000001';

beforeEach(function () {
    $this->app = efakturaBoot(migrate: false);

    foreach (efakturaMigrations('aFina') as $file) {
        (require $file)->up();
    }

    $this->migration = fn () => require efakturaPath('database/migrations/2026_12_08_200001_create_efaktura_tables.php');
});

/** @return list<string> */
function efakturaTablesNow(): array
{
    return array_map(static fn ($row) => $row->name, DB::select("select name from sqlite_master where type = 'table' and name like 'efaktura_%' order by name"));
}

function efakturaReview(array $override = []): array
{
    return $override + [
        'connection_id' => EFAKTURA_CONNECTION,
        'environment' => 'test',
        'code' => 'PEPPOL_NO_RECIPIENT',
        'subject_key' => 'order:813',
        'details' => '{"participant":"9915:2099000001"}',
        'created_at' => '2026-12-08 10:00:00',
        'updated_at' => '2026-12-08 10:00:00',
    ];
}

it('ships the §22 migration, the connection flags, organisation locks and payment ones, and the first creates the four §22 tables', function () {
    expect(array_map('basename', efakturaMigrations()))->toBe([
        '2026_12_08_200001_create_efaktura_tables.php',
        '2026_12_08_200002_create_efaktura_connection_flags.php',
        '2026_12_08_200003_create_efaktura_organization_locks.php',
        '2026_12_08_200004_create_efaktura_payment_tables.php',
        '2026_12_08_200005_create_efaktura_inbound_tables.php',
        '2026_12_08_200006_create_efaktura_leases.php',
        '2026_12_08_200007_extend_efaktura_deadlines.php',
        '2026_12_08_200008_create_efaktura_credit_notes.php',
        '2026_12_08_200009_add_efaktura_create_sent_at.php',
        '2026_12_14_200010_add_efaktura_review_recheck_reason.php',
        '2026_12_19_200011_create_efaktura_starts.php',
        '2026_12_21_200012_add_efaktura_credit_note_ledger.php',
        '2026_12_21_200013_add_efaktura_credit_note_blocked_code.php',
        '2026_12_21_200014_create_efaktura_refund_allocations.php',
        '2026_12_22_200015_create_efaktura_refund_line_maps.php',
        '2026_12_22_200016_add_efaktura_refund_allocation_event_id.php',
        '2026_12_23_200016_add_efaktura_payment_intent_origin_ref.php',
        '2026_12_24_200017_add_efaktura_credit_note_adopted_by.php',
        '2026_12_27_200018_remove_efaktura_timestamp_on_update.php',
    ]);

    ($this->migration)()->up();

    expect(efakturaTablesNow())->toBe(EFAKTURA_TABLES)
        ->and(Schema::getColumnListing('efaktura_quota'))->toEqualCanonicalizing(['id', 'connection_id', 'month', 'calls', 'sends', 'limit_calls', 'synced_at'])
        ->and(Schema::getColumnListing('efaktura_reviews'))->toEqualCanonicalizing([
            'id', 'connection_id', 'environment', 'code', 'subject_key', 'details', 'count', 'status', 'open_marker',
            'resolved_by', 'reason', 'resolution', 'created_at', 'updated_at',
        ])
        ->and(Schema::getColumnListing('efaktura_create_intents'))->toEqualCanonicalizing([
            'id', 'connection_id', 'environment', 'operation_key', 'order_local_id', 'commerce_source', 'document_type', 'issue_date',
            'order_revision', 'payload_hash', 'invoice_id', 'status', 'created_at', 'updated_at',
        ])
        ->and(Schema::getColumnListing('efaktura_deadlines'))->toEqualCanonicalizing([
            'id', 'connection_id', 'environment', 'order_local_id', 'commerce_source', 'kind', 'due_on', 'status', 'created_at', 'updated_at',
        ]);
});

it('holds no column for personal data', function () {
    ($this->migration)()->up();

    foreach (EFAKTURA_TABLES as $table) {
        expect(preg_grep('~name|email|phone|address|street|city|ico|dic|vat|customer|buyer|recipient~i', Schema::getColumnListing($table)))
            // The one exception: a create attempt's recipient until K44 records the invoice (IssueSendPayTest).
            ->toBe($table === 'efaktura_create_intents' ? array_values(preg_grep('~^recipient$~', Schema::getColumnListing($table))) : []);
    }
});

it('is harmless to run twice and reversible, and leaves the kernel tables alone', function () {
    ($this->migration)()->up();
    DB::table('efaktura_quota')->insert(['connection_id' => EFAKTURA_CONNECTION, 'month' => '2026-12', 'calls' => 7]);

    ($this->migration)()->up();

    expect(DB::table('efaktura_quota')->value('calls'))->toBe(7);

    ($this->migration)()->down();

    expect(efakturaTablesNow())->toBe([])
        ->and(Schema::hasTable('afina_connections'))->toBeTrue();

    ($this->migration)()->down();
    ($this->migration)()->up();

    expect(efakturaTablesNow())->toBe(EFAKTURA_TABLES);
});

it('keeps one quota row per connection and month', function () {
    ($this->migration)()->up();
    $row = ['connection_id' => EFAKTURA_CONNECTION, 'month' => '2026-12'];
    DB::table('efaktura_quota')->insert($row);
    DB::table('efaktura_quota')->insert(['month' => '2027-01'] + $row);

    expect(fn () => DB::table('efaktura_quota')->insert($row))->toThrow(QueryException::class)
        ->and(DB::table('efaktura_quota')->where('month', '2027-01')->value('sends'))->toBe(0);
});

it('allows one open review item per connection, code and subject, and any number of closed ones', function () {
    ($this->migration)()->up();
    DB::table('efaktura_reviews')->insert(efakturaReview());

    expect(fn () => DB::table('efaktura_reviews')->insert(efakturaReview()))->toThrow(QueryException::class);

    DB::table('efaktura_reviews')->update(['status' => 'resolved', 'open_marker' => null, 'resolution' => '{"action":"retry_lookup"}']);
    DB::table('efaktura_reviews')->insert(efakturaReview(['status' => 'dismissed', 'open_marker' => null]));
    DB::table('efaktura_reviews')->insert(efakturaReview());
    DB::table('efaktura_reviews')->insert(efakturaReview(['subject_key' => 'order:814']));

    expect(DB::table('efaktura_reviews')->count())->toBe(4)
        ->and(DB::table('efaktura_reviews')->where('status', 'open')->count())->toBe(2);
});

it('keeps one create intent per operation key and one open deadline row per order and kind', function () {
    ($this->migration)()->up();
    $intent = [
        'connection_id' => EFAKTURA_CONNECTION, 'environment' => 'test', 'operation_key' => 'afinaefaktura/c/invoice.create/order-813',
        'order_local_id' => '813', 'commerce_source' => 'shop', 'document_type' => 'invoice', 'issue_date' => '2026-12-08',
        'payload_hash' => str_repeat('a', 64),
    ];
    $deadline = [
        'connection_id' => EFAKTURA_CONNECTION, 'environment' => 'test', 'order_local_id' => '813', 'commerce_source' => 'shop',
        'kind' => 'issue_by', 'due_on' => '2026-12-23',
    ];
    DB::table('efaktura_create_intents')->insert($intent);
    DB::table('efaktura_deadlines')->insert($deadline);

    expect(fn () => DB::table('efaktura_create_intents')->insert($intent))->toThrow(QueryException::class)
        ->and(fn () => DB::table('efaktura_deadlines')->insert($deadline))->toThrow(QueryException::class)
        ->and(DB::table('efaktura_create_intents')->value('status'))->toBe('pending')
        ->and(DB::table('efaktura_deadlines')->value('status'))->toBe('open');
});

it('creates the connection flags table with one row per connection and flag, harmless twice and reversible', function () {
    $flags = require efakturaPath('database/migrations/2026_12_08_200002_create_efaktura_connection_flags.php');
    $flags->up();
    $flags->up();
    $row = ['connection_id' => EFAKTURA_CONNECTION, 'flag' => 'insufficient_credit', 'set_at' => '2026-12-08 10:00:00'];
    DB::table('efaktura_connection_flags')->insert($row);

    expect(Schema::getColumnListing('efaktura_connection_flags'))->toEqualCanonicalizing(['id', 'connection_id', 'flag', 'set_at'])
        ->and(fn () => DB::table('efaktura_connection_flags')->insert($row))->toThrow(QueryException::class);

    $flags->down();

    expect(Schema::hasTable('efaktura_connection_flags'))->toBeFalse()
        ->and(Schema::hasTable('afina_connections'))->toBeTrue();
});

it('stores once, in UTC, since when the package cancels invoices itself, and a second run never moves it', function () {
    $starts = require efakturaPath('database/migrations/2026_12_19_200011_create_efaktura_starts.php');
    $before = gmdate('Y-m-d H:i:s');
    $starts->up();
    $stored = DB::table('efaktura_starts')->pluck('started_at', 'name')->all();
    $after = gmdate('Y-m-d H:i:s');
    DB::table('efaktura_starts')->update(['started_at' => '2026-12-01 00:00:00']);
    $starts->up();

    expect(array_keys($stored))->toBe([\Elcreator\aFinaEfaktura\Refunds\CancellationStart::NAME])
        ->and($stored['order_cancellations'] >= $before && $stored['order_cancellations'] <= $after)->toBeTrue()
        ->and(DB::table('efaktura_starts')->pluck('started_at')->all())->toBe(['2026-12-01 00:00:00']);

    $starts->down();
    expect(Schema::hasTable('efaktura_starts'))->toBeFalse();
});

it('creates the organisation locks table with one row per environment and organisation, harmless twice and reversible', function () {
    $locks = require efakturaPath('database/migrations/2026_12_08_200003_create_efaktura_organization_locks.php');
    $locks->up();
    $locks->up();
    $row = ['environment' => 'live', 'organization_id' => 'org_live_demo'];
    DB::table('efaktura_organization_locks')->insert($row);
    DB::table('efaktura_organization_locks')->insert(['environment' => 'test'] + $row);

    expect(Schema::getColumnListing('efaktura_organization_locks'))->toEqualCanonicalizing(['id', 'environment', 'organization_id'])
        ->and(fn () => DB::table('efaktura_organization_locks')->insert($row))->toThrow(QueryException::class);

    $locks->down();

    expect(Schema::hasTable('efaktura_organization_locks'))->toBeFalse()
        ->and(Schema::hasTable('afina_connections'))->toBeTrue();
});

it('creates the payment intents, the named locks and the lookup windows, adds the create attempt, harmless twice and reversible', function () {
    ($this->migration)()->up();
    $payments = require efakturaPath('database/migrations/2026_12_08_200004_create_efaktura_payment_tables.php');
    $payments->up();
    $payments->up();
    $intent = ['connection_id' => EFAKTURA_CONNECTION, 'environment' => 'test', 'invoice_id' => '5e1c0d2a-0000-4000-b000-000000000001', 'amount_minor' => 12300,
        'currency' => 'EUR', 'paid_on' => '2026-12-08', 'fact_ref' => 'fact-1', 'operation_key' => 'afinaefaktura/c/invoice.payment/i/fact-fact-1'];
    DB::table('efaktura_payment_intents')->insert($intent);
    DB::table('efaktura_locks')->insert(['name' => 'afinaefaktura:finance-payment:p']);
    DB::table('efaktura_first_tries')->insert(['connection_id' => EFAKTURA_CONNECTION, 'subject_key' => 'order:shop:813', 'first_tried_at' => '2026-12-08 10:00:00']);

    expect(Schema::getColumnListing('efaktura_payment_intents'))->toEqualCanonicalizing([
        'id', 'connection_id', 'environment', 'invoice_id', 'amount_minor', 'currency', 'paid_on', 'fact_ref', 'operation_key', 'finance_payment_id',
        'payment_id', 'status', 'created_at', 'updated_at',
    ])
        ->and(fn () => DB::table('efaktura_payment_intents')->insert($intent))->toThrow(QueryException::class)
        ->and(fn () => DB::table('efaktura_locks')->insert(['name' => 'afinaefaktura:finance-payment:p']))->toThrow(QueryException::class)
        ->and(fn () => DB::table('efaktura_first_tries')->insert(['connection_id' => EFAKTURA_CONNECTION, 'subject_key' => 'order:shop:813', 'first_tried_at' => '2026-12-08 11:00:00']))->toThrow(QueryException::class)
        ->and(DB::table('efaktura_payment_intents')->value('status'))->toBe('pending')
        ->and(Schema::hasColumns('efaktura_create_intents', ['attempt', 'attempt_at', 'order_number', 'changed_fields', 'peppol_expected', 'build_context', 'held_fingerprint', 'accepted_fingerprint', 'hold_review_id', 'recipient']))->toBeTrue();

    foreach (['efaktura_payment_intents', 'efaktura_locks', 'efaktura_first_tries'] as $table) {
        expect(preg_grep('~name$|email|phone|address|street|city|ico|dic|vat|customer|buyer~i', array_diff(Schema::getColumnListing($table), ['name'])))->toBe([]);
    }

    $payments->down();

    expect(Schema::hasTable('efaktura_payment_intents'))->toBeFalse()
        ->and(Schema::hasTable('efaktura_locks'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'attempt'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'order_number'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'changed_fields'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'peppol_expected'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'build_context'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'hold_review_id'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'recipient'))->toBeFalse()
        ->and(Schema::hasTable('efaktura_create_intents'))->toBeTrue();
});

it('extends the deadline rows with the watch and the hold decision, harmless twice and reversible, without personal data', function () {
    ($this->migration)()->up();
    $extend = require efakturaPath('database/migrations/2026_12_08_200007_extend_efaktura_deadlines.php');
    $extend->up();
    $extend->up();
    DB::table('efaktura_deadlines')->insert(['connection_id' => EFAKTURA_CONNECTION, 'environment' => 'test', 'order_local_id' => '813', 'commerce_source' => 'shop',
        'kind' => 'status_by', 'due_on' => '2026-12-08', 'due_at' => '2026-12-08 14:00:00', 'document_id' => '0192a4f0-0000-7000-8000-000000000001', 'invoice_id' => 'inv-1']);
    $added = ['due_at', 'document_id', 'invoice_id', 'warned_at', 'alerted_at', 'decision', 'decision_review_id', 'decided_by', 'decided_at', 'decision_details'];

    expect(Schema::hasColumns('efaktura_deadlines', $added))->toBeTrue()
        ->and(preg_grep('~name|email|phone|address|street|city|ico|dic|vat|customer|buyer|recipient~i', $added))->toBe([])
        ->and(DB::table('efaktura_deadlines')->value('due_at'))->toBe('2026-12-08 14:00:00');

    $extend->down();

    expect(Schema::getColumnListing('efaktura_deadlines'))->toEqualCanonicalizing([
        'id', 'connection_id', 'environment', 'order_local_id', 'commerce_source', 'kind', 'due_on', 'status', 'created_at', 'updated_at',
    ])
        ->and(DB::table('efaktura_deadlines')->count())->toBe(1);
});

it('adds the create-sent mark in its own migration, which runs twice and rolls back cleanly', function () {
    ($this->migration)()->up();
    (require efakturaPath('database/migrations/2026_12_08_200004_create_efaktura_payment_tables.php'))->up();
    $mark = require efakturaPath('database/migrations/2026_12_08_200009_add_efaktura_create_sent_at.php');
    $mark->up();
    $mark->up();

    expect(Schema::hasColumn('efaktura_create_intents', 'create_sent_at'))->toBeTrue();

    $mark->down();

    expect(Schema::hasColumn('efaktura_create_intents', 'create_sent_at'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_create_intents', 'recipient'))->toBeTrue();
});

it('adds the origin ref of payment intents, wide enough for a bounded capture ref, harmless twice and reversible', function () {
    ($this->migration)()->up();
    (require efakturaPath('database/migrations/2026_12_08_200004_create_efaktura_payment_tables.php'))->up();
    $origin = require efakturaPath('database/migrations/2026_12_23_200016_add_efaktura_payment_intent_origin_ref.php');
    $origin->up();
    $origin->up();
    $ref = \Elcreator\aFinaEfaktura\Support\Keys::bounded('capture/' . str_repeat('f', 400));

    expect(Schema::hasColumn('efaktura_payment_intents', 'origin_ref'))->toBeTrue()
        ->and(strlen($ref))->toBe(191)
        // SQLite keeps no varchar length; MySQL and PostgreSQL do.
        ->and(file_get_contents(efakturaPath('database/migrations/2026_12_23_200016_add_efaktura_payment_intent_origin_ref.php')))->toContain("string('origin_ref', 191)");

    $origin->down();
    $origin->down();

    expect(Schema::hasColumn('efaktura_payment_intents', 'origin_ref'))->toBeFalse()
        ->and(Schema::hasColumn('efaktura_payment_intents', 'finance_payment_id'))->toBeTrue();
});
