<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The efaktura.* mapping domains (spec §8.2): local checks, resolution on use, export, import and check.
 */

use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Connectors\MappingValueValidator;
use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Console\MappingsCheckCommand;
use Elcreator\aFinaEfaktura\Console\MappingsExportCommand;
use Elcreator\aFinaEfaktura\Console\MappingsImportCommand;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappingValidator;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Mappings\MappingTransfer;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;

beforeEach(function () {
    efakturaBoot();
    $this->settings = new Settings(efakturaPackage());
    $this->repo = new MappingRepository();
    $this->connections = new EfakturaConnections(\Illuminate\Container\Container::getInstance()->make(\Elcreator\aFina\Connections\ConnectionRepository::class));
    $this->connection = efakturaBareConnection(FakeEfaktura::ORG);
    $this->other = efakturaBareConnection(FakeEfaktura::ORG_NEW);
    $this->mappings = new EfakturaMappings($this->repo, $this->settings);
    $this->transfer = fn (int $pageSize = 500) => new MappingTransfer($this->repo, $this->settings, $pageSize);
    $this->run = fn (object $command, array $input, ?MappingTransfer $transfer = null) => efakturaRun($command, $input, $this->connections, $transfer ?? ($this->transfer)());
    $this->file = function (array $file): string {
        $path = efakturaTempDir('mappings') . '/mappings.json';
        file_put_contents($path, json_encode($file));

        return $path;
    };
});

it('accepts the valid keys and values of each domain', function (string $domain, string $key, array $value) {
    expect((new MappingDomains())->check($domain, $key, $value)->ok)->toBeTrue();
})->with([
    [MappingDomains::VAT_RATE, 'rate:23', ['vat_rate' => '23']],
    [MappingDomains::VAT_RATE, 'rate:19.5', ['vat_rate' => '19']],
    [MappingDomains::VAT_RATE, 'code:REDUCED-5', ['vat_rate' => '5']],
    [MappingDomains::VAT_RATE, 'shipping', ['vat_rate' => '23']],
    [MappingDomains::VAT_RATE, '*', ['vat_rate' => '0']],
    [MappingDomains::TAX_TREATMENT, 'country:CZ', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'Prenesenie daňovej povinnosti']],
    [MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'standard']],
    [MappingDomains::PAYMENT_METHOD, 'bank-transfer', ['payment_method' => 'bank_transfer']],
    [MappingDomains::PAYMENT_METHOD, 'kind:cash_on_delivery', ['payment_method' => 'cod']],
    [MappingDomains::PAYMENT_METHOD, '*', ['payment_method' => 'card']],
    [MappingDomains::LANGUAGE, 'sk', ['language' => 'sk']],
    [MappingDomains::LANGUAGE, 'en-gb', ['language' => 'en']],
    [MappingDomains::LANGUAGE, '*', ['language' => 'sk']],
    [MappingDomains::UNIT, 'sku:FLT 100', ['unit' => 'bal']],
    [MappingDomains::UNIT, '*', ['unit' => 'ks']],
]);

it('refuses wrong keys and values with a translated message', function (string $domain, string $key, mixed $value, string $message) {
    $check = (new MappingDomains())->check($domain, $key, $value);

    expect($check->ok)->toBeFalse()
        ->and($check->messageKey)->toBe('aFinaEfaktura::global.' . $message)
        ->and($check->message)->not->toStartWith('aFinaEfaktura::');
})->with([
    'unknown domain' => ['efaktura.number_format', 'invoice', ['id' => 1], 'mapping_domain_unknown'],
    'rate key' => [MappingDomains::VAT_RATE, 'rate:abc', ['vat_rate' => '23'], 'mapping_key_invalid'],
    'country rate key' => [MappingDomains::VAT_RATE, 'country:CZ:rate:21', ['vat_rate' => '23'], 'mapping_key_invalid'],
    'non-canonical rate key' => [MappingDomains::VAT_RATE, 'rate:20.0', ['vat_rate' => '23'], 'mapping_key_invalid'],
    'rate key over 100' => [MappingDomains::VAT_RATE, 'rate:120', ['vat_rate' => '23'], 'mapping_key_invalid'],
    'list value' => [MappingDomains::VAT_RATE, '*', ['23'], 'mapping_value_object'],
    'scalar value' => [MappingDomains::VAT_RATE, '*', '23', 'mapping_value_object'],
    'extra field' => [MappingDomains::VAT_RATE, '*', ['vat_rate' => '23', 'note' => 'x'], 'mapping_value_keys'],
    'rate not a number' => [MappingDomains::VAT_RATE, '*', ['vat_rate' => 'high'], 'mapping_vat_rate_number'],
    'rate not allowed' => [MappingDomains::VAT_RATE, '*', ['vat_rate' => '21'], 'mapping_vat_rate_not_allowed'],
    'treatment key' => [MappingDomains::TAX_TREATMENT, 'country:cz', ['tax_treatment' => 'x1'], 'mapping_key_invalid'],
    'treatment token' => [MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'Reverse Charge'], 'mapping_token'],
    'treatment missing' => [MappingDomains::TAX_TREATMENT, '*', ['exemption_reason' => 'x'], 'mapping_token'],
    'empty reason' => [MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'exempt', 'exemption_reason' => ' '], 'mapping_exemption_reason'],
    'long reason' => [MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'exempt', 'exemption_reason' => str_repeat('a', 501)], 'mapping_exemption_reason'],
    'unknown kind' => [MappingDomains::PAYMENT_METHOD, 'kind:crypto', ['payment_method' => 'card'], 'mapping_key_invalid'],
    'method token' => [MappingDomains::PAYMENT_METHOD, '*', ['payment_method' => 7], 'mapping_token'],
    'language code' => [MappingDomains::LANGUAGE, '*', ['language' => 'slovak'], 'mapping_language'],
    'language key' => [MappingDomains::LANGUAGE, 'slovak', ['language' => 'sk'], 'mapping_key_invalid'],
    'language key with _' => [MappingDomains::LANGUAGE, 'en_US', ['language' => 'en'], 'mapping_key_canonical'],
    'language key in capitals' => [MappingDomains::LANGUAGE, 'sk-SK', ['language' => 'sk'], 'mapping_key_canonical'],
    'language key EN' => [MappingDomains::LANGUAGE, 'EN', ['language' => 'en'], 'mapping_key_canonical'],
    'unit empty' => [MappingDomains::UNIT, '*', ['unit' => ''], 'mapping_unit'],
    'unit spaces' => [MappingDomains::UNIT, '*', ['unit' => ' ks'], 'mapping_unit'],
    'unit long' => [MappingDomains::UNIT, '*', ['unit' => str_repeat('k', 21)], 'mapping_unit'],
    'unit key' => [MappingDomains::UNIT, 'FLT-100', ['unit' => 'ks'], 'mapping_key_invalid'],
]);

it('normalizes VAT rates and checks them against the connection\'s allowed rates, overrides included', function () {
    $domains = MappingDomains::forConnection($this->connection, $this->settings);
    $narrow = efakturaBareConnection('org-narrow', config: ['overrides' => ['tax' => ['allowed_rates' => ['0', '23']]]]);

    expect($domains->check(MappingDomains::VAT_RATE, '*', ['vat_rate' => 23])->value)->toBe(['vat_rate' => '23'])
        ->and($domains->check(MappingDomains::VAT_RATE, '*', ['vat_rate' => '19.0'])->value)->toBe(['vat_rate' => '19'])
        ->and($domains->check(MappingDomains::VAT_RATE, '*', ['vat_rate' => '23'])->normalized)->toBeFalse()
        ->and(MappingDomains::forConnection($narrow, $this->settings)->check(MappingDomains::VAT_RATE, '*', ['vat_rate' => '19'])->ok)->toBeFalse();
});

it('serves as the kernel\'s MappingValueValidator for the connection', function () {
    $validator = new EfakturaMappingValidator($this->connections, $this->settings);

    expect($validator)->toBeInstanceOf(MappingValueValidator::class)
        ->and($validator->validateMapping($this->connection, MappingDomains::VAT_RATE, '*', ['vat_rate' => '23'])->ok)->toBeTrue()
        ->and($validator->validateMapping($this->connection, MappingDomains::VAT_RATE, '*', ['vat_rate' => '21'])->ok)->toBeFalse();
});

it('writes a rate the canonical way', function (mixed $rate, ?string $canonical) {
    expect(MappingDomains::rate($rate))->toBe($canonical);
})->with([
    ['023.0', '23'],
    ['0.50', '0.5'],
    ['00', '0'],
    ['005.25', '5.25'],
    ['20', '20'],
    ['0.0', '0'],
    [23, '23'],
    ['100.0', '100'],
    ['100.5', null],
    ['abc', null],
]);

it('finds a rate:23 mapping for a line whose rate is written 023.0', function () {
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:23', ['vat_rate' => '23']);

    expect($this->mappings->vatRate($this->connection, null, '023.0'))->toBe('23')
        ->and((new MappingDomains())->check(MappingDomains::VAT_RATE, 'rate:023', ['vat_rate' => '23'])->ok)->toBeFalse();
});

it('resolves the most specific key first, the order source before the connection, and * last', function () {
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, '*', ['vat_rate' => '0'], EFAKTURA_TEST_SOURCE);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:20', ['vat_rate' => '23']);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'code:BOOKS', ['vat_rate' => '5']);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'shipping', ['vat_rate' => 23]);

    expect($this->mappings->vatRate($this->connection, 'BOOKS', '20', EFAKTURA_TEST_SOURCE))->toBe('5')
        ->and($this->mappings->vatRate($this->connection, null, '20.00', EFAKTURA_TEST_SOURCE))->toBe('23')
        ->and($this->mappings->vatRate($this->connection, null, '10', EFAKTURA_TEST_SOURCE))->toBe('0')
        ->and($this->mappings->vatRate($this->connection, null, '10', 'other-shop'))->toBeNull()
        ->and($this->mappings->shippingRate($this->connection))->toBe('23')
        ->and($this->mappings->vatRate($this->other, 'BOOKS', '20'))->toBeNull();
});

it('refuses a broken stored value on use, naming domain and key but not the value', function () {
    efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'sk', ['language' => 'slovenčina']);

    $e = efakturaCatch(fn () => $this->mappings->language($this->connection, 'sk'));

    expect($e)->toBeInstanceOf(OrderRefused::class)
        ->and($e->errorCode)->toBe(OrderRefused::MAPPING_INVALID)
        ->and($e->getMessage())->toContain('efaktura.language sk')->not->toContain('slovenčina')
        ->and($e->remedy())->toBe('aFinaEfaktura::global.remedy_mapping_invalid');
});

it('skips a deleted mapping', function () {
    $saved = efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'sk', ['language' => 'sk']);
    $this->repo->delete($this->connection->id(), 'test', MappingDomains::LANGUAGE, 'sk', $saved->revision, 'tester', 'test');

    expect($this->mappings->language($this->connection, 'sk'))->toBeNull();
});

it('maps the payment method by capture code, order code, kind and *, and sends none unmapped', function () {
    $order = efakturaOrder(['paymentMethod' => new PaymentMethod('bank-wire', PaymentMethod::BANK_TRANSFER)]);

    $none = $this->mappings->paymentMethod($this->connection, $order);
    efakturaMapping($this->connection, MappingDomains::PAYMENT_METHOD, '*', ['payment_method' => 'other']);
    $wildcard = $this->mappings->paymentMethod($this->connection, $order);
    efakturaMapping($this->connection, MappingDomains::PAYMENT_METHOD, 'kind:bank_transfer', ['payment_method' => 'transfer']);
    $kind = $this->mappings->paymentMethod($this->connection, $order);
    efakturaMapping($this->connection, MappingDomains::PAYMENT_METHOD, 'bank-wire', ['payment_method' => 'wire']);
    $code = $this->mappings->paymentMethod($this->connection, $order);
    efakturaMapping($this->connection, MappingDomains::PAYMENT_METHOD, 'stripe-card', ['payment_method' => 'card']);
    $capture = $this->mappings->paymentMethod($this->connection, $order, 'stripe-card');

    expect([$none, $wildcard, $kind, $code, $capture])->toBe([null, 'other', 'transfer', 'wire', 'card'])
        ->and($this->mappings->paymentMethod($this->connection, efakturaOrder()))->toBe('other');
});

it('maps the language and the tax treatment by country, else the organisation default applies', function () {
    efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'en', ['language' => 'en']);
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'country:CZ', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'Reverse charge']);

    expect($this->mappings->language($this->connection, 'EN'))->toBe('en')
        ->and($this->mappings->language($this->connection, 'de'))->toBeNull()
        ->and($this->mappings->language($this->connection, null))->toBeNull()
        ->and($this->mappings->taxTreatment($this->connection, 'cz'))->toBe(['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'Reverse charge'])
        ->and($this->mappings->taxTreatment($this->connection, 'SK'))->toBeNull()
        ->and($this->mappings->unit($this->connection, null))->toBeNull();
});

it('finds a language mapping for en_US and sk-SK orders by the canonical key, then by the base language', function () {
    efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'en-us', ['language' => 'en']);
    efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'sk', ['language' => 'sk']);

    expect($this->mappings->language($this->connection, 'en_US'))->toBe('en')
        ->and($this->mappings->language($this->connection, 'EN-us'))->toBe('en')
        ->and($this->mappings->language($this->connection, 'sk-SK'))->toBe('sk')
        ->and($this->mappings->language($this->connection, 'en_GB'))->toBeNull()
        ->and(MappingDomains::languageKey(' sk_SK '))->toBe('sk-sk')
        ->and((new MappingDomains())->check(MappingDomains::LANGUAGE, 'sk_SK', ['language' => 'sk'])->message)->toContain('sk-sk');
});

it('exports every page and imports the same into another connection', function () {
    foreach (['sk', 'en', 'de', 'hu', 'pl'] as $lang) {
        efakturaMapping($this->connection, MappingDomains::LANGUAGE, $lang, ['language' => $lang]);
    }

    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'shipping', ['vat_rate' => '23'], EFAKTURA_TEST_SOURCE);
    [$code, $json] = ($this->run)(new MappingsExportCommand(), ['connection' => $this->connection->id()], ($this->transfer)(2));
    $export = json_decode($json, true);
    [$imported, $output] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => ($this->file)($export)]);

    expect($code)->toBe(0)
        ->and($export['format'])->toBe(MappingTransfer::FORMAT)
        ->and($export['organization_id'])->toBe(FakeEfaktura::ORG)
        ->and($export['mappings'])->toHaveCount(6)
        ->and($imported)->toBe(0)
        ->and($output)->toContain('6 mappings written')
        ->and(($this->transfer)()->export($this->other)['mappings'])->toBe($export['mappings'])
        ->and($json)->not->toMatch('~efk_|api_key|secret~i');
});

it('exports only the asked domains and refuses an unknown one', function () {
    efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'sk', ['language' => 'sk']);
    efakturaMapping($this->connection, MappingDomains::UNIT, '*', ['unit' => 'ks']);

    [, $json] = ($this->run)(new MappingsExportCommand(), ['connection' => FakeEfaktura::ORG, '--domain' => [MappingDomains::UNIT]]);
    [$code, $error] = ($this->run)(new MappingsExportCommand(), ['connection' => FakeEfaktura::ORG, '--domain' => ['efaktura.item']]);

    expect(array_column(json_decode($json, true)['mappings'], 'domain'))->toBe([MappingDomains::UNIT])
        ->and($code)->toBe(1)
        ->and($error)->toContain('efaktura.item');
});

it('writes nothing on a dry run, or when one row is invalid or repeated', function () {
    $good = ['domain' => MappingDomains::LANGUAGE, 'key' => 'sk', 'value' => ['language' => 'sk']];
    $file = fn (array $rows) => ($this->file)(['format' => MappingTransfer::FORMAT, 'version' => 1, 'mappings' => $rows]);

    [$dry, $dryOut] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => $file([$good]), '--dry-run' => true]);
    [$bad, $badOut] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => $file([$good, ['domain' => MappingDomains::VAT_RATE, 'key' => '*', 'value' => ['vat_rate' => '21']]])]);
    [$twice] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => $file([$good, $good])]);
    [$foreign, $foreignOut] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => ($this->file)(['format' => 'afinafakturoid.mappings', 'version' => 1, 'mappings' => []])]);

    $sourced = fn (mixed $source) => ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => $file([$good + ['source' => $source]])]);
    [$intSource, $intOut] = $sourced(7);
    [$arraySource] = $sourced(['demo-shop']);
    [$spaceSource] = $sourced('demo shop');
    [$falseSource] = $sourced(false);

    efakturaMapping($this->connection, MappingDomains::UNIT, '*', ['unit' => 'ks'], managedBy: 'config');
    [$dryConflict, $dryConflictOut] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->connection->id(),
        'file' => $file([['domain' => MappingDomains::UNIT, 'key' => '*', 'value' => ['unit' => 'bal']]]), '--dry-run' => true]);

    expect($dry)->toBe(0)->and($dryOut)->toContain('create')->toContain('Dry run')
        ->and($dryConflict)->toBe(1)->and($dryConflictOut)->toContain('conflict')
        ->and($bad)->toBe(1)->and($badOut)->toContain('Nothing was written')
        ->and($twice)->toBe(1)
        ->and([$intSource, $arraySource, $spaceSource, $falseSource])->toBe([1, 1, 1, 1])
        ->and($intOut)->toContain('source is not a valid order source name')->toContain('Nothing was written')
        ->and($foreign)->toBe(1)->and($foreignOut)->toContain('not an aFinaEfaktura mapping export')
        ->and($this->repo->list($this->other->id(), 'test'))->toBe([]);
});

it('reports unchanged and updated rows and leaves config-managed mappings alone with exit code 1', function () {
    efakturaMapping($this->other, MappingDomains::LANGUAGE, 'sk', ['language' => 'sk']);
    efakturaMapping($this->other, MappingDomains::LANGUAGE, 'en', ['language' => 'sk']);
    efakturaMapping($this->other, MappingDomains::UNIT, '*', ['unit' => 'ks'], managedBy: 'config');
    $plan = ($this->transfer)()->plan($this->other, ['format' => MappingTransfer::FORMAT, 'version' => 1, 'mappings' => [
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'sk', 'value' => ['language' => 'sk']],
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'en', 'value' => ['language' => 'en']],
        ['domain' => MappingDomains::UNIT, 'key' => '*', 'value' => ['unit' => 'bal']],
        ['domain' => MappingDomains::VAT_RATE, 'key' => '*', 'value' => ['vat_rate' => 23]],
    ]]);

    [$code, $output] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => ($this->file)(['format' => MappingTransfer::FORMAT, 'version' => 1,
        'mappings' => array_map(static fn (array $r) => ['domain' => $r['domain'], 'key' => $r['key'], 'value' => $r['value']], $plan)])]);

    expect(array_column($plan, 'status'))->toBe([MappingTransfer::UNCHANGED, MappingTransfer::UPDATE, MappingTransfer::CONFLICT, MappingTransfer::CREATE])
        ->and($plan[3]['value'])->toBe(['vat_rate' => '23'])
        ->and($code)->toBe(1)
        ->and($output)->toContain('Managed by config')->toContain('2 mappings written')
        ->and($this->repo->getExact(new MappingQuery(MappingDomains::UNIT, '*', $this->other->id(), 'test'))->value)->toBe(['unit' => 'ks']);
});

it('warns about a source no mapping of the connection uses yet, on a dry run and on import, and still writes it', function () {
    efakturaMapping($this->other, MappingDomains::UNIT, '*', ['unit' => 'ks'], EFAKTURA_TEST_SOURCE);
    $file = ($this->file)(['format' => MappingTransfer::FORMAT, 'version' => 1, 'mappings' => [
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'sk', 'value' => ['language' => 'sk'], 'source' => 'demo-shp'],
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'en', 'value' => ['language' => 'en'], 'source' => 'demo-shp'],
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'sk', 'value' => ['language' => 'sk'], 'source' => EFAKTURA_TEST_SOURCE],
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'de', 'value' => ['language' => 'de']],
    ]]);

    [$dry, $dryOut] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => $file, '--dry-run' => true]);
    [$code, $out] = ($this->run)(new MappingsImportCommand(), ['connection' => $this->other->id(), 'file' => $file]);

    expect($dry)->toBe(0)
        ->and(substr_count($dryOut, 'uses the source demo-shp yet'))->toBe(1)
        ->and($dryOut)->not->toContain('uses the source ' . EFAKTURA_TEST_SOURCE)
        ->and($code)->toBe(0)
        ->and($out)->toContain('uses the source demo-shp yet')->toContain('4 mappings written')
        ->and(($this->transfer)()->unknownSources($this->other, [['source' => 'demo-shp'], ['source' => '']]))->toBe([]);
});

it('rolls the whole import back when a mapping changed between plan and apply', function () {
    $transfer = ($this->transfer)();
    efakturaMapping($this->other, MappingDomains::LANGUAGE, 'en', ['language' => 'sk']);
    $plan = $transfer->plan($this->other, ['format' => MappingTransfer::FORMAT, 'version' => 1, 'mappings' => [
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'sk', 'value' => ['language' => 'sk']],
        ['domain' => MappingDomains::LANGUAGE, 'key' => 'en', 'value' => ['language' => 'en']],
    ]]);
    efakturaMapping($this->other, MappingDomains::LANGUAGE, 'en', ['language' => 'de']);

    $e = efakturaCatch(fn () => $transfer->apply($this->other, $plan, 'tester'));

    expect($e)->toBeInstanceOf(MappingException::class)
        ->and($this->repo->getExact(new MappingQuery(MappingDomains::LANGUAGE, 'sk', $this->other->id(), 'test')))->toBeNull()
        ->and($this->repo->getExact(new MappingQuery(MappingDomains::LANGUAGE, 'en', $this->other->id(), 'test'))->value)->toBe(['language' => 'de']);
});

it('checks every stored mapping and exits with 1 on a broken one', function () {
    efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'sk', ['language' => 'sk']);
    [$ok, $okOut] = ($this->run)(new MappingsCheckCommand(), ['connection' => $this->connection->id()]);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:21', ['vat_rate' => '21'], EFAKTURA_TEST_SOURCE);
    [$bad, $badOut] = ($this->run)(new MappingsCheckCommand(), ['connection' => $this->connection->id()]);
    [$unknown] = ($this->run)(new MappingsCheckCommand(), ['connection' => 'no-such-connection']);

    expect($ok)->toBe(0)->and($okOut)->toContain('All 1 efaktura.sk mappings are valid')
        ->and($bad)->toBe(1)->and($badOut)->toContain('rate:21')->toContain(EFAKTURA_TEST_SOURCE)->toContain('tax.allowed_rates')
        ->and($unknown)->toBe(1);
});

it('has the fake refuse payment methods, languages and tax treatments outside a configured list', function () {
    $fake = FakeEfaktura::seeded();
    $client = efakturaClient($fake)['client'];
    $body = fn (array $extra = [], array $item = []) => ['customer' => ['name' => 'Example Buyer s.r.o.'],
        'items' => [$item + ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => 100, 'vat_rate' => 23]]] + $extra;

    $any = $client->post('/v1/agent/invoices', $body(['payment_method' => 'whatever', 'language' => 'xx'], ['tax_treatment' => 'anything']));
    $fake->switch('payment_method_values', 'bank_transfer, card')->switch('language_values', 'sk,en')->switch('tax_treatment_values', 'reverse_charge');
    $listed = $client->post('/v1/agent/invoices', $body(['payment_method' => 'card', 'language' => 'en'], ['tax_treatment' => 'reverse_charge']));
    $method = efakturaCatch(fn () => $client->post('/v1/agent/invoices', $body(['payment_method' => 'cash'])));
    $language = efakturaCatch(fn () => $client->post('/v1/agent/invoices', $body(['language' => 'de'])));
    $treatment = efakturaCatch(fn () => $client->post('/v1/agent/invoices', $body([], ['tax_treatment' => 'exempt'])));

    expect([$any->status, $listed->status])->toBe([201, 201])
        ->and($method)->toBeInstanceOf(ValidationFailed::class)->and($method->errorCode)->toBe('VALIDATION_PAYMENT_METHOD')
        ->and(array_keys($language->fields))->toBe(['language'])
        ->and(array_keys($treatment->fields))->toBe(['items[0].tax_treatment']);
});
