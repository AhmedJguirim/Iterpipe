<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Actions\LogActivityAction;
use App\Filament\Actions\MergeCompaniesAction;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Support\AbilityCheck;
use App\Filament\Support\Concerns\KeepsMergedRecordsReadOnly;
use App\Filament\Support\CustomFields\HandlesDuplicateCustomFieldValues;
use App\Filament\Support\SegmentUsageGuard;
use App\Models\Company;
use App\Models\Quote;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * @method Company getRecord()
 */
class EditCompany extends EditRecord
{
    use HandlesDuplicateCustomFieldValues;
    use KeepsMergedRecordsReadOnly;

    protected static string $resource = CompanyResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->haltOnDuplicateCustomFieldValue(fn (): Model => parent::handleRecordUpdate($record, $data));
    }

    protected function getHeaderActions(): array
    {
        return [
            MergeCompaniesAction::mergedIntoLink(),
            SendContactEmailAction::forCompany(),
            LogActivityAction::forCompany(),
            Action::make('createQuote')
                ->authorize(AbilityCheck::for('create', Quote::class))
                ->label('Create Quote')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->visible(! $this->getRecord()->trashed() && ! $this->getRecord()->isMerged())
                ->url(fn (): string => QuoteResource::getUrl('create', [
                    'company' => $this->getRecord()->getKey(),
                ])),
            SegmentUsageGuard::protectDelete(DeleteAction::make()),
            RestoreAction::make(),
        ];
    }

    protected function getFooterWidgets(): array
    {
        return [
            CompanyActivityFeed::class,
        ];
    }
}
