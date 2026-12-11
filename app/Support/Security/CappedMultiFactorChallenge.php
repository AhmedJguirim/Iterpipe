<?php

namespace App\Support\Security;

use Filament\Auth\MultiFactor\MultiFactorChallenge;

/**
 * Filament 5.12 gives the sign-in challenge its own per-user limiter and no longer counts a challenge submission in the
 * per-IP login limit, which allowed 5 wrong codes instead of the 4 the panel always allowed. The owner kept 4 (REF-60).
 */
class CappedMultiFactorChallenge extends MultiFactorChallenge
{
    public const MAX_ATTEMPTS = 4;

    protected int $maxRateLimiterAttempts = self::MAX_ATTEMPTS;
}
