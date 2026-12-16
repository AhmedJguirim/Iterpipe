<?php

use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\RelationManagers\ContactsRelationManager as CompanyContactsRelationManager;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Exceptions\PublicPropertyNotFoundException;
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
 * @return list<array<string, mixed>>
 */
function defaultColumnState(): array
{
    return Livewire::test(ListContacts::class)->instance()->getDefaultTableColumnState();
}

function columnIndex(string $name): int
{
    return collect(defaultColumnState())->search(fn (array $item): bool => $item['name'] === $name);
}

/**
 * @return list<array{event: string, level: string, context: array<string, mixed>}>
 */
function columnStateForgedLines(TestHandler $log): array
{
    return array_values(collect(securityLogEntries($log))->where('event', 'request.forged_payload')->all());
}

test('a malformed update of the column manager state is a logged 419 in both debug modes', function (bool $debug, string $path, mixed $value) {
    config(['app.debug' => $debug]);
    $name = Livewire::test(ListContacts::class)->instance()->getName();
    $log = fakeSecurityLog();

    Livewire::test(ListContacts::class)->set($path, $value)->assertStatus(419);

    $lines = columnStateForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_column_state')
        ->and($lines[0]['context']['member'])->toBe('tableColumns')
        ->and($lines[0]['context']['component'])->toBe($name)
        ->and($this->ann->fresh()->only(['name', 'email']))->toBe(['name' => 'Ann Lee', 'email' => 'ann.lee@example.test']);
})->with([
    [true, 'tableColumns.0', 'x'],
    [false, 'tableColumns.0', 'x'],
    [true, 'tableColumns.0', ['name' => 'x']],
    [false, 'tableColumns.0', ['name' => 'x']],
    [true, 'tableColumns.0', ['type' => 'column', 'name' => 'name']],
    [true, 'tableColumns.0', null],
    [true, 'tableColumns.0.type', ['x']],
    [true, 'tableColumns.0.type', '__rm__'],
    [false, 'tableColumns.0.name', 5],
    [true, 'tableColumns.0.isToggled', 'yes'],
    [true, 'tableColumns.99.isToggled', true],
    [true, 'tableColumns.0.columns', 'x'],
    [true, 'tableColumns.0.columns', [['name' => 'x']]],
    [true, 'tableColumns', ['x']],
    [false, 'tableColumns', [['name' => 'x']]],
]);

test('a malformed applyTableColumnManager state is a logged 419 in both debug modes', function (bool $debug, string $shape) {
    config(['app.debug' => $debug]);
    $state = match ($shape) {
        'scalar item' => ['x'],
        'partial item' => [['type' => 'column']],
        'missing isToggled' => (function (): array {
            $state = defaultColumnState();
            unset($state[0]['isToggled']);

            return $state;
        })(),
        'string isToggled' => [...defaultColumnState(), ['type' => 'column', 'name' => 'x', 'isToggled' => 'true']],
    };
    $log = fakeSecurityLog();

    Livewire::test(ListContacts::class)->call('applyTableColumnManager', $state)->assertStatus(419);

    $lines = columnStateForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_column_state')
        ->and($lines[0]['context']['member'])->toBe('applyTableColumnManager');
})->with([
    [true, 'scalar item'],
    [false, 'scalar item'],
    [true, 'partial item'],
    [false, 'missing isToggled'],
    [true, 'string isToggled'],
]);

test('the table of a relation manager is guarded too', function () {
    config(['app.debug' => true]);
    $company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Acme']);
    $log = fakeSecurityLog();

    Livewire::test(CompanyContactsRelationManager::class, ['ownerRecord' => $company, 'pageClass' => EditCompany::class])
        ->set('tableColumns.0', 'x')
        ->assertStatus(419);

    $lines = columnStateForgedLines($log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_column_state')
        ->and($lines[0]['context']['member'])->toBe('tableColumns');
});

test('a whole scalar keeps the BUG-121 refusal', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();

    Livewire::test(ListContacts::class)->set('tableColumns', 'x')->assertStatus(419);

    $lines = columnStateForgedLines($log);

    expect($lines)->toHaveCount(1)->and($lines[0]['context']['guard'])->toBe('mistyped_property');
});

test('a non-array applyTableColumnManager argument keeps the argument refusal', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();

    Livewire::test(ListContacts::class)->call('applyTableColumnManager', 'x')->assertStatus(419);

    $lines = columnStateForgedLines($log);

    expect($lines)->toHaveCount(1)->and($lines[0]['context']['guard'])->toBe('mistyped_argument');
});

test('the log line of a refused column state never carries the value', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();

    Livewire::test(ListContacts::class)->set('tableColumns.0', '1 OR 1=1')->assertStatus(419);

    $lines = columnStateForgedLines($log);

    expect($lines)->toHaveCount(1)->and(json_encode($lines[0]['context']))->not->toContain('1 OR 1');
});

test('a refused column state is not kept', function () {
    config(['app.debug' => true]);
    $default = defaultColumnState();

    Livewire::test(ListContacts::class)->set('tableColumns.0', 'x')->assertStatus(419);

    $fresh = Livewire::test(ListContacts::class);

    expect($fresh->get('tableColumns'))->toBe($fresh->instance()->getDefaultTableColumnState())
        ->and($fresh->get('tableColumns'))->toBe($default);
});

test('a component without a column manager is left to Livewire', function () {
    config(['app.debug' => false]);
    $log = fakeSecurityLog();

    expect(fn () => Livewire::test(ContactActivityFeed::class, ['record' => $this->ann])->set('tableColumns.0', 'x'))
        ->toThrow(PublicPropertyNotFoundException::class);

    expect(columnStateForgedLines($log))->toBe([]);
});

test('legitimate column manager use still works and logs nothing', function (string $action, string $column, bool $hidden) {
    config(['app.debug' => true]);
    $default = defaultColumnState();
    $phone = columnIndex('phone');
    $withPhoneOff = collect($default)->map(fn (array $item): array => $item['name'] === 'phone' ? [...$item, 'isToggled' => false] : $item)->all();
    $withLeadSourceOn = collect($default)->map(fn (array $item): array => $item['name'] === 'lead_source' ? [...$item, 'isToggled' => true] : $item)->all();
    $log = fakeSecurityLog();

    $page = Livewire::test(ListContacts::class);

    match ($action) {
        'toggle one flag' => $page->set("tableColumns.{$phone}.isToggled", false),
        'replace one item' => $page->set("tableColumns.{$phone}", [...$default[$phone], 'isToggled' => false]),
        'replace the state' => $page->set('tableColumns', $withPhoneOff),
        'reversed state' => $page->set('tableColumns', array_reverse($default)),
        'empty state' => $page->set('tableColumns', []),
        'apply a state' => $page->call('applyTableColumnManager', $withLeadSourceOn),
        'apply null' => $page->call('applyTableColumnManager', null),
        'apply empty' => $page->call('applyTableColumnManager', []),
        'reset' => $page->call('resetTableColumnManager'),
    };

    $page->assertSuccessful();

    expect(columnStateForgedLines($log))->toBe([])
        ->and($page->instance()->isTableColumnToggledHidden($column))->toBe($hidden);
})->with([
    'toggle one flag' => ['toggle one flag', 'phone', true],
    'replace one item' => ['replace one item', 'phone', true],
    'replace the state' => ['replace the state', 'phone', true],
    'reversed state' => ['reversed state', 'phone', false],
    'empty state' => ['empty state', 'phone', false],
    'apply a state' => ['apply a state', 'lead_source', false],
    'apply null' => ['apply null', 'lead_source', true],
    'apply empty' => ['apply empty', 'lead_source', true],
    'reset' => ['reset', 'lead_source', true],
]);

test('the columns key of a child item is not looked at and a list under a top-level item is accepted', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();
    $child = ['type' => 'column', 'name' => 'x', 'isToggled' => true, 'columns' => 'junk'];

    Livewire::test(ListContacts::class)->set('tableColumns.0.columns', [$child])->assertSuccessful();

    expect(columnStateForgedLines($log))->toBe([]);
});
