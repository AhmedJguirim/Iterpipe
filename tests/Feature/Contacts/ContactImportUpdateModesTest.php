<?php

use App\Enums\ContactStatus;
use App\Enums\ExportFormat;
use App\Enums\ImportMode;
use App\Enums\LeadSource;
use App\Jobs\ProcessContactImportJob;
use App\Jobs\SyncSegmentMembership;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContactExportWriter;
use App\Services\Contacts\ContactEraser;
use App\Services\Contacts\ContactMerger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();

    $this->plan = CustomField::factory()->select()->for($this->org)->create(['name' => 'Plan', 'unique' => false, 'options' => [['label' => 'Free', 'value' => 'free'], ['label' => 'Pro', 'value' => 'pro']]]);
    $this->seats = CustomField::factory()->for($this->org)->create(['name' => 'Seats', 'type' => 'number', 'unique' => false]);
    $this->badge = CustomField::factory()->for($this->org)->create(['name' => 'Badge', 'type' => 'text', 'unique' => true]);

    $this->vip = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'VIP']);

    $this->ann = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Ann Old',
        'email' => 'ann@example.test',
        'phone' => '+33 1 11',
        'status' => ContactStatus::ActiveClient,
        'lead_source' => LeadSource::Referral,
        'custom_field_values' => [$this->plan->key => 'pro', $this->seats->key => 5, $this->badge->key => 'A-1'],
    ]);
    $this->ann->tags()->sync([$this->vip->id]);

    $this->bob = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Bob',
        'email' => 'bob@example.test',
        'phone' => null,
        'status' => ContactStatus::Lead,
        'lead_source' => null,
        'custom_field_values' => [],
    ]);

    $this->importFile = function (string $content, ImportMode $mode): DatabaseNotification {
        $path = 'contact-imports/test-'.uniqid().'.csv';
        Storage::disk('local')->put($path, $content);
        DatabaseNotification::query()->delete();

        ProcessContactImportJob::dispatchSync($path, $this->org->id, $this->user->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->user->id)->latest('created_at')->firstOrFail();
    };

    $this->update = fn (string $content): DatabaseNotification => ($this->importFile)($content, ImportMode::UpdateOnly);
    $this->upsert = fn (string $content): DatabaseNotification => ($this->importFile)($content, ImportMode::CreateAndUpdate);
    $this->fresh = fn (Contact $contact): Contact => Contact::withTrashed()->withoutGlobalScope('organization')->findOrFail($contact->id);
    $this->count = fn (): int => Contact::withTrashed()->withoutGlobalScope('organization')->where('organization_id', $this->org->id)->count();
    $this->tagNames = fn (Contact $contact): array => $contact->tags()->withoutGlobalScopes()->pluck('name')->sort()->values()->all();
    $this->companyNames = fn (Contact $contact): array => $contact->companies()->withoutGlobalScopes()->pluck('name')->sort()->values()->all();
    $this->untouched = fn (Contact $contact): array => $contact->only(['name', 'email', 'phone', 'status', 'lead_source', 'custom_field_values']);
});

describe('the mode enum', function () {
    it('tells what each mode does', function () {
        expect(ImportMode::CreateOnly->updatesExisting())->toBeFalse()
            ->and(ImportMode::CreateOnly->createsNew())->toBeTrue()
            ->and(ImportMode::UpdateOnly->updatesExisting())->toBeTrue()
            ->and(ImportMode::UpdateOnly->createsNew())->toBeFalse()
            ->and(ImportMode::CreateAndUpdate->updatesExisting())->toBeTrue()
            ->and(ImportMode::CreateAndUpdate->createsNew())->toBeTrue()
            ->and(ImportMode::CreateOnly->getLabel())->toBe('Create only')
            ->and(ImportMode::UpdateOnly->getDescription())->toBe('Updates the contacts that already exist. A contact that is not found is reported as failed.');
    });

    it('reads the state of the form, a case or a value', function () {
        expect(ImportMode::fromState(ImportMode::UpdateOnly))->toBe(ImportMode::UpdateOnly)
            ->and(ImportMode::fromState('create_and_update'))->toBe(ImportMode::CreateAndUpdate)
            ->and(ImportMode::fromState('create'))->toBe(ImportMode::CreateOnly);
    });
});

it('keeps create only as it was', function () {
    $notification = ($this->importFile)("name,email\nAnn New,ann@example.test\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toStartWith('Imported: 0 | Failed: 1')
        ->and($notification->data['body'])->toContain("A contact with email 'ann@example.test' already exists.")
        ->and(($this->fresh)($this->ann)->name)->toBe('Ann Old');
});

it('never reads the id column in create only', function () {
    $notification = ($this->importFile)("id,name,email\n{$this->ann->id},Zed,zed@example.test\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->name)->toBe('Ann Old')
        ->and(Contact::forOrganization($this->org->id)->where('email', 'zed@example.test')->exists())->toBeTrue();
});

it('updates by email and leaves the values of blank cells', function () {
    $notification = ($this->update)("name,email,phone,status,Plan,Seats\nAnn Renamed,ann@example.test,,,,\n");
    $ann = ($this->fresh)($this->ann);

    expect($ann->name)->toBe('Ann Renamed')
        ->and($ann->phone)->toBe('+33 1 11')
        ->and($ann->status)->toBe(ContactStatus::ActiveClient)
        ->and($ann->custom_field_values[$this->plan->key])->toBe('pro')
        ->and($ann->custom_field_values[$this->seats->key])->toEqual(5)
        ->and($notification->data['title'])->toBe('Import complete')
        ->and($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0');
});

it('replaces a value and clears with a dash', function () {
    ($this->update)("email,phone,lead source,Plan,Seats\nann@example.test,-,-,-,12\n");
    $ann = ($this->fresh)($this->ann);

    expect($ann->phone)->toBeNull()
        ->and($ann->lead_source)->toBeNull()
        ->and($ann->custom_field_values)->not->toHaveKey($this->plan->key)
        ->and($ann->custom_field_values[$this->seats->key])->toEqual(12)
        ->and($ann->custom_field_values[$this->badge->key])->toBe('A-1');
});

it('refuses a dash in a column that can not be cleared', function (string $column) {
    $content = $column === 'email'
        ? "id,email\n{$this->ann->id},-\n"
        : "email,{$column}\nann@example.test,-\n";
    $before = ($this->untouched)(($this->fresh)($this->ann));

    $notification = ($this->update)($content);

    expect($notification->data['body'])->toContain("Row 1: The '{$column}' column can't be cleared.")
        ->and(($this->untouched)(($this->fresh)($this->ann)))->toEqual($before);
})->with(['name', 'email', 'status', 'tags', 'company', 'company website']);

it('refuses a dash in a column that can not be cleared even when the contact does not exist', function () {
    $notification = ($this->upsert)("name,email\n-,nobody@example.test\n");

    expect($notification->data['body'])->toContain("The 'name' column can't be cleared.")
        ->and(($this->count)())->toBe(2);
});

it('only adds tags', function () {
    ($this->update)("email,tags\nann@example.test,Newsletter;VIP\n");

    expect(($this->tagNames)(($this->fresh)($this->ann)))->toBe(['Newsletter', 'VIP']);

    ($this->update)("email,tags\nann@example.test,\n");

    expect(($this->tagNames)(($this->fresh)($this->ann)))->toBe(['Newsletter', 'VIP']);
});

it('restores a trashed tag it adds', function () {
    $old = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old']);
    $old->delete();

    ($this->update)("email,tags\nbob@example.test,Old\n");

    expect(($this->tagNames)(($this->fresh)($this->bob)))->toBe(['Old'])
        ->and(Tag::withTrashed()->withoutGlobalScope('organization')->find($old->id)->trashed())->toBeFalse();
});

it('fails an unknown email in update only and creates nothing', function () {
    $notification = ($this->update)("email\nnobody@example.test\n");

    expect($notification->data['body'])->toContain("Row 1: No contact with email 'nobody@example.test'.")
        ->and(($this->count)())->toBe(2);
});

it('requires a valid email to find a contact', function (string $cell, string $error) {
    $notification = ($this->update)("name,email\nX,{$cell}\n");

    expect($notification->data['body'])->toContain($error);
})->with([
    'invalid' => ['not-an-email', 'Invalid email: not-an-email'],
]);

it('fails a row with neither an id nor an email in update only', function () {
    $notification = ($this->update)("name,email\nX,\n");

    expect($notification->data['body'])->toContain('Row 1: An id or an email is required to find the contact.')
        ->and(($this->count)())->toBe(2);
});

it('creates a contact without an email in create only', function () {
    $notification = ($this->importFile)("name,email,phone\nZoe Name,,+33 1 22\n", ImportMode::CreateOnly);
    $zoe = Contact::forOrganization($this->org->id)->where('name', 'Zoe Name')->sole();

    expect($notification->data['body'])->toStartWith('Imported: 1 | Failed: 0')
        ->and($zoe->email)->toBeNull()
        ->and($zoe->phone)->toBe('+33 1 22');
});

it('creates two contacts for two email-less rows with the same name', function () {
    $notification = ($this->importFile)("name,email\nSam,\nSam,\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toStartWith('Imported: 2 | Failed: 0')
        ->and(Contact::forOrganization($this->org->id)->where('name', 'Sam')->whereNull('email')->count())->toBe(2);
});

it('refuses an email-less row whose id names an existing contact in create only', function () {
    $nora = Contact::factory()->withoutEmail()->create(['organization_id' => $this->org->id, 'name' => 'Nora']);

    $notification = ($this->importFile)("id,name,email\n{$nora->id},Nora,\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toStartWith('Imported: 0 | Failed: 1')
        ->and($notification->data['body'])->toContain("Row 1: A contact with id {$nora->id} already exists.")
        ->and(($this->count)())->toBe(3);
});

it('refuses an email-less row whose id names a deleted contact in create only', function () {
    $nora = Contact::factory()->withoutEmail()->create(['organization_id' => $this->org->id, 'name' => 'Nora']);
    $nora->delete();

    $notification = ($this->importFile)("id,name,email\n{$nora->id},Nora,\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toContain("A deleted contact with id {$nora->id} already exists. Restore it from the trash instead of importing it again.")
        ->and(($this->count)())->toBe(3);
});

it('creates an email-less row whose id cell matches no contact of the organization', function (string $idCell) {
    $globex = Organization::factory()->create();
    $foreign = Contact::factory()->withoutEmail()->create(['organization_id' => $globex->id, 'name' => 'Globex Gus']);
    $idCell = match ($idCell) {
        'foreign' => (string) $foreign->id,
        'letter' => $this->ann->id.'x',
        default => $idCell,
    };

    $notification = ($this->importFile)("id,name,email\n{$idCell},Nora,\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(Contact::forOrganization($this->org->id)->where('name', 'Nora')->sole()->email)->toBeNull()
        ->and(($this->fresh)($foreign)->only(['name', 'organization_id']))->toBe(['name' => 'Globex Gus', 'organization_id' => $globex->id]);
})->with(['unknown id' => '999999', 'not digits' => 'abc', 'digits with a letter' => 'letter', 'id of another organization' => 'foreign']);

it('ignores the id cell of a row with an email in create only, even for an email-less contact', function () {
    $nora = Contact::factory()->withoutEmail()->create(['organization_id' => $this->org->id, 'name' => 'Nora']);

    $notification = ($this->importFile)("id,name,email\n{$nora->id},Zed,zed@example.test\n", ImportMode::CreateOnly);

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(($this->fresh)($nora)->name)->toBe('Nora');
});

it('creates a contact without an email in create and update when the row has no id', function () {
    $notification = ($this->upsert)("name,email\nAnn Two,ann@example.test\nZoe Name,\n");

    expect($notification->data['body'])->toBe('Created: 1 | Updated: 1 | Failed: 0')
        ->and(Contact::forOrganization($this->org->id)->where('name', 'Zoe Name')->sole()->email)->toBeNull();
});

it('gives an email to an email-less contact found by id', function () {
    $nora = Contact::factory()->withoutEmail()->create(['organization_id' => $this->org->id, 'name' => 'Nora', 'phone' => null]);

    $notification = ($this->update)("id,email\n{$nora->id},Nora@Example.test\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($nora)->email)->toBe('nora@example.test');
});

it('fills a field of an email-less contact found by id and keeps its email empty', function () {
    $nora = Contact::factory()->withoutEmail()->create(['organization_id' => $this->org->id, 'name' => 'Nora', 'phone' => null]);

    ($this->update)("id,name,email,phone\n{$nora->id},,,+33 6 00\n");

    expect(($this->fresh)($nora)->only(['name', 'email', 'phone']))->toBe(['name' => 'Nora', 'email' => null, 'phone' => '+33 6 00']);
});

it('creates and updates in create and update', function () {
    $notification = ($this->upsert)("name,email\nAnn Two,ann@example.test\nCarl,carl@example.test\n");
    $carl = Contact::forOrganization($this->org->id)->where('email', 'carl@example.test')->sole();

    expect(($this->fresh)($this->ann)->name)->toBe('Ann Two')
        ->and($carl->status)->toBe(ContactStatus::Lead)
        ->and($notification->data['body'])->toBe('Created: 1 | Updated: 1 | Failed: 0');
});

it('keeps the status of an existing contact when the cell is blank, and gives a new one Lead', function () {
    ($this->upsert)("name,email,status\nAnn,ann@example.test,\nDan,dan@example.test,\n");

    expect(($this->fresh)($this->ann)->status)->toBe(ContactStatus::ActiveClient)
        ->and(Contact::forOrganization($this->org->id)->where('email', 'dan@example.test')->sole()->status)->toBe(ContactStatus::Lead);
});

it('updates a contact without an email by id and keeps its email empty', function () {
    $nora = Contact::factory()->withoutEmail()->create(['organization_id' => $this->org->id, 'name' => 'Nora']);

    $notification = ($this->update)("id,name,email\n{$nora->id},Nora Renamed,\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($nora)->name)->toBe('Nora Renamed')
        ->and(($this->fresh)($nora)->email)->toBeNull();
});

it('lets the id win over the email', function () {
    $before = [($this->untouched)(($this->fresh)($this->ann)), ($this->untouched)(($this->fresh)($this->bob))];

    $notification = ($this->update)("id,email,name\n{$this->ann->id},bob@example.test,Ann By Id\n");

    expect($notification->data['body'])->toContain("A contact with email 'bob@example.test' already exists.")
        ->and([($this->untouched)(($this->fresh)($this->ann)), ($this->untouched)(($this->fresh)($this->bob))])->toEqual($before);

    ($this->update)("id,email,name\n{$this->ann->id},,Ann By Id\n");

    expect(($this->fresh)($this->ann)->name)->toBe('Ann By Id')
        ->and(($this->fresh)($this->ann)->email)->toBe('ann@example.test');
});

it('never falls back to the email when the id is not found', function () {
    $notification = ($this->upsert)("id,email,name\n999999,ann@example.test,Hijack\n");

    expect($notification->data['body'])->toContain('No contact with id 999999.')
        ->and(($this->fresh)($this->ann)->name)->toBe('Ann Old')
        ->and(($this->count)())->toBe(2);
});

it('corrects an email through the id, lowercased', function () {
    ($this->update)("id,email\n{$this->ann->id},ANN.NEW@example.test\n");

    expect(($this->fresh)($this->ann)->email)->toBe('ann.new@example.test');
});

it('refuses the email of a deleted contact when correcting an email', function () {
    $this->bob->delete();

    $notification = ($this->update)("id,email\n{$this->ann->id},bob@example.test\n");

    expect($notification->data['body'])->toContain("A contact with email 'bob@example.test' already exists.")
        ->and(($this->fresh)($this->ann)->email)->toBe('ann@example.test');
});

it('refuses an invalid email correction', function () {
    $notification = ($this->update)("id,email\n{$this->ann->id},nope\n");

    expect($notification->data['body'])->toContain('Invalid email: nope');
});

it('fails the rows with a bad id', function (string $mode, string $idCell, string $error) {
    $other = Organization::factory()->create();
    $stranger = Contact::factory()->create(['organization_id' => $other->id, 'name' => 'Stranger', 'email' => 'ann@example.test']);
    $gone = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gone', 'email' => 'gone@example.test']);
    $gone->delete();
    $cell = str_replace(['{stranger}', '{gone}'], [(string) $stranger->id, (string) $gone->id], $idCell);

    $notification = ($this->importFile)("id,name,email\n{$cell},Zed,zed@example.test\n", ImportMode::from($mode));

    expect($notification->data['body'])->toContain('Row 1: '.str_replace(['{stranger}', '{gone}'], [(string) $stranger->id, (string) $gone->id], $error))
        ->and(Contact::withTrashed()->withoutGlobalScope('organization')->where('organization_id', $this->org->id)->count())->toBe(3)
        ->and(Contact::withTrashed()->withoutGlobalScope('organization')->where('email', 'zed@example.test')->exists())->toBeFalse();
})->with([
    'update, not a number' => ['update', 'abc', "Invalid value for field 'id': abc"],
    'create and update, not a number' => ['create_and_update', '1.5', "Invalid value for field 'id': 1.5"],
    'update, unknown' => ['update', '999999', 'No contact with id 999999.'],
    'create and update, unknown' => ['create_and_update', '999999', 'No contact with id 999999.'],
    'update, other organization' => ['update', '{stranger}', 'No contact with id {stranger}.'],
    'create and update, other organization' => ['create_and_update', '{stranger}', 'No contact with id {stranger}.'],
    'update, deleted' => ['update', '{gone}', 'The contact with id {gone} is deleted. Restore it from the trash first.'],
    'create and update, deleted' => ['create_and_update', '{gone}', 'The contact with id {gone} is deleted. Restore it from the trash first.'],
]);

it('refuses a deleted contact found by email, in both modes', function (ImportMode $mode) {
    $this->bob->delete();

    $notification = ($this->importFile)("email\nbob@example.test\n", $mode);

    expect($notification->data['body'])->toContain("A deleted contact with email 'bob@example.test' exists. Restore it from the trash first.")
        ->and(($this->fresh)($this->bob)->trashed())->toBeTrue();
})->with([ImportMode::UpdateOnly, ImportMode::CreateAndUpdate]);

it('changes nothing when a value is invalid', function () {
    $notification = ($this->update)("email,Plan,phone\nann@example.test,Gold,+33 9\n");

    expect($notification->data['body'])->toContain("Invalid value for field 'Plan': Gold")
        ->and(($this->fresh)($this->ann)->phone)->toBe('+33 1 11');
});

it('fails an invalid status and lead source', function (string $column) {
    $notification = ($this->update)("email,{$column}\nann@example.test,nonsense\n");

    expect($notification->data['body'])->toContain("Invalid value for field '{$column}': nonsense");
})->with(['status', 'lead source']);

it('reads a status and a lead source by label and sets them', function () {
    ($this->update)("email,status,lead source\nbob@example.test,Active Client,LinkedIn\n");

    expect(($this->fresh)($this->bob)->status)->toBe(ContactStatus::ActiveClient)
        ->and(($this->fresh)($this->bob)->lead_source)->toBe(LeadSource::LinkedIn);
});

it('checks the unique custom fields against the others, not the contact itself', function () {
    $this->bob->update(['custom_field_values' => [$this->badge->key => 'B-1']]);

    $taken = ($this->update)("email,Badge\nann@example.test,B-1\n");

    expect($taken->data['body'])->toContain("Duplicate value for unique field 'Badge'.")
        ->and(($this->fresh)($this->ann)->custom_field_values[$this->badge->key])->toBe('A-1');

    $own = ($this->update)("email,Badge,Seats\nann@example.test,A-1,9\n");

    expect($own->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->custom_field_values[$this->seats->key])->toEqual(9);
});

describe('the companies of an update', function () {
    beforeEach(function () {
        $this->acme = Company::factory()->create([
            'organization_id' => $this->org->id,
            'name' => 'Acme',
            'website' => 'acme.com',
            'address_id' => Address::factory()->create(['organization_id' => $this->org->id, 'city' => 'Paris'])->id,
        ]);
    });

    it('links an existing company without changing it, and says so', function () {
        $notification = ($this->update)("email,company,company website,company city\nbob@example.test,Acme,acme.com,Lyon\n");

        expect(($this->companyNames)(($this->fresh)($this->bob)))->toBe(['Acme'])
            ->and(Address::withoutGlobalScopes()->find($this->acme->address_id)->city)->toBe('Paris')
            ->and($notification->data['body'])->toContain('Company details were not changed for existing companies.');
    });

    it('creates a new company and keeps the other links', function () {
        $this->bob->companies()->attach($this->acme->id);

        $notification = ($this->update)("email,company,company city\nbob@example.test,Nova,Lyon\n");

        expect(($this->companyNames)(($this->fresh)($this->bob)))->toBe(['Acme', 'Nova'])
            ->and(Address::withoutGlobalScopes()->find(Company::forOrganization($this->org->id)->where('name', 'Nova')->sole()->address_id)->city)->toBe('Lyon')
            ->and($notification->data['body'])->toContain('Companies created: 1');
    });

    it('never links twice', function () {
        $this->bob->companies()->attach($this->acme->id);

        ($this->update)("email,company,company website\nbob@example.test,Acme,acme.com\n");

        expect(($this->companyNames)(($this->fresh)($this->bob)))->toBe(['Acme']);
    });

    it('fails the row for a company in the trash and changes nothing', function () {
        $this->acme->delete();

        $notification = ($this->update)("email,phone,company,company website\nbob@example.test,+33 7,Acme,acme.com\n");

        expect($notification->data['body'])->toContain('Row 1:')
            ->and(($this->fresh)($this->bob)->phone)->toBeNull()
            ->and(($this->companyNames)(($this->fresh)($this->bob)))->toBe([]);
    });

    it('creates no company when the row fails on another cell', function () {
        ($this->update)("email,Plan,company\nbob@example.test,Gold,Nova\n");

        expect(Company::forOrganization($this->org->id)->where('name', 'Nova')->exists())->toBeFalse();
    });
});

it('queues the sync of the published segments after an update', function () {
    Queue::fake([SyncSegmentMembership::class]);
    $segment = Segment::factory()->for($this->org)->published()->create();

    ($this->update)("email,Plan\nbob@example.test,Pro\n");

    Queue::assertPushed(SyncSegmentMembership::class, fn (SyncSegmentMembership $job): bool => (fn () => $this->segmentId)->call($job) === $segment->id);
});

it('does not queue a sync when no row succeeded', function () {
    Queue::fake([SyncSegmentMembership::class]);
    Segment::factory()->for($this->org)->published()->create();

    ($this->update)("email\nnobody@example.test\n");

    Queue::assertNotPushed(SyncSegmentMembership::class);
});

it('never touches the contact of another organization with the same email', function () {
    $other = Organization::factory()->create();
    $theirs = Contact::factory()->create(['organization_id' => $other->id, 'name' => 'Theirs', 'email' => 'bob@example.test']);

    ($this->update)("email,name\nbob@example.test,Mine\n");

    expect(($this->fresh)($this->bob)->name)->toBe('Mine')
        ->and(Contact::withoutGlobalScopes()->find($theirs->id)->name)->toBe('Theirs');
});

it('names the created and updated contacts when some rows fail', function () {
    $notification = ($this->upsert)("name,email,status\nAnn Two,ann@example.test,\nCarl,carl@example.test,\nBad,bad@example.test,nonsense\n");

    expect($notification->data['title'])->toBe('Import complete with errors')
        ->and($notification->data['body'])->toStartWith('Created: 1 | Updated: 1 | Failed: 1');
});

it('keeps the id column in the failed rows file', function () {
    ($this->update)("id,email,Plan\n{$this->ann->id},ann@example.test,Gold\n");

    $file = Storage::disk('local')->files('contact-imports');

    expect(collect($file)->contains(fn (string $path): bool => str_contains(Storage::disk('local')->get($path), '_row_number,_error,id,email,Plan')))->toBeTrue();
});

it('tells in update modes that rows were kept when the import crashes', function () {
    $job = new ProcessContactImportJob('contact-imports/none.csv', $this->org->id, $this->user->id, ImportMode::UpdateOnly);
    Queue::fake([SyncSegmentMembership::class]);
    DatabaseNotification::query()->delete();

    $job->failed(null);

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])
        ->toBe('Something went wrong while importing your file. Rows already imported or updated were kept; you can upload the file again.');

    DatabaseNotification::query()->delete();
    (new ProcessContactImportJob('contact-imports/none.csv', $this->org->id, $this->user->id))->failed(null);

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toContain('existing contacts will be reported as already existing');
});

describe('values longer than their column', function () {
    it('fails the row in update only and leaves the contact untouched, whatever the column', function (string $header, string $cells, string $letter, string $error) {
        $before = ($this->untouched)(($this->fresh)($this->ann));
        $csv = "{$header}\n".str_replace(['{A}', '{LONG}'], [(string) $this->ann->id, str_repeat($letter, 300)], $cells)."\n";

        $notification = ($this->update)($csv);

        expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 0 | Failed: 1')
            ->and($notification->data['body'])->toContain($error)
            ->and(($this->untouched)(($this->fresh)($this->ann)))->toBe($before)
            ->and(($this->tagNames)($this->ann))->toBe(['VIP']);
    })->with([
        'name by email' => ['name,email', '{LONG},ann@example.test', 'n', "Invalid value for field 'name': ".str_repeat('n', 50).'...'],
        'phone by email' => ['email,phone', 'ann@example.test,{LONG}', '1', "The value of 'phone' can't be longer than 50 characters."],
        'tags by email' => ['email,tags', 'ann@example.test,{LONG}', 't', "Invalid value for field 'tags': ".str_repeat('t', 50).'...'],
        'name by id' => ['id,name', '{A},{LONG}', 'n', "Invalid value for field 'name': ".str_repeat('n', 50).'...'],
    ]);

    it('creates no tag when a tag cell of an update is too long', function () {
        ($this->update)("email,tags\nann@example.test,Fresh;".str_repeat('t', 300)."\n");

        expect(Tag::withTrashed()->where('name', 'Fresh')->exists())->toBeFalse();
    });

    it('goes on after the bad row in update only', function () {
        $notification = ($this->update)("email,name\nann@example.test,Ann Two\nbob@example.test,".str_repeat('n', 300)."\nann@example.test,Ann Three\n");

        expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 2 | Failed: 1')
            ->and(($this->fresh)($this->ann)->name)->toBe('Ann Three')
            ->and(($this->fresh)($this->bob)->name)->toBe('Bob');
    });

    it('fails the row in create and update and creates nothing', function () {
        $before = ($this->count)();

        $notification = ($this->upsert)("name,email\n".str_repeat('n', 300).",new@example.test\n");

        expect($notification->data['body'])->toContain("Invalid value for field 'name': ".str_repeat('n', 50).'...')
            ->and(($this->count)())->toBe($before);
    });

    it('still reports a 300 character email as invalid in update only', function () {
        $email = str_repeat('a', 300).'@example.test';

        $notification = ($this->update)("email,name\n{$email},X\n");

        expect($notification->data['body'])->toContain('Failed: 1');
    });
});

describe('merged contacts and companies', function () {
    beforeEach(function () {
        $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
        $this->adaOld = Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada L.', 'email' => 'ada.l@example.test']);
        $this->globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex', 'website' => 'globex.test']);
        Company::factory()->mergedInto($this->globex)->create(['name' => 'Globex Old', 'website' => 'globex-old.test']);
        $this->replaceIds = fn (string $text): string => str_replace(['{ada}', '{old}', '{globex}'], [(string) $this->ada->id, (string) $this->adaOld->id, (string) $this->globex->id], $text);
    });

    it('refuses the rows that point at a merged contact and names its survivor', function (string $mode, string $csv, string $message) {
        $before = ($this->count)();
        $oldBefore = ($this->fresh)($this->adaOld)->only(['name', 'email', 'deleted_at', 'merged_into_id']);

        $notification = ($this->importFile)(($this->replaceIds)($csv), ImportMode::from($mode));

        expect($notification->data['body'])->toMatch('/^(Imported: 0|Created: 0 \| Updated: 0) \| Failed: 1/')
            ->and($notification->data['body'])->toContain('Row 1: '.($this->replaceIds)($message))
            ->and(($this->fresh)($this->adaOld)->only(['name', 'email', 'deleted_at', 'merged_into_id']))->toEqual($oldBefore)
            ->and(($this->count)())->toBe($before);
    })->with([
        'create only, by email' => ['create', "name,email\nAda Again,ada.l@example.test\n", "The contact with email 'ada.l@example.test' was merged into Ada Lovelace (id {ada}). Use that contact instead."],
        'create only, by id' => ['create', "id,name,email\n{old},Ada Again,\n", 'The contact with id {old} was merged into Ada Lovelace (id {ada}). Use that contact instead.'],
        'update only, by email' => ['update', "name,email\nAda Again,ada.l@example.test\n", "The contact with email 'ada.l@example.test' was merged into Ada Lovelace (id {ada}). Use that contact instead."],
        'create and update, by email' => ['create_and_update', "name,email\nAda Again,ada.l@example.test\n", "The contact with email 'ada.l@example.test' was merged into Ada Lovelace (id {ada}). Use that contact instead."],
        'update only, by id' => ['update', "id,name\n{old},Ada Again\n", 'The contact with id {old} was merged into Ada Lovelace (id {ada}). Use that contact instead.'],
        'create and update, by id' => ['create_and_update', "id,name\n{old},Ada Again\n", 'The contact with id {old} was merged into Ada Lovelace (id {ada}). Use that contact instead.'],
    ]);

    it('keeps the plain deleted messages for a deleted contact that was not merged', function () {
        $tom = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom Trash', 'email' => 'tom@example.test']);
        $tom->delete();

        $create = ($this->importFile)("name,email\nTom Again,tom@example.test\n", ImportMode::CreateOnly);
        $update = ($this->update)("id,name\n{$tom->id},Tom Again\n");

        expect($create->data['body'])->toContain("A deleted contact with email 'tom@example.test' already exists. Restore it from the trash instead of importing it again.")
            ->and($update->data['body'])->toContain("The contact with id {$tom->id} is deleted. Restore it from the trash first.");
    });

    it('does not let an update row move a live contact onto a merged contact email', function () {
        $notification = ($this->update)("id,email\n{$this->bob->id},ada.l@example.test\n");

        expect($notification->data['body'])->toContain("Row 1: The email 'ada.l@example.test' belongs to a contact merged into Ada Lovelace (id {$this->ada->id}). It can't be reused.")
            ->and(($this->fresh)($this->bob)->email)->toBe('bob@example.test');
    });

    it('keeps the plain message when an update row moves a contact onto a live contact email', function () {
        $notification = ($this->update)("id,email\n{$this->bob->id},ann@example.test\n");

        expect($notification->data['body'])->toContain("Row 1: A contact with email 'ann@example.test' already exists.")
            ->and(($this->fresh)($this->bob)->email)->toBe('bob@example.test');
    });

    it('names the survivor of a merged company in the company column', function () {
        $notification = ($this->importFile)("name,email,company\nCara,cara@example.test,Globex Old\n", ImportMode::CreateOnly);

        expect($notification->data['body'])->toContain("Row 1: The company Globex Old was merged into Globex (id {$this->globex->id}). Use that company instead.")
            ->and(Contact::withTrashed()->withoutGlobalScope('organization')->where('name', 'Cara')->exists())->toBeFalse();
    });

    it('shows a survivor name with markup as plain text in the notification', function () {
        $this->ada->update(['name' => '<img src=x onerror=alert(1)>']);

        $notification = ($this->importFile)("name,email\nAda Again,ada.l@example.test\n", ImportMode::CreateOnly);

        expect($notification->data['body'])->toContain('was merged into &lt;img src=x onerror=alert(1)&gt; (id')
            ->and($notification->data['body'])->not->toContain('<img');
    });
});

describe('erased contacts', function () {
    beforeEach(function () {
        $this->ada = Contact::factory()->erased()->create(['organization_id' => $this->org->id]);
        $this->adaBefore = ($this->fresh)($this->ada)->only(['name', 'email', 'phone', 'erased_at', 'deleted_at']);
    });

    it('says an erased contact was erased, in every mode that reads the id', function (ImportMode $mode, string $email) {
        $before = ($this->count)();

        $notification = ($this->importFile)("id,name,email\n{$this->ada->id},Ada Lovelace,{$email}\n", $mode);

        expect($notification->data['body'])->toContain("Row 1: The contact with id {$this->ada->id} was erased and can't be restored or updated.")
            ->and($notification->data['body'])->not->toContain('Restore it from the trash')
            ->and(($this->fresh)($this->ada)->only(['name', 'email', 'phone', 'erased_at', 'deleted_at']))->toEqual($this->adaBefore)
            ->and(($this->fresh)($this->ada)->trashed())->toBeTrue()
            ->and(($this->count)())->toBe($before)
            ->and(Contact::withTrashed()->withoutGlobalScope('organization')->where('email', 'ada@example.test')->exists())->toBeFalse();
    })->with([
        'create only' => [ImportMode::CreateOnly, ''],
        'update only' => [ImportMode::UpdateOnly, ''],
        'create and update' => [ImportMode::CreateAndUpdate, ''],
        'update only, with an email cell' => [ImportMode::UpdateOnly, 'ada@example.test'],
        'create and update, with an email cell' => [ImportMode::CreateAndUpdate, 'ada@example.test'],
    ]);

    it('says erased, not merged, for a contact merged into another and erased with it', function (ImportMode $mode) {
        $bea = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bea', 'email' => 'bea@example.test']);
        $cid = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Cid', 'email' => 'cid@example.test']);
        app(ContactMerger::class)->merge($bea, $cid, [], $this->user);
        expect(app(ContactEraser::class)->erase($bea, $this->user))->toBeTrue()
            ->and(($this->fresh)($cid)->isErased())->toBeTrue()
            ->and(($this->fresh)($cid)->isMerged())->toBeTrue();

        $notification = ($this->importFile)("id,name\n{$cid->id},Cid\n", $mode);

        expect($notification->data['body'])->toContain("Row 1: The contact with id {$cid->id} was erased and can't be restored or updated.")
            ->and($notification->data['body'])->not->toContain('was merged into');
    })->with([ImportMode::CreateOnly, ImportMode::UpdateOnly, ImportMode::CreateAndUpdate]);

    it('keeps the restore hint for a contact that is only deleted', function (ImportMode $mode, string $expected) {
        $nora = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Nora', 'email' => 'nora@example.test']);
        $nora->delete();

        $notification = ($this->importFile)("id,name\n{$nora->id},Nora\n", $mode);

        expect($notification->data['body'])->toContain(str_replace('{id}', (string) $nora->id, $expected))
            ->and($notification->data['body'])->not->toContain('was erased');
    })->with([
        'create only' => [ImportMode::CreateOnly, 'A deleted contact with id {id} already exists. Restore it from the trash instead of importing it again.'],
        'update only' => [ImportMode::UpdateOnly, 'The contact with id {id} is deleted. Restore it from the trash first.'],
    ]);

    it('does not reveal an erased contact of another organization', function (ImportMode $mode) {
        $other = Organization::factory()->create();
        $gil = Contact::factory()->erased()->create(['organization_id' => $other->id]);
        $before = $gil->only(['name', 'email', 'erased_at', 'deleted_at']);

        $notification = ($this->importFile)("id,name\n{$gil->id},Gil\n", $mode);

        expect($notification->data['body'])->toContain("Row 1: No contact with id {$gil->id}.")
            ->and($notification->data['body'])->not->toContain('erased')
            ->and(($this->fresh)($gil)->only(['name', 'email', 'erased_at', 'deleted_at']))->toEqual($before);
    })->with([ImportMode::UpdateOnly, ImportMode::CreateAndUpdate]);
});

it('fails only the row with a too long text, without repeating it', function () {
    $background = CustomField::factory()->for($this->org)->create(['name' => 'Background', 'type' => 'textarea', 'unique' => false]);
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $background->key => 'before']]);
    $tooLong = str_repeat('é', 10001);

    $notification = ($this->update)("name,email,phone,Background\n,ann@example.test,+33 9 99,{$tooLong}\n,bob@example.test,+33 8 88,after\n");

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 1 | Failed: 1')
        ->toContain("Row 1: The value of 'Background' can't be longer than 10,000 characters.")
        ->not->toContain('ééé')
        ->and(($this->fresh)($this->ann)->phone)->toBe('+33 1 11')
        ->and(($this->fresh)($this->ann)->custom_field_values[$background->key])->toBe('before')
        ->and(($this->fresh)($this->bob)->phone)->toBe('+33 8 88')
        ->and(($this->fresh)($this->bob)->custom_field_values[$background->key])->toBe('after');
});

it('imports a longer stored text again and leaves its bytes as they are', function (Closure $cell) {
    $background = CustomField::factory()->for($this->org)->create(['name' => 'Background', 'type' => 'textarea', 'unique' => false]);
    $stored = "  line one\r\nline two\n".str_repeat('é', 12000)."  \r\n";
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $background->key => $stored]]);

    $notification = ($this->update)("name,email,phone,Background\n,ann@example.test,+33 9 99,\"{$cell($stored)}\"\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->phone)->toBe('+33 9 99')
        ->and(($this->fresh)($this->ann)->custom_field_values[$background->key])->toBe($stored);
})->with([
    'the same bytes' => [fn (string $stored): string => $stored],
    'line feeds' => [fn (string $stored): string => str_replace("\r\n", "\n", $stored)],
    'carriage returns and line feeds' => [fn (string $stored): string => str_replace(["\r\n", "\n"], ["\n", "\r\n"], $stored)],
]);

it('fails a row that edits a longer stored text', function () {
    $background = CustomField::factory()->for($this->org)->create(['name' => 'Background', 'type' => 'textarea', 'unique' => false]);
    $stored = str_repeat('a', 12000);
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $background->key => $stored]]);

    $notification = ($this->update)("name,email,phone,Background\n,ann@example.test,+33 9 99,{$stored}b\n");

    expect($notification->data['body'])->toContain("Row 1: The value of 'Background' can't be longer than 10,000 characters.")
        ->and(($this->fresh)($this->ann)->phone)->toBe('+33 1 11')
        ->and(($this->fresh)($this->ann)->custom_field_values[$background->key])->toBe($stored);
});

it('takes back an exported file holding a longer text under its field name', function (ExportFormat $format) {
    $background = CustomField::factory()->for($this->org)->create(['name' => 'Life, so far', 'type' => 'textarea', 'unique' => false]);
    $stored = ($format === ExportFormat::Xlsx ? '=' : '')."line one\r\nline two\n".str_repeat('é', 12000);
    $this->ann->update(['custom_field_values' => [$background->key => $stored]]);
    $path = 'contact-imports/round-trip.'.$format->value;
    Storage::disk('local')->makeDirectory('contact-imports');
    app(TenantContext::class)->run($this->org->id, fn (): int => (new ContactExportWriter(collect([$background])))
        ->write(Storage::disk('local')->path($path), $format, [[$this->ann->fresh()->load(['tags', 'companies', 'owner'])]]));
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync($path, $this->org->id, $this->user->id, ImportMode::UpdateOnly);

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toStartWith('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->custom_field_values)->toBe([$background->key => $stored]);
})->with([
    'a CSV file' => [ExportFormat::Csv],
    'an xlsx file' => [ExportFormat::Xlsx],
]);

it('writes the cell of a text within the maximum, even when only line breaks or outer spaces changed', function (string $stored, string $cell, string $written) {
    $background = CustomField::factory()->for($this->org)->create(['name' => 'Background', 'type' => 'textarea', 'unique' => false]);
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $background->key => $stored]]);

    $notification = ($this->update)("name,email,Background\n,ann@example.test,\"{$cell}\"\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->custom_field_values[$background->key])->toBe($written);
})->with([
    'another line break' => ["a\r\nb", "a\nb", "a\nb"],
    'outer spaces dropped' => ["  ab \n", 'ab', 'ab'],
    'exactly 10,000 characters' => [str_repeat('a', 9998)."\r\n", str_repeat('a', 9998), str_repeat('a', 9998)],
]);

it('fails only the row with a too long short value, without repeating it', function (string $type, string $before, string $max) {
    $field = CustomField::factory()->for($this->org)->create(['name' => 'Short', 'type' => $type, 'unique' => false]);
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $field->key => $before]]);
    $tooLong = $max.mb_substr($max, -1);

    $notification = ($this->update)("name,email,phone,Short\n,ann@example.test,+33 9 99,{$tooLong}\n,bob@example.test,+33 8 88,{$max}\n");

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 1 | Failed: 1')
        ->toContain("Row 1: The value of 'Short' can't be longer than ".mb_strlen($max).' characters.')
        ->not->toContain(mb_substr($max, -3))
        ->and(($this->fresh)($this->ann)->phone)->toBe('+33 1 11')
        ->and(($this->fresh)($this->ann)->custom_field_values[$field->key])->toBe($before)
        ->and(($this->fresh)($this->bob)->phone)->toBe('+33 8 88')
        ->and(($this->fresh)($this->bob)->custom_field_values[$field->key])->toBe($max);
})->with([
    'a text field' => ['text', 'before', str_repeat('é', 255)],
    'a url field' => ['url', 'https://before.test', 'https://example.com/'.str_repeat('a', 235)],
    'a phone field' => ['phone', '123', str_repeat('1', 50)],
]);

it('fails only the row with a too long contact phone, without repeating it', function () {
    $tooLong = str_repeat('1', 51);
    $max = str_repeat('2', 50);

    $notification = ($this->update)("name,email,phone\nAnn New,ann@example.test,{$tooLong}\nBob New,bob@example.test,{$max}\n");

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 1 | Failed: 1')
        ->toContain("Row 1: The value of 'phone' can't be longer than 50 characters.")
        ->not->toContain('111')
        ->and(($this->fresh)($this->ann)->only(['name', 'phone']))->toBe(['name' => 'Ann Old', 'phone' => '+33 1 11'])
        ->and(($this->fresh)($this->bob)->only(['name', 'phone']))->toBe(['name' => 'Bob New', 'phone' => $max]);
});

it('applies the maximum of a short value to both kinds of row in create and update', function (string $column, string $max) {
    CustomField::factory()->for($this->org)->create(['name' => 'Short', 'type' => 'text', 'unique' => false]);
    $tooLong = $max.mb_substr($max, -1);
    $before = ($this->untouched)($this->ann);

    $notification = ($this->upsert)("name,email,{$column}\nAnn New,ann@example.test,{$tooLong}\nNew,new@example.test,{$tooLong}\n");

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 0 | Failed: 2')
        ->and(($this->untouched)(($this->fresh)($this->ann)))->toEqual($before)
        ->and(($this->count)())->toBe(2);
})->with([
    'a text field' => ['Short', str_repeat('é', 255)],
    'the contact phone' => ['phone', str_repeat('1', 50)],
]);

it('applies the maximum to the company fields of an existing contact that names a new company', function () {
    $field = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Code', 'type' => 'text', 'unique' => false, 'order' => 1]);
    $nova = fn (): ?Company => Company::forOrganization($this->org->id)->where('name', 'Nova')->first();
    $before = ($this->untouched)($this->ann);
    $row = fn (string $value): string => "name,email,company,company: Code\nAnn New,ann@example.test,Nova,{$value}\n";

    $notification = ($this->update)($row(str_repeat('é', 256)));

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 0 | Failed: 1')
        ->toContain("Row 1: The value of 'company: Code' can't be longer than 255 characters.")
        ->and($nova())->toBeNull()
        ->and(($this->untouched)(($this->fresh)($this->ann)))->toEqual($before)
        ->and(($this->companyNames)($this->ann))->toBe([]);

    ($this->update)($row(str_repeat('é', 255)));

    expect($nova()->custom_field_values)->toBe([$field->key => str_repeat('é', 255)])
        ->and(($this->companyNames)($this->ann))->toBe(['Nova']);
});

it('imports a longer stored short value again and leaves it as it is', function (string $type, string $stored, string $cell) {
    $field = CustomField::factory()->for($this->org)->create(['name' => 'Short', 'type' => $type, 'unique' => false]);
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $field->key => $stored]]);

    $notification = ($this->update)("name,email,phone,Short\n,ann@example.test,+33 9 99,\"{$cell}\"\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->phone)->toBe('+33 9 99')
        ->and(($this->fresh)($this->ann)->custom_field_values[$field->key])->toBe($stored);
})->with([
    'a text with outer spaces' => ['text', '  '.str_repeat('a', 300).' ', str_repeat('a', 300)],
    'a phone sent with spaces' => ['phone', str_repeat('1', 51), implode(' ', str_split(str_repeat('1', 51)))],
    'a url' => ['url', 'https://example.com/'.str_repeat('a', 300), 'https://example.com/'.str_repeat('a', 300)],
]);

it('fails a row that edits a longer stored short value', function (string $type, string $stored, string $cell, int $max) {
    $field = CustomField::factory()->for($this->org)->create(['name' => 'Short', 'type' => $type, 'unique' => false]);
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $field->key => $stored]]);

    $notification = ($this->update)("name,email,phone,Short\n,ann@example.test,+33 9 99,{$cell}\n");

    expect($notification->data['body'])->toContain("Row 1: The value of 'Short' can't be longer than {$max} characters.")
        ->and(($this->fresh)($this->ann)->phone)->toBe('+33 1 11')
        ->and(($this->fresh)($this->ann)->custom_field_values[$field->key])->toBe($stored);
})->with([
    'a shorter text' => ['text', str_repeat('a', 300), str_repeat('a', 299), 255],
    'a longer phone' => ['phone', str_repeat('1', 51), str_repeat('1', 52), 50],
]);

it('writes the cell of a short text within the maximum that only lost a space', function () {
    $field = CustomField::factory()->for($this->org)->create(['name' => 'Short', 'type' => 'text', 'unique' => false]);
    $this->ann->update(['custom_field_values' => [...$this->ann->custom_field_values, $field->key => ' ab ']]);

    $notification = ($this->update)("name,email,Short\n,ann@example.test,ab\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->custom_field_values[$field->key])->toBe('ab');
});

it('measures the digits of a phone cell for a contact with no stored value', function () {
    $field = CustomField::factory()->for($this->org)->create(['name' => 'Short', 'type' => 'phone', 'unique' => false]);
    $cell = implode(' ', str_split(str_repeat('1', 50)));

    $notification = ($this->update)("name,email,Short\n,bob@example.test,{$cell}\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->bob)->custom_field_values[$field->key])->toBe(str_repeat('1', 50));
});

it('imports a longer stored contact phone again and keeps its spaces', function () {
    $stored = ' '.str_repeat('1', 51).' ';
    $this->ann->update(['phone' => $stored]);

    expect(($this->fresh)($this->ann)->phone)->toBe($stored);

    $notification = ($this->update)("name,email,phone\nAnn New,ann@example.test,".str_repeat('1', 51)."\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->only(['name', 'phone']))->toBe(['name' => 'Ann New', 'phone' => $stored]);
});

it('fails a row that edits a longer stored contact phone', function () {
    $stored = str_repeat('1', 51);
    $this->ann->update(['phone' => $stored]);

    $notification = ($this->update)("name,email,phone\nAnn New,ann@example.test,".str_repeat('1', 52)."\n");

    expect($notification->data['body'])->toContain("Row 1: The value of 'phone' can't be longer than 50 characters.")
        ->and(($this->fresh)($this->ann)->only(['name', 'phone']))->toBe(['name' => 'Ann Old', 'phone' => $stored]);
});

it('writes a contact phone within the maximum that only lost a space', function () {
    $this->ann->update(['phone' => ' +33 1 11']);

    expect(($this->fresh)($this->ann)->phone)->toBe(' +33 1 11');

    ($this->update)("name,email,phone\n,ann@example.test,+33 1 11\n");

    expect(($this->fresh)($this->ann)->phone)->toBe('+33 1 11');
});

it('clears a longer stored contact phone with a dash', function () {
    $this->ann->update(['phone' => str_repeat('1', 51)]);

    $notification = ($this->update)("name,email,phone\n,ann@example.test,-\n");

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->phone)->toBeNull();
});

it('takes back an exported file holding longer short values', function (ExportFormat $format) {
    $text = CustomField::factory()->for($this->org)->create(['name' => 'Life, so far', 'type' => 'text', 'unique' => false]);
    $url = CustomField::factory()->for($this->org)->create(['name' => 'Home page', 'type' => 'url', 'unique' => false]);
    $phone = CustomField::factory()->for($this->org)->create(['name' => 'Other phone', 'type' => 'phone', 'unique' => false]);
    $values = [
        $text->key => ($format === ExportFormat::Xlsx ? '=' : '').str_repeat('é', 300),
        $url->key => 'https://example.com/'.str_repeat('a', 300),
        $phone->key => str_repeat('1', 51),
    ];
    $this->ann->update(['phone' => str_repeat('2', 51), 'custom_field_values' => $values]);
    $path = 'contact-imports/round-trip-short.'.$format->value;
    Storage::disk('local')->makeDirectory('contact-imports');
    app(TenantContext::class)->run($this->org->id, fn (): int => (new ContactExportWriter(collect([$text, $url, $phone])))
        ->write(Storage::disk('local')->path($path), $format, [[$this->ann->fresh()->load(['tags', 'companies', 'owner'])]]));
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync($path, $this->org->id, $this->user->id, ImportMode::UpdateOnly);

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toStartWith('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->fresh)($this->ann)->phone)->toBe(str_repeat('2', 51))
        ->and(($this->fresh)($this->ann)->custom_field_values)->toEqual($values);
})->with([
    'a CSV file' => [ExportFormat::Csv],
    'an xlsx file' => [ExportFormat::Xlsx],
]);
