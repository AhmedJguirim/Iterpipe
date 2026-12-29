<?php

namespace App\Services\Owners;

use App\Enums\TaskStatus;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Notifications\DatabaseNotification;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;

/**
 * Tells a member, in the panel bell only, that someone else assigned them a contact, company, deal or task. The only
 * writer of these messages. Bound as scoped, so no queue worker keeps a group or a silence from one job to the next.
 *
 * A message is written after the commit, from what the database holds at that moment, and never to the person who made
 * the assignment. Nothing is sent outside a Livewire component: jobs, commands, seeders and factories are silent.
 */
class AssignmentNotices
{
    private const RESOURCES = [
        Contact::class => ContactResource::class,
        Company::class => CompanyResource::class,
        Deal::class => DealResource::class,
        Task::class => TaskResource::class,
    ];

    private bool $isSilent = false;

    /**
     * @var list<array{class: class-string<Contact|Company|Deal|Task>, id: int, organization_id: int, recipient_id: int, actor: string, automatic: bool}>|null
     */
    private ?array $group = null;

    /**
     * Records that the record's owner just got it. Called by AssignmentObserver only.
     */
    public function assigned(Contact|Company|Deal|Task $record): void
    {
        $actor = Auth::user();

        if ($this->isSilent || ! Livewire::current() instanceof Component || $actor === null || $record->owner_id === null) {
            return;
        }

        if ((int) $record->owner_id === (int) $actor->getKey()) {
            return;
        }

        $assignment = [
            'class' => $record::class,
            'id' => (int) $record->getKey(),
            'organization_id' => (int) $record->organization_id,
            'recipient_id' => (int) $record->owner_id,
            'actor' => (string) $actor->name,
            'automatic' => $record instanceof Task && $record->wasRecentlyCreated && $record->created_by_stage_id !== null,
        ];

        if ($this->group !== null) {
            $this->group[] = $assignment;

            return;
        }

        $this->sendAfterCommit([$assignment]);
    }

    /**
     * Runs the callback and sends, for the records it assigned, one message per organization, recipient and kind of
     * record, also when it throws part of the way. Automatic tasks keep one message each. A nested call only runs its
     * callback.
     */
    public function grouped(callable $callback): mixed
    {
        if ($this->group !== null) {
            return $callback();
        }

        $this->group = [];

        try {
            return $callback();
        } finally {
            $assignments = $this->group;
            $this->group = null;
            $this->sendAfterCommit($assignments);
        }
    }

    /**
     * Runs the callback without telling anyone about the owners it saves, then restores the previous state.
     */
    public function withoutSending(callable $callback): mixed
    {
        $previous = $this->isSilent;
        $this->isSilent = true;

        try {
            return $callback();
        } finally {
            $this->isSilent = $previous;
        }
    }

    /**
     * A rolled back write sends nothing. A message that fails is reported and never breaks the save.
     *
     * @param  list<array{class: class-string<Contact|Company|Deal|Task>, id: int, organization_id: int, recipient_id: int, actor: string, automatic: bool}>  $assignments
     */
    private function sendAfterCommit(array $assignments): void
    {
        if ($assignments === []) {
            return;
        }

        DB::afterCommit(function () use ($assignments): void {
            $messages = collect($assignments)->groupBy(fn (array $assignment): string => implode('|', [
                $assignment['organization_id'],
                $assignment['recipient_id'],
                $assignment['class'],
                $assignment['automatic'] ? $assignment['id'] : '',
            ]));

            foreach ($messages as $message) {
                rescue(fn () => $this->send($message->first(), $message->pluck('id')->unique()->values()->all()));
            }
        });
    }

    /**
     * Writes one message, now and not queued. The recipient and the records are read again: a former member, and a
     * record that is gone, was given to someone else or is a task already done, are left out.
     *
     * @param  array{class: class-string<Contact|Company|Deal|Task>, id: int, organization_id: int, recipient_id: int, actor: string, automatic: bool}  $assignment
     * @param  list<int>  $ids
     */
    private function send(array $assignment, array $ids): void
    {
        $recipient = User::query()->find($assignment['recipient_id']);
        $organization = Organization::query()->find($assignment['organization_id']);

        if ($recipient === null || $organization === null || ! $recipient->isMemberOf($organization->getKey())) {
            return;
        }

        $records = $this->records($assignment, $ids);

        if ($records->isEmpty()) {
            return;
        }

        $noun = Str::lower(class_basename($assignment['class']));
        $extra = ['organization_id' => $organization->getKey()];

        if ($records->count() === 1) {
            $record = $records->first();
            $extra['notification_key'] = "assigned:{$noun}:{$record->getKey()}";
            $extra["{$noun}_id"] = (int) $record->getKey();

            if ($recipient->unreadNotifications()->where('data->notification_key', $extra['notification_key'])->exists()) {
                return;
            }

            $notification = $this->oneRecord($assignment, $record, $recipient, $organization);
        } else {
            $notification = $this->severalRecords($assignment, $records->count(), $organization);
        }

        $recipient->notifyNow(new DatabaseNotification([...$notification->getDatabaseMessage(), ...$extra]));
    }

    /**
     * @param  array{class: class-string<Contact|Company|Deal|Task>, id: int, organization_id: int, recipient_id: int, actor: string, automatic: bool}  $assignment
     * @param  list<int>  $ids
     * @return Collection<int, Contact|Company|Deal|Task>
     */
    private function records(array $assignment, array $ids): Collection
    {
        $query = $assignment['class']::forOrganization($assignment['organization_id'])
            ->whereKey($ids)
            ->where('owner_id', $assignment['recipient_id']);

        if ($assignment['class'] === Task::class) {
            $query->where('status', TaskStatus::Pending);
        }

        return $query->get();
    }

    /**
     * The button of a company or a task leads to the list when the recipient may not edit it, as these have no view page.
     *
     * @param  array{class: class-string<Contact|Company|Deal|Task>, id: int, organization_id: int, recipient_id: int, actor: string, automatic: bool}  $assignment
     */
    private function oneRecord(array $assignment, Contact|Company|Deal|Task $record, User $recipient, Organization $organization): Notification
    {
        $noun = Str::lower(class_basename($record));
        $name = $record instanceof Deal || $record instanceof Task ? $record->title : $record->name;
        $hasViewPage = $record instanceof Contact || $record instanceof Deal;

        $button = ! $hasViewPage && Gate::forUser($recipient)->denies('update', $record)
            ? $this->listButton($assignment['class'], $organization)
            : Action::make('open')
                ->label("Open {$noun}")
                ->url(self::RESOURCES[$assignment['class']]::getUrl($hasViewPage ? 'view' : 'edit', ['record' => $record], panel: 'admin', tenant: $organization));

        return $assignment['automatic']
            ? $this->message('New task for you', "The task \"{$name}\" was created automatically for you in {$organization->name}.", $button)
            : $this->message(ucfirst($noun).' assigned to you', "{$assignment['actor']} assigned \"{$name}\" to you in {$organization->name}.", $button);
    }

    /**
     * @param  array{class: class-string<Contact|Company|Deal|Task>, id: int, organization_id: int, recipient_id: int, actor: string, automatic: bool}  $assignment
     */
    private function severalRecords(array $assignment, int $count, Organization $organization): Notification
    {
        $plural = Str::plural(Str::lower(class_basename($assignment['class'])));

        return $this->message(
            "{$count} {$plural} assigned to you",
            "{$assignment['actor']} assigned {$count} {$plural} to you in {$organization->name}.",
            $this->listButton($assignment['class'], $organization),
        );
    }

    /**
     * @param  class-string<Contact|Company|Deal|Task>  $class
     */
    private function listButton(string $class, Organization $organization): Action
    {
        return Action::make('seeMine')
            ->label('See my '.Str::plural(Str::lower(class_basename($class))))
            ->url(self::RESOURCES[$class]::getUrl('index', ['tab' => 'mine'], panel: 'admin', tenant: $organization));
    }

    private function message(string $title, string $body, Action $button): Notification
    {
        return Notification::make()
            ->info()
            ->icon(Heroicon::OutlinedUserCircle)
            ->title(NotificationText::plain($title))
            ->body(NotificationText::plain($body))
            ->actions([$button]);
    }
}
