<?php

use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.debug' => true]);

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->window = fn (string $place, ActivityType $type): Testable => (match ($place) {
        'contact page' => Livewire::test(ViewContact::class, ['record' => $this->contact->id])->mountAction('logActivity'),
        'contacts row' => Livewire::test(ListContacts::class)->mountAction(TestAction::make('logActivity')->table($this->contact)),
    })->fillForm(['type' => $type->value, 'occurred_at' => '2026-11-10 10:00:00']);
});

test('a forged call result is refused and nothing is stored', function (string $place, mixed $value) {
    $page = ($this->window)($place, ActivityType::Call)
        ->set('mountedActions.0.data.call_result', $value)
        ->callMountedAction()
        ->assertOk();

    expect($page->errors()->get('mountedActions.0.data.call_result'))->toContain('The selected call result is invalid.')
        ->and(Activity::query()->count())->toBe(0);
})->with(['contact page', 'contacts row'])->with([
    'unknown value' => ['hacked'],
    'number' => [7],
    'array' => [['connected']],
]);

test('a call result forged on another type is not stored', function (string $place) {
    ($this->window)($place, ActivityType::Email)
        ->set('mountedActions.0.data.call_result', CallResult::NoAnswer->value)
        ->callMountedAction()
        ->assertOk()
        ->assertHasNoFormErrors();

    expect(Activity::query()->sole()->call_result)->toBeNull();
})->with(['contact page', 'contacts row']);
