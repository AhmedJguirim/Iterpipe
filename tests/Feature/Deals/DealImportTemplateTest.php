<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Jobs\ProcessDealImportJob;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\DealImportService;
use App\Services\DealImportTemplate;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function () {
    Storage::fake('local');
    Carbon::setTestNow('2026-12-18 10:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->org->update(['currency' => Currency::Eur]);

    $this->importTemplate = function (): DatabaseNotification {
        $path = DealImportTemplate::forOrganization($this->org->id)->writeXlsx();
        Storage::disk('local')->put('deal-imports/t.xlsx', file_get_contents($path));
        unlink($path);

        DatabaseNotification::query()->delete();
        ProcessDealImportJob::dispatchSync('deal-imports/t.xlsx', $this->org->id, $this->user->id, ImportMode::CreateOnly);

        return DatabaseNotification::where('notifiable_id', $this->user->id)->sole();
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

it('has the headers of the deal import, without the id column', function () {
    expect(DealImportTemplate::forOrganization($this->org->id)->headers())->toBe(DealImportService::COLUMNS)
        ->and(DealImportTemplate::forOrganization($this->org->id)->headers())->not->toContain('id');
});

it('has the example row of the ticket', function () {
    $row = DealImportTemplate::forOrganization($this->org->id)->exampleRow();

    expect($row)->toHaveCount(16)
        ->and($row[0])->toBe('Website redesign')
        ->and($row[1])->toBe(12500.5)
        ->and(array_slice($row, 2, 3))->toBe(['EUR', 'Lead', 'Open'])
        ->and($row[5])->toBeInstanceOf(DateTimeInterface::class)
        ->and($row[5]->format('Y-m-d H:i:s'))->toBe('2027-01-18 00:00:00')
        ->and(array_slice($row, 6, 9))->toBe(array_fill(0, 9, ''))
        ->and($row[15])->toBe('Found at the trade fair');
});

it('writes typed cells that read back as the example row', function () {
    $path = DealImportTemplate::forOrganization($this->org->id)->writeXlsx();
    $rows = SimpleExcelReader::create($path, 'xlsx')->noHeaderRow()->take(2)->getRows()->values()->all();
    unlink($path);

    expect($rows[0])->toBe(DealImportService::COLUMNS)
        ->and($rows[1][0])->toBe('Website redesign')
        ->and($rows[1][1])->toBe(12500.5)
        ->and($rows[1][5])->toBeInstanceOf(DateTimeInterface::class)
        ->and($rows[1][15])->toBe('Found at the trade fair');
});

it('imports unchanged (a blank owner cell leaves the deal without an owner), and the formatted empty rows are ignored', function () {
    $notification = ($this->importTemplate)();
    $deal = Deal::forOrganization($this->org->id)->sole();

    expect($notification->data['title'])->toBe('Import complete')
        ->and($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and($deal->title)->toBe('Website redesign')
        ->and(PipelineStage::query()->withoutGlobalScopes()->whereKey($deal->pipeline_stage_id)->value('name'))->toBe('Lead')
        ->and($deal->status)->toBe(DealStatus::Open)
        ->and($deal->value)->toBe('12500.50')
        ->and($deal->expected_close_date->toDateString())->toBe('2027-01-18')
        ->and($deal->owner_id)->toBeNull()
        ->and($deal->created_by)->toBe($this->user->id)
        ->and($deal->contact_id)->toBeNull()
        ->and($deal->company_id)->toBeNull()
        ->and($deal->notes)->toBe('Found at the trade fair');
});

it('uses the renamed first open stage of the organization', function () {
    $lead = PipelineStage::query()->withoutGlobalScopes()->where('organization_id', $this->org->id)->where('name', 'Lead')->firstOrFail();
    $lead->update(['name' => 'New']);

    $template = DealImportTemplate::forOrganization($this->org->id);
    $notification = ($this->importTemplate)();

    expect($template->exampleRow()[3])->toBe('New')
        ->and($notification->data['body'])->toBe('Imported: 1 | Failed: 0');
});

it('formats the value as a number, the date as dd-mm-yyyy and every other column as text, empty rows included', function () {
    $path = DealImportTemplate::forOrganization($this->org->id)->writeXlsx();
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $styles = new SimpleXMLElement($zip->getFromName('xl/styles.xml'));
    $zip->close();
    unlink($path);

    $format = function (string $cell) use ($sheet, $styles): string|int {
        preg_match('/<c r="'.$cell.'"[^>]*? s="(\d+)"/', $sheet, $matches);

        if (! isset($matches[1])) {
            return 'no style';
        }

        $formatId = (int) $styles->cellXfs->xf[(int) $matches[1]]['numFmtId'];

        foreach ($styles->numFmts->numFmt ?? [] as $custom) {
            if ((int) $custom['numFmtId'] === $formatId) {
                return (string) $custom['formatCode'];
            }
        }

        return $formatId;
    };

    expect([
        'title, example' => $format('A2'),
        'title, last empty row' => $format('A1002'),
        'value, example' => $format('B2'),
        'value, last empty row' => $format('B1002'),
        'currency, example' => $format('C2'),
        'expected close date, example' => $format('F2'),
        'expected close date, last empty row' => $format('F1002'),
        'contact id, last empty row' => $format('J1002'),
        'company id, last empty row' => $format('M1002'),
        'notes, last empty row' => $format('P1002'),
    ])->toBe([
        'title, example' => 49,
        'title, last empty row' => 49,
        'value, example' => 0,
        'value, last empty row' => 'no style',
        'currency, example' => 49,
        'expected close date, example' => 'dd-mm-yyyy',
        'expected close date, last empty row' => 'dd-mm-yyyy',
        'contact id, last empty row' => 49,
        'company id, last empty row' => 49,
        'notes, last empty row' => 49,
    ]);
});

it('is returned by the download action to every role, a viewer included', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->org);

    Livewire::test(ListDeals::class)
        ->callAction('downloadTemplate')
        ->assertFileDownloaded('deals-import-template.xlsx');
})->with([OrganizationRole::Viewer, OrganizationRole::Member, OrganizationRole::Owner]);
