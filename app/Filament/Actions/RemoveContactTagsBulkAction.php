<?php

namespace App\Filament\Actions;

use App\Filament\Support\RecordKeyField;
use App\Jobs\ResyncContactSegments;
use App\Models\Contact;
use App\Models\Tag;
use App\Support\NotificationText;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The bulk "Remove Tags" of the contacts list. It refuses the whole run above `MAX_CONTACTS` selected contacts, counted
 * before any contact is loaded. Contacts the user cannot update (merged, erased) and deleted contacts keep their tags.
 * `detach()` fires no model event, so the segment resync of the contacts that lost a tag is queued here by hand.
 */
final class RemoveContactTagsBulkAction
{
    public const int MAX_CONTACTS = 200;

    public static function make(): BulkAction
    {
        return BulkAction::make('removeTags')
            ->authorize('updateAny')
            ->authorizeIndividualRecords('update')
            ->label('Remove Tags')
            ->icon(Heroicon::OutlinedMinusCircle)
            ->modalHeading('Remove tags from contacts')
            ->modalDescription('The chosen tags are removed from every selected contact that has them. Segments that use these tags are updated. To undo this, you have to add the tags again.')
            ->modalSubmitActionLabel('Remove tags')
            ->schema([
                RecordKeyField::multiSelect('tags')
                    ->label('Tags')
                    ->options(fn (): array => Tag::query()
                        ->where('organization_id', CurrentOrganization::find()?->id)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->required()
                    ->validationMessages([
                        'required' => 'Choose at least one tag.',
                        '*.in' => 'One of the chosen tags is no longer available. Choose again.',
                    ]),
            ])
            ->action(function (BulkAction $action, array $data): void {
                $selectedCount = $action->getSelectedRecordsQuery()->count();

                if ($selectedCount > self::MAX_CONTACTS) {
                    self::warn('Too many contacts selected', 'Select at most '.self::MAX_CONTACTS." contacts at a time. You selected {$selectedCount}. Nothing was changed.");

                    return;
                }

                $contacts = $action->getIndividuallyAuthorizedSelectedRecords()
                    ->reject(fn (Contact $contact): bool => $contact->trashed())
                    ->sortBy('id');

                $totalCount = $action->getTotalSelectedRecordsCount();

                $changedIds = DB::transaction(fn (): array => $contacts
                    ->filter(fn (Contact $contact): bool => $contact->tags()->detach($data['tags']) > 0)
                    ->pluck('id')->all());

                ResyncContactSegments::dispatchForContacts(CurrentOrganization::find()?->id, $changedIds);

                self::report(count($changedIds), $totalCount);
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function report(int $changedCount, int $totalCount): void
    {
        if ($changedCount === 0) {
            self::warn('No contact was changed', $totalCount === 0
                ? 'The selected contacts are no longer in this list.'
                : "The selected contacts don't have these tags, or they are deleted, merged or erased.");

            return;
        }

        $notification = Notification::make()
            ->title(NotificationText::plain("Removed tags from {$changedCount} ".Str::plural('contact', $changedCount)))
            ->success();

        $unchangedCount = $totalCount - $changedCount;

        if ($unchangedCount > 0) {
            $notification->body(NotificationText::plain($unchangedCount === 1
                ? "1 contact was left unchanged: it didn't have these tags, or it is deleted, merged or erased."
                : "{$unchangedCount} contacts were left unchanged: they didn't have these tags, or they are deleted, merged or erased."));
        }

        $notification->send();
    }

    private static function warn(string $title, string $body): void
    {
        Notification::make()
            ->title(NotificationText::plain($title))
            ->body(NotificationText::plain($body))
            ->warning()
            ->send();
    }
}
