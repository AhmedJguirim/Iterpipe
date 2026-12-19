<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\ExportFormat;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\LostReason;
use App\Models\User;
use App\Services\ContactImportFileReader;
use App\Services\DealExportWriter;
use App\Services\DealImportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * @return list<array<string, mixed>>
 */
function dealRoundTripSnapshot(int $organizationId): array
{
    return Deal::forOrganization($organizationId)->orderBy('id')->get()
        ->map(fn (Deal $deal): array => $deal->only([
            'id', 'title', 'value', 'pipeline_stage_id', 'status', 'won_at', 'lost_at', 'lost_reason_id', 'lost_reason_note',
            'owner_id', 'contact_id', 'company_id', 'expected_close_date', 'notes', 'updated_at',
        ]))
        ->map(fn (array $attributes): array => array_map(fn (mixed $value): mixed => $value instanceof DateTimeInterface ? $value->format('c') : $value, $attributes))
        ->all();
}

beforeEach(function () {
    Storage::fake('local');
    Carbon::setTestNow('2026-12-18 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'owner@acme.test']);
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Eur, 'timezone' => 'Africa/Tunis']);
    $this->sam = User::factory()->create(['email' => 'sam@acme.test']);
    $this->org->members()->attach($this->sam, ['role' => OrganizationRole::Member->value]);

    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    $client = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']);
    $reason = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Too expensive']);
    $make = fn (array $attributes): Deal => Deal::factory()->create(['organization_id' => $this->org->id, 'created_by' => $this->owner->id, 'value' => null, 'expected_close_date' => null, 'notes' => null, ...$attributes]);

    $this->open = $make([
        'title' => '=Big deal', 'pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Negotiating')->id, 'value' => '1250.50',
        'contact_id' => $ana->id, 'company_id' => $client->id, 'owner_id' => $this->sam->id, 'expected_close_date' => '2027-01-31', 'notes' => "Line 1\nLine 2",
    ]);
    $this->won = $make(['title' => 'Won deal', 'pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Won')->id, 'status' => DealStatus::Won, 'won_at' => '2026-06-01 10:00:00']);
    $this->lost = $make([
        'title' => 'Lost deal', 'pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Lost')->id, 'status' => DealStatus::Lost, 'lost_at' => '2026-07-01 10:00:00',
        'lost_reason_id' => $reason->id, 'lost_reason_note' => 'Chose B',
    ]);
    $this->bare = $make(['title' => 'Bare deal']);

    $this->exportedRows = function (): array {
        $deals = Deal::forOrganization($this->org->id)->orderBy('id')
            ->with(['pipelineStage', 'lostReason', 'owner', 'contact' => fn ($query) => $query->withTrashed(), 'companyWithTrashed'])
            ->get();
        $path = Storage::disk('local')->path('deals-round-trip.xlsx');
        Storage::disk('local')->put('deals-round-trip.xlsx', '');

        (new DealExportWriter('Africa/Tunis', 'EUR'))->write($path, ExportFormat::Xlsx, [$deals]);

        return iterator_to_array((new ContactImportFileReader)->rows($path, 'xlsx'), false);
    };

    $this->process = function (array $rows, DealImportService $service, ImportMode $mode = ImportMode::UpdateOnly): array {
        $headers = array_shift($rows);
        $canonical = $service->canonicalHeaders($headers);

        return array_map(fn (array $row): array => $service->processRow(array_combine($canonical, array_pad($row, count($headers), ''))), $rows);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

it('imports the exported file back in update only and changes nothing', function () {
    $before = dealRoundTripSnapshot($this->org->id);
    $historyBefore = DealStageChange::query()->withoutGlobalScopes()->count();
    $rows = ($this->exportedRows)();
    $service = new DealImportService($this->org->id, $this->owner->id, null, ImportMode::UpdateOnly);

    Carbon::setTestNow('2026-12-20 10:00:00');
    $results = ($this->process)($rows, $service);

    expect($results)->toHaveCount(4)
        ->and(array_column($results, 'error'))->toBe([null, null, null, null])
        ->and($service->updatedDealsCount())->toBe(4)
        ->and(dealRoundTripSnapshot($this->org->id))->toBe($before)
        ->and(DealStageChange::query()->withoutGlobalScopes()->count())->toBe($historyBefore)
        ->and($service->ignoredColumns($rows[0]))->toBe([])
        ->and($service->duplicatedColumn($rows[0]))->toBeNull();
});

it('refuses every exported row as existing in create only', function () {
    $rows = ($this->exportedRows)();
    $service = new DealImportService($this->org->id, $this->owner->id);

    $results = ($this->process)($rows, $service, ImportMode::CreateOnly);

    expect(array_column($results, 'error'))->toBe([
        "A deal with id {$this->open->id} already exists.",
        "A deal with id {$this->won->id} already exists.",
        "A deal with id {$this->lost->id} already exists.",
        "A deal with id {$this->bare->id} already exists.",
    ])->and(Deal::forOrganization($this->org->id)->count())->toBe(4);
});

it('fixes the failed row of a re-import and imports it again', function () {
    $rows = ($this->exportedRows)();
    $headers = $rows[0];
    $stageAt = array_search('stage', $headers, true);
    $service = new DealImportService($this->org->id, $this->owner->id, null, ImportMode::UpdateOnly);

    $broken = $rows[1];
    $broken[$stageAt] = 'Pilot';

    expect(($this->process)([$headers, $broken], $service)[0])->toBe(['success' => false, 'error' => "No stage named 'Pilot' in the pipeline.", 'warning' => null]);

    $failedFile = [['_row_number', '_error', ...$headers], [1, "No stage named 'Pilot' in the pipeline.", ...array_replace($broken, [$stageAt => 'Discovery'])]];

    expect($service->ignoredColumns($failedFile[0]))->toBe([])
        ->and($service->duplicatedColumn($failedFile[0]))->toBeNull()
        ->and(($this->process)($failedFile, $service)[0])->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and($this->open->refresh()->pipeline_stage_id)->toBe(pipelineStageNamed($this->org->id, 'Discovery')->id);
});
