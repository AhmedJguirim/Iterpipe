<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

enum OrganizationPlan: string implements HasColor, HasIcon, HasLabel
{
    case Free = 'free';
    case Paid = 'paid';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Free => 'Free',
            self::Paid => 'Paid',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Free => 'gray',
            self::Paid => 'success',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Free => Heroicon::OutlinedGift,
            self::Paid => Heroicon::OutlinedSparkles,
        };
    }
}
