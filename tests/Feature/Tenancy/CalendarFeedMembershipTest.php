<?php

use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\OrganizationMembers;
use App\Models\CalendarFeed;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Livewire\Topbar;
use Livewire\Livewire;

/*
 * FEAT-246: a feed row goes when its user leaves, or is removed from, its organization.
 */

function cfmLeave(Organization $organization, string $confirmation)
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($organization);

    return Livewire::test(Topbar::class)
        ->call('mountAction', 'leaveOrganization')
        ->set('mountedActions.0.data.confirmation', $confirmation)
        ->call('callMountedAction');
}

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->ann = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->bob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();

    $this->acme = Organization::factory()->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->ann->id, ['role' => OrganizationRole::Admin->value]);
    $this->acme->members()->attach($this->bob->id, ['role' => OrganizationRole::Admin->value]);

    $this->annAcme = CalendarFeed::issueFor($this->ann, $this->acme);
    $this->bobAcme = CalendarFeed::issueFor($this->bob, $this->acme);
    $this->annPersonal = CalendarFeed::issueFor($this->ann, $this->ann->personalOrganization());

    $this->status = fn (string $token): int => $this->get('/calendar/'.$token.'.ics')->status();
});

test('leaving deletes the leaver feed in that organization only', function () {
    $this->actingAs($this->ann);

    cfmLeave($this->acme, 'Acme')->assertHasNoErrors();

    expect($this->acme->members()->whereKey($this->ann->id)->exists())->toBeFalse()
        ->and(($this->status)($this->annAcme))->toBe(404)
        ->and(($this->status)($this->annPersonal))->toBe(200)
        ->and(($this->status)($this->bobAcme))->toBe(200)
        ->and(CalendarFeed::query()->count())->toBe(2);
});

test('a refused leave (wrong confirmation) deletes nothing', function () {
    $this->actingAs($this->ann);

    cfmLeave($this->acme, 'Wrong')->assertHasErrors();

    expect($this->acme->members()->whereKey($this->ann->id)->exists())->toBeTrue()
        ->and(CalendarFeed::query()->count())->toBe(3);
});

test('an owner who cannot leave keeps the feed', function () {
    $olgaFeed = CalendarFeed::issueFor($this->olga, $this->acme);
    $this->actingAs($this->olga);

    cfmLeave($this->acme, 'Acme');

    expect($this->acme->members()->whereKey($this->olga->id)->exists())->toBeTrue()
        ->and(($this->status)($olgaFeed))->toBe(200);
});

test('removing a member deletes that member feed in that organization', function () {
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $pivot = OrganizationUser::query()->where('organization_id', $this->acme->id)->where('user_id', $this->ann->id)->sole();

    Livewire::test(OrganizationMembers::class)
        ->callAction(TestAction::make('removeMember')->table($pivot))
        ->assertNotified('Member removed');

    expect($this->acme->members()->whereKey($this->ann->id)->exists())->toBeFalse()
        ->and(($this->status)($this->annAcme))->toBe(404)
        ->and(($this->status)($this->bobAcme))->toBe(200)
        ->and(($this->status)($this->annPersonal))->toBe(200)
        ->and(CalendarFeed::query()->count())->toBe(2);
});

test('a removed member who is invited back gets no old URL back', function () {
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $pivot = OrganizationUser::query()->where('organization_id', $this->acme->id)->where('user_id', $this->ann->id)->sole();

    Livewire::test(OrganizationMembers::class)->callAction(TestAction::make('removeMember')->table($pivot));
    $this->acme->members()->attach($this->ann->id, ['role' => OrganizationRole::Member->value]);

    expect(($this->status)($this->annAcme))->toBe(404)
        ->and(CalendarFeed::query()->where('user_id', $this->ann->id)->where('organization_id', $this->acme->id)->exists())->toBeFalse();
});
