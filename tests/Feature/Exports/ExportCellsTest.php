<?php

use App\Enums\ExportFormat;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\User;
use App\Services\Exports\ExportCells;
use App\Services\Exports\ExportFileWriter;
use App\Services\Imports\TextPreservingExcelReader;
use Filament\Facades\Filament;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

it('writes the custom field of a contact the way a person reads it', function (string $type, ?array $options, mixed $stored, ExportFormat $format, string|int|float $expected) {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'type' => $type,
        'unique' => false,
        'options' => $options,
    ]);
    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'custom_field_values' => $stored === null ? [] : [$field->key => $stored],
    ]);

    $cell = ExportCells::customField($contact->fresh(), $field, $format);

    expect($cell)->toBe($expected);
})->with([
    'select label' => ['select', [['label' => 'Gold', 'value' => 'gold']], 'gold', ExportFormat::Xlsx, 'Gold'],
    'select that is no longer an option' => ['select', [['label' => 'Gold', 'value' => 'gold']], 'retired', ExportFormat::Csv, 'retired'],
    'multiselect labels' => ['multiselect', [['label' => 'PHP', 'value' => 'php'], ['label' => 'Vue', 'value' => 'vue']], ['php', 'vue'], ExportFormat::Xlsx, 'PHP; Vue'],
    'date' => ['date', null, '2026-03-16', ExportFormat::Xlsx, '16-03-2026'],
    'number in xlsx' => ['number', null, 25.5, ExportFormat::Xlsx, 25.5],
    'number in csv' => ['number', null, 25.5, ExportFormat::Csv, '25.5'],
    'whole number in csv' => ['number', null, 1500000, ExportFormat::Csv, '1500000'],
    'decimal string with zeros in csv' => ['number', null, '1500000.00', ExportFormat::Csv, '1500000'],
    'text' => ['text', null, 'hello', ExportFormat::Csv, 'hello'],
    'array stored in a text field' => ['text', null, ['a', 'b'], ExportFormat::Csv, 'a; b'],
    'empty value' => ['text', null, null, ExportFormat::Xlsx, ''],
    'yes' => ['boolean', null, true, ExportFormat::Csv, 'Yes'],
    'no' => ['boolean', null, false, ExportFormat::Xlsx, 'No'],
    'yes/no not set' => ['boolean', null, null, ExportFormat::Csv, ''],
    'money in a csv' => ['money', null, '1250.50', ExportFormat::Csv, '1250.50'],
    'money in an xlsx' => ['money', null, '1250.50', ExportFormat::Xlsx, 1250.5],
    'money zero in a csv' => ['money', null, '0.00', ExportFormat::Csv, '0.00'],
    'money not set' => ['money', null, null, ExportFormat::Csv, ''],
]);

it('writes the custom field of a company with the same code', function () {
    $field = CompanyCustomField::factory()->create([
        'organization_id' => $this->org->id,
        'type' => 'multiselect',
        'unique' => false,
        'options' => [['label' => 'Cloud', 'value' => 'cloud'], ['label' => 'Security', 'value' => 'security']],
    ]);
    $company = Company::factory()->create([
        'organization_id' => $this->org->id,
        'custom_field_values' => [$field->key => ['cloud', 'security']],
    ]);

    expect(ExportCells::customField($company->fresh(), $field, ExportFormat::Xlsx))->toBe('Cloud; Security');
});

it('guards a CSV cell that a spreadsheet app would evaluate', function (string $value, string $safe) {
    expect(ExportCells::csvSafe($value))->toBe($safe);
})->with([
    ['=1+1', "'=1+1"],
    ['@SUM(A1)', "'@SUM(A1)"],
    ['-cmd', "'-cmd"],
    ['+33 1 23', '+33 1 23'],
    ['-12.5', '-12.5'],
    ['Acme', 'Acme'],
]);

it('guards the headers and the text cells of a CSV only', function () {
    expect(ExportCells::headers(['=x', 'name'], ExportFormat::Csv))->toBe(["'=x", 'name'])
        ->and(ExportCells::headers(['=x', 'name'], ExportFormat::Xlsx))->toBe(['=x', 'name'])
        ->and(ExportCells::row(['=1', 5, 'a'], ExportFormat::Csv))->toBe(["'=1", 5, 'a'])
        ->and(ExportCells::row(['=1', 5, 'a'], ExportFormat::Xlsx))->toBe(['=1', 5, 'a']);
});

it('writes the header, then every record of every chunk in order, and counts them', function () {
    $path = tempnam(sys_get_temp_dir(), 'export-cells').'.xlsx';

    $count = ExportFileWriter::write(
        $path,
        ['name', 'rank'],
        [['Ann', 'Bob'], ['Cy']],
        fn (string $name): array => [$name, 7],
    );

    $rows = TextPreservingExcelReader::create($path, 'xlsx')->noHeaderRow()->getRows()->values()->all();
    unlink($path);

    expect($count)->toBe(3)
        ->and($rows)->toHaveCount(4)
        ->and($rows[0])->toBe(['name', 'rank'])
        ->and(array_column($rows, 0))->toBe(['name', 'Ann', 'Bob', 'Cy'])
        ->and($rows[1][1])->toBeNumeric()->not->toBeString();
});

it('starts a CSV with the UTF-8 BOM', function () {
    $path = tempnam(sys_get_temp_dir(), 'export-cells').'.csv';

    ExportFileWriter::write($path, ['name'], [['Hélène']], fn (string $name): array => [$name]);

    $contents = file_get_contents($path);
    unlink($path);

    expect($contents)->toStartWith("\xEF\xBB\xBFname\n")->toContain('Hélène');
});

it('writes a money amount as exact text in a CSV and as a number in an .xlsx', function (?string $value, ExportFormat $format, string|float $expected) {
    $cell = ExportCells::money($value, $format);

    expect($cell)->toBe($expected);
})->with([
    'null in a csv' => [null, ExportFormat::Csv, ''],
    'null in an xlsx' => [null, ExportFormat::Xlsx, ''],
    'decimal in a csv' => ['1234.50', ExportFormat::Csv, '1234.50'],
    'the largest value in a csv' => ['99999999.99', ExportFormat::Csv, '99999999.99'],
    'decimal in an xlsx' => ['1234.50', ExportFormat::Xlsx, 1234.5],
    'zero in a csv' => ['0.00', ExportFormat::Csv, '0.00'],
]);

it('writes a stored decimal with its exact digits', function (string $value, string $csv, string|float $xlsx) {
    expect(ExportCells::decimal($value, ExportFormat::Csv))->toBe($csv)
        ->and(ExportCells::decimal($value, ExportFormat::Xlsx))->toBe($xlsx);
})->with([
    'cents' => ['1250000.40', '1250000.4', 1250000.4],
    'whole' => ['1500000.00', '1500000', 1500000.0],
    'whole ending in zeros' => ['100.00', '100', 100.0],
    'zero' => ['0.00', '0', 0.0],
    '14 digits' => ['1234567890123.40', '1234567890123.4', 1234567890123.4],
    '15 digits' => ['1234567890123.45', '1234567890123.45', '1234567890123.45'],
    'the maximum' => ['9999999999999.99', '9999999999999.99', '9999999999999.99'],
]);

it('writes a number in a csv as the shortest text that reads back as the same number', function (int|float|string $value, string $expected) {
    expect(ExportCells::number($value, ExportFormat::Csv))->toBe($expected);
})->with([
    'one decimal above a million' => [1250000.4, '1250000.4'],
    'two decimals above a million' => [1234567.89, '1234567.89'],
    'eight digits' => [12345678.91, '12345678.91'],
    'two decimals below a million' => [250000.35, '250000.35'],
    'trillion with cents' => [1234567890123.45, '1234567890123.45'],
    'a text number_format cannot shorten' => [96426078954.90997, '96426078954.90997'],
    'numeric string with eight decimals' => ['1234567.12345678', '1234567.12345678'],
    'negative' => [-1250000.4, '-1250000.4'],
    'arithmetic noise, exact as stored' => [array_sum([0.1, 0.2]), '0.30000000000000004'],
    'a typed 0.3' => [0.3, '0.3'],
    'small, without an exponent' => [0.00003345, '0.00003345'],
    'thirty decimals' => [1.0E-30, '0.000000000000000000000000000001'],
    'more than thirty decimals' => [1.0E-31, '0'],
    'integer' => [100, '100'],
    'whole float' => [100.0, '100'],
    'zero' => [0.0, '0'],
    'negative zero' => [-0.0, '0'],
    'whole float at the integer shortcut limit' => [1.0E15, '1000000000000000'],
    'huge' => [1.0E22, '10000000000000000000000'],
    'huge negative' => [-1.0E22, '-10000000000000000000000'],
]);

it('keeps a number in an xlsx', function (int|float $value) {
    expect(ExportCells::number($value, ExportFormat::Xlsx))->toBe($value);
})->with([1250000.4, 100, -1250000.4, 0, 1.0E-12]);

it('gives a negative number no leading quote in a csv', function (float $value, string $expected) {
    $row = ExportCells::row([ExportCells::number($value, ExportFormat::Csv)], ExportFormat::Csv);

    expect($row)->toBe([$expected]);
})->with([
    'above a million' => [-1250000.4, '-1250000.4'],
    'written with an exponent by PHP' => [-0.0000001, '-0.0000001'],
    'huge' => [-1.0E22, '-10000000000000000000000'],
]);

it('writes a number the same whatever the float precision settings of PHP are', function (string $precision) {
    $precisionBefore = ini_set('precision', $precision);
    $serializeBefore = ini_set('serialize_precision', $precision);

    try {
        $cells = array_map(
            fn (float|string $value): string|int|float => ExportCells::number($value, ExportFormat::Csv),
            [1250000.4, '1250000.4', 96426078954.90997, 0.00003345, 1.0E15, 1.0E22],
        );
    } finally {
        ini_set('precision', $precisionBefore);
        ini_set('serialize_precision', $serializeBefore);
    }

    expect($cells)->toBe(['1250000.4', '1250000.4', '96426078954.90997', '0.00003345', '1000000000000000', '10000000000000000000000']);
})->with(['3', '17']);
