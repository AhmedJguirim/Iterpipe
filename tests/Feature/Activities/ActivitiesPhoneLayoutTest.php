<?php

use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Activities\Tables\ActivitiesTable;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Livewire\Livewire;

beforeEach(function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $organization = $user->personalOrganization();
    $this->actingAs($user);
    Filament::setTenant($organization);

    $contact = Contact::factory()->create(['organization_id' => $organization->id]);
    $company = Company::factory()->create(['organization_id' => $organization->id]);
    $deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $organization->id,
        'contact_id' => $contact->id,
        'created_by' => $user->id,
    ]);

    $this->everything = Activity::factory()->create([
        'organization_id' => $organization->id,
        'contact_id' => $contact->id,
        'deal_id' => $deal->id,
        'company_id' => $company->id,
        'user_id' => $user->id,
    ]);
    $this->dealOnly = Activity::factory()->onlyOnDeal($deal)->create(['user_id' => $user->id]);
    $this->companyOnly = Activity::factory()->onlyOnCompany($company)->create(['user_id' => $user->id]);
});

test('a phone card keeps the activity and at most four fields', function () {
    $page = Livewire::test(ListActivities::class)
        ->assertCanSeeTableRecords([$this->everything, $this->dealOnly, $this->companyOnly])
        ->instance();
    $table = $page->getTable();
    $header = ActivitiesTable::configure(Table::make($page));

    $visibleFrom = fn (string $column, Activity $activity): ?string => $table->getColumn($column)->record($activity)->getVisibleFrom();

    expect($table->isStackedOnMobile())->toBeTrue();

    foreach (['contact_id', 'deal.title', 'company_id'] as $column) {
        expect($header->getColumn($column)->getVisibleFrom())->toBeNull("{$column} is hidden in the header");
    }

    $linked = [
        [$this->everything, 'contact_id'],
        [$this->dealOnly, 'deal.title'],
        [$this->companyOnly, 'company_id'],
    ];

    foreach ($linked as [$activity, $shown]) {
        foreach (['subject', 'occurred_at', 'type', 'user_id'] as $column) {
            expect($visibleFrom($column, $activity))->toBeNull("{$column} is hidden");
        }

        foreach (['contact_id', 'deal.title', 'company_id'] as $column) {
            expect($visibleFrom($column, $activity))->toBe($column === $shown ? null : 'sm', "{$column} of the activity showing {$shown}");
        }

        foreach (['call_result', 'outcome', 'duration_minutes'] as $column) {
            expect($visibleFrom($column, $activity))->toBe('sm', "{$column} is shown on a phone");
        }
    }
});
