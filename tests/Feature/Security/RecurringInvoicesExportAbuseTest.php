<?php

use App\Enums\ExportFormat;
use App\Enums\OrganizationRole;
use App\Filament\Resources\RecurringInvoices\Pages\ListRecurringInvoices;
use App\Jobs\ExportRecurringInvoicesJob;
use App\Models\Contact;
use App\Models\User;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * FEAT-263: forged, repeated and stale recurring invoice exports queue and write nothing.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return $user;
    };

    $this->template = recurringTemplate($this->org, [
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace'])->id,
    ]);
    $this->globexOrg = User::factory()->withPersonalOrganization()->create()->personalOrganization();
    $this->globexTemplate = recurringTemplate($this->globexOrg, [
        'contact_id' => Contact::factory()->create(['organization_id' => $this->globexOrg->id, 'name' => 'Globex secret'])->id,
        'notes' => 'Globex notes',
    ]);

    $this->queuedLines = fn (mixed $log): int => collect(securityLogEntries($log))->where('event', 'data.export_queued')->count();

    $this->linkFor = fn (User $user, string $file): string => URL::temporarySignedRoute('exports.download', now()->addHour(), [
        'file' => $file, 'user' => $user->id, 'organization' => $this->org->id, 'name' => 'recurring-invoices-2027-01-10.csv',
    ]);
    $this->storedFile = function (User $user, string $extension = 'csv'): string {
        $file = 'recurringinvoices-o'.$this->org->id.'-u'.$user->id.'-'.Str::random(40).'.'.$extension;
        Storage::disk('local')->put("exports/{$file}", 'id');

        return $file;
    };
});

it('hides the export from a member or a viewer and refuses calling it', function (OrganizationRole $role) {
    Queue::fake();
    ($this->actAs)($role);
    $log = fakeSecurityLog();

    Livewire::test(ListRecurringInvoices::class)->assertActionHidden('exportRecurringInvoices');

    Livewire::test(ListRecurringInvoices::class)
        ->call('mountAction', 'exportRecurringInvoices', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    Queue::assertNothingPushed();
    expect(($this->queuedLines)($log))->toBe(0);
})->with([OrganizationRole::Member, OrganizationRole::Viewer]);

it('queues nothing for an admin demoted to member with the page open', function () {
    Queue::fake();
    $admin = ($this->actAs)(OrganizationRole::Admin);
    $log = fakeSecurityLog();

    $page = Livewire::test(ListRecurringInvoices::class);

    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Member->value]);
    $admin->forgetRoles();

    $page->call('mountAction', 'exportRecurringInvoices', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    Queue::assertNothingPushed();
    expect(($this->queuedLines)($log))->toBe(0);
});

it('never writes another organization\'s recurring invoice', function () {
    Storage::fake('local');

    ExportRecurringInvoicesJob::dispatchSync([$this->template->id, $this->globexTemplate->id], $this->org->id, $this->owner->id, 'csv', 'recurring-invoices.csv');

    $file = Storage::disk('local')->files('exports')[0];
    $rows = SimpleExcelReader::create(Storage::disk('local')->path($file), 'csv')->getRows()->all();

    expect(array_column($rows, 'id'))->toBe([(string) $this->template->id])
        ->and(json_encode($rows))->not->toContain('Globex secret')->not->toContain('Globex notes');
});

it('names its organization in the query, whatever tenant is in use', function () {
    Storage::fake('local');
    $this->globexOrg->members()->attach($this->owner->id, ['role' => OrganizationRole::Admin->value]);
    $this->actingAs($this->owner);
    Filament::setTenant($this->globexOrg);

    ExportRecurringInvoicesJob::dispatchSync([$this->template->id, $this->globexTemplate->id], $this->org->id, $this->owner->id, 'csv', 'recurring-invoices.csv');

    $file = Storage::disk('local')->files('exports')[0];
    $rows = SimpleExcelReader::create(Storage::disk('local')->path($file), 'csv')->getRows()->all();

    expect(array_column($rows, 'id'))->toBe([(string) $this->template->id]);
});

it('keeps no file and sends no notification when the admin is made a viewer before the job ends', function () {
    Storage::fake('local');
    $admin = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($admin, ['role' => OrganizationRole::Admin->value]);
    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Viewer->value]);
    DatabaseNotification::query()->delete();

    ExportRecurringInvoicesJob::dispatchSync([$this->template->id], $this->org->id, $admin->id, 'csv', 'recurring-invoices.csv');

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(DatabaseNotification::where('notifiable_id', $admin->id)->count())->toBe(0);
});

it('answers 403 to an existing link once the admin is a member or was removed', function (string $change) {
    Storage::fake('local');
    $admin = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($admin, ['role' => OrganizationRole::Admin->value]);
    $link = ($this->linkFor)($admin, ($this->storedFile)($admin));

    $this->actingAs($admin)->get($link)->assertOk();

    $change === 'member'
        ? $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Member->value])
        : $this->org->members()->detach($admin->id);
    $admin->forgetRoles();

    $this->actingAs($admin)->get($link)->assertForbidden();
})->with(['member', 'removed']);

it('answers 404 to a stored zip file of this export, even for the owner', function () {
    Storage::fake('local');
    $file = ($this->storedFile)($this->owner, 'zip');

    $this->actingAs($this->owner)->get(($this->linkFor)($this->owner, $file))->assertNotFound();
});

it('refuses a forged format and queues nothing', function (mixed $format) {
    Queue::fake();
    ($this->actAs)(OrganizationRole::Admin);
    $log = fakeSecurityLog();

    Livewire::test(ListRecurringInvoices::class)
        ->mountAction('exportRecurringInvoices')
        ->setActionData(['format' => $format])
        ->callMountedAction()
        ->assertHasActionErrors(['format']);

    Queue::assertNothingPushed();
    expect(($this->queuedLines)($log))->toBe(0);
})->with(['pdf', [['csv']], '', 'CSV ']);

it('refuses a third export while two are held', function () {
    Queue::fake();
    $admin = ($this->actAs)(OrganizationRole::Admin);
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $admin->id, 'slot-a');
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $admin->id, 'slot-b');

    Livewire::test(ListRecurringInvoices::class)
        ->callAction('exportRecurringInvoices', ['format' => ExportFormat::Csv->value]);

    $notification = sentFilamentNotificationData()[0] ?? [];

    expect($notification['title'] ?? null)->toBe('Export not queued')
        ->and($notification['body'] ?? null)->toBe('You already have 2 exports waiting or being built. Try again when one of them is ready.');
    Queue::assertNothingPushed();
});
