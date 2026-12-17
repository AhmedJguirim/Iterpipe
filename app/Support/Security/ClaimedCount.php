<?php

namespace App\Support\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One accepted or refused count on one rolling-window counter, with the end of the window it was counted in (BUG-125).
 *
 * A rolling limit keeps the same cache key for every window, so a give-back that names only the key, made after the
 * window ended and a new one started, would be taken off the new window and let extra mails through. A claim therefore
 * remembers when its window ends, and a give-back after that moment does nothing.
 *
 * While a claim is not given back its counter is above 0, so the counter cannot be restarted before it expires: the end
 * is fixed at claim time and the give-back needs no second look at the cache. The call that started the window (its
 * returned count equals its own amount) writes the end under `<key>:ends` (an integer timestamp, not a counter, so
 * counters are still never `put()`). `RateLimiter::availableIn()` alone is not enough: the limiter's `:timer` key is not
 * renewed when a counter that was given back to 0 is counted again, but the counter is. It is only the fallback for a
 * counter that has no `:ends` key (it existed before this class, or a parallel request read before it was written).
 * The end is computed before the increment, so it is never later than the real end.
 *
 * A give-back in the last few seconds of the window is skipped too: the counter disappears by itself within them, and
 * this leaves no gap between asking whether the window is over and subtracting. When in doubt the count stays.
 * Make it for one request only; never keep it in a Livewire property.
 */
final readonly class ClaimedCount
{
    private const int MARGIN_SECONDS = 5;

    private const int EXTRA_LIFETIME_SECONDS = 60;

    private function __construct(
        public int $count,
        private string $key,
        private int $seconds,
        private int $amount,
        private int $endsAt,
    ) {}

    /**
     * Counts `$amount` more on `$key` (a window of `$seconds`) and remembers when that window ends.
     */
    public static function take(string $key, int $seconds, int $amount = 1): self
    {
        $cache = Cache::store(config('cache.limiter'));
        $endsAt = now()->getTimestamp() + $seconds;
        $count = RateLimiter::increment($key, $seconds, $amount);

        if ($count === $amount) {
            $cache->put($key.':ends', $endsAt, $seconds + self::EXTRA_LIFETIME_SECONDS);
        } else {
            $endsAt = (int) ($cache->get($key.':ends') ?? now()->getTimestamp() + RateLimiter::availableIn($key));
        }

        return new self($count, $key, $seconds, $amount, $endsAt);
    }

    /**
     * Gives the amount back, unless the window it was counted in is over or about to be.
     */
    public function giveBack(): void
    {
        if (now()->getTimestamp() >= $this->endsAt - self::MARGIN_SECONDS) {
            return;
        }

        RateLimiter::decrement($this->key, $this->seconds, $this->amount);
    }
}
