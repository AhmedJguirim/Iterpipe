<?php

use App\Enums\OrganizationRole;
use App\Enums\ReportPeriodPreset;
use App\Enums\ReportSliceKind;
use App\Filament\Pages\Dashboard;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\User;
use App\Support\Reports\DashboardFilters;
use App\Support\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-21 10:00:00', 'UTC'));

    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Alice Anders']);
    $this->org = $this->alice->personalOrganization();
    $this->org->update(['timezone' => 'Europe/Paris']);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Brown']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->carol = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Carol Clark']);

    $this->actingAs($this->alice);
    Filament::setTenant($this->org->refresh());
});

test('forged or junk input falls back to the defaults', function (mixed $filters, ReportPeriodPreset $preset, string $start, string $end, string $owner) {
    $ids = ['alice' => $this->alice->id, 'bob' => $this->bob->id, 'carol' => $this->carol->id, 'none' => null];

    if (is_callable($filters)) {
        $filters = $filters($ids);
    }

    $result = DashboardFilters::fromPageFilters($filters);

    expect($result->period->preset)->toBe($preset)
        ->and($result->period->dates())->toBe([$start, $end])
        ->and($result->ownerId)->toBe($ids[$owner]);
})->with([
    'null' => [null, ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a string' => ['junk', ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a preset value' => [['period' => 'last_month'], ReportPeriodPreset::LastMonth, '2026-09-01', '2026-09-30', 'none'],
    'a preset instance' => [['period' => ReportPeriodPreset::LastMonth], ReportPeriodPreset::LastMonth, '2026-09-01', '2026-09-30', 'none'],
    'an unknown preset' => [['period' => 'next_decade'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'an array preset' => [['period' => ['x']], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range' => [['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-10-31'], ReportPeriodPreset::Custom, '2026-09-01', '2026-10-31', 'none'],
    'a custom range with an impossible date' => [['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-10-31'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range with an array date' => [['period' => 'custom', 'from' => ['x'], 'to' => '2026-10-31'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range without an end' => [['period' => 'custom', 'from' => '2026-09-01'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range from year 1' => [['period' => 'custom', 'from' => '0001-01-01', 'to' => '2026-10-31'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range to year 9999' => [['period' => 'custom', 'from' => '2026-09-01', 'to' => '9999-12-31'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range from year 1 to year 9999' => [['period' => 'custom', 'from' => '0001-01-01', 'to' => '9999-12-31'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range the day before the earliest date' => [['period' => 'custom', 'from' => '1899-12-31', 'to' => '2026-10-31'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a custom range the day after the latest date' => [['period' => 'custom', 'from' => '2026-09-01', 'to' => '2101-01-01'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a reversed custom range with one side out of bounds' => [['period' => 'custom', 'from' => '2101-01-01', 'to' => '2026-09-01'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'the widest custom range' => [['period' => 'custom', 'from' => '1900-01-01', 'to' => '2100-12-31'], ReportPeriodPreset::Custom, '1900-01-01', '2100-12-31', 'none'],
    'the widest custom range, reversed' => [['period' => 'custom', 'from' => '2100-12-31', 'to' => '1900-01-01'], ReportPeriodPreset::Custom, '1900-01-01', '2100-12-31', 'none'],
    'me' => [['owner' => 'me'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'alice'],
    'a member id as a string' => [fn (array $ids) => ['owner' => (string) $ids['bob']], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'bob'],
    'a member id as an int' => [fn (array $ids) => ['owner' => $ids['bob']], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'bob'],
    'a user of another organization' => [fn (array $ids) => ['owner' => (string) $ids['carol']], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'an unknown id' => [['owner' => '999999'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'an injection' => [['owner' => '1 OR 1=1'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'an array owner' => [['owner' => ['1']], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'zero' => [['owner' => '0'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a negative id' => [['owner' => -1], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'an id with a trailing newline' => [fn (array $ids) => ['owner' => $ids['bob']."\n"], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'the largest 19 digit id' => [['owner' => '9999999999999999999'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
    'a huge id' => [['owner' => '99999999999999999999'], ReportPeriodPreset::ThisMonth, '2026-10-01', '2026-10-31', 'none'],
]);

test('a member who left is no longer a valid owner filter', function () {
    $this->org->members()->detach($this->bob);

    expect(DashboardFilters::fromPageFilters(['owner' => (string) $this->bob->id])->ownerId)->toBeNull();
});

test('me is kept only while the user is a member of the current organization', function () {
    expect(DashboardFilters::fromPageFilters(['owner' => 'me'])->ownerId)->toBe($this->alice->id);

    Filament::setTenant($this->carol->personalOrganization());

    expect(DashboardFilters::fromPageFilters(['owner' => 'me'])->ownerId)->toBeNull();

    Filament::setTenant(null);

    expect(DashboardFilters::fromPageFilters(['owner' => 'me'])->ownerId)->toBeNull();
});

test('the period follows the given timezone', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-21 23:30:00', 'UTC'));

    expect(DashboardFilters::fromPageFilters(['period' => 'today'], 'Europe/Paris')->period->dates())->toBe(['2026-10-22', '2026-10-22'])
        ->and(DashboardFilters::fromPageFilters(['period' => 'today'], 'UTC')->period->dates())->toBe(['2026-10-21', '2026-10-21']);
});

test('the panel dashboard is the app page with the filter form', function () {
    $this->get(Filament::getUrl($this->org))->assertOk()->assertSeeLivewire(Dashboard::class);

    Livewire::test(Dashboard::class)
        ->assertSee('Period')
        ->assertSee('Owner')
        ->assertFormFieldExists('period', 'filtersForm')
        ->assertFormFieldHidden('from', 'filtersForm')
        ->assertFormFieldHidden('to', 'filtersForm')
        ->fillForm(['period' => ReportPeriodPreset::Custom], 'filtersForm')
        ->assertFormFieldVisible('from', 'filtersForm')
        ->assertFormFieldVisible('to', 'filtersForm')
        ->fillForm(['period' => ReportPeriodPreset::LastMonth], 'filtersForm')
        ->assertFormFieldHidden('from', 'filtersForm');
});

test('the date pickers offer only the allowed years', function () {
    $form = Livewire::test(Dashboard::class)->set('filters.period', ReportPeriodPreset::Custom->value)->instance()->getFiltersForm();

    foreach (['from', 'to'] as $name) {
        expect(substr((string) $form->getComponent($name)->getMinDate(), 0, 10))->toBe(ReportPeriod::EARLIEST_DATE)
            ->and(substr((string) $form->getComponent($name)->getMaxDate(), 0, 10))->toBe(ReportPeriod::LATEST_DATE);
    }
});

test('the owner field is hidden in a one-member organization', function () {
    $dave = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($dave);
    Filament::setTenant($dave->personalOrganization());

    Livewire::test(Dashboard::class)
        ->assertFormFieldVisible('period', 'filtersForm')
        ->assertFormFieldHidden('owner', 'filtersForm');
});

test('the owner options are me and the members by name', function () {
    $options = Livewire::test(Dashboard::class)->assertFormFieldVisible('owner', 'filtersForm')->instance()
        ->getFiltersForm()->getComponent('owner')->getOptions();

    expect($options)->toBe(['me' => 'Me', $this->alice->id => 'Alice Anders', $this->bob->id => 'Bob Brown'])
        ->and(Livewire::test(Dashboard::class)->instance()->getFiltersForm()->getComponent('owner')->getPlaceholder())->toBe('Everyone');
});

test('the filters stored in the session are per organization', function () {
    $globex = Organization::factory()->create();
    $globex->members()->attach($this->alice, ['role' => OrganizationRole::Member->value]);
    $globex->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);

    Livewire::test(Dashboard::class)
        ->set('filters.owner', (string) $this->bob->id)
        ->set('filters.period', ReportPeriodPreset::LastMonth->value);

    expect(session(md5(Dashboard::class).'_filters_'.$this->org->id)['owner'])->toBe((string) $this->bob->id);

    Filament::setTenant($globex);

    $page = Livewire::test(Dashboard::class);

    expect($page->get('filters.owner'))->not->toBe((string) $this->bob->id)
        ->and($page->get('filters.period'))->not->toBe(ReportPeriodPreset::LastMonth->value)
        ->and(session()->has(md5(Dashboard::class).'_filters_'.$globex->id))->toBeTrue();
});

test('forged URL filters never break the page', function (array $filters) {
    $this->get(Dashboard::getUrl(['filters' => $filters], tenant: $this->org))->assertOk();

    Livewire::withQueryParams(['filters' => $filters])->test(Dashboard::class)->assertSuccessful();
})->with([
    'arrays and junk' => [['period' => ['x'], 'from' => ['x'], 'to' => 'junk', 'owner' => ['1']]],
    'impossible date and injection' => [['period' => 'custom', 'from' => '2026-99-99', 'owner' => '1 OR 1=1']],
    'nested arrays' => [['period' => ['a' => ['b' => 'c']], 'owner' => ['a' => ['b']]]],
]);

test('every role uses the filters', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->org);

    $this->get(Filament::getUrl($this->org))->assertOk();

    Livewire::test(Dashboard::class)->assertFormFieldVisible('period', 'filtersForm')->assertFormFieldVisible('owner', 'filtersForm');
})->with([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member, OrganizationRole::Viewer]);

test('the page filters carry the slice', function () {
    $hot = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'Hot']);

    $with = DashboardFilters::fromPageFilters(['period' => 'this_month', 'slice' => 'tag:'.$hot->id]);
    $without = DashboardFilters::fromPageFilters(['period' => 'this_month']);

    expect($with->slice?->kind)->toBe(ReportSliceKind::Tag)
        ->and($with->slice->id)->toBe($hot->id)
        ->and($with->period->dates())->toBe($without->period->dates())
        ->and($with->ownerId)->toBe($without->ownerId);
});

test('a forged slice in the page filters is dropped and the rest is kept', function (string $format, string $kind) {
    $record = match ($kind) {
        'other segment' => Segment::factory()->published()->create(['organization_id' => $this->carol->personalOrganization()->id]),
        'draft segment' => Segment::factory()->create(['organization_id' => $this->org->id]),
        default => Tag::factory()->create(['organization_id' => $this->org->id]),
    };

    $result = DashboardFilters::fromPageFilters(['period' => 'last_month', 'owner' => 'me', 'slice' => sprintf($format, $record->id)]);

    expect($result->slice)->toBeNull()
        ->and($result->period->preset)->toBe(ReportPeriodPreset::LastMonth)
        ->and($result->period->dates())->toBe(['2026-09-01', '2026-09-30'])
        ->and($result->ownerId)->toBe($this->alice->id);
})->with([
    'a segment of another organization' => ['segment:%s', 'other segment'],
    'a draft segment' => ['segment:%s', 'draft segment'],
    'trailing junk' => ['tag:%sx', 'tag'],
]);

test('an array slice in the page filters is dropped', function () {
    $tag = Tag::factory()->create(['organization_id' => $this->org->id]);

    $result = DashboardFilters::fromPageFilters(['period' => 'last_month', 'owner' => 'me', 'slice' => ['tag:'.$tag->id]]);

    expect($result->slice)->toBeNull()
        ->and($result->period->preset)->toBe(ReportPeriodPreset::LastMonth)
        ->and($result->ownerId)->toBe($this->alice->id);
});

test('no slice key means no slice', function () {
    expect(DashboardFilters::fromPageFilters(['period' => 'this_month'])->slice)->toBeNull()
        ->and(DashboardFilters::fromPageFilters(null)->slice)->toBeNull();
});
