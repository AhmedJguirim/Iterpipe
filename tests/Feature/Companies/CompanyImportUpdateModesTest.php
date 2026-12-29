<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\CompanyIndustry;
use App\Enums\ImportMode;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Jobs\ProcessCompanyImportJob;
use App\Jobs\SyncSegmentMembership;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();

    $this->sme = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'SME']);
    $this->vat = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'VAT Number', 'type' => 'text', 'unique' => true, 'order' => 1]);

    $this->initech = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Initech',
        'website' => 'initech.com',
        'company_type_id' => $this->sme->id,
        'industry' => CompanyIndustry::Software,
        'employees' => 85,
        'notes' => 'big',
        'address_id' => Address::factory()->create(['organization_id' => $this->org->id, 'street' => '1 Main St', 'city' => 'Paris'])->id,
        'custom_field_values' => [$this->vat->key => 'FR1'],
    ]);
    $this->plain = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Plain Co', 'website' => null, 'company_type_id' => null, 'industry' => null, 'employees' => null, 'notes' => null, 'address_id' => null, 'phone' => null, 'custom_field_values' => []]);
    Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Other Co', 'website' => 'other.com', 'custom_field_values' => [$this->vat->key => 'FR2']]);

    $this->importFile = function (string $content, ImportMode $mode): DatabaseNotification {
        $path = 'company-imports/test-'.uniqid().'.csv';
        Storage::disk('local')->put($path, $content);
        DatabaseNotification::query()->delete();

        ProcessCompanyImportJob::dispatchSync($path, $this->org->id, $this->user->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->user->id)->latest('created_at')->firstOrFail();
    };

    $this->update = fn (string $content): DatabaseNotification => ($this->importFile)($content, ImportMode::UpdateOnly);
    $this->upsert = fn (string $content): DatabaseNotification => ($this->importFile)($content, ImportMode::CreateAndUpdate);
    $this->fresh = fn (Company $company): Company => Company::withTrashed()->withoutGlobalScope('organization')->findOrFail($company->id);
    $this->count = fn (): int => Company::withTrashed()->withoutGlobalScope('organization')->where('organization_id', $this->org->id)->count();
    $this->addressOf = fn (Company $company): ?Address => Address::withoutGlobalScopes()->find(($this->fresh)($company)->address_id);
});

it('keeps create only as it was', function () {
    $notification = ($this->importFile)("name,website\nInitech,initech.com\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toStartWith('Imported: 0 | Failed: 1')
        ->and($notification->data['body'])->toContain('A company named Initech (initech.com) already exists.');
});

it('never reads the id column in create only', function () {
    $notification = ($this->importFile)("id,name\n{$this->initech->id},Brand New\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(($this->fresh)($this->initech)->name)->toBe('Initech');
});

it('updates by name and website, a blank cell leaving the value', function () {
    $notification = ($this->update)("name,website,industry,employees,notes\nInitech,initech.com,Finance & Banking,,\n");
    $initech = ($this->fresh)($this->initech);

    expect($initech->industry)->toBe(CompanyIndustry::FinanceBanking)
        ->and($initech->employees)->toBe(85)
        ->and($initech->notes)->toBe('big')
        ->and(($this->addressOf)($this->initech)->street)->toBe('1 Main St')
        ->and($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and($notification->data['title'])->toBe('Import complete');
});

it('clears with a dash', function () {
    ($this->update)("name,website,type,employees,street,notes,VAT Number\nInitech,initech.com,-,-,-,-,-\n");
    $initech = ($this->fresh)($this->initech);

    expect($initech->company_type_id)->toBeNull()
        ->and($initech->employees)->toBeNull()
        ->and($initech->notes)->toBeNull()
        ->and($initech->custom_field_values)->not->toHaveKey($this->vat->key)
        ->and(($this->addressOf)($this->initech)->street)->toBeNull()
        ->and(($this->addressOf)($this->initech)->city)->toBe('Paris');
});

it('sets, keeps and clears the billing email', function () {
    $this->initech->update(['billing_email' => 'old@initech.test']);

    ($this->update)("name,website,billing email\nInitech,initech.com,New@Initech.TEST\n");
    expect(($this->fresh)($this->initech)->billing_email)->toBe('new@initech.test');

    ($this->update)("name,website,billing email\nInitech,initech.com,\n");
    expect(($this->fresh)($this->initech)->billing_email)->toBe('new@initech.test');

    ($this->update)("name,website,billing email\nInitech,initech.com,-\n");
    expect(($this->fresh)($this->initech)->billing_email)->toBeNull();
});

it('changes nothing of a row with an invalid billing email', function () {
    $this->initech->update(['billing_email' => 'old@initech.test', 'phone' => '+33 1']);

    $notification = ($this->update)("name,website,phone,billing email\nInitech,initech.com,+33 2,a@x.test;b@x.test\n");

    expect($notification->data['body'])->toContain("Row 1: Invalid value for field 'billing email': a@x.test;b@x.test")
        ->and(($this->fresh)($this->initech)->billing_email)->toBe('old@initech.test')
        ->and(($this->fresh)($this->initech)->phone)->toBe('+33 1');
});

it('creates a company with a billing email in create and update, and refuses a dash on creation', function () {
    ($this->upsert)("name,website,billing email\nNova,nova.io,  Bill@Nova.TEST \n");
    $notification = ($this->upsert)("name,website,billing email\nZeta,zeta.io,-\n");

    expect(Company::withoutGlobalScope('organization')->where('name', 'Nova')->first()->billing_email)->toBe('bill@nova.test')
        ->and($notification->data['body'])->toContain("Row 1: Invalid value for field 'billing email': -")
        ->and(Company::withoutGlobalScope('organization')->where('name', 'Zeta')->exists())->toBeFalse();
});

it('never changes the name and website of a company found by them', function () {
    ($this->update)("name,website\nINITECH,https://www.initech.com/about\n");

    expect(($this->fresh)($this->initech)->name)->toBe('Initech')
        ->and(($this->fresh)($this->initech)->website)->toBe('initech.com');
});

it('refuses a dash in the name, and in the website without an id', function (string $content, string $column) {
    $notification = ($this->update)($content);

    expect($notification->data['body'])->toContain("Row 1: The '{$column}' column can't be cleared.")
        ->and(($this->fresh)($this->initech)->website)->toBe('initech.com');
})->with([
    'website' => ["name,website\nInitech,-\n", 'website'],
    'name' => ["name,website\n-,initech.com\n", 'name'],
]);

it('refuses a dash in the name even with an id', function () {
    $notification = ($this->update)("id,name\n{$this->initech->id},-\n");

    expect($notification->data['body'])->toContain("The 'name' column can't be cleared.")
        ->and(($this->fresh)($this->initech)->name)->toBe('Initech');
});

it('gives a company found by name its missing website', function () {
    ($this->update)("name,website\nPlain Co,https://plain.example\n");

    $plain = ($this->fresh)($this->plain);

    expect($plain->website)->toBe('https://plain.example')
        ->and($plain->domain)->toBe('plain.example');
});

it('fails an update only row that matches nothing, and creates nothing', function (string $content, string $error) {
    $notification = ($this->update)($content);

    expect($notification->data['body'])->toContain("Row 1: {$error}")
        ->and(($this->count)())->toBe(3);
})->with([
    'name' => ["name\nNowhere Ltd\n", 'No company named Nowhere Ltd.'],
    'website' => ["name,website\nNowhere,https://www.nowhere.io/x\n", 'No company with the website nowhere.io.'],
]);

it('creates and updates in create and update', function () {
    $notification = ($this->upsert)("name,website\nInitech,initech.com\nNova,nova.io\n");

    expect(Company::forOrganization($this->org->id)->where('name', 'Nova')->exists())->toBeTrue()
        ->and($notification->data['body'])->toBe('Created: 1 | Updated: 1 | Failed: 0');

    $blank = ($this->upsert)("name,website,notes\n,,x\n");

    expect($blank->data['body'])->toContain('Name is required.');
});

it('creates a company named by a row whose website is new', function () {
    ($this->upsert)("name,website,notes\nZed,zed.io,hello\n");

    $zed = Company::forOrganization($this->org->id)->where('name', 'Zed')->sole();

    expect($zed->domain)->toBe('zed.io')
        ->and($zed->notes)->toBe('hello');
});

it('renames and changes the website of a company found by its id', function () {
    $notification = ($this->update)("id,name,website\n{$this->initech->id},Initech Global,initech.io\n");
    $initech = ($this->fresh)($this->initech);

    expect($initech->name)->toBe('Initech Global')
        ->and($initech->website)->toBe('initech.io')
        ->and($initech->domain)->toBe('initech.io')
        ->and($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0');
});

it('removes the website of a company found by its id', function () {
    ($this->update)("id,website\n{$this->initech->id},-\n");

    expect(($this->fresh)($this->initech)->website)->toBeNull()
        ->and(($this->fresh)($this->initech)->domain)->toBeNull();
});

it('refuses an invalid website or a name that is too long by id', function (string $name, string $website, string $error) {
    $cells = str_replace(['{name}', '{website}'], [$name, $website], "id,name,website\n{$this->initech->id},{name},{website}\n");

    $notification = ($this->update)($cells);

    expect($notification->data['body'])->toContain($error)
        ->and(($this->fresh)($this->initech)->name)->toBe('Initech');
})->with([
    'website without a domain' => ['Initech', 'not a site', "Invalid value for field 'website': not a site"],
    'name too long' => [str_repeat('a', 256), 'initech.com', "Invalid value for field 'name'"],
]);

it('does not match a later row through the memo of a website that changed', function () {
    $notification = ($this->update)("id,name,website\n,Initech,initech.com\n{$this->initech->id},,initech.io\n,Initech,initech.com\n");

    expect($notification->data['body'])->toContain('Created: 0 | Updated: 2 | Failed: 1')
        ->and($notification->data['body'])->toContain('Row 3: No company with the website initech.com.')
        ->and(($this->fresh)($this->initech)->website)->toBe('initech.io');
});

it('finds a company renamed by an earlier row through its new name', function () {
    $notification = ($this->update)("id,name,website\n{$this->initech->id},Initech Global,initech.io\n,Initech Global,initech.io\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 2 | Failed: 0');
});

it('fails the rows with a bad id', function (string $mode, string $idCell, string $error) {
    $other = Organization::factory()->create();
    $stranger = Company::factory()->create(['organization_id' => $other->id, 'name' => 'Stranger']);
    $gone = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gone']);
    $gone->delete();
    $replace = fn (string $text): string => str_replace(['{stranger}', '{gone}'], [(string) $stranger->id, (string) $gone->id], $text);

    $notification = ($this->importFile)("id,name\n{$replace($idCell)},Zed\n", ImportMode::from($mode));

    expect($notification->data['body'])->toContain('Row 1: '.$replace($error))
        ->and(($this->count)())->toBe(4)
        ->and(Company::withTrashed()->withoutGlobalScope('organization')->where('name', 'Zed')->exists())->toBeFalse()
        ->and(($this->fresh)($stranger)->name)->toBe('Stranger');
})->with([
    'update, not a number' => ['update', 'abc', "Invalid value for field 'id': abc"],
    'create and update, not a number' => ['create_and_update', '1.5', "Invalid value for field 'id': 1.5"],
    'update, unknown' => ['update', '999999', 'No company with id 999999.'],
    'create and update, unknown' => ['create_and_update', '999999', 'No company with id 999999.'],
    'update, other organization' => ['update', '{stranger}', 'No company with id {stranger}.'],
    'create and update, other organization' => ['create_and_update', '{stranger}', 'No company with id {stranger}.'],
    'update, trashed' => ['update', '{gone}', 'The company with id {gone} is in the trash. Restore it first.'],
    'create and update, trashed' => ['create_and_update', '{gone}', 'The company with id {gone} is in the trash. Restore it first.'],
]);

it('reports what the matcher refuses', function () {
    Company::factory()->count(2)->create(['organization_id' => $this->org->id, 'name' => 'Twin', 'website' => null]);

    $notification = ($this->update)("name\nTwin\n");

    expect($notification->data['body'])->toContain('Row 1: Several companies are named Twin. Add the company website to choose.');
});

it('fails a company in the trash found by name', function () {
    $this->plain->delete();

    $notification = ($this->update)("name,phone\nPlain Co,+33 1\n");

    expect($notification->data['body'])->toContain('is in the trash. Restore it first.');
});

it('validates the values and changes nothing when one is invalid', function () {
    $notification = ($this->update)("name,website,industry,employees\nInitech,initech.com,Space,10\n");

    expect($notification->data['body'])->toContain("Invalid value for field 'industry': Space")
        ->and(($this->fresh)($this->initech)->employees)->toBe(85);
});

it('checks the unique custom field against the others, not the company itself', function () {
    $taken = ($this->update)("name,website,VAT Number\nInitech,initech.com,FR2\n");

    expect($taken->data['body'])->toContain("Duplicate value for unique field 'VAT Number'.")
        ->and(($this->fresh)($this->initech)->custom_field_values[$this->vat->key])->toBe('FR1');

    $own = ($this->update)("name,website,VAT Number,phone\nInitech,initech.com,FR1,+33 1\n");

    expect($own->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->initech)->phone)->toBe('+33 1');
});

it('creates the address of a company that has none, only when a cell has a value', function () {
    ($this->update)("name,website,city\nPlain Co,,-\n");

    expect(($this->fresh)($this->plain)->address_id)->toBeNull();

    ($this->update)("name,website,city\nPlain Co,,Lyon\n");

    $address = ($this->addressOf)($this->plain);

    expect($address->city)->toBe('Lyon')
        ->and($address->organization_id)->toBe($this->org->id);
});

it('changes only the given cells of an existing address', function () {
    ($this->update)("name,website,street\nInitech,initech.com,2 Side St\n");

    expect(($this->addressOf)($this->initech)->street)->toBe('2 Side St')
        ->and(($this->addressOf)($this->initech)->city)->toBe('Paris');
});

it('queues the sync of the segments when the type changes', function () {
    Queue::fake([SyncSegmentMembership::class]);
    $other = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Enterprise']);
    $segment = Segment::factory()->for($this->org)->published()->withRules([
        new SegmentRuleData('rule-1', 'Company', [
            SegmentConditionData::make(SegmentConditionType::Company, null, SegmentOperator::CompanyTypeIsAnyOf, ['values' => [$other->id]]),
        ]),
    ])->create();

    ($this->update)("name,website,type\nInitech,initech.com,Enterprise\n");

    expect(($this->fresh)($this->initech)->company_type_id)->toBe($other->id);
    Queue::assertPushed(SyncSegmentMembership::class, fn (SyncSegmentMembership $job): bool => $job->segmentId === $segment->id);
});

it('never touches the company of another organization with the same name', function () {
    $other = Organization::factory()->create();
    $theirs = Company::factory()->create(['organization_id' => $other->id, 'name' => 'Initech', 'website' => 'initech.com', 'phone' => '000']);

    ($this->update)("name,website,phone\nInitech,initech.com,+33 1\n");

    expect(($this->fresh)($this->initech)->phone)->toBe('+33 1')
        ->and(($this->fresh)($theirs)->phone)->toBe('000');
});

it('names the created and updated companies when some rows fail', function () {
    $notification = ($this->upsert)("name,website,industry\nInitech,initech.com,\nNova,nova.io,\nBad,bad.io,Space\n");

    expect($notification->data['title'])->toBe('Import complete with errors')
        ->and($notification->data['body'])->toStartWith('Created: 1 | Updated: 1 | Failed: 1');
});

it('tells in update modes that rows were kept when the import crashes', function () {
    DatabaseNotification::query()->delete();
    (new ProcessCompanyImportJob('company-imports/none.csv', $this->org->id, $this->user->id, ImportMode::CreateAndUpdate))->failed(null);

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])
        ->toBe('Something went wrong while importing your file. Rows already imported or updated were kept; you can upload the file again.');

    DatabaseNotification::query()->delete();
    (new ProcessCompanyImportJob('company-imports/none.csv', $this->org->id, $this->user->id))->failed(null);

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toContain('existing companies will be reported as already existing');
});

it('refuses a merged company by id and names its survivor', function (string $mode) {
    $survivor = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex', 'website' => 'globex.test']);
    $old = Company::factory()->mergedInto($survivor)->create(['name' => 'Globex Old', 'website' => 'globex-old.test']);
    $before = ($this->fresh)($old)->only(['name', 'website', 'deleted_at', 'merged_into_id']);
    $count = ($this->count)();

    $notification = ($this->importFile)("id,name\n{$old->id},Renamed\n", ImportMode::from($mode));

    expect($notification->data['body'])->toContain("Row 1: The company with id {$old->id} was merged into Globex (id {$survivor->id}). Use that company instead.")
        ->and(($this->fresh)($old)->only(['name', 'website', 'deleted_at', 'merged_into_id']))->toEqual($before)
        ->and(($this->count)())->toBe($count);
})->with(['update', 'create_and_update']);

it('fails only the row with a too long text, without repeating it', function () {
    $background = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Background', 'type' => 'textarea', 'unique' => false, 'order' => 2]);
    $this->initech->update(['custom_field_values' => [...$this->initech->custom_field_values, $background->key => 'before']]);
    $tooLong = str_repeat('é', 10001);

    $notification = ($this->update)("name,website,phone,Background\nInitech,initech.com,+33 9 99,{$tooLong}\nPlain Co,,+33 8 88,after\n");

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 1 | Failed: 1')
        ->toContain("Row 1: The value of 'Background' can't be longer than 10,000 characters.")
        ->not->toContain('ééé')
        ->and(($this->fresh)($this->initech)->phone)->toBe($this->initech->phone)
        ->and(($this->fresh)($this->initech)->custom_field_values[$background->key])->toBe('before')
        ->and(($this->fresh)($this->plain)->phone)->toBe('+33 8 88')
        ->and(($this->fresh)($this->plain)->custom_field_values[$background->key])->toBe('after');
});

it('imports a longer stored text again and leaves its bytes as they are', function (Closure $cell) {
    $background = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Background', 'type' => 'textarea', 'unique' => false, 'order' => 2]);
    $stored = "  line one\r\nline two\n".str_repeat('é', 12000)."  \r\n";
    $this->initech->update(['custom_field_values' => [...$this->initech->custom_field_values, $background->key => $stored]]);

    $notification = ($this->update)("name,website,phone,Background\nInitech,initech.com,+33 9 99,\"{$cell($stored)}\"\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->initech)->phone)->toBe('+33 9 99')
        ->and(($this->fresh)($this->initech)->custom_field_values[$background->key])->toBe($stored);
})->with([
    'the same bytes' => [fn (string $stored): string => $stored],
    'line feeds' => [fn (string $stored): string => str_replace("\r\n", "\n", $stored)],
    'carriage returns and line feeds' => [fn (string $stored): string => str_replace(["\r\n", "\n"], ["\n", "\r\n"], $stored)],
]);

it('fails a row that edits a longer stored text', function () {
    $background = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Background', 'type' => 'textarea', 'unique' => false, 'order' => 2]);
    $stored = str_repeat('a', 12000);
    $this->initech->update(['custom_field_values' => [...$this->initech->custom_field_values, $background->key => $stored]]);

    $notification = ($this->update)("name,website,phone,Background\nInitech,initech.com,+33 9 99,{$stored}b\n");

    expect($notification->data['body'])->toContain("Row 1: The value of 'Background' can't be longer than 10,000 characters.")
        ->and(($this->fresh)($this->initech)->custom_field_values[$background->key])->toBe($stored);
});

it('writes the cell of a text within the maximum, even when only line breaks or outer spaces changed', function (string $stored, string $cell, string $written) {
    $background = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Background', 'type' => 'textarea', 'unique' => false, 'order' => 2]);
    $this->initech->update(['custom_field_values' => [...$this->initech->custom_field_values, $background->key => $stored]]);

    $notification = ($this->update)("name,website,Background\nInitech,initech.com,\"{$cell}\"\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->initech)->custom_field_values[$background->key])->toBe($written);
})->with([
    'another line break' => ["a\r\nb", "a\nb", "a\nb"],
    'outer spaces dropped' => ["  ab \n", 'ab', 'ab'],
    'exactly 10,000 characters' => [str_repeat('a', 9998)."\r\n", str_repeat('a', 9998), str_repeat('a', 9998)],
]);

it('fails only the row with a too long short value, without repeating it', function (string $type, string $before, string $max) {
    $field = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Short', 'type' => $type, 'unique' => false, 'order' => 2]);
    $this->initech->update(['phone' => '+33 1 11', 'custom_field_values' => [...$this->initech->custom_field_values, $field->key => $before]]);
    $tooLong = $max.mb_substr($max, -1);

    $notification = ($this->update)("name,website,phone,Short\nInitech,initech.com,+33 9 99,{$tooLong}\nPlain Co,,+33 8 88,{$max}\n");

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 1 | Failed: 1')
        ->toContain("Row 1: The value of 'Short' can't be longer than ".mb_strlen($max).' characters.')
        ->not->toContain(mb_substr($max, -3))
        ->and(($this->fresh)($this->initech)->phone)->toBe('+33 1 11')
        ->and(($this->fresh)($this->initech)->custom_field_values[$field->key])->toBe($before)
        ->and(($this->fresh)($this->plain)->phone)->toBe('+33 8 88')
        ->and(($this->fresh)($this->plain)->custom_field_values[$field->key])->toBe($max);
})->with([
    'a text field' => ['text', 'before', str_repeat('é', 255)],
    'a url field' => ['url', 'https://before.test', 'https://example.com/'.str_repeat('a', 235)],
    'a phone field' => ['phone', '123', str_repeat('1', 50)],
]);

it('applies the maximum of a short value to both kinds of row in create and update', function () {
    $field = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Short', 'type' => 'text', 'unique' => false, 'order' => 2]);
    $this->initech->update(['custom_field_values' => [...$this->initech->custom_field_values, $field->key => 'before']]);
    $tooLong = str_repeat('é', 256);

    $notification = ($this->upsert)("name,website,Short\nInitech,initech.com,{$tooLong}\nNova,nova.io,{$tooLong}\n");

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 0 | Failed: 2')
        ->and(($this->fresh)($this->initech)->custom_field_values[$field->key])->toBe('before')
        ->and(($this->count)())->toBe(3);
});

it('imports a longer stored short value again and leaves it as it is', function (string $type, string $stored, string $cell) {
    $field = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Short', 'type' => $type, 'unique' => false, 'order' => 2]);
    $this->initech->update(['custom_field_values' => [...$this->initech->custom_field_values, $field->key => $stored]]);

    $notification = ($this->update)("name,website,phone,Short\nInitech,initech.com,+33 9 99,\"{$cell}\"\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->initech)->phone)->toBe('+33 9 99')
        ->and(($this->fresh)($this->initech)->custom_field_values[$field->key])->toBe($stored);
})->with([
    'a text with outer spaces' => ['text', '  '.str_repeat('a', 300).' ', str_repeat('a', 300)],
    'a phone sent with spaces' => ['phone', str_repeat('1', 51), implode(' ', str_split(str_repeat('1', 51)))],
    'a url' => ['url', 'https://example.com/'.str_repeat('a', 300), 'https://example.com/'.str_repeat('a', 300)],
]);

it('fails a row that edits a longer stored short value', function (string $type, string $stored, string $cell, int $max) {
    $field = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Short', 'type' => $type, 'unique' => false, 'order' => 2]);
    $this->initech->update(['phone' => '+33 1 11', 'custom_field_values' => [...$this->initech->custom_field_values, $field->key => $stored]]);

    $notification = ($this->update)("name,website,phone,Short\nInitech,initech.com,+33 9 99,{$cell}\n");

    expect($notification->data['body'])->toContain("Row 1: The value of 'Short' can't be longer than {$max} characters.")
        ->and(($this->fresh)($this->initech)->phone)->toBe('+33 1 11')
        ->and(($this->fresh)($this->initech)->custom_field_values[$field->key])->toBe($stored);
})->with([
    'a shorter text' => ['text', str_repeat('a', 300), str_repeat('a', 299), 255],
    'a longer phone' => ['phone', str_repeat('1', 51), str_repeat('1', 52), 50],
]);

it('writes the cell of a short text within the maximum that only lost a space', function () {
    $field = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Short', 'type' => 'text', 'unique' => false, 'order' => 2]);
    $this->initech->update(['custom_field_values' => [...$this->initech->custom_field_values, $field->key => ' ab ']]);

    $notification = ($this->update)("name,website,Short\nInitech,initech.com,ab\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->initech)->custom_field_values[$field->key])->toBe('ab');
});

it('measures the digits of a phone cell for a company with no stored value', function () {
    $field = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Short', 'type' => 'phone', 'unique' => false, 'order' => 2]);
    $cell = implode(' ', str_split(str_repeat('1', 50)));

    $notification = ($this->update)("name,website,Short\nPlain Co,,{$cell}\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->plain)->custom_field_values[$field->key])->toBe(str_repeat('1', 50));
});
