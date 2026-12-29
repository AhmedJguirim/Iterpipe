<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

enum EmailDirection: string implements HasColor, HasIcon, HasLabel
{
    case Sent = 'sent';
    case Received = 'received';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Sent => 'Sent',
            self::Received => 'Received',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Sent => 'info',
            self::Received => 'success',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Sent => Heroicon::OutlinedPaperAirplane,
            self::Received => Heroicon::OutlinedInboxArrowDown,
        };
    }
}
