<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

enum MeetingResult: string implements HasColor, HasIcon, HasLabel
{
    case Held = 'held';
    case NoShow = 'no_show';
    case Cancelled = 'cancelled';
    case Rescheduled = 'rescheduled';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Held => 'Held',
            self::NoShow => 'No-show',
            self::Cancelled => 'Cancelled',
            self::Rescheduled => 'Rescheduled',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Held => 'success',
            self::NoShow => 'danger',
            self::Cancelled => 'gray',
            self::Rescheduled => 'warning',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Held => Heroicon::OutlinedCheckCircle,
            self::NoShow => Heroicon::OutlinedUserMinus,
            self::Cancelled => Heroicon::OutlinedXCircle,
            self::Rescheduled => Heroicon::OutlinedCalendarDays,
        };
    }
}
