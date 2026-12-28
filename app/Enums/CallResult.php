<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

enum CallResult: string implements HasColor, HasIcon, HasLabel
{
    case Connected = 'connected';
    case NoAnswer = 'no_answer';
    case LeftVoicemail = 'left_voicemail';
    case Busy = 'busy';
    case WrongNumber = 'wrong_number';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Connected => 'Connected',
            self::NoAnswer => 'No answer',
            self::LeftVoicemail => 'Left voicemail',
            self::Busy => 'Busy',
            self::WrongNumber => 'Wrong number',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Connected => 'success',
            self::NoAnswer => 'gray',
            self::LeftVoicemail => 'info',
            self::Busy => 'warning',
            self::WrongNumber => 'danger',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Connected => Heroicon::OutlinedCheckCircle,
            self::NoAnswer => Heroicon::OutlinedPhoneXMark,
            self::LeftVoicemail => Heroicon::OutlinedMicrophone,
            self::Busy => Heroicon::OutlinedClock,
            self::WrongNumber => Heroicon::OutlinedExclamationTriangle,
        };
    }
}
