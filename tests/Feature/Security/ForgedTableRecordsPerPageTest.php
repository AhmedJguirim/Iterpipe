<?php

use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\RelationManagers\ContactsRelationManager as CompanyContactsRelationManager;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\PipelineStages\Pages\ManagePipelineStages;
use App\Filament\Widgets\MyTasksWidget;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Test Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann Lee', 'email' => 'ann.lee@example.test']);
});

/**
 * @return list<array{event: string, level: string, context: array<string, mixed>}>
 */
function recordsPerPageForgedLines(TestHandler $log): array
{
    return array_values(collect(securityLogEntries($log))->where('event', 'request.forged_payload')->all());
}

test('a forged rows-per-page value is a logged 419 in both debug modes', function (bool $debug, mixed $value) {
    config(['app.debug' => $debug]);
    $name = Livewire::test(ListContacts::class)->instance()->getName();
    $log = fakeSecurityLog();

    Livewire::test(ListContacts::class)->set('tableRecordsPerPage', $value)->assertStatus(419);

    $lines = recordsPerPageForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_records_per_page')
        ->and($lines[0]['context']['member'])->toBe('tableRecordsPerPage')
        ->and($lines[0]['context']['component'])->toBe($name)
        ->and($this->ann->fresh()->only(['name', 'email']))->toBe(['name' => 'Ann Lee', 'email' => 'ann.lee@example.test']);
})->with([
    [true, ['x']],
    [false, ['x']],
    [true, [25]],
    [true, []],
    [true, 'abc'],
    [false, 'abc'],
    [true, '25abc'],
    [true, '025'],
    [true, 2.5],
    [true, true],
    [true, 0],
    [true, -1],
    [false, -1],
    [true, 100],
    [true, 100000],
    [true, 'all'],
]);

test('a sub-path below the rows-per-page value keeps its existing refusal', function (string $path) {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();

    Livewire::test(ListContacts::class)->set($path, 'x')->assertStatus(419);

    $lines = recordsPerPageForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('sub_key_update')
        ->and($lines[0]['context']['member'])->toBe('tableRecordsPerPage');
})->with(['tableRecordsPerPage.0', 'tableRecordsPerPage.0.a']);

test('choosing a real option still works and logs nothing', function (mixed $value, int $rows) {
    config(['app.debug' => true]);
    Contact::factory()->count(25)->create(['organization_id' => $this->org->id]);
    expect(Contact::query()->forOrganization($this->org->id)->count())->toBe(26);
    $log = fakeSecurityLog();

    $page = Livewire::test(ListContacts::class)->set('tableRecordsPerPage', $value)->assertSuccessful();

    expect($page->instance()->getTableRecords())->toHaveCount($rows)
        ->and(recordsPerPageForgedLines($log))->toBe([]);
})->with([
    ['25', 25],
    [25, 25],
    ['5', 5],
    ['50', 26],
    [null, 15],
]);

test('the table of a relation manager is guarded too', function () {
    config(['app.debug' => true]);
    $company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Acme']);
    $log = fakeSecurityLog();

    Livewire::test(CompanyContactsRelationManager::class, ['ownerRecord' => $company, 'pageClass' => EditCompany::class])
        ->set('tableRecordsPerPage', ['x'])
        ->assertStatus(419);

    $lines = recordsPerPageForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_records_per_page');
});

test('a dashboard widget with a single option refuses any other size', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();

    Livewire::test(MyTasksWidget::class)->set('tableRecordsPerPage', 10)->assertStatus(419);

    $lines = recordsPerPageForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_records_per_page');

    $log = fakeSecurityLog();

    Livewire::test(MyTasksWidget::class)->set('tableRecordsPerPage', '5')->assertSuccessful();

    expect(recordsPerPageForgedLines($log))->toBe([]);
});

test('a forged value on a non-paginated table is refused', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();

    Livewire::test(ManagePipelineStages::class)->set('tableRecordsPerPage', ['x'])->assertStatus(419);

    $lines = recordsPerPageForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_records_per_page');
});
