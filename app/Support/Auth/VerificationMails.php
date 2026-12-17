<?php

namespace App\Support\Auth;

use App\Models\User;
use App\Notifications\QueuedVerifyEmail;
use App\Support\Security\ClaimedCount;
use Filament\Facades\Filament;

/**
 * Sends the verification mail of the panel and claims the email-change links, at most 5 per user per 24 hours in total
 * (SEC-24, SEC-56). The counter lives in the cache through the RateLimiter and is incremented first, then compared, so
 * parallel requests cannot pass the same count. A refusal gives its count back through `ClaimedCount`, which leaves a new
 * window alone when the one it was counted in has ended (BUG-125).
 */
final class VerificationMails
{
    public const int PER_DAY = 5;

    public const int WINDOW_SECONDS = 86400;

    /**
     * Queues the verification mail to the panel link unless the user is verified or the cap is reached.
     *
     * @return string|null the text to show when the mail is refused, null when it was sent or nothing had to be sent
     */
    public static function send(User $user): ?string
    {
        if ($user->hasVerifiedEmail()) {
            return null;
        }

        $refusal = self::claim($user);

        if ($refusal !== null) {
            return $refusal;
        }

        $notification = new QueuedVerifyEmail;
        $notification->url = Filament::getPanel('admin')->getVerifyEmailUrl($user);

        $user->notify($notification);

        return null;
    }

    /**
     * Takes one of the user's 5 daily slots for a link that proves an address; the slot is given back when refused.
     *
     * @return string|null the text to show when the cap is reached, null when the slot was taken
     */
    public static function claim(User $user): ?string
    {
        $count = ClaimedCount::take("verification-mails:user:{$user->id}", self::WINDOW_SECONDS);

        if ($count->count > self::PER_DAY) {
            $count->giveBack();

            return 'You have asked for '.self::PER_DAY.' verification emails in the last 24 hours. Try again later.';
        }

        return null;
    }
}
