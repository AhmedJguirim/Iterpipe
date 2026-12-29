<?php

namespace App\Filament\Actions;

use App\Models\Activity;
use App\Services\Activities\ActivityChanges;
use App\Support\NotificationText;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * The Edit and Delete windows of a logged activity, shared by the activity feeds and the activities list. The action
 * passed in decides which record it holds and who may run it; the only writer is ActivityChanges.
 */
final class ChangeActivityActions
{
    /**
     * @param  (Closure(Component): void)|null  $after  Runs after a successful save, with the page or widget.
     */
    public static function configureEdit(Action $action, ?Closure $after = null): Action
    {
        return $action
            ->modalHeading('Edit activity')
            ->modalDescription(fn (?Activity $record): ?string => $record === null ? null : self::linksOf($record))
            ->modalSubmitActionLabel('Save changes')
            ->extraModalWindowAttributes(['class' => 'log-activity-window'])
            ->fillForm(fn (?Activity $record): array => $record === null ? [] : [
                ...$record->only(ActivityChanges::EDITABLE),
                'opened_version' => ActivityChanges::version($record),
            ])
            ->schema([Hidden::make('opened_version'), ...LogActivityAction::fields(null, false, offersEmail: false)])
            ->action(function (array $data, ?Activity $record, Component $livewire) use ($after): void {
                $openedVersion = is_string($data['opened_version'] ?? null) ? $data['opened_version'] : '';

                if ($record === null || ! app(ActivityChanges::class)->update($record, $data, Auth::user(), $openedVersion)) {
                    self::refuse('It was changed or deleted after you opened this window, or your access changed. Reload the page to see the current version.');

                    return;
                }

                Notification::make()->title('Activity updated')->success()->send();

                if ($after !== null) {
                    $after($livewire);
                }
            });
    }

    /**
     * @param  (Closure(Component): void)|null  $after  Runs after a successful delete, with the page or widget.
     */
    public static function configureDelete(Action $action, ?Closure $after = null): Action
    {
        return $action
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedTrash)
            ->modalHeading('Delete activity')
            ->modalDescription('It disappears from every page and report that shows it. This cannot be undone.')
            ->modalSubmitActionLabel('Yes, delete activity')
            ->action(function (?Activity $record, Component $livewire) use ($after): void {
                if ($record === null || ! app(ActivityChanges::class)->delete($record, Auth::user())) {
                    self::refuse();

                    return;
                }

                Notification::make()->title('Activity deleted')->success()->send();

                if ($after !== null) {
                    $after($livewire);
                }
            });
    }

    private static function linksOf(Activity $activity): string
    {
        $contact = $activity->linkedContact;

        return implode(' · ', array_filter([
            $contact === null ? null : "Contact: {$contact->name}".($contact->trashed() ? ' (deleted)' : ''),
            $activity->deal === null ? null : "Deal: {$activity->deal->title}",
            $activity->company === null ? null : "Company: {$activity->company->name}",
        ]));
    }

    private static function refuse(?string $body = null): void
    {
        $notification = Notification::make()->title('This activity can no longer be changed')->warning();

        if ($body !== null) {
            $notification->body(NotificationText::plain($body));
        }

        $notification->send();
    }
}
