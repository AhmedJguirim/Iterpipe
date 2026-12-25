<?php

use App\Enums\ContactStatus;
use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Tables\ContactsTable;
use App\Models\Contact;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Livewire\Livewire;

beforeEach(function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $organization = $user->personalOrganization();
    $this->actingAs($user);
    Filament::setTenant($organization);

    $this->filled = Contact::factory()->create([
        'organization_id' => $organization->id,
        'name' => 'Ingrid Svensson',
        'status' => ContactStatus::Lead,
        'phone' => '+49 30 1234567',
    ]);
    $this->blank = Contact::factory()->create([
        'organization_id' => $organization->id,
        'name' => 'Marco Bianchi',
        'status' => null,
        'phone' => null,
    ]);
});

test('a phone card keeps the contact name and at most four fields', function () {
    $page = Livewire::test(ListContacts::class)
        ->assertCanSeeTableRecords([$this->filled, $this->blank])
        ->instance();
    $table = $page->getTable();
    $header = ContactsTable::configure(Table::make($page));

    $visibleFrom = fn (string $column, Contact $contact): ?string => $table->getColumn($column)->record($contact)->getVisibleFrom();

    expect($table->isStackedOnMobile())->toBeTrue()
        ->and($header->getColumn('status')->getVisibleFrom())->toBeNull('status is hidden in the header')
        ->and($header->getColumn('phone')->getVisibleFrom())->toBeNull('phone is hidden in the header');

    foreach ([$this->filled, $this->blank] as $contact) {
        foreach (['name', 'email', 'companies.name'] as $column) {
            expect($visibleFrom($column, $contact))->toBeNull("{$column} is hidden for {$contact->name}");
        }

        foreach (['do_not_email', 'lead_source', 'tags', 'owner_id', 'created_at'] as $column) {
            expect($visibleFrom($column, $contact))->toBe('sm', "{$column} is shown for {$contact->name}");
        }
    }

    foreach (['status', 'phone'] as $column) {
        expect($visibleFrom($column, $this->filled))->toBeNull("{$column} is hidden on a filled card")
            ->and($visibleFrom($column, $this->blank))->toBe('sm', "{$column} is shown on a blank card");
    }
});

test('the create page carries the classes the phone theme rules target', function () {
    Livewire::test(CreateContact::class)
        ->assertSeeHtml('fi-resource-create-record-page fi-resource-contacts');

    expect(file_get_contents(resource_path('css/filament/admin/theme.css')))
        ->toContain('.fi-resource-create-record-page.fi-resource-contacts');
});
