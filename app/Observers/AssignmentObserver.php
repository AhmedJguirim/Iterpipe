<?php

namespace App\Observers;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Services\Owners\AssignmentNotices;

class AssignmentObserver
{
    public function created(Contact|Company|Deal|Task $record): void
    {
        if ($record->owner_id !== null) {
            app(AssignmentNotices::class)->assigned($record);
        }
    }

    public function updated(Contact|Company|Deal|Task $record): void
    {
        if ($record->wasChanged('owner_id') && $record->owner_id !== null) {
            app(AssignmentNotices::class)->assigned($record);
        }
    }
}
