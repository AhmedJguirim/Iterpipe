<?php

namespace App\Enums;

/**
 * What a change of owner did. Stored with the row, so a user deleted later (their id is emptied) is not read as an
 * owner that was removed.
 */
enum OwnerChangeType: string
{
    case Assigned = 'assigned';
    case Changed = 'changed';
    case Removed = 'removed';

    public static function between(?int $from, ?int $to): self
    {
        return match (true) {
            $from === null => self::Assigned,
            $to === null => self::Removed,
            default => self::Changed,
        };
    }
}
