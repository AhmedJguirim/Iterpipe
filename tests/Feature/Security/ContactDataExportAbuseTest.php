<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Jobs\ExportContactDataJob;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * FEAT-218: forged, repeated and stale contact data export calls queue and write nothing.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->userWith = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->acme->members()->attach($user->id, ['role' => $role->value]);

        return $user;
    };
    $this->ann = ($this->userWith)(OrganizationRole::Admin, 'Ann Admin');
    $this->bob = ($this->userWith)(OrganizationRole::Member, 'Bob Member');
    $this->vera = ($this->userWith)(OrganizationRole::Viewer, 'Vera Viewer');

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    $this->globexAda = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);

    $this->notifications = function (): Collection {
        $notifications = sentFilamentNotifications();

        return $notifications;
    };
    $this->queuedLines = fn (mixed $log): int => collect(securityLogEntries($log))->where('event', 'data.export_queued')->count();
});

it('refuses a forged export call from a member or a viewer and queues nothing', function (string $who) {
    Queue::fake();
    $log = fakeSecurityLog();
    $this->actingAs($this->{$who});

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])->assertActionHidden('exportData');

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->call('mountAction', 'exportData')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['format' => 'xlsx']);

    Queue::assertNotPushed(ExportContactDataJob::class);

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(($this->queuedLines)($log))->toBe(0)
        ->and(($this->notifications)())->toHaveCount(0);
})->with(['member' => 'bob', 'viewer' => 'vera']);

it('refuses an erased or a merged contact to every role, hides the action and queues nothing', function (string $case, OrganizationRole $role) {
    Queue::fake();
    $log = fakeSecurityLog();
    $contact = $case === 'erased'
        ? Contact::factory()->erased()->create(['organization_id' => $this->acme->id])
        : Contact::factory()->mergedInto($this->ada)->create(['organization_id' => $this->acme->id]);
    $user = $role === OrganizationRole::Owner ? $this->olga : ($this->userWith)($role, 'Someone');
    $this->actingAs($user);

    expect(Gate::forUser($user)->allows('exportData', $contact))->toBeFalse();

    Livewire::test(ViewContact::class, ['record' => $contact->id])
        ->assertActionHidden('exportData')
        ->call('mountAction', 'exportData')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['format' => 'xlsx']);

    Queue::assertNotPushed(ExportContactDataJob::class);

    expect(($this->queuedLines)($log))->toBe(0);
})->with(['erased', 'merged'])->with([OrganizationRole::Owner, OrganizationRole::Admin]);

it('answers 404 for the contact of another organization and queues nothing', function () {
    Queue::fake();
    $this->actingAs($this->olga);

    $this->get(ContactResource::getUrl('view', ['record' => $this->globexAda->id]))->assertNotFound();

    Queue::assertNotPushed(ExportContactDataJob::class);
});

it('refuses a forged format without an error and queues nothing', function (mixed $format) {
    Queue::fake();
    $log = fakeSecurityLog();

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->callAction('exportData', ['format' => $format])
        ->assertHasActionErrors(['format']);

    Queue::assertNotPushed(ExportContactDataJob::class);

    expect(($this->queuedLines)($log))->toBe(0);
})->with(['pdf', 'an array' => [['xlsx']], 'empty' => '', 'padded' => 'XLSX ']);

it('refuses a third export of the same user while two are waiting, and queues nothing more', function () {
    Queue::fake();
    $log = fakeSecurityLog();
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->acme->id, $this->olga->id, 'slot-a');
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->acme->id, $this->olga->id, 'slot-b');

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])->callAction('exportData', ['format' => 'xlsx']);

    $notification = ($this->notifications)()->last();

    Queue::assertNotPushed(ExportContactDataJob::class);

    expect($notification->getTitle())->toBe('Export not queued')
        ->and($notification->getBody())->toBe('You already have 2 exports waiting or being built. Try again when one of them is ready.')
        ->and(($this->queuedLines)($log))->toBe(0);
});

it('keeps no file and sends no notification to an admin demoted before the job ends', function () {
    Queue::fake();
    $this->actingAs($this->ann);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])->callAction('exportData', ['format' => 'xlsx']);

    $job = Queue::pushed(ExportContactDataJob::class)->sole();

    $this->acme->members()->updateExistingPivot($this->ann->id, ['role' => OrganizationRole::Member->value]);
    $this->ann->forgetRoles();

    dispatch_sync($job);

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(DatabaseNotification::where('notifiable_id', $this->ann->id)->count())->toBe(0);
});

it('lets only the user of the link download the file, and only while they may still export', function () {
    $file = 'contactdata-o'.$this->acme->id.'-u'.$this->ann->id.'-'.Str::random(40).'.zip';
    Storage::disk('local')->put("exports/{$file}", 'zip bytes');
    $url = fn (): string => URL::temporarySignedRoute('exports.download', now()->addDays(7), [
        'file' => $file, 'user' => $this->ann->id, 'organization' => $this->acme->id, 'name' => 'contact-1-data-2026-12-08.zip',
    ]);

    $this->actingAs($this->bob)->get($url())->assertForbidden();

    $this->actingAs($this->ann->fresh())->get($url())->assertOk()->assertHeader('Content-Type', 'application/zip');

    $this->acme->members()->detach($this->ann->id);

    $this->actingAs($this->ann->fresh())->get($url())->assertForbidden();
});

it('refuses a contact data file as another prefix would be, without a contacts export right', function () {
    $file = 'contactdata-o'.$this->acme->id.'-u'.$this->bob->id.'-'.Str::random(40).'.xlsx';
    Storage::disk('local')->put("exports/{$file}", 'bytes');

    $this->actingAs($this->bob)->get(URL::temporarySignedRoute('exports.download', now()->addDays(7), [
        'file' => $file, 'user' => $this->bob->id, 'organization' => $this->acme->id,
    ]))->assertForbidden();
});

it('never puts the name or the email of the contact in the file name, the log or the notification', function () {
    $log = fakeSecurityLog();
    $this->ada->update(['name' => '=cmdleak|calc!A1']);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])->callAction('exportData', ['format' => 'csv'])->assertHasNoActionErrors();

    $notification = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole();
    $dump = json_encode([securityLogEntries($log), $notification->data, Storage::disk('local')->files('exports')]);

    expect($dump)->not->toContain('cmdleak')->not->toContain('ada@example.test');
});
