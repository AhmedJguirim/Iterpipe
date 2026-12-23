<?php

namespace App\Filament\Resources\Contacts\Pages;

use App\Filament\Actions\EraseContactAction;
use App\Filament\Actions\ExportContactDataAction;
use App\Filament\Actions\LogActivityAction;
use App\Filament\Actions\MergeContactsAction;
use App\Filament\Actions\QuickTaskAction;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactDetailsWidget;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Support\AbilityCheck;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Quote;
use App\Support\MergedRecordText;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * @method Contact getRecord()
 */
class ViewContact extends Page
{
    use InteractsWithRecord;

    protected static string $resource = ContactResource::class;

    protected string $view = 'filament.resources.contacts.pages.view-contact';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getSubheading(): string|Htmlable|null
    {
        $contact = $this->getRecord();

        if ($contact->isErased()) {
            return 'This contact\'s personal data was erased. This record is read-only.';
        }

        if (! $contact->isMerged()) {
            return parent::getSubheading();
        }

        $survivorName = MergedRecordText::finalSurvivor($contact)?->name;

        return $survivorName === null
            ? 'This record was merged and is read-only.'
            : "Merged into {$survivorName}. This record is read-only.";
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return 3;
    }

    protected function getFooterWidgets(): array
    {
        return [
            ContactDetailsWidget::class,
            ContactActivityFeed::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            MergeContactsAction::mergedIntoLink()
                ->record($this->getRecord()),

            QuickTaskAction::makeForContact($this->getRecord())
                ->visible(! $this->getRecord()->trashed() && ! $this->getRecord()->isMerged() && ! $this->getRecord()->isErased()),

            SendContactEmailAction::forContact()
                ->record($this->getRecord()),

            LogActivityAction::forContact(),

            Action::make('createQuote')
                ->authorize(AbilityCheck::for('create', Quote::class))
                ->label('Create Quote')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->visible(! $this->getRecord()->isMerged() && ! $this->getRecord()->trashed())
                ->url(fn (): string => QuoteResource::getUrl('create', [
                    'contact' => $this->getRecord()->getKey(),
                ])),

            Action::make('customFields')
                ->label('Custom Fields')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->color('gray')
                ->modalHeading('Custom Fields')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->schema(function (): array {
                    $record = $this->getRecord();
                    $fields = $record->customFieldDefinitions()
                        ->filter(fn (CustomField $field): bool => $field->formatValue($record->customFieldValue($field->key)) !== null);

                    if ($fields->isEmpty()) {
                        return [
                            TextEntry::make('empty')
                                ->hiddenLabel()
                                ->state('This contact has no custom field values.'),
                        ];
                    }

                    return $fields
                        ->map(fn (CustomField $field): TextEntry => TextEntry::make("custom_field_{$field->key}")
                            ->label($field->name)
                            ->state($field->formatValue($record->customFieldValue($field->key))))
                        ->all();
                }),

            EditAction::make()
                ->record($this->getRecord()),

            ExportContactDataAction::make()
                ->record($this->getRecord()),

            EraseContactAction::make()
                ->record($this->getRecord()),
        ];
    }
}
