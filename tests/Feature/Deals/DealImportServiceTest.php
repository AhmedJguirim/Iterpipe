<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Jobs\ResyncContactSegments;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\LostReason;
use App\Models\PipelineStage;
use App\Models\Segment;
use App\Models\Task;
use App\Models\User;
use App\Services\DealImportService;
use App\Support\CsvDialect;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Carbon::setTestNow('2026-12-18 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'owner@acme.test']);
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Eur]);
    $this->sam = User::factory()->create(['email' => 'sam@acme.test']);
    $this->org->members()->attach($this->sam, ['role' => OrganizationRole::Member->value]);

    $this->makeDeal = fn (array $attributes = []): Deal => Deal::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->owner->id,
        'value' => null,
        'expected_close_date' => null,
        'notes' => null,
        ...$attributes,
    ]);
    $this->service = fn (ImportMode $mode = ImportMode::CreateOnly, ?CsvDialect $dialect = null): DealImportService => new DealImportService($this->org->id, $this->owner->id, $dialect, $mode);
    $this->import = fn (array $row, ImportMode $mode = ImportMode::CreateOnly, ?CsvDialect $dialect = null): array => ($this->service)($mode, $dialect)->processRow($row);
    $this->dealTitled = fn (string $title): ?Deal => Deal::forOrganization($this->org->id)->where('title', $title)->first();
    $this->stageName = fn (Deal $deal): string => PipelineStage::query()->withoutGlobalScopes()->whereKey($deal->pipeline_stage_id)->value('name');
    $this->ok = ['success' => true, 'error' => null, 'warning' => null];
    $this->fails = fn (string $message): array => ['success' => false, 'error' => $message, 'warning' => null];
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates a deal from a Pipedrive-shaped row', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    $client = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']);
    $ana->companies()->attach($client);

    $result = ($this->import)([
        'title' => 'Website redesign', 'value' => '12500.50', 'stage' => 'Proposal Sent', 'status' => '',
        'owner' => 'sam@acme.test', 'contact email' => 'ANA@client.test', 'expected close date' => '31-01-2027',
    ]);

    $deal = ($this->dealTitled)('Website redesign');

    expect($result)->toBe($this->ok)
        ->and(($this->stageName)($deal))->toBe('Proposal Sent')
        ->and($deal->status)->toBe(DealStatus::Open)
        ->and($deal->value)->toBe('12500.50')
        ->and($deal->owner_id)->toBe($this->sam->id)
        ->and($deal->contact_id)->toBe($ana->id)
        ->and($deal->company_id)->toBe($client->id)
        ->and($deal->expected_close_date->toDateString())->toBe('2027-01-31')
        ->and($deal->created_by)->toBe($this->owner->id)
        ->and($deal->organization_id)->toBe($this->org->id);

    $changes = DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $deal->id)->get();

    expect($changes)->toHaveCount(1)
        ->and($changes->first()->from_pipeline_stage_id)->toBeNull()
        ->and($changes->first()->to_pipeline_stage_id)->toBe($deal->pipeline_stage_id)
        ->and($changes->first()->changed_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
});

it('reads the numbers and dates of a European file', function () {
    $result = ($this->import)(['title' => 'Euro deal', 'value' => '1250,50', 'expected close date' => '31/01/2027'], dialect: new CsvDialect(';'));

    $deal = ($this->dealTitled)('Euro deal');

    expect($result)->toBe($this->ok)
        ->and($deal->value)->toBe('1250.50')
        ->and($deal->expected_close_date->toDateString())->toBe('2027-01-31');
});

it('resolves the stage and the status of a new deal', function (string $stage, string $status, string $expectedStage, DealStatus $expectedStatus) {
    $result = ($this->import)(['title' => 'S', 'stage' => $stage, 'status' => $status]);

    $deal = ($this->dealTitled)('S');

    expect($result)->toBe($this->ok)
        ->and(($this->stageName)($deal))->toBe($expectedStage)
        ->and($deal->status)->toBe($expectedStatus)
        ->and($deal->won_at?->toDateTimeString())->toBe($expectedStatus === DealStatus::Won ? '2026-12-18 10:00:00' : null)
        ->and($deal->lost_at?->toDateTimeString())->toBe($expectedStatus === DealStatus::Lost ? '2026-12-18 10:00:00' : null);
})->with([
    'blank and blank' => ['', '', 'Lead', DealStatus::Open],
    'a won status wins over an open stage' => ['Negotiating', 'won', 'Won', DealStatus::Won],
    'a lost status wins over an open stage' => ['Negotiating', 'LOST', 'Lost', DealStatus::Lost],
    'the stage alone decides' => ['won', '', 'Won', DealStatus::Won],
    'an open status and an open stage' => ['Negotiating', 'Open', 'Negotiating', DealStatus::Open],
]);

it('refuses a stage or a status that does not fit', function (string $stage, string $status, string $message) {
    $result = ($this->import)(['title' => 'S', 'stage' => $stage, 'status' => $status]);

    expect($result)->toBe(($this->fails)($message))
        ->and(($this->dealTitled)('S'))->toBeNull();
})->with([
    'a closed stage with an open status' => ['Won', 'Open', "The stage 'Won' is not an open stage, but the status is Open."],
    'an unknown stage' => ['Pilot', '', "No stage named 'Pilot' in the pipeline."],
    'an unknown status' => ['', 'deleted', "Invalid value for field 'status': deleted"],
    'a dash stage' => ['-', '', "The 'stage' column can't be cleared."],
]);

it('refuses a dash in the title, status and currency, and reads the stage of another organization as unknown', function (string $column) {
    $result = ($this->import)(['title' => 'S', $column => '-']);

    expect($result)->toBe(($this->fails)("The '{$column}' column can't be cleared."));
})->with(['title', 'status', 'currency']);

it('moves a won deal back to Lead when the status is Open, and drops its date', function () {
    $deal = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Won')->id, 'status' => DealStatus::Won, 'won_at' => '2026-06-01 10:00:00']);

    $result = ($this->import)(['id' => (string) $deal->id, 'status' => 'Open'], ImportMode::UpdateOnly);

    $deal->refresh();

    expect($result)->toBe($this->ok)
        ->and(($this->stageName)($deal))->toBe('Lead')
        ->and($deal->status)->toBe(DealStatus::Open)
        ->and($deal->won_at)->toBeNull();
});

it('keeps the open stage of an open deal on an Open status and the stage of a deal without a status', function () {
    $deal = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Negotiating')->id]);

    expect(($this->import)(['id' => (string) $deal->id, 'status' => 'Open'], ImportMode::UpdateOnly))->toBe($this->ok)
        ->and(($this->stageName)($deal->refresh()))->toBe('Negotiating')
        ->and(($this->import)(['id' => (string) $deal->id, 'title' => 'Renamed'], ImportMode::UpdateOnly))->toBe($this->ok)
        ->and(($this->stageName)($deal->refresh()))->toBe('Negotiating')
        ->and($deal->title)->toBe('Renamed');
});

it('keeps the won date of a deal that stays won, and writes no history', function () {
    $deal = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Won')->id, 'status' => DealStatus::Won, 'won_at' => '2026-06-01 10:00:00']);
    $historyBefore = DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $deal->id)->count();

    $result = ($this->import)([
        'id' => (string) $deal->id, 'stage' => 'Won', 'status' => 'Won', 'won at' => '01-01-2020 09:00',
    ], ImportMode::UpdateOnly);

    expect($result)->toBe($this->ok)
        ->and($deal->refresh()->won_at->toDateTimeString())->toBe('2026-06-01 10:00:00')
        ->and(DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $deal->id)->count())->toBe($historyBefore);
});

it('reads the lost reason of a lost deal', function () {
    $tooExpensive = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Too expensive']);
    LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old reason'])->delete();

    $result = ($this->import)(['title' => 'L', 'status' => 'Lost', 'lost reason' => 'too expensive', 'lost reason note' => 'Chose B']);

    $deal = ($this->dealTitled)('L');

    expect($result)->toBe($this->ok)
        ->and($deal->lost_reason_id)->toBe($tooExpensive->id)
        ->and($deal->lost_reason_note)->toBe('Chose B');
});

it('refuses a lost reason it can not give', function (string $status, string $reason, string $note, string $message) {
    LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Too expensive']);
    LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old reason'])->delete();
    $globex = User::factory()->onboardingCompleted()->withPersonalOrganization()->create()->personalOrganization();
    LostReason::factory()->create(['organization_id' => $globex->id, 'name' => 'Budget cut']);

    $result = ($this->import)(['title' => 'L', 'status' => $status, 'lost reason' => $reason, 'lost reason note' => str_replace('{long}', str_repeat('a', 1001), $note)]);

    expect($result)->toBe(($this->fails)($message))
        ->and(($this->dealTitled)('L'))->toBeNull();
})->with([
    'a deleted reason' => ['Lost', 'Old reason', '', "No lost reason named 'Old reason'. Add it on the Lost reasons page first."],
    'a reason of another organization' => ['Lost', 'Budget cut', '', "No lost reason named 'Budget cut'. Add it on the Lost reasons page first."],
    'a reason on an open deal' => ['Open', 'Too expensive', '', 'A lost reason can only be given to a lost deal.'],
    'a note on a deal without a status' => ['', '', 'Why', 'A lost reason can only be given to a lost deal.'],
    'a note of 1001 characters' => ['Lost', '', '{long}', "The lost reason note can't be longer than 1000 characters."],
]);

it('accepts a note of exactly 1000 characters and clears reason and note with a dash', function () {
    $reason = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Too expensive']);

    expect(($this->import)(['title' => 'L', 'status' => 'Lost', 'lost reason note' => str_repeat('n', 1000)]))->toBe($this->ok);

    $deal = ($this->dealTitled)('L');
    $deal->update(['lost_reason_id' => $reason->id]);

    expect(($this->import)(['id' => (string) $deal->id, 'status' => 'Lost', 'lost reason' => '-', 'lost reason note' => '-'], ImportMode::UpdateOnly))->toBe($this->ok)
        ->and($deal->refresh()->lost_reason_id)->toBeNull()
        ->and($deal->lost_reason_note)->toBeNull();
});

it('keeps the deleted reason of a lost deal on re-import, and refuses it for another deal', function () {
    $old = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old reason']);
    $deal = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Lost')->id, 'status' => DealStatus::Lost, 'lost_at' => '2026-06-01 10:00:00', 'lost_reason_id' => $old->id]);
    $other = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Lost')->id, 'status' => DealStatus::Lost, 'lost_at' => '2026-06-01 10:00:00']);
    $old->delete();

    expect(($this->import)(['id' => (string) $deal->id, 'status' => 'Lost', 'lost reason' => 'Old reason'], ImportMode::UpdateOnly))->toBe($this->ok)
        ->and($deal->refresh()->lost_reason_id)->toBe($old->id)
        ->and(($this->import)(['id' => (string) $other->id, 'status' => 'Lost', 'lost reason' => 'Old reason'], ImportMode::UpdateOnly))
        ->toBe(($this->fails)("No lost reason named 'Old reason'. Add it on the Lost reasons page first."))
        ->and($other->refresh()->lost_reason_id)->toBeNull();
});

it('checks the title, value, currency and expected close date', function (string $title, string $value, string $currency, string $date, ?string $error) {
    $result = ($this->import)(['title' => str_replace(['{256}'], [str_repeat('t', 256)], $title), 'value' => $value, 'currency' => $currency, 'expected close date' => $date]);

    expect($result)->toBe($error === null ? $this->ok : ($this->fails)($error));

    if ($error === null) {
        expect(Deal::forOrganization($this->org->id)->count())->toBe(1);
    } else {
        expect(Deal::forOrganization($this->org->id)->count())->toBe(0);
    }
})->with([
    'no title' => ['', '10', '', '', 'Title is required.'],
    'a title of 256 characters' => ['{256}', '', '', '', "The title can't be longer than 255 characters."],
    'a value over the limit' => ['T', '100000000', '', '', "Invalid value for field 'value': 100000000"],
    'a negative value' => ['T', '-5', '', '', "Invalid value for field 'value': -5"],
    'three decimals' => ['T', '10.555', '', '', "Invalid value for field 'value': 10.555"],
    'the largest value and a lowercase currency' => ['T', '99999999.99', 'eur', '', null],
    'another currency' => ['T', '10', 'USD', '', 'This value is in USD, but deals are in EUR. Convert the value, then write EUR or leave the currency blank.'],
    'a currency that is no code' => ['T', '10', 'dollars', '', "Invalid value for field 'currency': dollars"],
    'an impossible date' => ['T', '', '', '31-02-2027', "Invalid value for field 'expected close date': 31-02-2027"],
]);

it('stores the largest value and a title of 255 characters', function () {
    expect(($this->import)(['title' => str_repeat('t', 255), 'value' => '99999999.99']))->toBe($this->ok)
        ->and(Deal::forOrganization($this->org->id)->sole()->value)->toBe('99999999.99');
});

it('keeps what a blank cell leaves and clears what a dash names, on update', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    $client = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']);
    $deal = ($this->makeDeal)([
        'value' => '500.00', 'expected_close_date' => '2027-03-01', 'notes' => 'Call back', 'contact_id' => $ana->id,
        'company_id' => $client->id, 'owner_id' => $this->sam->id,
    ]);

    $result = ($this->import)([
        'id' => (string) $deal->id, 'value' => '', 'expected close date' => '-', 'notes' => '-', 'contact email' => '-', 'company' => '-', 'owner' => '-',
    ], ImportMode::UpdateOnly);

    $deal->refresh();

    expect($result)->toBe($this->ok)
        ->and($deal->value)->toBe('500.00')
        ->and($deal->expected_close_date)->toBeNull()
        ->and($deal->notes)->toBeNull()
        ->and($deal->contact_id)->toBeNull()
        ->and($deal->company_id)->toBeNull()
        ->and($deal->owner_id)->toBeNull();
});

it('clears the value with a dash and counts an update that changes nothing', function () {
    $deal = ($this->makeDeal)(['value' => '500.00']);
    $service = ($this->service)(ImportMode::UpdateOnly);

    expect($service->processRow(['id' => (string) $deal->id, 'value' => '-']))->toBe($this->ok)
        ->and($deal->refresh()->value)->toBeNull()
        ->and($service->processRow(['id' => (string) $deal->id]))->toBe($this->ok)
        ->and($service->updatedDealsCount())->toBe(2);
});

it('follows the mode and the id', function (ImportMode $mode, string $id, ?string $error, string $outcome) {
    $mine = ($this->makeDeal)(['title' => 'Mine']);
    $globex = User::factory()->onboardingCompleted()->withPersonalOrganization()->create()->personalOrganization();
    $theirs = Deal::factory()->create(['organization_id' => $globex->id, 'title' => 'Theirs']);
    $id = str_replace(['{mine}', '{theirs}'], [(string) $mine->id, (string) $theirs->id], $id);
    $service = ($this->service)($mode);

    $result = $service->processRow(['id' => $id, 'title' => 'New one']);

    expect($result)->toBe($error === null ? $this->ok : ($this->fails)(str_replace(['{mine}', '{theirs}'], [(string) $mine->id, (string) $theirs->id], $error)))
        ->and(Deal::forOrganization($this->org->id)->where('title', 'New one')->count())->toBe($outcome === 'none' ? 0 : 1)
        ->and($mine->refresh()->title)->toBe($outcome === 'updated' ? 'New one' : 'Mine')
        ->and($theirs->refresh()->title)->toBe('Theirs')
        ->and($service->updatedDealsCount())->toBe($outcome === 'updated' ? 1 : 0);
})->with([
    'create only, an existing id' => [ImportMode::CreateOnly, '{mine}', 'A deal with id {mine} already exists.', 'none'],
    'create only, an id of another organization' => [ImportMode::CreateOnly, '{theirs}', null, 'created'],
    'create only, a word' => [ImportMode::CreateOnly, 'abc', null, 'created'],
    'create only, blank' => [ImportMode::CreateOnly, '', null, 'created'],
    'update only, blank' => [ImportMode::UpdateOnly, '', 'An id is required to update a deal.', 'none'],
    'update only, an id of another organization' => [ImportMode::UpdateOnly, '{theirs}', 'No deal with id {theirs}.', 'none'],
    'update only, a 19-digit id' => [ImportMode::UpdateOnly, '9999999999999999999', "Invalid value for field 'id': 9999999999999999999", 'none'],
    'update only, a word' => [ImportMode::UpdateOnly, 'abc', "Invalid value for field 'id': abc", 'none'],
    'create and update, blank' => [ImportMode::CreateAndUpdate, '', null, 'created'],
    'create and update, my id' => [ImportMode::CreateAndUpdate, '{mine}', null, 'updated'],
    'create and update, an unknown id' => [ImportMode::CreateAndUpdate, '987654', 'No deal with id 987654.', 'none'],
]);

it('resolves the contact of a deal', function (string $id, string $email, string $name, string|int|null $expected) {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    Contact::factory()->count(2)->create(['organization_id' => $this->org->id, 'name' => 'Lee']);
    $erased = Contact::factory()->erased()->create(['organization_id' => $this->org->id]);
    $merged = Contact::factory()->mergedInto($ana)->create(['name' => 'Ann Ruiz']);
    $tom = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom', 'email' => 'tom@client.test']);
    $tom->delete();

    $map = ['{ana}' => (string) $ana->id, '{erased}' => (string) $erased->id, '{merged}' => (string) $merged->id];
    $result = ($this->import)(['title' => 'C', 'contact id' => strtr($id, $map), 'contact email' => $email, 'contact' => $name]);
    $deal = ($this->dealTitled)('C');

    if (is_string($expected) && str_starts_with($expected, '!')) {
        expect($result)->toBe(($this->fails)(strtr(substr($expected, 1), [...$map, '{anaId}' => (string) $ana->id])))
            ->and($deal)->toBeNull();

        return;
    }

    expect($result)->toBe($this->ok)->and($deal->contact_id)->toBe($ana->id);
})->with([
    'the id decides over the other cells' => ['{ana}', 'wrong@x.test', 'Nobody', 1],
    'the name, ignoring case' => ['', '', 'ana ruiz', 1],
    'the email, ignoring case' => ['', 'ANA@client.test', '', 1],
    'two contacts of that name' => ['', '', 'Lee', '!Several contacts are named Lee. Use the contact id or email to choose.'],
    'an erased contact' => ['{erased}', '', '', "!The contact with id {erased} was erased and can't be linked to a deal."],
    'a merged contact' => ['{merged}', '', '', '!The contact with id {merged} was merged into Ana Ruiz (id {anaId}). Use that contact instead.'],
    'a contact in the trash' => ['', 'tom@client.test', '', "!The contact with email 'tom@client.test' is in the trash. Restore it first."],
    'an id that is no number' => ['1x', '', '', "!Invalid value for field 'contact id': 1x"],
    'an id that is too long' => ['99999999999999999999', '', '', "!Invalid value for field 'contact id': 99999999999999999999"],
]);

it('leaves out a contact or company that is not found and warns', function (string $column, string $cell, string $warning) {
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']);

    $result = ($this->import)(['title' => 'C', $column => $cell]);
    $deal = ($this->dealTitled)('C');

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => $warning])
        ->and($deal)->not->toBeNull()
        ->and($deal->contact_id)->toBeNull()
        ->and($deal->company_id)->toBeNull();
})->with([
    'contact' => ['contact', 'Zoe', 'No contact named Zoe. The deal was imported without this contact.'],
    'contact email' => ['contact email', 'ZOE@client.test', "No contact with email 'zoe@client.test'. The deal was imported without this contact."],
    'contact id' => ['contact id', '987654', 'No contact with id 987654. The deal was imported without this contact.'],
    'company' => ['company', 'Nope Ltd', 'No company named Nope Ltd. The deal was imported without this company.'],
    'company website' => ['company website', 'nope.example', 'No company with the website nope.example. The deal was imported without this company.'],
    'company id' => ['company id', '987654', 'No company with id 987654. The deal was imported without this company.'],
]);

it('names the company by its id, else its name, else its website, in the warning', function (array $cells, string $warning) {
    $result = ($this->import)(['title' => 'P', ...$cells]);

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => $warning])
        ->and(($this->dealTitled)('P')->company_id)->toBeNull();
})->with([
    'id, name and website' => [['company id' => '987654', 'company' => 'Nope Ltd', 'company website' => 'nope.example'], 'No company with id 987654. The deal was imported without this company.'],
    'name and website' => [['company' => 'Nope Ltd', 'company website' => 'nope.example'], 'No company named Nope Ltd. The deal was imported without this company.'],
]);

it('gives one warning for an unknown contact and an unknown company, contact part first', function () {
    $result = ($this->import)(['title' => 'D', 'contact' => 'Zoe', 'company' => 'Nope Ltd']);

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => 'No contact named Zoe. The deal was imported without this contact. No company named Nope Ltd. The deal was imported without this company.'])
        ->and(($this->dealTitled)('D'))->not->toBeNull();
});

it('gives no default company to a deal whose company is not found', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    $ana->companies()->attach(Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']));

    $result = ($this->import)(['title' => 'E', 'contact email' => 'ana@client.test', 'company' => 'Nope Ltd']);
    $deal = ($this->dealTitled)('E');

    expect($result['success'])->toBeTrue()
        ->and($result['warning'])->toBe('No company named Nope Ltd. The deal was imported without this company.')
        ->and($deal->contact_id)->toBe($ana->id)
        ->and($deal->company_id)->toBeNull();
});

it('keeps the current contact and company of a deal when the links of the row are not found', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    $client = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']);
    $deal = ($this->makeDeal)(['title' => 'K', 'contact_id' => $ana->id, 'company_id' => $client->id]);

    $result = ($this->import)(['id' => (string) $deal->id, 'contact' => 'Zoe', 'company id' => '987654', 'value' => '10'], ImportMode::UpdateOnly);
    $deal->refresh();

    expect($result)->toBe(['success' => true, 'error' => null, 'warning' => 'No contact named Zoe. The deal was imported without this contact. No company with id 987654. The deal was imported without this company.'])
        ->and($deal->contact_id)->toBe($ana->id)
        ->and($deal->company_id)->toBe($client->id)
        ->and($deal->value)->toBe('10.00');
});

it('gives a failing row no warning and creates nothing', function () {
    $result = ($this->import)(['title' => 'F', 'contact' => 'Zoe', 'stage' => 'Pilot']);

    expect($result)->toBe(($this->fails)("No stage named 'Pilot' in the pipeline."))
        ->and(($this->dealTitled)('F'))->toBeNull();
});

it('gives a row that fails after a not-found link no warning, whatever the order of the checks', function () {
    $result = ($this->import)(['title' => 'F', 'contact' => 'Zoe', 'company id' => '1x']);

    expect($result)->toBe(($this->fails)("Invalid value for field 'company id': 1x"))
        ->and(($this->dealTitled)('F'))->toBeNull();
});

it('starts every row without the warning of the previous row', function () {
    $service = ($this->service)();

    $first = $service->processRow(['title' => 'G', 'contact' => 'Zoe']);
    $second = $service->processRow(['title' => 'H']);

    expect($first['warning'])->toBe('No contact named Zoe. The deal was imported without this contact.')
        ->and($second)->toBe($this->ok);
});

it('keeps the current contact and company of a deal that are in the trash when the row names them', function () {
    $tom = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom', 'email' => 'tom@client.test']);
    $old = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old Ltd']);
    $deal = ($this->makeDeal)(['contact_id' => $tom->id, 'company_id' => $old->id]);
    $tom->delete();
    $old->delete();

    expect(($this->import)(['id' => (string) $deal->id, 'contact id' => (string) $tom->id, 'company id' => (string) $old->id], ImportMode::UpdateOnly))->toBe($this->ok)
        ->and(($this->import)(['id' => (string) $deal->id, 'contact email' => 'TOM@client.test', 'company' => 'old ltd'], ImportMode::UpdateOnly))->toBe($this->ok)
        ->and($deal->refresh()->contact_id)->toBe($tom->id)
        ->and($deal->company_id)->toBe($old->id)
        ->and(($this->import)(['id' => (string) $deal->id, 'contact' => 'Tom'], ImportMode::UpdateOnly))->toBe($this->ok)
        ->and($deal->refresh()->contact_id)->toBe($tom->id);

    $other = ($this->makeDeal)();

    expect(($this->import)(['id' => (string) $other->id, 'contact id' => (string) $tom->id], ImportMode::UpdateOnly))
        ->toBe(($this->fails)("The contact with id {$tom->id} is in the trash. Restore it first."))
        ->and(($this->import)(['id' => (string) $other->id, 'company id' => (string) $old->id], ImportMode::UpdateOnly))
        ->toBe(($this->fails)("The company with id {$old->id} is in the trash. Restore it first."));
});

it('gives a new deal the only company of its contact, and no company when there are several', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'ana@client.test']);
    $ben = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'ben@client.test']);
    $one = Company::factory()->create(['organization_id' => $this->org->id]);
    $two = Company::factory()->create(['organization_id' => $this->org->id]);
    $ana->companies()->attach($one);
    $ben->companies()->attach([$one->id, $two->id]);

    ($this->import)(['title' => 'A', 'contact email' => 'ana@client.test']);
    ($this->import)(['title' => 'B', 'contact email' => 'ben@client.test']);
    ($this->import)(['title' => 'C', 'contact email' => 'ana@client.test', 'company' => '-']);

    expect(($this->dealTitled)('A')->company_id)->toBe($one->id)
        ->and(($this->dealTitled)('B')->company_id)->toBeNull()
        ->and(($this->dealTitled)('C')->company_id)->toBeNull();
});

it('resolves the company of a deal', function (string $id, string $name, string $site, string $expected) {
    $client = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']);
    $acmeCom = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Acme', 'website' => 'https://acme.com']);
    $acmeFr = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Acme', 'website' => 'https://acme.fr']);
    $merged = Company::factory()->mergedInto($client)->create(['name' => 'Client']);
    $trashed = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gone Ltd']);
    $trashed->delete();

    $map = ['{client}' => (string) $client->id, '{merged}' => (string) $merged->id, '{trashed}' => (string) $trashed->id];
    $result = ($this->import)(['title' => 'K', 'company id' => strtr($id, $map), 'company' => $name, 'company website' => $site]);
    $deal = ($this->dealTitled)('K');

    if (str_starts_with($expected, '!')) {
        expect($result)->toBe(($this->fails)(strtr(substr($expected, 1), $map)))
            ->and($deal)->toBeNull();

        return;
    }

    expect($result)->toBe($this->ok)
        ->and($deal->company_id)->toBe(['client' => $client->id, 'acmeFr' => $acmeFr->id][$expected]);
})->with([
    'a name, ignoring case' => ['', 'client sa', '', 'client'],
    'two companies of that name' => ['', 'Acme', '', '!Several companies are named Acme. Add the company website to choose.'],
    'a name and its website' => ['', 'Acme', 'acme.fr', 'acmeFr'],
    'a merged company' => ['{merged}', '', '', '!The company with id {merged} was merged into Client SA (id {client}). Use that company instead.'],
    'a company in the trash' => ['{trashed}', '', '', '!The company with id {trashed} is in the trash. Restore it first.'],
    'an id that is no number' => ['1x', '', '', "!Invalid value for field 'company id': 1x"],
    'the id decides over the name' => ['{client}', 'Nope Ltd', '', 'client'],
]);

it('gives a created deal the importer as owner without an owner column, and refuses an unknown owner', function () {
    expect(($this->import)(['title' => 'A']))->toBe($this->ok)
        ->and(($this->dealTitled)('A')->owner_id)->toBe($this->owner->id)
        ->and(($this->import)(['title' => 'B', 'owner' => 'sam@acme.test']))->toBe($this->ok)
        ->and(($this->dealTitled)('B')->owner_id)->toBe($this->sam->id)
        ->and(($this->import)(['title' => 'C', 'owner' => 'nobody@acme.test']))->toBe(($this->fails)("No member of this organization has the email 'nobody@acme.test'."))
        ->and(($this->dealTitled)('C'))->toBeNull();
});

it('reads the headers of the file', function () {
    $service = ($this->service)();
    $headers = ['Title ', 'VALUE', 'Won At (Africa/Tunis)', 'lost at', 'Created at (UTC)', 'updated at', 'ID', '_row_number', '_error', 'Pipeline', 'Colour'];

    expect($service->canonicalHeaders($headers))->toBe(['title', 'value', 'won at', 'lost at', 'created at', 'updated at', 'id', '_row_number', '_error', 'Pipeline', 'Colour'])
        ->and($service->ignoredColumns($headers))->toBe(['"Pipeline"', '"Colour"'])
        ->and($service->duplicatedColumn($headers))->toBeNull()
        ->and($service->duplicatedColumn(['title', 'Title ']))->toBe('title')
        ->and($service->duplicatedColumn(['title', 'updated at', 'updated at (UTC)', '_error', '_error']))->toBeNull();
});

it('counts the won at, lost at and created at headers as duplicates', function () {
    $service = ($this->service)();

    expect($service->duplicatedColumn(['title', 'created at', 'Created at (UTC)']))->toBe('created at')
        ->and($service->duplicatedColumn(['title', 'won at', 'Won at (UTC)']))->toBe('won at')
        ->and($service->duplicatedColumn(['title', 'lost at (UTC)', 'LOST AT']))->toBe('lost at')
        ->and($service->duplicatedColumn(['title', 'won at', 'lost at (UTC)']))->toBeNull();
});

it('writes through model events, so the segments of the contact are resynced', function () {
    Segment::factory()->for($this->org)->published()->create();
    Queue::fake([ResyncContactSegments::class]);
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'ana@client.test']);

    ($this->import)(['title' => 'Seg', 'contact email' => 'ana@client.test']);

    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $ana->id);
});

describe('won and lost dates of created deals', function () {
    beforeEach(function () {
        $this->org->update(['timezone' => 'Africa/Tunis']);
        $this->closedService = function (array $headers = [], ImportMode $mode = ImportMode::CreateOnly, ?CsvDialect $dialect = null): DealImportService {
            $service = ($this->service)($mode, $dialect);

            if ($headers !== []) {
                $service->canonicalHeaders($headers);
            }

            return $service;
        };
        $this->history = fn (Deal $deal) => DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $deal->id)->get();
    });

    it('gives a created closed deal the date of its column and dates its history row the same', function (array $headers, string $status, string $column, string $cell, string $attribute, string $stage, string $utc) {
        $result = ($this->closedService)($headers)->processRow(['title' => 'Old', 'status' => $status, $column => $cell]);

        $deal = ($this->dealTitled)('Old');
        $other = $attribute === 'won_at' ? 'lost_at' : 'won_at';
        $history = ($this->history)($deal);

        expect($result)->toBe($this->ok)
            ->and($deal->{$attribute}->toDateTimeString())->toBe($utc)
            ->and($deal->{$other})->toBeNull()
            ->and($history)->toHaveCount(1)
            ->and($history->first()->from_pipeline_stage_id)->toBeNull()
            ->and($history->first()->to_pipeline_stage_id)->toBe(pipelineStageNamed($this->org->id, $stage)->id)
            ->and($history->first()->changed_at->toDateTimeString())->toBe($utc)
            ->and($history->first()->changed_by)->toBeNull();
    })->with([
        'header timezone' => [['title', 'status', 'won at (Africa/Tunis)'], 'Won', 'won at', '01-06-2026 10:00', 'won_at', 'Won', '2026-06-01 09:00:00'],
        'organization timezone' => [['title', 'status', 'won at'], 'Won', 'won at', '01-06-2026 10:00', 'won_at', 'Won', '2026-06-01 09:00:00'],
        'UTC header' => [['title', 'status', 'won at (UTC)'], 'Won', 'won at', '01-06-2026 10:00', 'won_at', 'Won', '2026-06-01 10:00:00'],
        'lower-case timezone, ambiguous hour' => [['title', 'status', 'Won At (europe/paris)'], 'Won', 'won at', '25-10-2026 02:30', 'won_at', 'Won', '2026-10-25 01:30:00'],
        'date only' => [['title', 'status', 'won at'], 'Won', 'won at', '15-03-2025', 'won_at', 'Won', '2025-03-14 23:00:00'],
        'iso with seconds' => [['title', 'status', 'won at'], 'Won', 'won at', '2025-03-15 08:05:30', 'won_at', 'Won', '2025-03-15 07:05:30'],
        'lost' => [['title', 'status', 'lost at'], 'Lost', 'lost at', '02-01-2024 18:45', 'lost_at', 'Lost', '2024-01-02 17:45:00'],
    ]);

    it('reads the won date of a row whose blank status takes the Won stage', function () {
        $result = ($this->import)(['title' => 'S', 'stage' => 'Won', 'won at' => '01-06-2026 10:00']);

        $deal = ($this->dealTitled)('S');

        expect($result)->toBe($this->ok)
            ->and($deal->won_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
            ->and(($this->history)($deal)->sole()->changed_at->toDateTimeString())->toBe('2026-06-01 09:00:00');
    });

    it('accepts d/m/Y and d.m.Y only in a european file', function () {
        $european = new CsvDialect(';');

        $won = ($this->closedService)([], ImportMode::CreateOnly, $european)->processRow(['title' => 'EW', 'status' => 'Won', 'won at' => '01/06/2026 10:00']);
        $lost = ($this->closedService)([], ImportMode::CreateOnly, $european)->processRow(['title' => 'EL', 'status' => 'Lost', 'lost at' => '01.06.2026']);

        expect($european->isEuropean())->toBeTrue()
            ->and($won)->toBe($this->ok)
            ->and($lost)->toBe($this->ok)
            ->and(($this->dealTitled)('EW')->won_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
            ->and(($this->dealTitled)('EL')->lost_at->toDateTimeString())->toBe('2026-05-31 23:00:00')
            ->and(($this->import)(['title' => 'DW', 'status' => 'Won', 'won at' => '01/06/2026 10:00']))->toBe(($this->fails)("Invalid value for field 'won at': 01/06/2026 10:00"));
    });

    it('keeps now for a blank or lone dash cell', function (string $cell) {
        $result = ($this->import)(['title' => 'B', 'status' => 'Won', 'won at' => $cell]);

        $deal = ($this->dealTitled)('B');

        expect($result)->toBe($this->ok)
            ->and($deal->won_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
            ->and(($this->history)($deal)->sole()->changed_at->toDateTimeString())->toBe($deal->created_at->toDateTimeString());
    })->with(['blank' => [''], 'dash' => ['-']]);

    it('fails only the row of a refused date', function (string $status, string $column, string $cell, array $headers, string $message) {
        $service = ($this->closedService)($headers);

        expect($service->processRow(['title' => 'R', 'status' => $status, $column => $cell]))->toBe(($this->fails)($message))
            ->and(($this->dealTitled)('R'))->toBeNull()
            ->and(DealStageChange::query()->withoutGlobalScopes()->count())->toBe(0);
    })->with([
        'won date on an open deal' => ['Open', 'won at', '01-06-2026 10:00', [], 'A won date can only be given to a won deal.'],
        'lost date on a deal without a status' => ['', 'lost at', '01-06-2026 10:00', [], 'A lost date can only be given to a lost deal.'],
        'lost date on a won deal' => ['Won', 'lost at', '01-06-2026 10:00', [], 'A lost date can only be given to a lost deal.'],
        'future' => ['Won', 'won at', '18-12-2026 12:00', [], "The won date can't be in the future."],
        'before 1970' => ['Lost', 'lost at', '31-12-1969 23:59', ['title', 'status', 'lost at (UTC)'], "The lost date can't be before 01-01-1970."],
        'impossible day' => ['Won', 'won at', '31-02-2024', [], "Invalid value for field 'won at': 31-02-2024"],
        'day without a zero' => ['Won', 'won at', '1-6-2026 10:00', [], "Invalid value for field 'won at': 1-6-2026 10:00"],
        'overflow' => ['Won', 'won at', '99-99-9999 99:99', [], "Invalid value for field 'won at': 99-99-9999 99:99"],
        'skipped hour' => ['Won', 'won at', '29-03-2026 02:30', ['title', 'status', 'won at (Europe/Paris)'], "Invalid value for field 'won at': 29-03-2026 02:30"],
        'unknown timezone' => ['Won', 'won at', '01-06-2026 10:00', ['title', 'status', 'won at (Mars/Base)'], "The timezone 'Mars/Base' in the 'won at' header is not known."],
        'unknown timezone on lost at' => ['Lost', 'lost at', '01-06-2026 10:00', ['title', 'status', 'lost at (Mars/Base)'], "The timezone 'Mars/Base' in the 'lost at' header is not known."],
    ]);

    it('accepts a date that is exactly now and the first instant of 1970', function () {
        $service = ($this->closedService)(['title', 'status', 'won at (UTC)', 'lost at (UTC)']);

        expect($service->processRow(['title' => 'Now', 'status' => 'Won', 'won at' => '18-12-2026 10:00']))->toBe($this->ok)
            ->and($service->processRow(['title' => 'Epoch', 'status' => 'Lost', 'lost at' => '01-01-1970 00:00']))->toBe($this->ok)
            ->and(($this->dealTitled)('Epoch')->lost_at->toDateTimeString())->toBe('1970-01-01 00:00:00');
    });

    it('does not fail a row that does not read the cell because of an unknown header timezone', function () {
        $service = ($this->closedService)(['title', 'status', 'won at (Mars/Base)']);

        expect($service->processRow(['title' => 'O', 'status' => 'Open', 'won at' => '']))->toBe($this->ok);
    });

    it('never reads the dates on an update row', function () {
        $won = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Won')->id, 'status' => DealStatus::Won, 'won_at' => '2026-06-01 10:00:00']);
        $open = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Discovery')->id]);
        $wonHistory = ($this->history)($won)->count();
        $openHistory = ($this->history)($open)->count();

        $service = ($this->closedService)([], ImportMode::UpdateOnly);

        expect($service->processRow(['id' => (string) $won->id, 'status' => 'Won', 'won at' => '01-01-2020 09:00']))->toBe($this->ok)
            ->and($service->processRow(['id' => (string) $open->id, 'status' => 'Won', 'won at' => '01-01-2020 09:00']))->toBe($this->ok)
            ->and($service->processRow(['id' => (string) $won->id, 'won at' => 'garbage', 'lost at' => '31-02-2024']))->toBe($this->ok)
            ->and($won->refresh()->won_at->toDateTimeString())->toBe('2026-06-01 10:00:00')
            ->and($won->lost_at)->toBeNull()
            ->and(($this->history)($won))->toHaveCount($wonHistory)
            ->and($open->refresh()->won_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
            ->and(($this->history)($open))->toHaveCount($openHistory + 1)
            ->and(($this->history)($open)->sortByDesc('id')->first()->changed_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
    });

    it('reads the dates only on the row that creates in create and update mode', function () {
        $won = ($this->makeDeal)(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Won')->id, 'status' => DealStatus::Won, 'won_at' => '2026-06-01 10:00:00']);
        $service = ($this->closedService)([], ImportMode::CreateAndUpdate);

        expect($service->processRow(['id' => (string) $won->id, 'status' => 'Won', 'won at' => '01-01-2020 09:00']))->toBe($this->ok)
            ->and($service->processRow(['title' => 'New', 'status' => 'Won', 'won at' => '01-01-2020 09:00']))->toBe($this->ok)
            ->and($won->refresh()->won_at->toDateTimeString())->toBe('2026-06-01 10:00:00')
            ->and(($this->dealTitled)('New')->won_at->toDateTimeString())->toBe('2020-01-01 08:00:00');
    });

    it('does not carry the date of a row over to the next row of the same service', function () {
        $service = ($this->closedService)();

        $service->processRow(['title' => 'Dated', 'status' => 'Won', 'won at' => '01-06-2026 10:00']);
        $service->processRow(['title' => 'Plain', 'status' => 'Won']);

        expect(($this->history)(($this->dealTitled)('Plain'))->sole()->changed_at->toDateTimeString())->toBe(($this->dealTitled)('Plain')->created_at->toDateTimeString())
            ->and(($this->dealTitled)('Plain')->won_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
    });

    it('writes nothing when the row fails after its date was read', function () {
        $result = ($this->import)(['title' => 'Bad owner', 'status' => 'Won', 'won at' => '01-06-2026 10:00', 'owner' => 'nobody@acme.test']);

        expect($result['success'])->toBeFalse()
            ->and(($this->dealTitled)('Bad owner'))->toBeNull()
            ->and(DealStageChange::query()->withoutGlobalScopes()->count())->toBe(0);
    });
});

describe('creation date of created deals', function () {
    beforeEach(function () {
        $this->org->update(['timezone' => 'Africa/Tunis']);
        $this->createdService = function (array $headers = [], ImportMode $mode = ImportMode::CreateOnly, ?CsvDialect $dialect = null): DealImportService {
            $service = ($this->service)($mode, $dialect);

            if ($headers !== []) {
                $service->canonicalHeaders($headers);
            }

            return $service;
        };
        $this->history = fn (Deal $deal) => DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $deal->id)->get();
    });

    it('gives a created open deal the date of its column and dates its history row the same', function (array $headers, string $cell, string $utc) {
        $result = ($this->createdService)($headers)->processRow(['title' => 'Old', 'created at' => $cell]);
        $deal = ($this->dealTitled)('Old');
        $history = ($this->history)($deal);

        expect($result)->toBe($this->ok)
            ->and($deal->created_at->toDateTimeString())->toBe($utc)
            ->and($deal->updated_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
            ->and($history)->toHaveCount(1)
            ->and($history->first()->from_pipeline_stage_id)->toBeNull()
            ->and($history->first()->to_pipeline_stage_id)->toBe(pipelineStageNamed($this->org->id, 'Lead')->id)
            ->and($history->first()->changed_at->toDateTimeString())->toBe($utc)
            ->and($history->first()->changed_by)->toBeNull();
    })->with([
        'header timezone' => [['title', 'created at (Africa/Tunis)'], '15-01-2026 09:00', '2026-01-15 08:00:00'],
        'organization timezone' => [['title', 'created at'], '15-01-2026 09:00', '2026-01-15 08:00:00'],
        'utc header in any case' => [['title', 'Created At (utc)'], '15-01-2026 09:00', '2026-01-15 09:00:00'],
        'date only' => [['title', 'created at'], '10-03-2019', '2019-03-09 23:00:00'],
        'iso with seconds' => [['title', 'created at'], '2025-03-15 08:05:30', '2025-03-15 07:05:30'],
        'headers never read' => [[], '15-01-2026 09:00', '2026-01-15 08:00:00'],
    ]);

    it('gives a created won deal both dates, and dates its history row at the won date', function () {
        $result = ($this->createdService)()->processRow(['title' => 'W', 'status' => 'Won', 'created at' => '15-01-2026 09:00', 'won at' => '01-06-2026 10:00']);
        $deal = ($this->dealTitled)('W');

        expect($result)->toBe($this->ok)
            ->and($deal->created_at->toDateTimeString())->toBe('2026-01-15 08:00:00')
            ->and($deal->won_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
            ->and(($this->history)($deal)->sole()->changed_at->toDateTimeString())->toBe('2026-06-01 09:00:00');
    });

    it('dates the history row of a created lost deal with only a creation date at its lost date', function () {
        $result = ($this->createdService)()->processRow(['title' => 'L', 'status' => 'Lost', 'created at' => '15-01-2026 09:00']);
        $deal = ($this->dealTitled)('L');

        expect($result)->toBe($this->ok)
            ->and($deal->created_at->toDateTimeString())->toBe('2026-01-15 08:00:00')
            ->and($deal->lost_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
            ->and(($this->history)($deal)->sole()->changed_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
    });

    it('dates the history row of a created won deal with only a creation date at its won date', function () {
        $result = ($this->createdService)()->processRow(['title' => 'W2', 'status' => 'Won', 'created at' => '15-01-2026 09:00']);
        $deal = ($this->dealTitled)('W2');

        expect($result)->toBe($this->ok)
            ->and($deal->won_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
            ->and(($this->history)($deal)->sole()->changed_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
    });

    it('accepts equal creation and won dates', function () {
        $result = ($this->createdService)()->processRow(['title' => 'E', 'status' => 'Won', 'created at' => '01-06-2026 10:00', 'won at' => '01-06-2026 10:00']);
        $deal = ($this->dealTitled)('E');

        expect($result)->toBe($this->ok)
            ->and($deal->created_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
            ->and($deal->won_at->toDateTimeString())->toBe('2026-06-01 09:00:00');
    });

    it('accepts d/m/Y in a European file only', function () {
        $european = new CsvDialect(';');
        $row = ['title' => 'EU', 'created at' => '15/01/2026 09:00'];

        expect(($this->createdService)([], ImportMode::CreateOnly, $european)->processRow($row))->toBe($this->ok)
            ->and(($this->dealTitled)('EU')->created_at->toDateTimeString())->toBe('2026-01-15 08:00:00')
            ->and(($this->createdService)()->processRow(['title' => 'EU2', 'created at' => '15/01/2026 09:00']))->toBe(($this->fails)("Invalid value for field 'created at': 15/01/2026 09:00"))
            ->and(($this->dealTitled)('EU2'))->toBeNull();
    });

    it('keeps today for a blank cell', function (string $cell) {
        $result = ($this->createdService)()->processRow(['title' => 'B', 'created at' => $cell]);
        $deal = ($this->dealTitled)('B');

        expect($result)->toBe($this->ok)
            ->and($deal->created_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
            ->and(($this->history)($deal)->sole()->changed_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
    })->with(['blank' => [''], 'dash' => ['-']]);

    it('fails only the row of a refused creation date', function (string $status, string $created, string $won, array $headers, string $message) {
        $service = ($this->createdService)($headers);
        $row = ['title' => 'R', 'status' => $status, 'created at' => $created, 'won at' => $won];

        expect($service->processRow($row))->toBe(($this->fails)($message))
            ->and(($this->dealTitled)('R'))->toBeNull()
            ->and(DealStageChange::query()->withoutGlobalScopes()->count())->toBe(0);
    })->with([
        'future' => ['', '18-12-2026 12:00', '', [], "The creation date can't be in the future."],
        'before 1970' => ['', '31-12-1969 23:59', '', ['title', 'status', 'created at (UTC)'], "The creation date can't be before 01-01-1970."],
        'impossible day' => ['', '31-02-2024', '', [], "Invalid value for field 'created at': 31-02-2024"],
        'overflow' => ['', '99-99-9999 99:99', '', [], "Invalid value for field 'created at': 99-99-9999 99:99"],
        'skipped hour' => ['', '29-03-2026 02:30', '', ['title', 'status', 'created at (Europe/Paris)'], "Invalid value for field 'created at': 29-03-2026 02:30"],
        'unknown timezone' => ['', '15-01-2026 09:00', '', ['title', 'status', 'created at (Mars/Base)'], "The timezone 'Mars/Base' in the 'created at' header is not known."],
        'won before creation' => ['Won', '01-07-2026 10:00', '01-06-2026 10:00', [], "The won date can't be before the creation date."],
        'future creation before the won checks' => ['Won', '18-12-2026 12:00', '01-06-2026 10:00', [], "The creation date can't be in the future."],
    ]);

    it('fails a lost date before the creation date', function () {
        $result = ($this->createdService)()->processRow(['title' => 'R', 'status' => 'Lost', 'created at' => '01-07-2026 10:00', 'lost at' => '01-06-2026 10:00']);

        expect($result)->toBe(($this->fails)("The lost date can't be before the creation date."))
            ->and(($this->dealTitled)('R'))->toBeNull();
    });

    it('does not fail a row with a blank creation date because of an unknown header timezone', function () {
        $result = ($this->createdService)(['title', 'created at (Mars/Base)'])->processRow(['title' => 'O', 'created at' => '']);

        expect($result)->toBe($this->ok)
            ->and(($this->dealTitled)('O')->created_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
    });

    it('does not carry the creation date of a row over to the next row of the same service', function () {
        $service = ($this->createdService)();

        $service->processRow(['title' => 'A', 'created at' => '15-01-2026 09:00']);
        $service->processRow(['title' => 'B']);

        expect(($this->dealTitled)('B')->created_at->toDateTimeString())->toBe('2026-12-18 10:00:00');
    });

    it('never reads the creation date on an update row', function () {
        $deal = ($this->makeDeal)(['created_at' => '2026-05-01 10:00:00']);
        $history = ($this->history)($deal)->count();
        $service = ($this->createdService)([], ImportMode::UpdateOnly);

        expect($service->processRow(['id' => (string) $deal->id, 'created at' => '15-01-2020 09:00']))->toBe($this->ok)
            ->and($service->processRow(['id' => (string) $deal->id, 'created at' => 'garbage']))->toBe($this->ok)
            ->and($deal->refresh()->created_at->toDateTimeString())->toBe('2026-05-01 10:00:00')
            ->and(($this->history)($deal))->toHaveCount($history);
    });

    it('reads the creation date only on the row that creates in create and update mode', function () {
        $deal = ($this->makeDeal)(['created_at' => '2026-05-01 10:00:00']);
        $service = ($this->createdService)([], ImportMode::CreateAndUpdate);

        expect($service->processRow(['id' => (string) $deal->id, 'created at' => '15-01-2020 09:00']))->toBe($this->ok)
            ->and($service->processRow(['title' => 'New', 'created at' => '15-01-2020 09:00']))->toBe($this->ok)
            ->and($deal->refresh()->created_at->toDateTimeString())->toBe('2026-05-01 10:00:00')
            ->and(($this->dealTitled)('New')->created_at->toDateTimeString())->toBe('2020-01-15 08:00:00');
    });

    it('writes through model events for a back-dated deal, so the segments are resynced', function () {
        Segment::factory()->for($this->org)->published()->create();
        Queue::fake([ResyncContactSegments::class]);
        $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'ana@client.test']);

        ($this->createdService)()->processRow(['title' => 'Back', 'contact email' => 'ana@client.test', 'created at' => '15-01-2026 09:00']);

        Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $ana->id);
    });
});

it('creates no automatic task, for a deal the file creates or moves', function () {
    pipelineStageNamed($this->org->id, 'Proposal Sent')->update(['task_title' => 'Send the proposal']);
    $engine = ($this->makeDeal)(['title' => 'Engine']);

    $created = ($this->import)(['title' => 'Turbine', 'stage' => 'Proposal Sent']);
    $moved = ($this->import)(['id' => (string) $engine->id, 'stage' => 'Proposal Sent'], ImportMode::UpdateOnly);

    expect($created)->toBe($this->ok)
        ->and($moved)->toBe($this->ok)
        ->and(($this->stageName)($engine->fresh()))->toBe('Proposal Sent')
        ->and(Task::forOrganization($this->org->id)->count())->toBe(0);
});
