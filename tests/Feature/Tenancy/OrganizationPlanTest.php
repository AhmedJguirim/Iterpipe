<?php

use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\RegisterOrganization;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
 * FEAT-241: every organization has a plan, free by default, switched only by the operator command.
 */

beforeEach(function () {
    $this->acme = Organization::factory()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->create(['name' => 'Globex']);
});

test('an organization is free by default, however it is created, before and after a fresh read', function () {
    $user = User::factory()->onboardingCompleted()->create();
    $personal = $user->createPersonalOrganization();

    $this->actingAs($user);
    Filament::setTenant($personal);

    Livewire::test(RegisterOrganization::class)
        ->fillForm(['name' => 'Second Org'])
        ->call('register')
        ->assertHasNoFormErrors();

    $second = Organization::query()->where('name', 'Second Org')->firstOrFail();

    foreach ([$personal, $second, $this->acme, new Organization] as $organization) {
        expect($organization->plan)->toBe(OrganizationPlan::Free)
            ->and($organization->isPaid())->toBeFalse();
    }

    foreach ([$personal, $second, $this->acme] as $organization) {
        $fresh = Organization::query()->find($organization->id);

        expect($fresh->plan)->toBe(OrganizationPlan::Free)
            ->and($fresh->isPaid())->toBeFalse()
            ->and(DB::table('organizations')->where('id', $organization->id)->value('plan'))->toBe('free');
    }
});

test('the paid factory state makes a paid organization', function () {
    $paid = Organization::factory()->paid()->create();

    expect($paid->isPaid())->toBeTrue()
        ->and(Organization::query()->find($paid->id)->plan)->toBe(OrganizationPlan::Paid);
});

test('the plan enum has a label, color and icon for each case', function () {
    expect(OrganizationPlan::Free->getLabel())->toBe('Free')
        ->and(OrganizationPlan::Paid->getLabel())->toBe('Paid')
        ->and(OrganizationPlan::Free->getColor())->toBe('gray')
        ->and(OrganizationPlan::Paid->getColor())->toBe('success')
        ->and(OrganizationPlan::Free->getIcon())->not->toBeNull()
        ->and(OrganizationPlan::Paid->getIcon())->not->toBeNull();
});

test('the plan is not fillable', function () {
    $organization = new Organization;
    $organization->fill(['name' => 'Hijack', 'plan' => 'paid']);

    expect($organization->plan)->toBe(OrganizationPlan::Free)
        ->and((new Organization)->isFillable('plan'))->toBeFalse();
});

test('the database refuses a value that is not a plan', function () {
    expect(fn () => DB::transaction(fn () => DB::table('organizations')->where('id', $this->acme->id)->update(['plan' => 'gold'])))
        ->toThrow(QueryException::class, 'organizations_plan_check');

    expect(Schema::hasColumn('organizations', 'plan'))->toBeTrue()
        ->and(Organization::query()->find($this->acme->id)->plan)->toBe(OrganizationPlan::Free);
});

test('the operator switches a plan by id, then back by slug', function (string $old, string $new, bool $byId) {
    $this->acme->forceFill(['plan' => OrganizationPlan::from($old)])->save();
    $log = fakeSecurityLog();
    $argument = $byId ? (string) $this->acme->id : $this->acme->slug;

    $this->artisan("organizations:set-plan {$argument} {$new}")
        ->expectsOutputToContain("Organization #{$this->acme->id} \"Acme Studio\" is now on the {$new} plan (was {$old}).")
        ->assertExitCode(0);

    $entries = collect(securityLogEntries($log))->where('event', 'organization.plan_changed');

    expect(Organization::query()->find($this->acme->id)->plan)->toBe(OrganizationPlan::from($new))
        ->and(Organization::query()->find($this->globex->id)->plan)->toBe(OrganizationPlan::Free)
        ->and($entries)->toHaveCount(1)
        ->and($entries->first()['context'])->toMatchArray(['changed_organization_id' => $this->acme->id, 'from' => $old, 'to' => $new]);
})->with([
    'free to paid by id' => ['free', 'paid', true],
    'paid to free by slug' => ['paid', 'free', false],
]);

test('switching to the plan it is already on changes and logs nothing', function () {
    $this->acme->forceFill(['plan' => OrganizationPlan::Paid])->save();
    $log = fakeSecurityLog();

    $this->artisan("organizations:set-plan {$this->acme->id} paid")
        ->expectsOutputToContain("Organization #{$this->acme->id} \"Acme Studio\" is already on the paid plan. Nothing was changed.")
        ->assertExitCode(0);

    expect(Organization::query()->find($this->acme->id)->isPaid())->toBeTrue()
        ->and(collect(securityLogEntries($log))->where('event', 'organization.plan_changed'))->toBeEmpty();
});

test('the command refuses what it cannot apply, exit 1, writes nothing and logs nothing', function (string $arguments, string $message) {
    $deleted = Organization::factory()->create(['name' => 'Gone Co']);
    $deleted->delete();
    $log = fakeSecurityLog();

    $arguments = str_replace(['<id>', '<deleted>'], [(string) $this->acme->id, (string) $deleted->id], $arguments);
    $message = str_replace('<deleted>', (string) $deleted->id, $message);

    $this->artisan("organizations:set-plan {$arguments}")
        ->expectsOutputToContain($message)
        ->assertExitCode(1);

    expect(Organization::withTrashed()->where('plan', '!=', 'free')->count())->toBe(0)
        ->and(collect(securityLogEntries($log))->where('event', 'organization.plan_changed'))->toBeEmpty();
})->with([
    'unknown plan' => ['<id> gold', 'The plan must be "free" or "paid".'],
    'upper case plan' => ['<id> PAID', 'The plan must be "free" or "paid".'],
    'unknown id' => ['999999 paid', 'No organization matches "999999".'],
    'id over the integer range' => ['99999999999999999999999 paid', 'No organization matches "99999999999999999999999".'],
    'unknown slug' => ['nope-abc123 paid', 'No organization matches "nope-abc123".'],
    'deleted organization' => ['<deleted> paid', 'Organization #<deleted> "Gone Co" is deleted. Restore it first with organizations:restore.'],
]);

test('an id with a sign, a space, a leading zero or a decimal point is looked up as a slug, never as an id', function (string $argument) {
    $this->artisan('organizations:set-plan', ['organization' => $argument, 'plan' => 'paid'])
        ->assertExitCode(1);

    expect(Organization::query()->where('plan', 'paid')->count())->toBe(0);
})->with(['+1', ' 1', '01', '1.0', '1e3', '-1']);

test('the plan stays through an ownership change, a delete and a restore', function () {
    $owner = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($owner->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->forceFill(['plan' => OrganizationPlan::Paid])->save();

    $this->acme->members()->updateExistingPivot($owner->id, ['role' => OrganizationRole::Admin->value]);
    $transferred = Organization::query()->find($this->acme->id);
    $transferred->delete();
    $transferred->restore();

    expect(Organization::query()->find($this->acme->id)->isPaid())->toBeTrue();
});
