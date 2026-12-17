<?php

namespace App\Support\Security;

use Illuminate\Cache\RateLimiter;

/**
 * The framework limiter, with a counter that parallel requests can neither overwrite nor push below zero (BUG-124).
 *
 * The framework's `increment()` ends with a `put()` of the amount when the key already existed and the result equals
 * the amount: every count made by other requests between its atomic increment and that `put()` is erased. Its
 * `decrement()` is `increment()` with a negative amount, so a give-back after the window ended creates a new counter
 * below zero. Here a counter is never `put()`: only `add`, `increment`, `decrement` and `touch` (which renews the
 * lifetime without writing the value) are used. `hit()`, `attempts()`, `clear()`, `tooManyAttempts()` and
 * `availableIn()` are inherited.
 *
 * It replaces the framework limiter in the container (`AppServiceProvider::registerRateLimiter()`), so the facade, the
 * `throttle:` middleware, Filament, Livewire and Fortify use it too. It is not final because tests mock the facade
 * (`RateLimiter::shouldReceive()`), and Mockery cannot mock a final class.
 */
class AtomicRateLimiter extends RateLimiter
{
    /**
     * Counts `$amount` more and returns the new count. A counter that already existed and was started again from 0 by
     * this call (it expired between the add and the increment) gets a full window again, without writing its value.
     *
     * @param  string  $key
     * @param  \DateTimeInterface|\DateInterval|int  $decaySeconds
     * @param  int  $amount
     * @return int
     */
    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        $key = $this->cleanRateLimiterKey($key);

        $this->cache->add($key.':timer', $this->availableAt($decaySeconds), $decaySeconds);

        $added = $this->withoutSerializationOrCompression(
            fn () => $this->cache->add($key, 0, $decaySeconds)
        );

        $hits = (int) $this->cache->increment($key, $amount);

        if (! $added && $hits === (int) $amount) {
            $this->cache->touch($key, $decaySeconds);
        }

        return $hits;
    }

    /**
     * Gives `$amount` back. It never creates a counter and never writes a counter below zero for other requests to
     * read: a give-back larger than the count (no counter, or a late give-back after the window ended and a new one
     * started) is ignored before any write and the current count is returned. Only when the count changes between
     * that read and the decrement (two give-backs at once, or a key that expires) can a result fall below zero; it is
     * then added back and the key gets a lifetime again.
     *
     * @param  string  $key
     * @param  \DateTimeInterface|\DateInterval|int  $decaySeconds
     * @param  int  $amount
     * @return int
     */
    public function decrement($key, $decaySeconds = 60, $amount = 1)
    {
        $key = $this->cleanRateLimiterKey($key);

        $current = (int) $this->withoutSerializationOrCompression(fn () => $this->cache->get($key));

        if ($current < $amount) {
            return max(0, $current);
        }

        $hits = (int) $this->cache->decrement($key, $amount);

        if ($hits >= 0) {
            return $hits;
        }

        $hits = (int) $this->cache->increment($key, $amount);

        $this->cache->touch($key, $decaySeconds);

        return $hits;
    }
}
