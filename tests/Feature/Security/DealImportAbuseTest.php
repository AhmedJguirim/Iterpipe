<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\LostReason;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\DealImportService;
use App\Services\Deals\DefaultPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow('2026-12-18 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'owner@acme.test']);
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Eur]);
    $this->sam = User::factory()->create(['email' => 'sam@acme.test']);
    $this->org->members()->attach($this->sam, ['role' => OrganizationRole::Member->value]);

    $this->rival = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'rival@globex.test']);
    $this->globex = $this->rival->personalOrganization();
    $pipeline = DefaultPipeline::ensureFor($this->globex);
    PipelineStage::create(['organization_id' => $this->globex->id, 'pipeline_id' => $pipeline->id, 'name' => 'Pilot', 'type' => DealStatus::Open, 'color' => 'gray', 'position' => 7, 'probability' => 5]);
    $this->globexContact = Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'zed@globex.test']);
    $this->globexCompany = Company::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Corp']);
    $this->globexDeal = Deal::factory()->create(['organization_id' => $this->globex->id, 'title' => 'Globex deal', 'contact_id' => $this->globexContact->id, 'company_id' => $this->globexCompany->id]);
    LostReason::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Budget cut']);

    $this->import = fn (array $row, ImportMode $mode = ImportMode::CreateOnly): array => (new DealImportService($this->org->id, $this->owner->id, null, $mode))->processRow($row);
    $this->fails = fn (string $message): array => ['success' => false, 'error' => $message, 'warning' => null];
    $this->globexSnapshot = fn (): array => [
        Deal::forOrganization($this->globex->id)->orderBy('id')->get()->toArray(),
        Contact::forOrganization($this->globex->id)->withTrashed()->orderBy('id')->get()->toArray(),
        Company::forOrganization($this->globex->id)->withTrashed()->orderBy('id')->get()->toArray(),
    ];
});

afterEach(function () {
    Carbon::setTestNow();
});

it('reads another organization as not found, and changes nothing of it', function () {
    $before = ($this->globexSnapshot)();
    $mine = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => null, 'company_id' => null]);
    $ownContact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $ownCompany = Company::factory()->create(['organization_id' => $this->org->id]);
    $mine->update(['contact_id' => $ownContact->id, 'company_id' => $ownCompany->id]);
    $historyBefore = DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $this->globexDeal->id)->count();

    $rows = [
        ['id' => (string) $this->globexDeal->id, 'title' => 'Hijack'],
        ['title' => 'A', 'contact id' => (string) $this->globexContact->id],
        ['title' => 'B', 'company id' => (string) $this->globexCompany->id],
        ['title' => 'C', 'contact email' => 'zed@globex.test'],
        ['title' => 'D', 'stage' => 'Pilot'],
        ['title' => 'E', 'status' => 'Lost', 'lost reason' => 'Budget cut'],
        ['title' => 'F', 'owner' => 'rival@globex.test'],
        ['title' => 'G', 'contact' => $this->globexContact->name],
        ['title' => 'H', 'company' => 'Globex Corp'],
        ['id' => (string) $mine->id, 'contact id' => (string) $this->globexContact->id, 'company id' => (string) $this->globexCompany->id],
    ];
    $contactLeftOut = ' The deal was imported without this contact.';
    $companyLeftOut = ' The deal was imported without this company.';
    $expectedErrors = [
        "No deal with id {$this->globexDeal->id}.",
        null,
        null,
        null,
        "No stage named 'Pilot' in the pipeline.",
        "No lost reason named 'Budget cut'. Add it on the Lost reasons page first.",
        "No member of this organization has the email 'rival@globex.test'.",
        null,
        null,
        null,
    ];
    $expectedWarnings = [
        null,
        "No contact with id {$this->globexContact->id}.{$contactLeftOut}",
        "No company with id {$this->globexCompany->id}.{$companyLeftOut}",
        "No contact with email 'zed@globex.test'.{$contactLeftOut}",
        null,
        null,
        null,
        "No contact named {$this->globexContact->name}.{$contactLeftOut}",
        "No company named Globex Corp.{$companyLeftOut}",
        "No contact with id {$this->globexContact->id}.{$contactLeftOut} No company with id {$this->globexCompany->id}.{$companyLeftOut}",
    ];

    $results = array_map(fn (array $row): array => ($this->import)($row, ImportMode::CreateAndUpdate), $rows);
    $unknownId = ($this->import)(['title' => 'Z', 'contact id' => '987654'], ImportMode::CreateAndUpdate);

    expect(array_column($results, 'error'))->toBe($expectedErrors)
        ->and(array_column($results, 'warning'))->toBe($expectedWarnings)
        ->and($unknownId['warning'])->toBe('No contact with id 987654.'.$contactLeftOut)
        ->and(($this->globexSnapshot)())->toBe($before)
        ->and(Deal::forOrganization($this->org->id)->count())->toBe(7)
        ->and($mine->refresh()->contact_id)->toBe($ownContact->id)
        ->and($mine->company_id)->toBe($ownCompany->id)
        ->and(Deal::forOrganization($this->org->id)->where(fn ($query) => $query->whereIn('contact_id', [$this->globexContact->id])->orWhereIn('company_id', [$this->globexCompany->id]))->count())->toBe(0)
        ->and(DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $this->globexDeal->id)->count())->toBe($historyBefore);
});

it('never trusts the organization or the creator of the file', function () {
    $result = ($this->import)([
        'title' => 'Forged', 'organization id' => (string) $this->globex->id, 'organization_id' => (string) $this->globex->id,
        'created by' => (string) $this->sam->id, 'created_by' => (string) $this->sam->id, 'won_at' => '2020-01-01 09:00:00', 'position' => '1', 'status' => 'Won',
    ]);

    $deal = Deal::forOrganization($this->org->id)->where('title', 'Forged')->sole();

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and($deal->organization_id)->toBe($this->org->id)
        ->and($deal->created_by)->toBe($this->owner->id)
        ->and($deal->won_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
        ->and($deal->lost_at)->toBeNull()
        ->and($deal->position)->toBeNull()
        ->and(Deal::forOrganization($this->globex->id)->count())->toBe(1);
});

it('stores a spreadsheet formula as plain text', function () {
    $title = '=HYPERLINK("http://x","y")';
    $notes = "+cmd|' /c calc'!A0";

    $result = ($this->import)(['title' => $title, 'notes' => $notes]);

    $deal = Deal::forOrganization($this->org->id)->sole();

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and($deal->title)->toBe($title)
        ->and($deal->notes)->toBe($notes);
});

it('fails an oversized cell on its own row and imports the next row', function () {
    $service = new DealImportService($this->org->id, $this->owner->id);
    $longName = str_repeat('n', 256);

    $results = [
        $service->processRow(['title' => str_repeat('t', 256)]),
        $service->processRow(['title' => 'Two', 'contact' => $longName]),
        $service->processRow(['title' => 'Three', 'company' => $longName]),
        $service->processRow(['title' => 'Four', 'company website' => $longName, 'company' => 'x']),
        $service->processRow(['title' => 'Five', 'notes' => str_repeat('n', 65536)]),
        $service->processRow(['title' => 'Six', 'lost reason note' => 'x', 'status' => 'Lost', 'owner' => $longName]),
        $service->processRow(['title' => 'OK']),
    ];

    expect(array_column($results, 'error'))->toBe([
        "The title can't be longer than 255 characters.",
        "Invalid value for field 'contact': ".Str::limit($longName, 50),
        "Invalid value for field 'company': ".Str::limit($longName, 50),
        "Invalid value for field 'company website': ".Str::limit($longName, 50),
        "The notes can't be longer than 65535 characters.",
        "Invalid value for field 'owner': ".Str::limit($longName, 50),
        null,
    ])->and(Deal::forOrganization($this->org->id)->pluck('title')->all())->toBe(['OK']);
});

it('stores notes of exactly 65535 characters', function () {
    expect(($this->import)(['title' => 'Long', 'notes' => str_repeat('n', 65535)])['success'])->toBeTrue()
        ->and(mb_strlen(Deal::forOrganization($this->org->id)->sole()->notes))->toBe(65535);
});

it('never throws on huge ids and fails those rows', function () {
    $huge = '99999999999999999999';

    $results = [
        ($this->import)(['title' => 'A', 'contact id' => $huge]),
        ($this->import)(['title' => 'B', 'company id' => $huge]),
        ($this->import)(['id' => $huge], ImportMode::UpdateOnly),
        ($this->import)(['id' => '9223372036854775808'], ImportMode::CreateAndUpdate),
        ($this->import)(['title' => 'C', 'value' => '1e30']),
    ];

    expect(array_column($results, 'error'))->toBe([
        "Invalid value for field 'contact id': {$huge}",
        "Invalid value for field 'company id': {$huge}",
        "Invalid value for field 'id': {$huge}",
        "Invalid value for field 'id': 9223372036854775808",
        "Invalid value for field 'value': 1e30",
    ])->and(Deal::forOrganization($this->org->id)->count())->toBe(0);
});

it('treats padded and look-alike ids as invalid, not as the id they contain', function () {
    $mine = Deal::factory()->create(['organization_id' => $this->org->id, 'title' => 'Mine']);
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $results = [
        ($this->import)(['id' => "{$mine->id}\n"], ImportMode::UpdateOnly),
        ($this->import)(['id' => "{$mine->id}.0", 'title' => 'X'], ImportMode::UpdateOnly),
        ($this->import)(['id' => "0{$mine->id}x", 'title' => 'X'], ImportMode::UpdateOnly),
        ($this->import)(['title' => 'P', 'contact id' => "{$contact->id}abc"]),
    ];

    expect(array_column($results, 'success'))->toBe([true, false, false, false])
        ->and($mine->refresh()->title)->toBe('Mine')
        ->and(Deal::forOrganization($this->org->id)->where('title', 'P')->exists())->toBeFalse();
});

it('does not read the SQL of a name as SQL', function () {
    $payload = "x' OR '1'='1";
    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana']);

    $results = [
        ($this->import)(['title' => 'A', 'contact' => $payload]),
        ($this->import)(['title' => 'B', 'company' => $payload]),
        ($this->import)(['title' => 'C', 'lost reason' => $payload, 'status' => 'Lost']),
        ($this->import)(['title' => 'D', 'contact email' => $payload]),
        ($this->import)(['title' => 'E', 'stage' => $payload]),
    ];

    expect(array_column($results, 'success'))->toBe([true, true, false, true, false])
        ->and(array_column($results, 'warning'))->toBe([
            "No contact named {$payload}. The deal was imported without this contact.",
            "No company named {$payload}. The deal was imported without this company.",
            null,
            "No contact with email '".mb_strtolower($payload)."'. The deal was imported without this contact.",
            null,
        ])
        ->and($contact->refresh()->name)->toBe('Ana')
        ->and(Deal::forOrganization($this->org->id)->where(fn ($query) => $query->whereNotNull('contact_id')->orWhereNotNull('company_id'))->count())->toBe(0)
        ->and(Deal::forOrganization($this->org->id)->pluck('title')->sort()->values()->all())->toBe(['A', 'B', 'D']);
});

it('strips null bytes from every cell before it reads or stores it', function () {
    $result = ($this->import)(['title' => "Fo\0o", 'notes' => "No\0tes", 'stage' => "Disc\0overy"]);

    $deal = Deal::forOrganization($this->org->id)->sole();

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and($deal->title)->toBe('Foo')
        ->and($deal->notes)->toBe('Notes')
        ->and($deal->pipeline_stage_id)->toBe(pipelineStageNamed($this->org->id, 'Discovery')->id);
});

it('never lets an update row back-date or rewrite the dates of an existing deal', function () {
    $mine = Deal::factory()->create([
        'organization_id' => $this->org->id, 'created_by' => $this->owner->id, 'title' => 'Mine',
        'pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Won')->id, 'status' => DealStatus::Won, 'won_at' => '2026-06-01 10:00:00', 'lost_at' => null,
    ]);
    $historyBefore = DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $mine->id)->count();

    $result = ($this->import)([
        'id' => (string) $mine->id, 'status' => 'Won', 'won at' => '01-01-1971 00:00', 'lost at' => '01-01-1971 00:00',
    ], ImportMode::CreateAndUpdate);

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and($mine->refresh()->won_at->toDateTimeString())->toBe('2026-06-01 10:00:00')
        ->and($mine->lost_at)->toBeNull()
        ->and(DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $mine->id)->count())->toBe($historyBefore);
});

it('fails the row, never throws, on a 300-character or SQL-shaped date cell, and imports the next row', function () {
    $long = str_repeat('1', 300);
    $sql = "2026-01-01'; DROP TABLE deals;--";

    expect(($this->import)(['title' => 'X', 'status' => 'Won', 'won at' => $long]))->toBe(($this->fails)("Invalid value for field 'won at': ".Str::limit($long, 50)))
        ->and(($this->import)(['title' => 'Y', 'status' => 'Won', 'won at' => $sql]))->toBe(($this->fails)("Invalid value for field 'won at': ".Str::limit($sql, 50)))
        ->and(Deal::forOrganization($this->org->id)->whereIn('title', ['X', 'Y'])->count())->toBe(0)
        ->and(($this->import)(['title' => 'Z', 'status' => 'Won', 'won at' => '01-06-2026 10:00']))->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and(Deal::forOrganization($this->org->id)->where('title', 'Z')->sole()->won_at->toDateTimeString())->toBe('2026-06-01 10:00:00');
});

it('never lets an update row back-date the creation of an existing deal', function () {
    $mine = Deal::factory()->create(['organization_id' => $this->org->id, 'created_by' => $this->owner->id, 'title' => 'Mine', 'created_at' => '2026-05-01 10:00:00']);
    $historyBefore = DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $mine->id)->count();

    $result = ($this->import)(['id' => (string) $mine->id, 'title' => 'Same', 'created at' => '01-01-1971 00:00'], ImportMode::CreateAndUpdate);

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and($mine->refresh()->created_at->toDateTimeString())->toBe('2026-05-01 10:00:00')
        ->and(DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $mine->id)->count())->toBe($historyBefore);
});

it('fails the row, never throws, on a 300-character or SQL-shaped creation date cell, and imports the next row', function () {
    $long = str_repeat('1', 300);
    $sql = "2026-01-01'; DROP TABLE deals;--";

    expect(($this->import)(['title' => 'X', 'created at' => $long]))->toBe(($this->fails)("Invalid value for field 'created at': ".Str::limit($long, 50)))
        ->and(($this->import)(['title' => 'Y', 'created at' => $sql]))->toBe(($this->fails)("Invalid value for field 'created at': ".Str::limit($sql, 50)))
        ->and(Deal::forOrganization($this->org->id)->whereIn('title', ['X', 'Y'])->count())->toBe(0)
        ->and(($this->import)(['title' => 'Z', 'created at' => '01-06-2026 10:00']))->toBe(['success' => true, 'error' => null, 'warning' => null])
        ->and(Deal::forOrganization($this->org->id)->where('title', 'Z')->sole()->created_at->toDateTimeString())->toBe('2026-06-01 10:00:00');
});
