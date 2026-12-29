<?php

use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => null, 'title' => 'Retainer']);
    $this->company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);

    $this->pageName = fn (string $feed): string => $feed === 'company' ? 'activitiesPage' : 'page';

    $this->feed = fn (string $feed) => Livewire::test(match ($feed) {
        'contact' => ContactActivityFeed::class,
        'deal' => DealActivityFeed::class,
        'company' => CompanyActivityFeed::class,
    }, [
        'record' => match ($feed) {
            'contact' => $this->contact,
            'deal' => $this->deal,
            'company' => $this->company,
        },
    ])->set('hideSystemEvents', true);

    $this->logAt = function (string $feed, CarbonImmutable|string $utc, array $attributes = []): Activity {
        $factory = Activity::factory();

        $factory = match ($feed) {
            'contact' => $factory->state(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'deal_id' => null, 'company_id' => null]),
            'deal' => $factory->onlyOnDeal($this->deal),
            'company' => $factory->onlyOnCompany($this->company),
        };

        return $factory->create([...$attributes, 'user_id' => $this->owner->id, 'occurred_at' => $utc]);
    };

    $this->listedIds = fn ($feed): array => $feed->viewData('activities')->pluck('id')->all();
});

test('activities with the same time are listed last logged first', function (string $feedName) {
    foreach ([900004, 900001, 900006, 900002, 900005, 900003] as $id) {
        ($this->logAt)($feedName, '2026-03-02 10:00:00', ['id' => $id]);
    }

    expect(($this->listedIds)(($this->feed)($feedName)))
        ->toBe([900006, 900005, 900004, 900003, 900002, 900001]);
})->with(['contact', 'deal', 'company']);

test('the time still comes before the id', function (string $feedName) {
    ($this->logAt)($feedName, '2026-03-02 10:00:00', ['id' => 900002]);
    ($this->logAt)($feedName, '2026-03-02 11:00:00', ['id' => 900001]);

    expect(($this->listedIds)(($this->feed)($feedName)))->toBe([900001, 900002]);
})->with(['contact', 'deal', 'company']);

/**
 * Index and bitmap scans are switched off for this test's transaction so PostgreSQL sorts each page on its own.
 * On so small a table it otherwise reads the (record, occurred_at) index, which happens to keep tied rows in one order.
 * The truncate (rolled back with the transaction) stores the rows in creation order, so the sort gets the same input
 * on every run.
 */
test('every activity is on exactly one page', function (string $feedName) {
    DB::statement('TRUNCATE contact_activities');

    $base = CarbonImmutable::parse('2026-03-02 10:00:00', 'UTC');
    $created = [];

    foreach (range(1, 40) as $number) {
        $minutes = $number <= 6 ? 13 : ($number * 7) % 34;
        $created[] = ($this->logAt)($feedName, $base->subMinutes($minutes))->id;
    }

    DB::statement('SET LOCAL enable_indexscan = off');
    DB::statement('SET LOCAL enable_bitmapscan = off');

    $feed = ($this->feed)($feedName);
    $pages = [($this->listedIds)($feed)];

    foreach ([2, 3] as $page) {
        $feed->call('gotoPage', $page, ($this->pageName)($feedName));
        $pages[] = ($this->listedIds)($feed);
    }

    expect(array_map(count(...), $pages))->toBe([15, 15, 10])
        ->and(collect($pages)->flatten()->sort()->values()->all())->toBe($created);
})->with(['contact', 'deal', 'company']);
