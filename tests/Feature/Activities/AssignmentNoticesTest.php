<?php

use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Deals\Pages\CreateDeal;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\TaskResource;
use App\Jobs\ProcessCompanyImportJob;
use App\Jobs\ProcessContactImportJob;
use App\Jobs\ProcessDealImportJob;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Services\Owners\AssignmentNotices;
use Filament\Facades\Filament;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Livewire;

/**
 * FEAT-285: a member finds one message in the bell when someone else assigns them a contact, company, deal or task.
 */
class AssignmentNoticeProbeComponent extends Component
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
    $this->travelTo('2026-12-30 10:00:00');

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner', 'email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Member', 'email' => 'bob@example.com']);
    $this->acme->members()->attach($this->bob->id, ['role' => OrganizationRole::Member->value]);
    $this->vera = User::factory()->onboardingCompleted()->create(['name' => 'Vera Viewer', 'email' => 'vera@example.com']);
    $this->acme->members()->attach($this->vera->id, ['role' => OrganizationRole::Viewer->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->make = fn (string $kind, ?User $owner, string $name): Contact|Company|Deal|Task => match ($kind) {
        'contact' => Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => $name, 'email' => str($name)->slug().'@example.test', 'owner_id' => $owner?->id]),
        'company' => Company::factory()->create(['organization_id' => $this->acme->id, 'name' => $name, 'owner_id' => $owner?->id]),
        'deal' => Deal::factory()->inStage('Lead')->create(['organization_id' => $this->acme->id, 'contact_id' => null, 'title' => $name, 'owner_id' => $owner?->id, 'created_by' => $this->olga->id]),
        'task' => Task::factory()->create(['organization_id' => $this->acme->id, 'title' => $name, 'owner_id' => $owner?->id, 'created_by' => $this->olga->id, 'due_at' => now()->addDay()]),
    };

    $this->bell = fn (User $user): array => $user->notifications()->get()->map(fn ($notification): array => $notification->data)->all();
    $this->titles = fn (User $user): array => collect(($this->bell)($user))->pluck('title')->sort()->values()->all();

    $this->inPanel = function (Closure $callback): void {
        AssignmentNoticeProbeComponent::$action = $callback;
        Livewire::test(AssignmentNoticeProbeComponent::class)->call('act');
    };

    $this->url = fn (string $kind, string $page, ?int $id = null): string => [
        'contact' => ContactResource::class,
        'company' => CompanyResource::class,
        'deal' => DealResource::class,
        'task' => TaskResource::class,
    ][$kind]::getUrl($page, $id === null ? ['tab' => 'mine'] : ['record' => $id], panel: 'admin', tenant: $this->acme);
});

dataset('assignable records', [
    'contact' => ['contact', EditContact::class, 'Jane Doe', 'Contact assigned to you', 'Open contact', 'view'],
    'company' => ['company', EditCompany::class, 'Initech', 'Company assigned to you', 'Open company', 'edit'],
    'deal' => ['deal', EditDeal::class, 'Retainer', 'Deal assigned to you', 'Open deal', 'view'],
    'task' => ['task', EditTask::class, 'Call back', 'Task assigned to you', 'Open task', 'edit'],
]);

test('assigning one record tells the new owner', function (string $kind, string $page, string $name, string $title, string $button, string $target) {
    $record = ($this->make)($kind, $this->olga, $name);

    Livewire::test($page, ['record' => $record->getRouteKey()])
        ->fillForm(['owner_id' => $this->bob->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->bell)($this->bob))->toHaveCount(1)
        ->and(($this->bell)($this->olga))->toBe([]);

    $data = ($this->bell)($this->bob)[0];

    expect($data['title'])->toBe($title)
        ->and($data['body'])->toBe("Olga Owner assigned \"{$name}\" to you in Acme.")
        ->and($data['actions'])->toHaveCount(1)
        ->and($data['actions'][0]['label'])->toBe($button)
        ->and($data['actions'][0]['url'])->toBe(($this->url)($kind, $target, $record->id))
        ->and($data['notification_key'])->toBe("assigned:{$kind}:{$record->id}")
        ->and($data["{$kind}_id"])->toBe($record->id)
        ->and($data['organization_id'])->toBe($this->acme->id)
        ->and($data['format'])->toBe('filament')
        ->and($data['status'])->toBe('info')
        ->and($data['icon'])->toBe('heroicon-o-user-circle');
})->with('assignable records');

test('creating a task for Bob on the create page tells Bob once', function () {
    Livewire::test(CreateTask::class)
        ->fillForm(['title' => 'Call back', 'owner_id' => $this->bob->id, 'due_at' => '2027-01-05 09:00:00', 'type' => TaskType::Call])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(($this->titles)($this->bob))->toBe(['Task assigned to you']);
});

test('saving again without changing the owner adds nothing, even once the message is read', function (string $kind, string $page) {
    $record = ($this->make)($kind, $this->olga, 'Record');

    Livewire::test($page, ['record' => $record->getRouteKey()])->fillForm(['owner_id' => $this->bob->id])->call('save')->assertHasNoFormErrors();
    $this->bob->unreadNotifications()->update(['read_at' => now()]);

    Livewire::test($page, ['record' => $record->getRouteKey()])->call('save')->assertHasNoFormErrors();
    $attribute = $record instanceof Deal || $record instanceof Task ? 'title' : 'name';
    ($this->inPanel)(fn () => $record->fresh()->update([$attribute => 'Renamed']));

    expect(($this->bell)($this->bob))->toHaveCount(1);
})->with([
    'contact' => ['contact', EditContact::class],
    'company' => ['company', EditCompany::class],
    'deal' => ['deal', EditDeal::class],
    'task' => ['task', EditTask::class],
]);

test('nobody is told of an own assignment or a cleared owner', function (string $kind, string $page) {
    $mine = ($this->make)($kind, $this->bob, 'Mine');
    $cleared = ($this->make)($kind, $this->bob, 'Cleared');

    Livewire::test($page, ['record' => $mine->getRouteKey()])->fillForm(['owner_id' => $this->olga->id])->call('save')->assertHasNoFormErrors();
    Livewire::test($page, ['record' => $cleared->getRouteKey()])->fillForm(['owner_id' => null])->call('save')->assertHasNoFormErrors();

    expect($mine->fresh()->owner_id)->toBe($this->olga->id)
        ->and($cleared->fresh()->owner_id)->toBeNull()
        ->and(DB::table('notifications')->count())->toBe(0);
})->with([
    'contact' => ['contact', EditContact::class],
    'company' => ['company', EditCompany::class],
    'deal' => ['deal', EditDeal::class],
    'task' => ['task', EditTask::class],
]);

test('a task already done is not worth a message', function () {
    $task = ($this->make)('task', $this->olga, 'Old call');
    $task->update(['status' => TaskStatus::Done]);

    Livewire::test(EditTask::class, ['record' => $task->getRouteKey()])
        ->fillForm(['owner_id' => $this->bob->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($task->fresh()->owner_id)->toBe($this->bob->id)
        ->and(($this->bell)($this->bob))->toBe([]);
});

dataset('bulk assignments', [
    'contacts' => ['contact', ListContacts::class, 'assignOwner', 'contacts'],
    'companies' => ['company', ListCompanies::class, 'assignOwner', 'companies'],
    'deals' => ['deal', ListDeals::class, 'assignOwner', 'deals'],
    'tasks' => ['task', ListTasks::class, 'assignTasks', 'tasks'],
]);

test('a bulk assignment gives one message', function (string $kind, string $list, string $action, string $plural) {
    $records = collect(['One', 'Two', 'Three'])->map(fn (string $name) => ($this->make)($kind, $this->olga, $name));

    Livewire::test($list)->callTableBulkAction($action, $records->all(), ['owner_id' => $this->bob->id])->assertHasNoTableBulkActionErrors();

    expect(($this->bell)($this->bob))->toHaveCount(1)
        ->and(($this->bell)($this->olga))->toBe([]);

    $data = ($this->bell)($this->bob)[0];

    expect($data['title'])->toBe("3 {$plural} assigned to you")
        ->and($data['body'])->toBe("Olga Owner assigned 3 {$plural} to you in Acme.")
        ->and($data['actions'][0]['label'])->toBe("See my {$plural}")
        ->and($data['actions'][0]['url'])->toBe(($this->url)($kind, 'index'))
        ->and($data['actions'][0]['url'])->toContain('tab=mine')
        ->and($data['organization_id'])->toBe($this->acme->id)
        ->and($data['format'])->toBe('filament')
        ->and(array_intersect(array_keys($data), ['notification_key', 'contact_id', 'company_id', 'deal_id', 'task_id']))->toBe([]);
})->with('bulk assignments');

test('a bulk assignment that changes one owner gives the one record message', function (string $kind, string $list, string $action) {
    $his = [($this->make)($kind, $this->bob, 'Already one'), ($this->make)($kind, $this->bob, 'Already two')];
    $third = ($this->make)($kind, $this->olga, 'Third');

    Livewire::test($list)->callTableBulkAction($action, [...$his, $third], ['owner_id' => $this->bob->id])->assertHasNoTableBulkActionErrors();

    expect(($this->bell)($this->bob))->toHaveCount(1)
        ->and(($this->bell)($this->bob)[0]['title'])->toBe(ucfirst($kind).' assigned to you')
        ->and(($this->bell)($this->bob)[0]['body'])->toBe('Olga Owner assigned "Third" to you in Acme.')
        ->and(($this->bell)($this->bob)[0]['notification_key'])->toBe("assigned:{$kind}:{$third->id}");
})->with('bulk assignments');

test('a deal deleted during the bulk assignment is not counted', function () {
    $deals = collect(['One', 'Two', 'Three'])->map(fn (string $name): Deal => ($this->make)('deal', $this->olga, $name));
    $updated = [];
    Deal::updated(function (Deal $deal) use (&$updated): void {
        $updated[] = $deal->id;

        if (count($updated) === 2) {
            DB::table('deals')->where('id', $updated[0])->delete();
        }
    });

    Livewire::test(ListDeals::class)->callTableBulkAction('assignOwner', $deals->all(), ['owner_id' => $this->bob->id]);

    expect(($this->titles)($this->bob))->toBe(['2 deals assigned to you']);
});

test('a group only counts the records the recipient still owns', function () {
    $given = ($this->make)('contact', $this->olga, 'Given');
    $taken = ($this->make)('contact', $this->olga, 'Taken back');

    ($this->inPanel)(fn () => app(AssignmentNotices::class)->grouped(function () use ($given, $taken): void {
        $given->update(['owner_id' => $this->bob->id]);
        $taken->update(['owner_id' => $this->bob->id]);
        $taken->update(['owner_id' => $this->olga->id]);
    }));

    expect(($this->titles)($this->bob))->toBe(['Contact assigned to you'])
        ->and(($this->bell)($this->bob)[0]['contact_id'])->toBe($given->id);
});

test('a group is split by recipient and by kind of record, and a nested group joins it', function () {
    $contacts = [($this->make)('contact', null, 'One'), ($this->make)('contact', null, 'Two'), ($this->make)('contact', null, 'Three')];
    $companies = [($this->make)('company', null, 'Four'), ($this->make)('company', null, 'Five')];
    $sentInsideTheOuterGroup = null;

    ($this->inPanel)(function () use ($contacts, $companies, &$sentInsideTheOuterGroup): void {
        $notices = app(AssignmentNotices::class);

        $notices->grouped(function () use ($notices, $contacts, $companies, &$sentInsideTheOuterGroup): void {
            $contacts[0]->update(['owner_id' => $this->bob->id]);
            $notices->grouped(fn () => $contacts[1]->update(['owner_id' => $this->bob->id]));
            $sentInsideTheOuterGroup = DB::table('notifications')->count();
            $contacts[2]->update(['owner_id' => $this->vera->id]);
            $companies[0]->update(['owner_id' => $this->bob->id]);
            $companies[1]->update(['owner_id' => $this->bob->id]);
        });
    });

    expect($sentInsideTheOuterGroup)->toBe(0)
        ->and(($this->titles)($this->bob))->toBe(['2 companies assigned to you', '2 contacts assigned to you'])
        ->and(($this->titles)($this->vera))->toBe(['Contact assigned to you']);
});

describe('the automatic task of a stage', function () {
    beforeEach(function () {
        $this->stage = pipelineStageNamed($this->acme->id, 'Proposal Sent');
        $this->stage->update(['task_title' => 'Send the quote', 'task_type' => TaskType::Email, 'task_due_in_days' => 2]);
        $this->engine = ($this->make)('deal', $this->bob, 'Engine');

        $this->move = fn (Deal $deal) => Livewire::test(DealPipeline::class)->call('moveCard', (string) $deal->id, (string) $this->stage->id);
    });

    test('tells the owner when someone else moved the deal', function () {
        ($this->move)($this->engine);

        $task = Task::forOrganization($this->acme->id)->sole();

        expect(($this->bell)($this->bob))->toHaveCount(1)
            ->and(($this->bell)($this->bob)[0]['title'])->toBe('New task for you')
            ->and(($this->bell)($this->bob)[0]['body'])->toBe('The task "Send the quote" was created automatically for you in Acme.')
            ->and(($this->bell)($this->bob)[0]['task_id'])->toBe($task->id)
            ->and(($this->bell)($this->bob)[0]['notification_key'])->toBe("assigned:task:{$task->id}")
            ->and(($this->bell)($this->bob)[0]['actions'][0]['label'])->toBe('Open task')
            ->and(($this->bell)($this->olga))->toBe([]);
    });

    test('says nothing to who moved their own deal', function () {
        $this->actingAs($this->bob);

        ($this->move)($this->engine);

        expect(Task::forOrganization($this->acme->id)->count())->toBe(1)
            ->and(DB::table('notifications')->count())->toBe(0);
    });

    test('comes on top of the deal message when the deal is created for someone else', function () {
        $contact = ($this->make)('contact', $this->olga, 'Buyer');

        Livewire::test(CreateDeal::class)
            ->fillForm(['title' => 'Big one', 'contact_id' => $contact->id, 'value' => 10, 'owner_id' => $this->bob->id, 'pipeline_stage_id' => $this->stage->id])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(($this->titles)($this->bob))->toBe(['Deal assigned to you', 'New task for you']);
    });

    test('keeps one message each inside a group', function () {
        $other = ($this->make)('deal', $this->bob, 'Other');

        ($this->inPanel)(fn () => app(AssignmentNotices::class)->grouped(function () use ($other): void {
            $this->engine->update(['pipeline_stage_id' => $this->stage->id]);
            $other->update(['pipeline_stage_id' => $this->stage->id]);
        }));

        expect(($this->titles)($this->bob))->toBe(['New task for you', 'New task for you']);
    });

    test('later given to someone else is an ordinary assignment', function () {
        ($this->move)($this->engine);
        $task = Task::forOrganization($this->acme->id)->sole();

        Livewire::test(EditTask::class, ['record' => $task->getRouteKey()])
            ->fillForm(['owner_id' => $this->vera->id])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(($this->titles)($this->vera))->toBe(['Task assigned to you']);
    });
});

test('an unread message is not repeated', function () {
    $contact = ($this->make)('contact', $this->olga, 'Jane Doe');
    $flip = fn () => ($this->inPanel)(function () use ($contact): void {
        $contact->update(['owner_id' => $this->olga->id]);
        $contact->update(['owner_id' => $this->bob->id]);
    });
    $flip();

    $flip();

    expect(($this->bell)($this->bob))->toHaveCount(1);

    $this->bob->unreadNotifications()->update(['read_at' => now()]);
    $flip();

    expect(($this->bell)($this->bob))->toHaveCount(2);
});

test('the unread message of one record does not hide another', function () {
    $first = ($this->make)('contact', $this->olga, 'First');
    $second = ($this->make)('contact', $this->olga, 'Second');

    ($this->inPanel)(fn () => $first->update(['owner_id' => $this->bob->id]));
    ($this->inPanel)(fn () => $second->update(['owner_id' => $this->bob->id]));

    expect(($this->bell)($this->bob))->toHaveCount(2);
});

test('a merge that gives the survivor Bob as owner sends nothing and still records the owner change', function (string $kind, string $list) {
    $survivor = ($this->make)($kind, $this->olga, 'Kept');
    $loser = ($this->make)($kind, $this->bob, 'Dropped');

    Livewire::test($list)
        ->callTableBulkAction('merge', [$survivor, $loser], ['survivor' => (string) $survivor->id, 'values' => ['owner_id' => (string) $loser->id]])
        ->assertHasNoTableBulkActionErrors();

    expect($survivor->fresh()->owner_id)->toBe($this->bob->id)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(DB::table('owner_changes')->where("{$kind}_id", $survivor->id)->where('to_user_id', $this->bob->id)->count())->toBe(1);
})->with([
    'contacts' => ['contact', ListContacts::class],
    'companies' => ['company', ListCompanies::class],
]);

test('an import run by Olga gives Bob no notification', function (string $kind, string $job, string $header, string $line) {
    Storage::fake('local');
    Storage::disk('local')->put('imports/owners.csv', "{$header}\n{$line}\n");

    $job::dispatchSync('imports/owners.csv', $this->acme->id, $this->olga->id, ImportMode::CreateAndUpdate);

    $table = ['contact' => 'contacts', 'company' => 'companies', 'deal' => 'deals'][$kind];

    expect(DB::table($table)->where('owner_id', $this->bob->id)->count())->toBe(1)
        ->and(($this->bell)($this->bob))->toBe([]);
})->with([
    'contact' => ['contact', ProcessContactImportJob::class, 'name,email,owner', 'New Person,new@example.test,bob@example.com'],
    'company' => ['company', ProcessCompanyImportJob::class, 'name,owner', 'New Company,bob@example.com'],
    'deal' => ['deal', ProcessDealImportJob::class, 'id,title,owner', ',New deal,bob@example.com'],
]);

test('a record saved outside a Livewire component gives no notification', function (string $kind) {
    $record = ($this->make)($kind, $this->olga, 'Outside');
    Livewire::test(ListContacts::class);

    $record->update(['owner_id' => $this->bob->id]);
    ($this->make)($kind, $this->bob, 'Created outside');

    expect(DB::table('notifications')->count())->toBe(0);
})->with(['contact', 'company', 'deal', 'task']);

test('a write with no signed in user gives no notification', function () {
    $contact = ($this->make)('contact', $this->olga, 'Anon');

    ($this->inPanel)(function () use ($contact): void {
        Auth::logout();
        $contact->update(['owner_id' => $this->bob->id]);
    });

    expect($contact->fresh()->owner_id)->toBe($this->bob->id)
        ->and(DB::table('notifications')->count())->toBe(0);
});

test('an assignment that is rolled back gives no notification', function (bool $grouped) {
    $contact = ($this->make)('contact', $this->olga, 'Rolled back');
    $save = fn () => $contact->update(['owner_id' => $this->bob->id]);

    expect(fn () => ($this->inPanel)(fn () => DB::transaction(function () use ($save, $grouped): void {
        $grouped ? app(AssignmentNotices::class)->grouped($save) : $save();

        throw new RuntimeException('rolled back');
    })))->toThrow(RuntimeException::class, 'rolled back');

    expect($contact->fresh()->owner_id)->toBe($this->olga->id)
        ->and(DB::table('notifications')->count())->toBe(0);
})->with(['one by one' => false, 'grouped' => true]);

test('the message is written after the commit of the save', function () {
    $contact = ($this->make)('contact', $this->olga, 'Committed');
    $base = DB::transactionLevel();
    $levels = [];
    Event::listen(NotificationSending::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    ($this->inPanel)(fn () => DB::transaction(function () use ($contact): void {
        $contact->update(['owner_id' => $this->bob->id]);
        expect(DB::table('notifications')->count())->toBe(0);
    }));

    expect($levels)->toBe([$base])
        ->and(($this->bell)($this->bob))->toHaveCount(1);
});

test('a notification that fails does not break the save', function () {
    Exceptions::fake();
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('bell down'));
    $contact = ($this->make)('contact', $this->olga, 'Jane Doe');

    Livewire::test(EditContact::class, ['record' => $contact->getRouteKey()])
        ->fillForm(['owner_id' => $this->bob->id])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Saved');

    expect($contact->fresh()->owner_id)->toBe($this->bob->id)
        ->and(($this->bell)($this->bob))->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'bell down');
});

test('one message that fails does not stop the others', function () {
    Exceptions::fake();
    Event::listen(NotificationSending::class, function (NotificationSending $event): void {
        if ($event->notifiable->is($this->bob)) {
            throw new RuntimeException('bell down');
        }
    });
    $his = ($this->make)('contact', $this->olga, 'His');
    $hers = ($this->make)('contact', $this->olga, 'Hers');

    ($this->inPanel)(fn () => app(AssignmentNotices::class)->grouped(function () use ($his, $hers): void {
        $his->update(['owner_id' => $this->bob->id]);
        $hers->update(['owner_id' => $this->vera->id]);
    }));

    expect(($this->titles)($this->vera))->toBe(['Contact assigned to you']);
    Exceptions::assertReportedCount(1);
});

test('the service is not kept from one job to the next', function () {
    $first = app(AssignmentNotices::class);

    expect(app(AssignmentNotices::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(AssignmentNotices::class))->not->toBe($first);
});
