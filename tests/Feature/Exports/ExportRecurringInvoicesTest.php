<?php

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\OrganizationRole;
use App\Filament\Resources\RecurringInvoices\Pages\ListRecurringInvoices;
use App\Jobs\ExportRecurringInvoicesJob;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * FEAT-263: the "Export" button of the recurring invoices list and the job behind it.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->timezone('Africa/Tunis')->create(['currency' => Currency::Usd, 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->ann = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($this->ann->id, ['role' => OrganizationRole::Admin->value]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $this->grace = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Grace Hopper', 'email' => 'grace@example.test']);
    $this->late = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'next_issue_on' => '2027-03-05', 'day_of_month' => 5]);
    $this->soon = recurringTemplate($this->acme, ['contact_id' => $this->grace->id, 'next_issue_on' => '2027-02-10', 'day_of_month' => 10]);

    $this->globex = Organization::factory()->create();
    $this->globexTemplate = recurringTemplate($this->globex, [
        'contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id,
        'next_issue_on' => '2027-02-01',
    ]);

    $this->pushed = fn (): ExportRecurringInvoicesJob => Queue::pushed(ExportRecurringInvoicesJob::class)->sole();
    $this->property = fn (object $job, string $name): mixed => (new ReflectionProperty($job, $name))->getValue($job);
});

it('queues the export for an admin and the owner, in the order of the list', function (string $who) {
    Queue::fake();
    $this->actingAs($this->{$who});
    $log = fakeSecurityLog();

    Livewire::test(ListRecurringInvoices::class)
        ->assertActionVisible('exportRecurringInvoices')
        ->callAction('exportRecurringInvoices', ['format' => ExportFormat::Csv->value])
        ->assertHasNoActionErrors();

    $job = ($this->pushed)();
    expect(($this->property)($job, 'recurringInvoiceIds'))->toBe([$this->soon->id, $this->late->id])
        ->and(($this->property)($job, 'downloadName'))->toBe('recurring-invoices-2027-01-10.csv')
        ->and(sentFilamentNotificationData()[0]['title'])->toBe('Export queued');

    $entry = collect(securityLogEntries($log))->where('event', 'data.export_queued')->sole();
    expect($entry['context'])->toMatchArray(['list' => 'recurring-invoices', 'format' => 'csv', 'rows' => 2])
        ->and(json_encode(securityLogEntries($log)))->not->toContain('Lovelace')->not->toContain('Hopper');
})->with(['owner' => 'olga', 'admin' => 'ann']);

it('follows the search and the sort picked by the user', function () {
    Queue::fake();

    Livewire::test(ListRecurringInvoices::class)
        ->searchTable('Ada')
        ->callAction('exportRecurringInvoices', ['format' => ExportFormat::Csv->value]);

    expect(($this->property)(($this->pushed)(), 'recurringInvoiceIds'))->toBe([$this->late->id]);

    Queue::fake();
    Livewire::test(ListRecurringInvoices::class)
        ->sortTable('day_of_month')
        ->callAction('exportRecurringInvoices', ['format' => ExportFormat::Csv->value]);

    expect(($this->property)(($this->pushed)(), 'recurringInvoiceIds'))->toBe([$this->late->id, $this->soon->id]);
});

it('says there is nothing to export for an empty list', function () {
    Queue::fake();

    Livewire::test(ListRecurringInvoices::class)
        ->searchTable('Nobody at all')
        ->callAction('exportRecurringInvoices', ['format' => ExportFormat::Csv->value]);

    expect(sentFilamentNotificationData()[0]['title'])->toBe('Nothing to export.');
    Queue::assertNothingPushed();
});

it('writes the file under its own prefix, tells the user and serves it with the signed link', function () {
    ExportRecurringInvoicesJob::dispatchSync([$this->soon->id, $this->late->id], $this->acme->id, $this->olga->id, 'csv', 'recurring-invoices-2027-01-10.csv');

    $files = Storage::disk('local')->files('exports');
    expect($files)->toHaveCount(1)
        ->and(basename($files[0]))->toMatch('/^recurringinvoices-o'.$this->acme->id.'-u'.$this->olga->id.'-[A-Za-z0-9]{40}\.csv$/');

    $rows = SimpleExcelReader::create(Storage::disk('local')->path($files[0]), 'csv')->getRows()->all();
    expect(array_column($rows, 'id'))->toBe([(string) $this->soon->id, (string) $this->late->id])
        ->and(array_column($rows, 'contact'))->toBe(['Grace Hopper', 'Ada Lovelace']);

    $notification = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole();
    expect($notification->data['title'])->toBe('Export ready')
        ->and($notification->data['body'])->toBe('2 recurring invoices');

    $this->get($notification->data['actions'][0]['url'])
        ->assertOk()
        ->assertDownload('recurring-invoices-2027-01-10.csv');
});

it('counts one recurring invoice in the singular and skips one deleted after queueing', function () {
    $gone = $this->late->id;
    $this->late->delete();

    ExportRecurringInvoicesJob::dispatchSync([$gone, $this->soon->id], $this->acme->id, $this->olga->id, 'csv', 'recurring-invoices-2027-01-10.csv');

    $rows = SimpleExcelReader::create(Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]), 'csv')->getRows()->all();
    expect(array_column($rows, 'id'))->toBe([(string) $this->soon->id])
        ->and(DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['body'])->toBe('1 recurring invoice');
});

it('keeps the order of the ids over more than one chunk', function () {
    $ids = [$this->late->id, ...array_map(fn (int $number): int => 900_000_000 + $number, range(1, 499)), $this->soon->id];

    ExportRecurringInvoicesJob::dispatchSync($ids, $this->acme->id, $this->olga->id, 'csv', 'recurring-invoices-2027-01-10.csv');

    $rows = SimpleExcelReader::create(Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]), 'csv')->getRows()->all();
    expect(array_column($rows, 'id'))->toBe([(string) $this->late->id, (string) $this->soon->id]);
});
