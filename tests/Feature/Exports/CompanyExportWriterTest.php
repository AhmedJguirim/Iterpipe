<?php

use App\Enums\CompanyIndustry;
use App\Enums\ExportFormat;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\User;
use App\Services\CompanyExportWriter;
use App\Services\Imports\TextPreservingExcelReader;
use Filament\Facades\Filament;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->field = fn (string $type, string $name, int $order, ?array $options = null): CompanyCustomField => CompanyCustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => $name,
        'type' => $type,
        'unique' => false,
        'order' => $order,
        'options' => $options,
    ]);

    $this->funding = ($this->field)('select', 'Funding', 1, [['label' => 'Seed', 'value' => 'seed'], ['label' => 'Series A', 'value' => 'series_a']]);
    $this->specialties = ($this->field)('multiselect', 'Specialties', 2, [['label' => 'PHP', 'value' => 'php'], ['label' => 'Vue', 'value' => 'vue']]);
    $this->founded = ($this->field)('date', 'Founded', 3);
    $this->band = ($this->field)('number', 'Headcount band', 4);

    $this->type = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client']);

    $this->acme = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Acme Corp',
        'website' => 'https://www.acme.com',
        'company_type_id' => $this->type->id,
        'phone' => '+33 1 23 45 67 89',
        'billing_email' => 'billing@acme.test',
        'industry' => CompanyIndustry::Software,
        'employees' => 120,
        'annual_revenue' => '1500000.50',
        'notes' => "Line 1\nLine 2",
        'address_id' => Address::factory()->create([
            'organization_id' => $this->org->id,
            'street' => '1 Main St',
            'city' => 'Lyon',
            'zip' => '69001',
            'country' => 'France',
        ])->id,
        'custom_field_values' => [
            $this->funding->key => 'series_a',
            $this->specialties->key => ['php', 'vue'],
            $this->founded->key => '2019-05-04',
            $this->band->key => 2.5,
        ],
    ]);
    $this->acme->contacts()->attach(collect(['Ann', 'Bob', 'Cid'])->map(fn (string $name): int => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => $name])->id)->all());
    Contact::query()->where('name', 'Cid')->first()->delete();

    $this->writer = fn (): CompanyExportWriter => new CompanyExportWriter(CompanyCustomField::forOrganization($this->org->id)->orderBy('order')->get());
    $this->load = fn (Company $company): Company => Company::query()->withCount('contacts')->with(['address', 'companyTypeWithTrashed'])->findOrFail($company->id);
});

it('names the columns like the import, then contacts, then the custom fields', function () {
    expect(($this->writer)()->headers())->toBe(['id', 'name', 'website', 'type', 'phone', 'billing email', 'industry', 'employees', 'annual revenue', 'street', 'city', 'zip', 'country', 'notes', 'owner', 'contacts', 'Funding', 'Specialties', 'Founded', 'Headcount band']);
});

it('writes the cells of a company as numbers in an xlsx', function () {
    expect(($this->writer)()->row(($this->load)($this->acme), ExportFormat::Xlsx))->toBe([
        $this->acme->id, 'Acme Corp', 'https://www.acme.com', 'Client', '+33 1 23 45 67 89', 'billing@acme.test', 'Software', 120, 1500000.5,
        '1 Main St', 'Lyon', '69001', 'France', "Line 1\nLine 2", '', 2, 'Series A', 'PHP; Vue', '04-05-2019', 2.5,
    ]);
});

it('writes the billing email at index 5, empty when the company has none', function () {
    $bare = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bare', 'billing_email' => null, 'custom_field_values' => []]);

    expect(($this->writer)()->headers()[5])->toBe('billing email')
        ->and(($this->writer)()->row(($this->load)($this->acme), ExportFormat::Xlsx)[5])->toBe('billing@acme.test')
        ->and(($this->writer)()->row(($this->load)($bare), ExportFormat::Xlsx)[5])->toBe('');
});

it('writes the numbers as text in a csv', function () {
    $row = ($this->writer)()->row(($this->load)($this->acme), ExportFormat::Csv);

    expect($row[0])->toBe($this->acme->id)
        ->and($row[1])->toBe('Acme Corp')
        ->and($row[7])->toBe('120')
        ->and($row[8])->toBe('1500000.5')
        ->and($row[15])->toBe(2)
        ->and($row[19])->toBe('2.5');
});

it('writes a number custom field above a million without float noise', function () {
    $this->acme->update(['custom_field_values' => [$this->band->key => 1250000.4]]);

    expect(($this->writer)()->row(($this->load)($this->acme), ExportFormat::Csv)[19])->toBe('1250000.4')
        ->and(($this->writer)()->row(($this->load)($this->acme), ExportFormat::Xlsx)[19])->toBe(1250000.4);
});

it('writes a whole annual revenue without decimals in a csv', function () {
    $this->acme->update(['annual_revenue' => '1500000.00']);

    expect(($this->writer)()->row(($this->load)($this->acme), ExportFormat::Csv)[8])->toBe('1500000');
});

it('writes the annual revenue with its exact amount', function (string $amount, string $csv, string|float $xlsx) {
    $this->acme->update(['annual_revenue' => $amount]);
    $company = ($this->load)($this->acme);

    expect(($this->writer)()->row($company, ExportFormat::Csv)[8])->toBe($csv)
        ->and(($this->writer)()->row($company, ExportFormat::Xlsx)[8])->toBe($xlsx);
})->with([
    'cents' => ['1250000.40', '1250000.4', 1250000.4],
    'zero' => ['0.00', '0', 0.0],
    'whole' => ['1500000.00', '1500000', 1500000.0],
    '15 digits' => ['1234567890123.45', '1234567890123.45', '1234567890123.45'],
    'the maximum' => ['9999999999999.99', '9999999999999.99', '9999999999999.99'],
]);

it('writes empty cells for a company with little data', function () {
    $bare = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bare', 'notes' => null, 'custom_field_values' => []]);

    $row = ($this->writer)()->row(($this->load)($bare), ExportFormat::Xlsx);

    expect($row)->toBe([$bare->id, 'Bare', '', '', '', '', '', '', '', '', '', '', '', '', '', 0, '', '', '', '']);
});

it('keeps the plain name of a deleted type', function () {
    $this->type->delete();

    expect(($this->writer)()->row(($this->load)($this->acme), ExportFormat::Xlsx)[3])->toBe('Client');
});

it('reads a deleted address as none', function () {
    $this->acme->address->delete();

    expect(array_slice(($this->writer)()->row(($this->load)($this->acme), ExportFormat::Xlsx), 9, 4))->toBe(['', '', '', '']);
});

it('keeps a text that starts like a formula safe', function () {
    $tricky = Company::factory()->create(['organization_id' => $this->org->id, 'name' => '=1+1', 'billing_email' => '=cmd@acme.test', 'notes' => '@home', 'custom_field_values' => []]);

    $csv = ($this->writer)()->row(($this->load)($tricky), ExportFormat::Csv);
    $xlsx = ($this->writer)()->row(($this->load)($tricky), ExportFormat::Xlsx);

    expect($csv[1])->toBe("'=1+1")
        ->and($csv[5])->toBe("'=cmd@acme.test")
        ->and($csv[13])->toBe("'@home")
        ->and($xlsx[1])->toBe('=1+1')
        ->and($xlsx[5])->toBe('=cmd@acme.test')
        ->and(($this->writer)()->headers(ExportFormat::Csv)[1])->toBe('name');
});

it('writes the header and the companies of every chunk to an xlsx and a csv', function (ExportFormat $format) {
    $path = tempnam(sys_get_temp_dir(), 'company-export').'.'.$format->value;
    $other = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Other', 'custom_field_values' => []]);

    $count = ($this->writer)()->write($path, $format, [[($this->load)($this->acme)], [($this->load)($other)]]);
    $contents = file_get_contents($path);
    $rows = TextPreservingExcelReader::create($path, $format->value)->noHeaderRow()->getRows()->values()->all();
    unlink($path);

    expect($count)->toBe(2)
        ->and($rows)->toHaveCount(3)
        ->and($rows[0])->toBe(($this->writer)()->headers($format))
        ->and(array_column($rows, 1))->toBe(['name', 'Acme Corp', 'Other'])
        ->and(array_map('strval', array_column($rows, 0)))->toBe(['id', (string) $this->acme->id, (string) $other->id]);

    if ($format === ExportFormat::Csv) {
        expect($contents)->toStartWith("\xEF\xBB\xBFid,name,website,type,phone,\"billing email\",industry,employees,");
    }
})->with([ExportFormat::Xlsx, ExportFormat::Csv]);

it('quotes the multi-select values in the csv, so no field holds a bare semicolon', function () {
    $path = tempnam(sys_get_temp_dir(), 'export-test').'.csv';

    ($this->writer)()->write($path, ExportFormat::Csv, [[($this->load)($this->acme)]]);
    $contents = file_get_contents($path);
    unlink($path);

    $unquoted = preg_replace('/"(?:[^"]|"")*"/', '', $contents);

    expect($contents)->toContain('"PHP; Vue"')
        ->and($unquoted)->not->toContain(';');
});
