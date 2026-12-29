<?php

namespace App\Filament\Actions;

use App\Filament\Support\CustomFields\CustomFieldValuesSection;
use App\Filament\Support\RecordKeyField;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Support\NotificationText;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The bulk "Set custom field" of the contacts and companies lists: one value of one field, written to the selected
 * records. It fills the records without a value; other values are replaced only when the user asks for it. It never
 * empties a field, and fields with a unique value are not offered. It refuses the whole run above `MAX_RECORDS` selected
 * records, counted before any of them is loaded. Deleted, merged and erased records are not written.
 *
 * The write locks the field definition first and then the records in id order, and reads all of them again: the new
 * values are built on the locked rows, so a value saved meanwhile in another field stays. The records are saved one by
 * one, so the model events queue the segment resync of the changed contacts.
 */
final class SetCustomFieldValueBulkAction
{
    public const int MAX_RECORDS = 200;

    public static function forContacts(): BulkAction
    {
        return self::make(Contact::class, CustomField::class, 'contact', 'deleted, merged or erased');
    }

    public static function forCompanies(): BulkAction
    {
        return self::make(Company::class, CompanyCustomField::class, 'company', 'deleted or merged');
    }

    /**
     * @param  class-string<Contact|Company>  $recordModel
     * @param  class-string<CustomField|CompanyCustomField>  $fieldModel
     * @param  string  $skippedStates  why a selected record can be left unchanged, as the message says it
     */
    private static function make(string $recordModel, string $fieldModel, string $noun, string $skippedStates): BulkAction
    {
        $nouns = Str::plural($noun);

        return BulkAction::make('setCustomField')
            ->authorize('updateAny')
            ->authorizeIndividualRecords('update')
            ->label('Set custom field')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalHeading("Set a custom field on {$nouns}")
            ->modalDescription("The value is written to the selected {$nouns}. Their other fields stay as they are. There is no undo.")
            ->modalSubmitActionLabel('Set value')
            ->schema([
                RecordKeyField::select('custom_field_id')
                    ->label('Field')
                    ->options(fn (): array => self::settableFields($fieldModel)->orderBy('order')->orderBy('id')->pluck('name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set) use ($fieldModel): void {
                        $field = self::chosenField($fieldModel, $get('custom_field_id'));

                        $set('values', $field === null ? [] : [$field->key => $field->type === 'multiselect' ? [] : null]);
                        $set('replace_existing', false);
                    })
                    ->required()
                    ->helperText("Fields with a unique value are not listed: several {$nouns} can't share one value.")
                    ->validationMessages([
                        'required' => 'Choose a field.',
                        'in' => 'This field is no longer available. Choose again.',
                    ]),
                Group::make()
                    ->statePath('values')
                    ->schema(function (Get $get) use ($fieldModel, $recordModel): array {
                        $field = self::chosenField($fieldModel, $get('custom_field_id'));

                        return $field === null ? [] : [CustomFieldValuesSection::component($field, $recordModel, mustBeFilled: true)];
                    }),
                Toggle::make('replace_existing')
                    ->label('Replace existing values')
                    ->default(false)
                    ->helperText(function (Get $get) use ($fieldModel, $nouns): string {
                        $text = "Off: only {$nouns} without a value are filled. On: {$nouns} with another value lose it.";

                        return self::chosenField($fieldModel, $get('custom_field_id'))?->type === 'multiselect'
                            ? "{$text} Your choices replace the whole list, they are not added to it."
                            : $text;
                    }),
            ])
            ->action(function (BulkAction $action, array $data) use ($recordModel, $fieldModel, $noun, $nouns, $skippedStates): void {
                $selectedCount = $action->getSelectedRecordsQuery()->count();

                if ($selectedCount > self::MAX_RECORDS) {
                    self::warn("Too many {$nouns} selected", 'Select at most '.self::MAX_RECORDS." {$nouns} at a time. You selected {$selectedCount}. Nothing was changed.");

                    return;
                }

                $recordIds = $action->getIndividuallyAuthorizedSelectedRecords()->pluck('id')->all();

                $result = self::write($recordModel, $fieldModel, $recordIds, (int) $data['custom_field_id'], $data['values'] ?? [], (bool) $data['replace_existing']);

                if ($result === null) {
                    self::warn("No {$noun} was changed", 'This field was changed or deleted in the meantime. Nothing was changed.');

                    return;
                }

                self::report($result, $action->getTotalSelectedRecordsCount(), $noun, $skippedStates);
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * The fields of the current organization that one value can be set on: live ones that are not unique.
     *
     * @param  class-string<CustomField|CompanyCustomField>  $fieldModel
     * @return Builder<CustomField|CompanyCustomField>
     */
    private static function settableFields(string $fieldModel): Builder
    {
        return $fieldModel::query()->where('unique', false);
    }

    /** @param  class-string<CustomField|CompanyCustomField>  $fieldModel */
    private static function chosenField(string $fieldModel, mixed $fieldId): CustomField|CompanyCustomField|null
    {
        $id = RecordKeyStateCast::toKey($fieldId);

        return $id === null ? null : self::settableFields($fieldModel)->whereKey($id)->first();
    }

    /**
     * @param  class-string<Contact|Company>  $recordModel
     * @param  class-string<CustomField|CompanyCustomField>  $fieldModel
     * @param  array<int, int>  $recordIds
     * @param  array<string, mixed>  $values
     * @return array{field: string, filled: int, replaced: int, same: int, kept: int}|null Null when the field or the chosen value is no longer available.
     */
    private static function write(string $recordModel, string $fieldModel, array $recordIds, int $fieldId, array $values, bool $replaceExisting): ?array
    {
        return DB::transaction(function () use ($recordModel, $fieldModel, $recordIds, $fieldId, $values, $replaceExisting): ?array {
            $field = self::settableFields($fieldModel)->whereKey($fieldId)->sharedLock()->first();
            $value = $field === null ? null : ($values[$field->key] ?? null);

            if ($field === null || blank($value) || ! self::optionsStillExist($field, $value)) {
                return null;
            }

            $result = ['field' => $field->name, 'filled' => 0, 'replaced' => 0, 'same' => 0, 'kept' => 0];

            $records = $recordModel::query()
                ->whereKey($recordIds)
                ->whereNull('merged_into_id')
                ->when($recordModel === Contact::class, fn (Builder $query): Builder => $query->whereNull('erased_at'))
                ->orderBy('id')
                ->lockForNoKeyUpdate()
                ->get();

            foreach ($records as $record) {
                $stored = $record->customFieldValue($field->key);

                $outcome = match (true) {
                    blank($stored) => 'filled',
                    self::isSameValue($field, $stored, $value) => 'same',
                    $replaceExisting => 'replaced',
                    default => 'kept',
                };

                $result[$outcome]++;

                if ($outcome === 'filled' || $outcome === 'replaced') {
                    $record->custom_field_values = array_replace($record->custom_field_values ?? [], [$field->key => $value]);
                    $record->save();
                }
            }

            return $result;
        }, attempts: 3);
    }

    private static function optionsStillExist(CustomField|CompanyCustomField $field, mixed $value): bool
    {
        if (! in_array($field->type, ['select', 'multiselect'], true)) {
            return true;
        }

        return array_diff((array) $value, array_map('strval', array_keys($field->optionLabels()))) === [];
    }

    /**
     * Numbers and amounts are compared as numbers, lists without regard to order, the rest as text.
     */
    private static function isSameValue(CustomField|CompanyCustomField $field, mixed $stored, mixed $value): bool
    {
        if (is_array($stored) && is_array($value)) {
            return array_diff($stored, $value) === [] && array_diff($value, $stored) === [];
        }

        if (is_array($stored) || is_array($value) || is_bool($stored) || is_bool($value)) {
            return $stored === $value;
        }

        if (in_array($field->type, ['number', 'money'], true) && is_numeric($stored) && is_numeric($value)) {
            return (float) $stored === (float) $value;
        }

        return (string) $stored === (string) $value;
    }

    /**
     * @param  array{field: string, filled: int, replaced: int, same: int, kept: int}  $result
     */
    private static function report(array $result, int $totalCount, string $noun, string $skippedStates): void
    {
        $counted = fn (int $count): string => "{$count} ".Str::plural($noun, $count);
        $changedCount = $result['filled'] + $result['replaced'];
        $skippedCount = $totalCount - $changedCount - $result['same'] - $result['kept'];
        $sentences = [];

        if ($result['replaced'] > 0) {
            $sentences[] = $counted($result['replaced']).' had another value, which was replaced.';
        }

        if ($result['same'] > 0) {
            $sentences[] = $counted($result['same']).' already had this value.';
        }

        if ($result['kept'] > 0) {
            $sentences[] = $counted($result['kept']).' kept another value.';
        }

        if ($skippedCount > 0) {
            $sentences[] = $counted($skippedCount).($skippedCount === 1 ? ' was left unchanged: it is ' : ' were left unchanged: they are ').$skippedStates.'.';
        }

        if ($changedCount === 0) {
            self::warn("No {$noun} was changed", $totalCount === 0
                ? 'The selected '.Str::plural($noun).' are no longer in this list.'
                : implode(' ', $sentences));

            return;
        }

        $notification = Notification::make()
            ->title(NotificationText::plain("Set {$result['field']} on {$counted($changedCount)}"))
            ->success();

        if ($sentences !== []) {
            $notification->body(NotificationText::plain(implode(' ', $sentences)));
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
