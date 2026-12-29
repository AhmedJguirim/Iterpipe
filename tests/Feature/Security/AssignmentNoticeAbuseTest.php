<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Services\Owners\AssignmentNotices;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Livewire;

/**
 * FEAT-285: the assignment messages of the bell, attacked.
 */
class AssignmentAbuseProbeComponent extends Component
{
    public static Closure $action;

    public function act(): void
    {
        (self::$action)();
    }

    public function render(): string
    {
        return '<div></div>';
    }
}

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner', 'email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Member', 'email' => 'bob@example.com']);
    $this->acme->members()->attach($this->bob->id, ['role' => OrganizationRole::Member->value]);
    $this->vera = User::factory()->onboardingCompleted()->create(['name' => 'Vera Viewer', 'email' => 'vera@example.com']);
    $this->acme->members()->attach($this->vera->id, ['role' => OrganizationRole::Viewer->value]);

    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    $this->eve = User::factory()->onboardingCompleted()->create(['name' => 'Eve Other', 'email' => 'eve@example.com']);
    $this->globex->members()->attach($this->eve->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = fn (string $name, ?User $owner = null): Contact => Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => $name, 'email' => fake()->unique()->safeEmail(), 'owner_id' => ($owner ?? $this->olga)->id]);
    $this->bell = fn (User $user): array => $user->notifications()->get()->map(fn ($notification): array => $notification->data)->all();

    $this->inPanel = function (Closure $callback): void {
        AssignmentAbuseProbeComponent::$action = $callback;
        Livewire::test(AssignmentAbuseProbeComponent::class)->call('act');
    };
});

test('a viewer gets the lists for a company and a task, and both open', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech', 'owner_id' => $this->olga->id]);
    $task = Task::factory()->create(['organization_id' => $this->acme->id, 'title' => 'Call back', 'owner_id' => $this->olga->id, 'created_by' => $this->olga->id, 'status' => TaskStatus::Pending, 'due_at' => now()->addDay()]);

    Livewire::test(EditCompany::class, ['record' => $company->id])->fillForm(['owner_id' => $this->vera->id])->call('save')->assertHasNoFormErrors();
    Livewire::test(EditTask::class, ['record' => $task->id])->fillForm(['owner_id' => $this->vera->id])->call('save')->assertHasNoFormErrors();

    $buttons = collect(($this->bell)($this->vera))->map(fn (array $data): array => $data['actions'][0])->keyBy('label');

    expect($buttons->keys()->sort()->values()->all())->toBe(['See my companies', 'See my tasks'])
        ->and($buttons['See my companies']['url'])->toBe(CompanyResource::getUrl('index', ['tab' => 'mine'], panel: 'admin', tenant: $this->acme))
        ->and($buttons['See my tasks']['url'])->toBe(TaskResource::getUrl('index', ['tab' => 'mine'], panel: 'admin', tenant: $this->acme));

    $this->actingAs($this->vera);
    $buttons->each(fn (array $button) => $this->get($button['url'])->assertOk());
});

test('markup in names shows as text', function () {
    $this->olga->update(['name' => '<b>Olga</b>']);
    $this->acme->update(['name' => '<i>Acme</i>']);
    $contact = ($this->contact)("<a href='https://evil.test'>Click</a>");

    Livewire::test(EditContact::class, ['record' => $contact->id])->fillForm(['owner_id' => $this->bob->id])->call('save')->assertHasNoFormErrors();

    $body = ($this->bell)($this->bob)[0]['body'];

    expect($body)->toContain('&lt;a href=')
        ->toContain('&lt;b&gt;Olga')
        ->toContain('&lt;i&gt;Acme')
        ->not->toContain('<a')
        ->not->toContain('<b>')
        ->not->toContain('<i>');
});

test('markup in a task title shows as text in the automatic task message', function () {
    $stage = pipelineStageNamed($this->acme->id, 'Proposal Sent');
    $stage->update(['task_title' => '<img src=x>', 'task_type' => 'email', 'task_due_in_days' => 1]);

    ($this->inPanel)(function () use ($stage): void {
        Deal::factory()->inStage($stage->name)->create(['organization_id' => $this->acme->id, 'contact_id' => null, 'owner_id' => $this->bob->id, 'created_by' => $this->olga->id]);
    });

    $body = collect(($this->bell)($this->bob))->firstWhere('title', 'New task for you')['body'];

    expect($body)->toContain('&lt;img')->not->toContain('<img');
});

test('a forged owner of another organization is a form error and is told nothing', function () {
    $contact = ($this->contact)('Forged');

    Livewire::test(EditContact::class, ['record' => $contact->id])
        ->fillForm(['owner_id' => $this->eve->id])
        ->call('save')
        ->assertHasFormErrors(['owner_id']);
    Livewire::test(ListContacts::class)
        ->callTableBulkAction('assignOwner', [$contact], ['owner_id' => $this->eve->id])
        ->assertHasTableBulkActionErrors(['owner_id']);

    expect($contact->fresh()->owner_id)->toBe($this->olga->id)
        ->and(($this->bell)($this->eve))->toBe([]);
});

test('someone who is not a member is told nothing, even when a write gives them the record', function () {
    $contact = ($this->contact)('Bypass');
    $former = User::factory()->onboardingCompleted()->create(['name' => 'Fred Former']);

    ($this->inPanel)(function () use ($contact, $former): void {
        $contact->update(['owner_id' => $this->eve->id]);
        $contact->update(['owner_id' => $former->id]);
    });

    expect($contact->fresh()->owner_id)->toBe($former->id)
        ->and(DB::table('notifications')->count())->toBe(0);
});

test('a former member who still owns the record has no new notification when it is saved', function () {
    $contact = ($this->contact)('Still his', $this->bob);
    $this->acme->members()->detach($this->bob->id);

    Livewire::test(EditContact::class, ['record' => $contact->id])->fillForm(['name' => 'Renamed'])->call('save');

    expect(($this->bell)($this->bob))->toBe([]);
});

test('the message links to and names the organization of the record, whatever the current tenant is', function () {
    $this->globex->members()->attach($this->olga->id, ['role' => OrganizationRole::Admin->value]);
    $this->globex->members()->attach($this->bob->id, ['role' => OrganizationRole::Member->value]);
    $contact = ($this->contact)('Elsewhere');
    Filament::setTenant($this->globex);

    ($this->inPanel)(fn () => Contact::forOrganization($this->acme->id)->findOrFail($contact->id)->update(['owner_id' => $this->bob->id]));

    $data = ($this->bell)($this->bob)[0];

    expect($data['body'])->toBe('Olga Owner assigned "Elsewhere" to you in Acme.')
        ->and($data['actions'][0]['url'])->toBe(ContactResource::getUrl('view', ['record' => $contact->id], panel: 'admin', tenant: $this->acme))
        ->and($data['organization_id'])->toBe($this->acme->id);
});

test('a removed member gets a 404 from the link of an old message', function () {
    $contact = ($this->contact)('Old link');
    Livewire::test(EditContact::class, ['record' => $contact->id])->fillForm(['owner_id' => $this->bob->id])->call('save')->assertHasNoFormErrors();
    $url = ($this->bell)($this->bob)[0]['actions'][0]['url'];
    $this->acme->members()->detach($this->bob->id);

    $this->actingAs($this->bob->refresh())->get($url)->assertNotFound();
});

test('a group that throws part of the way still tells who was given the saved records, and is over', function () {
    $saved = ($this->contact)('Saved');
    $later = ($this->contact)('Later');

    ($this->inPanel)(function () use ($saved, $later): void {
        try {
            app(AssignmentNotices::class)->grouped(function () use ($saved): void {
                $saved->update(['owner_id' => $this->bob->id]);

                throw new RuntimeException('stopped');
            });
        } catch (RuntimeException) {
        }

        expect(($this->bell)($this->bob))->toHaveCount(1);

        $later->update(['owner_id' => $this->bob->id]);
    });

    expect(($this->bell)($this->bob))->toHaveCount(2);
});

test('silence does not outlive an exception, and an inner silence keeps the outer one', function () {
    $first = ($this->contact)('First');
    $second = ($this->contact)('Second');
    $third = ($this->contact)('Third');

    ($this->inPanel)(function () use ($first, $second, $third): void {
        $notices = app(AssignmentNotices::class);

        $notices->withoutSending(function () use ($notices, $first): void {
            $notices->withoutSending(fn () => null);
            $first->update(['owner_id' => $this->bob->id]);
        });

        try {
            $notices->withoutSending(function () use ($second): void {
                $second->update(['owner_id' => $this->bob->id]);

                throw new RuntimeException('stopped');
            });
        } catch (RuntimeException) {
        }

        $third->update(['owner_id' => $this->bob->id]);
    });

    expect(collect(($this->bell)($this->bob))->pluck('contact_id')->all())->toBe([$third->id]);
});
