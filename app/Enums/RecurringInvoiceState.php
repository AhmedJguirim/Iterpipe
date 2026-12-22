<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * What a recurring invoice template is doing now. Computed from the template by
 * `App\Services\Invoices\RecurringInvoices::stateOf()`, never stored.
 */
enum RecurringInvoiceState: string implements HasColor, HasIcon, HasLabel
{
    case Active = 'active';
    case Paused = 'paused';
    case Blocked = 'blocked';
    case Finished = 'finished';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Paused => 'Paused',
            self::Blocked => 'Needs attention',
            self::Finished => 'Finished',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Active => 'success',
            self::Paused => 'gray',
            self::Blocked => 'danger',
            self::Finished => 'info',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Active => Heroicon::OutlinedCheckCircle,
            self::Paused => Heroicon::OutlinedPauseCircle,
            self::Blocked => Heroicon::OutlinedExclamationTriangle,
            self::Finished => Heroicon::OutlinedFlag,
        };
    }
}
