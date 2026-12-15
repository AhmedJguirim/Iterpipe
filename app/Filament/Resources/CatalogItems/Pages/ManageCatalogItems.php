<?php

namespace App\Filament\Resources\CatalogItems\Pages;

use App\Enums\ImportMode;
use App\Filament\Actions\ExportCatalogItemsAction;
use App\Filament\Resources\CatalogItems\CatalogItemResource;
use App\Filament\Resources\CatalogItems\Schemas\CatalogItemForm;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Jobs\ProcessCatalogItemImportJob;
use App\Models\CatalogItem;
use App\Services\ContactImportFileReader;
use App\Services\Imports\ImportFileIsNotBinary;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use App\Support\Security\UploadIsVirusFree;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

class ManageCatalogItems extends ManageRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = CatalogItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExportCatalogItemsAction::forList(),
            $this->importAction(),
            CreateAction::make()
                ->authorize('create')
                ->label('New item')
                ->modalHeading('New catalog item')
                ->createAnother(false)
                ->using(function (array $data, CreateAction $action): CatalogItem {
                    $item = new CatalogItem($data);
                    $item->organization_id = CurrentOrganization::get()->getKey();

                    return CatalogItemForm::saveUnlessNameTaken($item, $action);
                })
                ->successNotificationTitle('Item added'),
        ];
    }

    /**
     * Imports the catalog items of a CSV or Excel file in the background (admins and the owner), like the company import.
     */
    private function importAction(): Action
    {
        $maximumSize = Number::fileSize(ContactImportFileReader::MAX_UPLOAD_KILOBYTES * 1024);

        return Action::make('importCatalogItems')
            ->authorize('import')
            ->label('Import')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->modalHeading('Import catalog items')
            ->schema([
                Radio::make('mode')
                    ->label('What should the import do?')
                    ->options(ImportMode::class)
                    ->descriptions(collect(ImportMode::cases())->mapWithKeys(fn (ImportMode $mode): array => [$mode->value => $mode->describeFor('catalog item', 'catalog items')])->all())
                    ->default(ImportMode::CreateOnly)
                    ->helperText('Update modes match each row by its "id" column (from an exported file) or, when the id is blank, by its name. A blank cell keeps the current value and "-" clears the description or the tax rate. Archived items are never imported or changed.')
                    ->required(),
                FileUpload::make('file')
                    ->label('File')
                    ->helperText(fn (): string => 'CSV or Excel (.xlsx). Comma- or semicolon-separated CSV files are accepted. The first row must contain the column headers: name, description, unit price, tax rate (an exported catalog file has them, with the id the update modes use). Prices are in '.CurrentOrganization::get()->currencyCode().'. An item that already exists is not updated in "Create only" mode. Up to '.$maximumSize.' and '.number_format(ContactImportFileReader::MAX_DATA_ROWS).' rows.')
                    ->rule(new ImportFileIsNotBinary)
                    ->rule(new UploadIsVirusFree('catalog_import'))
                    ->acceptedFileTypes([
                        'text/csv',
                        'application/csv',
                        'text/plain',
                        'application/vnd.ms-excel',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ])
                    ->maxSize(ContactImportFileReader::MAX_UPLOAD_KILOBYTES)
                    ->validationMessages(['mimetypes' => 'Upload a CSV or an Excel (.xlsx) file.', 'max' => "This file is too large: the maximum is {$maximumSize}. Tip: save it as .xlsx, which is much smaller than CSV."])
                    ->disk('local')
                    ->directory('catalog-imports')
                    ->visibility('private')
                    ->required(),
            ])
            ->action(function (array $data): void {
                $path = $data['file'];

                if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['csv', 'txt', 'xlsx'], true)) {
                    Storage::disk('local')->delete($path);

                    Notification::make()
                        ->danger()
                        ->title('Unsupported file type')
                        ->body('Upload a CSV or an Excel (.xlsx) file.')
                        ->send();

                    return;
                }

                $orgId = CurrentOrganization::get()->id;
                $userId = auth()->id();
                $slot = (string) Str::uuid();
                $refusal = ImportExportLimits::claim(ImportExportLimits::IMPORTS, $orgId, $userId, $slot);

                if ($refusal !== null) {
                    Storage::disk('local')->delete($path);

                    Notification::make()
                        ->danger()
                        ->title('Import not queued')
                        ->body(NotificationText::plain($refusal))
                        ->send();

                    return;
                }

                $mode = ImportMode::fromState($data['mode'] ?? ImportMode::CreateOnly);

                dispatch((new ProcessCatalogItemImportJob($path, $orgId, $userId, $mode))->holdingSlot(ImportExportLimits::IMPORTS, $slot));

                SecurityLog::info('data.import_queued', auth()->user(), [
                    'list' => 'catalog',
                    'mode' => $mode->value,
                ]);

                Notification::make()
                    ->success()
                    ->title('Import queued')
                    ->body('Your file is being processed. You will receive a notification when complete.')
                    ->send();
            });
    }
}
