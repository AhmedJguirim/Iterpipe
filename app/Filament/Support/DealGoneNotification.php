<?php

namespace App\Filament\Support;

use Filament\Notifications\Notification;

/**
 * The message of a change to one deal that was deleted meanwhile.
 */
final class DealGoneNotification
{
    public static function send(): void
    {
        Notification::make()
            ->title('This deal no longer exists')
            ->body('It was deleted in the meantime. Nothing was changed.')
            ->warning()
            ->send();
    }
}
