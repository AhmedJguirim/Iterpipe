<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when the owner or the stage of a deal is about to be saved and the deal has been deleted meanwhile (deals are
 * hard-deleted). Nothing has been written, and no statement failed, so a surrounding transaction stays usable.
 */
class DealNoLongerExists extends RuntimeException
{
    protected $message = 'This deal no longer exists.';
}
