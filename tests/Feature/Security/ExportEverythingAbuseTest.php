<?php

use App\Actions\Organization\TransferOwnership;
use App\Enums\OrganizationRole;
use App\Filament\Actions\ExportEverythingAction;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Jobs\ExportEverythingJob;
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
 * FEAT-221: forged, repeated and stale "Export everything" calls queue and write nothing.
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

    Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);

    $this->globex = Organization::factory()->create(['name' => 'Globex']);

    $this->notifications = function (): Collection {
        $notifications = sentFilamentNotifications();

        return $notifications;
    };
    $this->queuedLines = fn (mixed $log): int => collect(securityLogEntries($log))->where('event', 'data.export_queued')->count();
    $this->link = fn (string $file, User $user, ?int $organizationId = null) => URL::temporarySignedRoute('exports.download', now()->addHours(24), [
        'file' => $file, 'user' => $user->id, 'organization' => $organizationId ?? $this->acme->id, 'name' => 'everything-2026-12-08.zip',
    ]);
    $this->storedFile = function (User $user): string {
        $file = 'everything-o'.$this->acme->id.'-u'.$user->id.'-'.Str::random(40).'.zip';
        Storage::disk('local')->put("exports/{$file}", 'zip bytes');

        return $file;
    };
});

it('answers 404 to an admin, a member or a viewer on the page and queues nothing', function (string $who) {
    Queue::fake();
    $log = fakeSecurityLog();
    $this->actingAs($this->{$who});
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->get(EditOrganization::getUrl(tenant: $this->acme))->assertNotFound();
    Livewire::test(EditOrganization::class)->assertNotFound();

    Queue::assertNothingPushed();

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(($this->queuedLines)($log))->toBe(0)
        ->and(Gate::forUser($this->{$who})->allows('export', Organization::class))->toBeFalse();
})->with(['admin' => 'ann', 'member' => 'bob', 'viewer' => 'vera']);

it('refuses the action of an owner demoted with the page open, and queues nothing', function () {
    Queue::fake();
    $log = fakeSecurityLog();
    $page = Livewire::test(EditOrganization::class)->assertOk();

    $this->acme->members()->updateExistingPivot($this->olga->id, ['role' => OrganizationRole::Admin->value]);
    $this->olga->forgetRoles();

    $page->call('mountAction', 'exportEverything')->assertNotFound();

    Queue::assertNothingPushed();

    expect(($this->queuedLines)($log))->toBe(0)
        ->and(Storage::disk('local')->files('exports'))->toBe([]);
});

it('authorizes the action itself on the export ability, owner only, whatever the page lets through', function (string $who, bool $allowed) {
    $this->actingAs($this->{$who});

    expect(ExportEverythingAction::make()->isAuthorized())->toBe($allowed);
})->with([
    'owner' => ['olga', true],
    'admin' => ['ann', false],
    'member' => ['bob', false],
    'viewer' => ['vera', false],
]);

it('refuses a forged format with a validation error and queues nothing', function (mixed $format) {
    Queue::fake();
    $log = fakeSecurityLog();

    Livewire::test(EditOrganization::class)
        ->callAction('exportEverything', ['format' => $format])
        ->assertHasActionErrors(['format']);

    Queue::assertNothingPushed();

    expect(($this->queuedLines)($log))->toBe(0);
})->with(['pdf', 'an array' => [['csv']], 'empty' => '', 'padded' => 'CSV ']);

it('drops the file and sends no notification when the owner handed the organization over before the job ran', function () {
    Queue::fake();

    Livewire::test(EditOrganization::class)->callAction('exportEverything', ['format' => 'csv']);

    $job = Queue::pushed(ExportEverythingJob::class)->sole();

    expect(app(TransferOwnership::class)->handle($this->olga, $this->acme, $this->ann->id))->toBeNull();
    $this->olga->forgetRoles();

    dispatch_sync($job);

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(DatabaseNotification::where('notifiable_id', $this->olga->id)->count())->toBe(0);
});

it('refuses the link of a former owner to an archive that exists', function () {
    $file = ($this->storedFile)($this->olga);
    $url = ($this->link)($file, $this->olga);

    $this->actingAs($this->olga->fresh())->get($url)->assertOk();

    expect(app(TransferOwnership::class)->handle($this->olga, $this->acme, $this->ann->id))->toBeNull();

    $this->actingAs($this->olga->fresh())->get($url)->assertForbidden();
});

it('refuses the link to another user, a changed organization and an expired link', function () {
    $file = ($this->storedFile)($this->olga);
    $url = ($this->link)($file, $this->olga);

    $this->actingAs($this->ann)->get($url)->assertForbidden();

    $initech = Organization::factory()->create(['name' => 'Initech']);
    $initech->members()->attach($this->ann->id, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($this->ann->fresh())->get(($this->link)($file, $this->ann, $initech->id))->assertForbidden();

    $this->actingAs($this->olga);
    $forged = str_replace('organization='.$this->acme->id, 'organization='.$this->globex->id, $url);
    $this->get($forged)->assertForbidden();

    $this->travelTo(now()->addHours(23)->addMinutes(59));
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/zip');

    $this->travelTo(now()->addMinutes(2));
    $this->get($url)->assertRedirect(Filament::getPanel('admin')->getUrl());
});

it('refuses a third export while two are held, and queues nothing more', function () {
    Queue::fake();
    $log = fakeSecurityLog();
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->acme->id, $this->olga->id, 'slot-a');
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->acme->id, $this->olga->id, 'slot-b');

    Livewire::test(EditOrganization::class)->callAction('exportEverything', ['format' => 'csv']);

    $notification = ($this->notifications)()->last();

    Queue::assertNothingPushed();

    expect($notification->getTitle())->toBe('Export not queued')
        ->and($notification->getBody())->toBe('You already have 2 exports waiting or being built. Try again when one of them is ready.')
        ->and(($this->queuedLines)($log))->toBe(0);
});

it('lets an admin never open an everything file', function () {
    $file = ($this->storedFile)($this->ann);

    $this->actingAs($this->ann)->get(($this->link)($file, $this->ann))->assertForbidden();
});
