<?php

namespace App\Filament\Resources\CatalogItems\Actions;

use App\Filament\Resources\CatalogItems\Schemas\CatalogItemForm;
use App\Models\CatalogItem;
use App\Support\NotificationText;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Soft delete and restore actions of catalog items.
 *
 * Deleting an item only hides it from new lines: lines that already use it keep their own copy until it is restored.
 * Names are unique among the live items of an organization (a unique index): a restore whose name is taken, checked here
 * or refused by the database, keeps the item deleted.
 */
class CatalogItemDeletionActions
{
    private const KEPT_BY_LINES = 'The item is no longer offered on new invoice and quote lines. Lines that already use it keep their own copy of the description, price and tax rate.';

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->requiresConfirmation()
            ->modalHeading(fn (CatalogItem $record): string => "Delete the \"{$record->name}\" item?")
            ->modalDescription(self::KEPT_BY_LINES)
            ->modalSubmitActionLabel('Yes, delete the item')
            ->successNotificationTitle('Item deleted.');
    }

    public static function deleteBulk(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->authorizeIndividualRecords()
            ->requiresConfirmation()
            ->modalHeading('Delete the selected items?')
            ->modalDescription(self::KEPT_BY_LINES)
            ->modalSubmitActionLabel('Yes, delete the items')
            ->successNotificationTitle('Items deleted.');
    }

    public static function restore(): RestoreAction
    {
        return RestoreAction::make()
            ->modalDescription('The item is offered again on new invoice and quote lines.')
            ->before(function (RestoreAction $action, CatalogItem $record): void {
                if (! self::nameIsTaken($record)) {
                    return;
                }

                Notification::make()->danger()->title(NotificationText::plain(self::nameTakenMessage($record)))->send();

                $action->halt();
            })
            ->using(function (RestoreAction $action, CatalogItem $record): bool {
                try {
                    return DB::transaction(fn (): bool => (bool) $record->restore());
                } catch (UniqueConstraintViolationException) {
                    Notification::make()->danger()->title(NotificationText::plain(self::nameTakenMessage($record)))->send();

                    $action->halt();

                    return false;
                }
            });
    }

    public static function restoreBulk(): RestoreBulkAction
    {
        return RestoreBulkAction::make()
            ->authorizeIndividualRecords()
            ->modalDescription('The items are offered again on new invoice and quote lines.')
            ->using(function (RestoreBulkAction $action, Collection $records): void {
                $records->each(function (CatalogItem $record) use ($action): void {
                    if (self::nameIsTaken($record)) {
                        self::reportNameTaken($action, $record);

                        return;
                    }

                    try {
                        DB::transaction(fn (): bool => (bool) $record->restore()) || $action->reportBulkProcessingFailure();
                    } catch (UniqueConstraintViolationException) {
                        self::reportNameTaken($action, $record);
                    }
                });
            });
    }

    private static function reportNameTaken(RestoreBulkAction $action, CatalogItem $record): void
    {
        $action->reportBulkProcessingFailure('name_taken', message: fn (int $failureCount): string => $failureCount === 1
            ? self::nameTakenMessage($record)
            : "{$failureCount} items were kept deleted because an active item with the same name already exists. Rename one of them first.");
    }

    private static function nameIsTaken(CatalogItem $record): bool
    {
        return CatalogItemForm::nameIsTaken($record->organization_id, $record->name, $record->getKey());
    }

    private static function nameTakenMessage(CatalogItem $record): string
    {
        return "An item named \"{$record->name}\" already exists. Rename one of them first.";
    }
}
