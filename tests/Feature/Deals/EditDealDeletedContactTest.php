<?php

use App\Enums\DealStatus;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Contacts\ContactMerger;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-129: a deal whose contact was deleted can still be edited, from its page and from the board, and keeps the contact.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);
    $this->tom = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom Trash', 'deleted_at' => now()]);
    $this->deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'company_id' => null,
        'created_by' => $this->owner->id,
        'title' => 'Website redesign',
        'status' => DealStatus::Open,
        'value' => 85000,
        'won_at' => null,
        'lost_at' => null,
    ]);

    $this->deleteAda = fn () => Contact::findOrFail($this->ada->id)->delete();
    $this->editPage = fn () => Livewire::test(EditDeal::class, ['record' => $this->deal->id]);
    $this->contactField = fn ($page) => $page->instance()->form->getFlatFields()['contact_id'];
});

it('saves the title and the value and keeps the deleted contact', function () {
    ($this->deleteAda)();

    ($this->editPage)()
        ->fillForm(['title' => 'Website relaunch', 'value' => 90000])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->deal->fresh())
        ->title->toBe('Website relaunch')
        ->contact_id->toBe($this->ada->id)
        ->and($this->deal->fresh()->value)->toBe('90000.00');
});

it('saves from the edit button of the board drawer and keeps the deleted contact', function () {
    ($this->deleteAda)();
    $recordKey = ['recordKey' => (string) $this->deal->id];

    Livewire::test(DealPipeline::class)
        ->call('mountAction', 'openDeal', [], $recordKey)
        ->call('mountAction', 'editDeal', [], $recordKey)
        ->fillForm(['title' => 'From the board'])
        ->call('callMountedAction')
        ->assertHasNoFormErrors()
        ->assertNotified('Saved');

    expect($this->deal->fresh())
        ->title->toBe('From the board')
        ->contact_id->toBe($this->ada->id);
});

it('shows the contact as deleted, then normally after a restore', function () {
    ($this->deleteAda)();

    $page = ($this->editPage)();
    $field = ($this->contactField)($page);

    expect($field->getOptionLabel())->toBe('Ada Lovelace (deleted)')
        ->and($field->getOptions())->toBe([$this->ada->id => 'Ada Lovelace (deleted)'])
        ->and($field->getSearchResults('Ada'))->toBe([$this->ada->id => 'Ada Lovelace (deleted)'])
        ->and($field->getSearchResults('Tom'))->toBe([]);

    $page->call('save')->assertHasNoFormErrors();
    Contact::withTrashed()->findOrFail($this->ada->id)->restore();

    $restored = ($this->editPage)()->assertSchemaStateSet(['contact_id' => $this->ada->id]);

    expect(($this->contactField)($restored)->getOptionLabel())->toBe('Ada Lovelace')
        ->and($this->deal->fresh()->contact_id)->toBe($this->ada->id);
});

it('lets the deleted contact be cleared', function () {
    ($this->deleteAda)();

    ($this->editPage)()
        ->fillForm(['contact_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->deal->fresh()->contact_id)->toBeNull();
});

it('lets the deleted contact be replaced by a live one', function () {
    $grace = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Grace Hopper']);
    ($this->deleteAda)();

    ($this->editPage)()
        ->fillForm(['contact_id' => $grace->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->deal->fresh()->contact_id)->toBe($grace->id);
});

it('saves a deal whose contact was erased, without showing the old name', function () {
    expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->ada->id), $this->owner))->toBeTrue();

    $page = ($this->editPage)();

    expect(($this->contactField)($page)->getOptionLabel())->toBe("Erased contact #{$this->ada->id} (deleted)")
        ->and(($this->contactField)($page)->getOptions())->toBe([$this->ada->id => "Erased contact #{$this->ada->id} (deleted)"]);

    $page->fillForm(['value' => 70000])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->deal->fresh())
        ->contact_id->toBe($this->ada->id)
        ->and($this->deal->fresh()->value)->toBe('70000.00');
});

it('shows and saves the survivor of a merged contact', function () {
    $grace = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Grace Hopper']);
    app(ContactMerger::class)->merge($grace, Contact::findOrFail($this->ada->id), [], $this->owner);

    $page = ($this->editPage)();

    expect(($this->contactField)($page)->getOptionLabel())->toBe('Grace Hopper');

    $page->fillForm(['title' => 'After the merge'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->deal->fresh())
        ->title->toBe('After the merge')
        ->contact_id->toBe($grace->id);
});
