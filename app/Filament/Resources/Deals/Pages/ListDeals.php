<?php

namespace App\Filament\Resources\Deals\Pages;

use App\Enums\ImportMode;
use App\Filament\Actions\ExportDealsAction;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Jobs\ProcessDealImportJob;
use App\Services\ContactImportFileReader;
use App\Services\DealImportTemplate;
use App\Services\Imports\ImportFileIsNotBinary;
use App\Services\Reports\DealsNeedingAttention;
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
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

class ListDeals extends ListRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = DealResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All deals'),
            'mine' => Tab::make('My deals')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('owner_id', Auth::id())),
            'attention' => Tab::make('Needs attention')
                ->modifyQueryUsing(fn (Builder $query): Builder => DealsNeedingAttention::constrain($query)),
        ];
    }

    protected function getHeaderActions(): array
    {
        $maximumSize = Number::fileSize(ContactImportFileReader::MAX_UPLOAD_KILOBYTES * 1024);

        return [
            CreateAction::make()
                ->label('New Deal'),

            Action::make('boardView')
                ->label('Board View')
                ->icon(Heroicon::OutlinedViewColumns)
                ->color('gray')
                ->url(DealResource::getUrl('pipeline')),

            Action::make('downloadTemplate')
                ->authorize('viewAny')
                ->label('Download Excel Template')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => response()
                    ->download(
                        DealImportTemplate::forOrganization(CurrentOrganization::get()->id)->writeXlsx(),
                        'deals-import-template.xlsx',
                        ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                    )
                    ->deleteFileAfterSend()),

            Action::make('importDeals')
                ->authorize('import')
                ->label('Import Excel')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->modalHeading('Import deals')
                ->schema([
                    Radio::make('mode')
                        ->label('What should the import do?')
                        ->options(ImportMode::class)
                        ->descriptions(collect(ImportMode::cases())->mapWithKeys(fn (ImportMode $mode): array => [$mode->value => $mode->describeFor('deal', 'deals')])->all())
                        ->default(ImportMode::CreateOnly)
                        ->helperText('Update modes match each row by its "id" column, from an exported deals file. Deals are never matched by title: in "Create only" and "Create and update", a row without an id always adds a new deal. A blank cell keeps the current value and "-" clears it.')
                        ->required(),
                    FileUpload::make('file')
                        ->label('File')
                        ->helperText('CSV or Excel (.xlsx). Comma- or semicolon-separated CSV files are accepted. The first row must contain the column headers — use the Excel template, or an exported deals file for the update modes. Stages, owners and lost reasons must already exist: they are found, never created. A contact or company that isn\'t found is left out: the deal is imported without it, and the notification lists the row. Values are in '.CurrentOrganization::get()->currencyCode().'. Write dates as dd-mm-yyyy (or yyyy-mm-dd). A new won or lost deal takes its date from the "won at" or "lost at" column (dd-mm-yyyy hh:mm, in the organization\'s timezone unless the header names one), or today when the cell is blank. An updated deal keeps its won or lost date, or gets today when it becomes won or lost. A new deal takes its creation date from the "created at" column, in the same format, or today when the cell is blank. An updated deal keeps its creation date. Up to '.$maximumSize.' and '.number_format(ContactImportFileReader::MAX_DATA_ROWS).' rows.')
                        ->rule(new ImportFileIsNotBinary)
                        ->rule(new UploadIsVirusFree('deal_import'))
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
                        ->directory('deal-imports')
                        ->visibility('private')
                        ->required(),
                ])
                ->action(function (array $data) {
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

                    dispatch((new ProcessDealImportJob($path, $orgId, $userId, $mode))->holdingSlot(ImportExportLimits::IMPORTS, $slot));

                    SecurityLog::info('data.import_queued', auth()->user(), [
                        'list' => 'deals',
                        'mode' => $mode->value,
                    ]);

                    Notification::make()
                        ->success()
                        ->title('Import queued')
                        ->body('Your file is being processed. You will receive a notification when complete.')
                        ->send();
                }),

            ExportDealsAction::forList(),
        ];
    }
}
