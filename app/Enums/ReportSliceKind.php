<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum ReportSliceKind: string implements HasLabel
{
    case Segment = 'segment';
    case Tag = 'tag';
    case CompanyType = 'company-type';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Segment => 'Segments',
            self::Tag => 'Tags',
            self::CompanyType => 'Company types',
        };
    }
}
