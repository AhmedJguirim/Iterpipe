<?php

namespace App\Filament\Resources\Deals\Pages;

use App\Exceptions\DealNoLongerExists;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Support\DealGoneNotification;
use App\Models\Deal;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

/**
 * @method Deal getRecord()
 */
class EditDeal extends EditRecord
{
    protected static string $resource = DealResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return [...$data, ...DealStageMover::attributesFor(DefaultPipeline::stageById($this->getRecord()->organization_id, $data['pipeline_stage_id']), $this->getRecord())];
    }

    /**
     * A deal deleted while it was being saved: says so and goes back to the list, without the "Saved" message.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return parent::handleRecordUpdate($record, $data);
        } catch (DealNoLongerExists) {
            DealGoneNotification::send();
            $this->redirect(DealResource::getUrl('index'));
            $this->halt();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
