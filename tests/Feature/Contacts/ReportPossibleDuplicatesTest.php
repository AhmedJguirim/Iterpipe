<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

const POSSIBLE_DUPLICATES_TITLE = 'Possible duplicate contacts and companies';
const POSSIBLE_DUPLICATES_LAST_LINE = 'Open a contact or company to see its possible duplicates. Nothing was merged.';

beforeEach(function () {
    $this->acmeOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->globexOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = $this->acmeOwner->personalOrganization();
    $this->globex = $this->globexOwner->personalOrganization();

    $this->contact = fn ($organization, string $name, ?string $phone = null, array $state = []) => Contact::factory()->create([
        'organization_id' => $organization->id,
        'name' => $name,
        'phone' => $phone,
        ...$state,
    ]);

    $this->company = fn ($organization, string $name, array $state = []) => Company::factory()->create([
        'organization_id' => $organization->id,
        'name' => $name,
        ...$state,
    ]);

    $this->notificationsOf = fn (User $user) => DatabaseNotification::where('notifiable_id', $user->id)->get();
});

it('tells the owner about contacts sharing a phone number written differently', function () {
    ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    ($this->contact)($this->acme, 'Bob Ray', '216-22-333-444');
    ($this->contact)($this->acme, 'Cy Doe', '+216 99 000 111');

    Artisan::call('custom-fields:report-duplicates');

    $notifications = ($this->notificationsOf)($this->acmeOwner);

    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]->data['title'])->toBe(POSSIBLE_DUPLICATES_TITLE)
        ->and($notifications[0]->data['body'])->toBe("Same phone number: 1 numbers shared by more than one contact\n".POSSIBLE_DUPLICATES_LAST_LINE)
        ->and($notifications[0]->data['body'])->not->toContain('21622333444')
        ->and($notifications[0]->data['body'])->not->toContain('+216')
        ->and($notifications[0]->data['body'])->not->toContain('Ann Lee')
        ->and($notifications[0]->data['body'])->not->toContain('Bob Ray')
        ->and(($this->notificationsOf)($this->globexOwner))->toHaveCount(0);
});

it('compares a phone number of exactly the minimum digits and not one digit less', function () {
    ($this->contact)($this->acme, 'Ann Lee', '12-345');
    ($this->contact)($this->acme, 'Bob Ray', '12-345');

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0);

    ($this->contact)($this->acme, 'Cy Doe', '123 456');
    ($this->contact)($this->acme, 'Di Fox', '12-34-56');

    Artisan::call('custom-fields:report-duplicates');

    expect(($this->notificationsOf)($this->acmeOwner)[0]->data['body'])->toContain('Same phone number: 1 numbers');
});

it('ignores contacts without a phone number', function () {
    ($this->contact)($this->acme, 'Ann Lee', null);
    ($this->contact)($this->acme, 'Bob Ray', null);
    ($this->contact)($this->acme, 'Cy Doe', '');
    ($this->contact)($this->acme, 'Di Fox', '');

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0);
});

it('tells the owner about the same name at the same live company, ignoring case and outer spaces', function () {
    $initech = ($this->company)($this->acme, 'Initech');
    ($this->contact)($this->acme, 'Peter Gibbons')->companies()->attach($initech);
    ($this->contact)($this->acme, ' peter gibbons ')->companies()->attach($initech);

    Artisan::call('custom-fields:report-duplicates');

    $notifications = ($this->notificationsOf)($this->acmeOwner);

    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]->data['body'])->toContain('Same name at the same company: 1 names shared by more than one contact');
});

it('does not call a name a duplicate unless it is at the same live company', function (string $setup) {
    $initech = ($this->company)($this->acme, 'Initech', $setup === 'trashed' ? ['deleted_at' => now()] : []);
    $initrode = ($this->company)($this->acme, 'Initrode');

    $first = ($this->contact)($this->acme, 'Peter Gibbons');
    $second = ($this->contact)($this->acme, 'Peter Gibbons');

    match ($setup) {
        'different companies' => [$first->companies()->attach($initech), $second->companies()->attach($initrode)],
        'trashed' => [$first->companies()->attach($initech), $second->companies()->attach($initech)],
        default => null,
    };

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0);
})->with(['different companies', 'no company', 'trashed']);

it('ignores contacts with a blank name', function () {
    $initech = ($this->company)($this->acme, 'Initech');

    foreach (['', '   '] as $name) {
        ($this->contact)($this->acme, $name)->companies()->attach($initech);
    }

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0);
});

it('tells the owner about companies with the same name ignoring case and spacing', function () {
    ($this->company)($this->acme, 'Initech  SA');
    ($this->company)($this->acme, ' initech sa');
    ($this->company)($this->acme, 'Initrode');

    Artisan::call('custom-fields:report-duplicates');

    $notifications = ($this->notificationsOf)($this->acmeOwner);

    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]->data['body'])->toContain('Same company name: 1 names shared by more than one company');
});

it('never counts trashed, merged or erased records', function () {
    ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    ($this->contact)($this->acme, 'Bob Ray', '+216 22 333 444', ['deleted_at' => now()]);

    $survivor = ($this->contact)($this->acme, 'Cy Doe', '+216 55 666 777');
    Contact::factory()->mergedInto($survivor)->create(['name' => 'Cy Doe', 'phone' => '+216 55 666 777']);
    Contact::factory()->erased()->create(['organization_id' => $this->acme->id, 'phone' => '+216 11 000 999']);
    Contact::factory()->erased()->create(['organization_id' => $this->acme->id, 'phone' => '+216 11 000 999']);

    ($this->company)($this->acme, 'Initech');
    ($this->company)($this->acme, 'initech', ['deleted_at' => now()]);

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0);
});

it('counts groups of all three kinds in a fixed order', function () {
    foreach (['+216 22 333 444', '216 22 333 444', '(216) 22-333-444'] as $phone) {
        ($this->contact)($this->acme, 'Phone '.$phone, $phone);
    }

    foreach (['+216 55 666 777', '216 55 666 777'] as $phone) {
        ($this->contact)($this->acme, 'Other '.$phone, $phone);
    }

    $initech = ($this->company)($this->acme, 'Initech');

    foreach (['Peter Gibbons', 'Milton Waddams'] as $name) {
        foreach (range(1, 2) as $copy) {
            ($this->contact)($this->acme, $name)->companies()->attach($initech);
        }
    }

    ($this->company)($this->acme, 'INITECH');

    Artisan::call('custom-fields:report-duplicates');

    $notifications = ($this->notificationsOf)($this->acmeOwner);

    expect($notifications)->toHaveCount(1)
        ->and(explode("\n", $notifications[0]->data['body']))->toBe([
            'Same phone number: 2 numbers shared by more than one contact',
            'Same name at the same company: 2 names shared by more than one contact',
            'Same company name: 1 names shared by more than one company',
            POSSIBLE_DUPLICATES_LAST_LINE,
        ]);
});

it('keeps the organizations apart, even with forged links between them', function () {
    ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    ($this->contact)($this->globex, 'Ann Lee', '+216 22 333 444');

    $acmeInitech = ($this->company)($this->acme, 'Initech');
    ($this->company)($this->globex, 'Initech');

    $acmePeter = ($this->contact)($this->acme, 'Peter Gibbons');
    $globexPeter = ($this->contact)($this->globex, 'Peter Gibbons');

    foreach ([$acmePeter, $globexPeter] as $contact) {
        DB::table('company_contact')->insert([
            'company_id' => $acmeInitech->id,
            'contact_id' => $contact->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0);
});

it('does not count two contacts forged onto the live company of another organization', function () {
    $globexInitech = ($this->company)($this->globex, 'Initech');

    foreach (range(1, 2) as $copy) {
        DB::table('company_contact')->insert([
            'company_id' => $globexInitech->id,
            'contact_id' => ($this->contact)($this->acme, 'Peter Gibbons')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0);
});

it('sends the possible duplicates as a separate notification from the unique field report', function () {
    $customerNumber = CustomField::factory()->for($this->acme)->create(['name' => 'Customer number', 'type' => 'text', 'unique' => true]);

    foreach (range(1, 2) as $copy) {
        DB::table('contacts')->insert(storedRowOf(Contact::factory()->make([
            'organization_id' => $this->acme->id,
            'name' => 'Contact '.$copy,
            'phone' => null,
            'custom_field_values' => [$customerNumber->key => 'C-9'],
        ])));
    }

    ($this->company)($this->acme, 'Initech');
    ($this->company)($this->acme, 'initech');

    Artisan::call('custom-fields:report-duplicates');

    $titles = ($this->notificationsOf)($this->acmeOwner)->map(fn ($notification) => $notification->data['title'])->sort()->values()->all();

    expect($titles)->toBe(['Duplicate values in unique fields', POSSIBLE_DUPLICATES_TITLE]);
});

it('reports each organization to its own owner', function () {
    ($this->company)($this->globex, 'Initech');
    ($this->company)($this->globex, 'initech');

    Artisan::call('custom-fields:report-duplicates');

    expect(($this->notificationsOf)($this->acmeOwner))->toHaveCount(0)
        ->and(($this->notificationsOf)($this->globexOwner))->toHaveCount(1);
});

it('prints the counts without listing a value', function () {
    ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    ($this->contact)($this->acme, 'Bob Ray', '+216 22 333 444');

    Artisan::call('custom-fields:report-duplicates');

    $output = Artisan::output();

    expect($output)->toContain("Organization #{$this->acme->id}: Same phone number: 1 numbers shared by more than one contact")
        ->and($output)->not->toContain('Nothing was merged')
        ->and($output)->not->toContain('21622333444')
        ->and($output)->not->toContain('22 333 444');
});

it('tells nobody when the organization has no owner left', function () {
    ($this->company)($this->acme, 'Initech');
    ($this->company)($this->acme, 'initech');

    DB::table('organization_user')
        ->where('organization_id', $this->acme->id)
        ->where('user_id', $this->acmeOwner->id)
        ->update(['role' => OrganizationRole::Admin->value]);

    Artisan::call('custom-fields:report-duplicates');

    expect(DatabaseNotification::count())->toBe(0)
        ->and(Artisan::output())->toContain("Organization #{$this->acme->id} has no owner to tell.");
});

it('adds one button per kind found to the possible duplicates notification, in order', function () {
    foreach (['+216 22 333 444', '216 22 333 444'] as $phone) {
        ($this->contact)($this->acme, 'Phone '.$phone, $phone);
    }

    $initech = ($this->company)($this->acme, 'Initech');

    foreach (range(1, 2) as $copy) {
        ($this->contact)($this->acme, 'Peter Gibbons')->companies()->attach($initech);
    }

    ($this->company)($this->acme, 'INITECH');

    Artisan::call('custom-fields:report-duplicates');

    $notification = ($this->notificationsOf)($this->acmeOwner)->first();
    $actions = $notification->data['actions'];

    expect($actions)->toHaveCount(3)
        ->and(array_column($actions, 'name'))->toBe(['sameContactPhones', 'sameContactNames', 'sameCompanyNames'])
        ->and(array_column($actions, 'label'))->toBe(['Contacts with the same phone', 'Contacts with the same name', 'Companies with the same name'])
        ->and(array_column($actions, 'url'))->toBe([
            ContactResource::getUrl('index', ['filters' => ['possible_duplicates' => ['value' => 'same_phone']]], panel: 'admin', tenant: $this->acme),
            ContactResource::getUrl('index', ['filters' => ['possible_duplicates' => ['value' => 'same_name_at_company']]], panel: 'admin', tenant: $this->acme),
            CompanyResource::getUrl('index', ['filters' => ['possible_duplicates' => ['value' => 'same_name']]], panel: 'admin', tenant: $this->acme),
        ])
        ->and($notification->data['body'])->toContain('Same phone number: 1 numbers')
        ->and(array_column($actions, 'url')[0])->toContain($this->acme->slug);
});

it('only adds buttons for the kinds found', function () {
    ($this->company)($this->acme, 'Initech');
    ($this->company)($this->acme, 'initech');

    Artisan::call('custom-fields:report-duplicates');

    $actions = ($this->notificationsOf)($this->acmeOwner)->first()->data['actions'];

    expect(array_column($actions, 'name'))->toBe(['sameCompanyNames']);
});

it('keeps the unique field notification without buttons', function () {
    $customerNumber = CustomField::factory()->for($this->acme)->create(['name' => 'Customer number', 'type' => 'text', 'unique' => true]);

    foreach (range(1, 2) as $copy) {
        DB::table('contacts')->insert(storedRowOf(Contact::factory()->make([
            'organization_id' => $this->acme->id,
            'name' => 'Contact '.$copy,
            'phone' => null,
            'custom_field_values' => [$customerNumber->key => 'C-9'],
        ])));
    }

    ($this->company)($this->acme, 'Initech');
    ($this->company)($this->acme, 'initech');

    Artisan::call('custom-fields:report-duplicates');

    $byTitle = ($this->notificationsOf)($this->acmeOwner)->keyBy(fn ($notification) => $notification->data['title']);

    expect($byTitle['Duplicate values in unique fields']->data['actions'])->toBe([])
        ->and($byTitle[POSSIBLE_DUPLICATES_TITLE]->data['actions'])->toHaveCount(1);
});
