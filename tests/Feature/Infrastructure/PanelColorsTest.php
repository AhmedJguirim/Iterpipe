<?php

use App\Enums\ActivityType;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->registered = array_keys(Filament::getPanel('admin')->getColors());
});

test('every color an enum names is registered on the panel', function () {
    $unregistered = [];
    $checkedEnums = 0;

    foreach (glob(app_path('Enums/*.php')) as $file) {
        $enum = 'App\\Enums\\'.basename($file, '.php');
        $methods = array_filter(['getColor', 'color'], fn (string $method): bool => method_exists($enum, $method));

        if ($methods === []) {
            continue;
        }

        $checkedEnums++;

        foreach ($enum::cases() as $case) {
            foreach ($methods as $method) {
                $color = $case->{$method}();

                if (is_string($color) && ! in_array($color, $this->registered, true)) {
                    $unregistered[] = class_basename($enum)."::{$case->name} = {$color}";
                }
            }
        }
    }

    expect($unregistered)->toBe([])
        ->and($checkedEnums)->toBeGreaterThanOrEqual(20);
});

test('the activity feed only uses registered color names', function (string $feedName) {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => null]);
    $company = Company::factory()->create(['organization_id' => $this->org->id]);

    foreach (ActivityType::cases() as $type) {
        $factory = Activity::factory()->type($type);

        $factory = match ($feedName) {
            'contact' => $factory->state(['organization_id' => $this->org->id, 'contact_id' => $contact->id, 'deal_id' => null, 'company_id' => null]),
            'deal' => $factory->onlyOnDeal($deal),
            'company' => $factory->onlyOnCompany($company),
        };

        $factory->create(['user_id' => $this->owner->id]);
    }

    [$feedClass, $record] = match ($feedName) {
        'contact' => [ContactActivityFeed::class, $contact],
        'deal' => [DealActivityFeed::class, $deal],
        'company' => [CompanyActivityFeed::class, $company],
    };

    $html = Livewire::test($feedClass, ['record' => $record])->html();

    preg_match_all('/fi-color-([a-z]+)/', $html, $matches);

    expect($html)->toContain('fi-color-sky', 'fi-color-blue')
        ->and(array_values(array_diff(array_unique($matches[1]), $this->registered)))->toBe([]);
})->with(['contact', 'company', 'deal']);

test('a panel page carries the style of every added color', function () {
    $page = $this->get(ContactResource::getUrl('index'))->assertOk();

    foreach (['blue', 'sky', 'purple', 'pink', 'emerald'] as $color) {
        $page->assertSee(".fi-color-{$color} {", false);
    }
});
