<?php

namespace App\Support\Mail;

use App\Enums\MailPriority;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Caps the mails one organization and one user can send to contacts from a contact page (FEAT-176), so the Send email
 * action cannot be used as a spam relay. Same pattern as `BillingMailLimits`, with its own counters: the organization
 * and the user per 24 hours and the user per hour. The counters live in the cache through the RateLimiter and are
 * incremented first, then compared, so parallel requests cannot pass the same count. The user counters span every
 * organization of the user. The global mail budget (FEAT-184) is peeked before anything is counted.
 */
final class ContactMailLimits
{
    public const int ORGANIZATION_PER_DAY = 100;

    public const int USER_PER_DAY = 50;

    public const int USER_PER_HOUR = 20;

    public const int DAY_SECONDS = 86400;

    public const int HOUR_SECONDS = 3600;

    /**
     * Counts one contact mail against the organization and the user, unless the global budget is spent or a cap is
     * reached. A refused call gives back what it counted. Every person in To or Cc counts as one email (`$recipients`,
     * FEAT-195).
     *
     * @return string|null the text to show when the mail is refused, null when it was counted
     */
    public static function claim(Organization $organization, User $user, int $recipients = 1): ?string
    {
        $window = MailBudget::roomFor(MailPriority::Standard, $recipients);

        if ($window !== null) {
            return MailBudget::refusalMessage($window);
        }

        $organizationKey = self::organizationKey($organization);
        $userKey = self::userKey($user);
        $hourKey = self::userHourKey($user);
        $suffix = $recipients > 1 ? ' Each person in To or Cc counts as one email.' : '';

        if (RateLimiter::increment($organizationKey, self::DAY_SECONDS, $recipients) > self::ORGANIZATION_PER_DAY) {
            RateLimiter::decrement($organizationKey, self::DAY_SECONDS, $recipients);

            return 'This organization has sent '.self::ORGANIZATION_PER_DAY.' emails to contacts in the last 24 hours. Try again later.'.$suffix;
        }

        if (RateLimiter::increment($userKey, self::DAY_SECONDS, $recipients) > self::USER_PER_DAY) {
            RateLimiter::decrement($userKey, self::DAY_SECONDS, $recipients);
            RateLimiter::decrement($organizationKey, self::DAY_SECONDS, $recipients);

            return 'You have sent '.self::USER_PER_DAY.' emails to contacts in the last 24 hours. Try again later.'.$suffix;
        }

        if (RateLimiter::increment($hourKey, self::HOUR_SECONDS, $recipients) > self::USER_PER_HOUR) {
            RateLimiter::decrement($hourKey, self::HOUR_SECONDS, $recipients);
            RateLimiter::decrement($userKey, self::DAY_SECONDS, $recipients);
            RateLimiter::decrement($organizationKey, self::DAY_SECONDS, $recipients);

            return 'You have sent '.self::USER_PER_HOUR.' emails to contacts in the last hour. Try again later.'.$suffix;
        }

        return null;
    }

    /**
     * Gives back what claim() counted (the same `$recipients`), when the mail could not be queued after it was counted.
     */
    public static function release(Organization $organization, User $user, int $recipients = 1): void
    {
        RateLimiter::decrement(self::organizationKey($organization), self::DAY_SECONDS, $recipients);
        RateLimiter::decrement(self::userKey($user), self::DAY_SECONDS, $recipients);
        RateLimiter::decrement(self::userHourKey($user), self::HOUR_SECONDS, $recipients);
    }

    private static function organizationKey(Organization $organization): string
    {
        return "contact-mails:organization:{$organization->id}";
    }

    private static function userKey(User $user): string
    {
        return "contact-mails:user:{$user->id}";
    }

    private static function userHourKey(User $user): string
    {
        return "contact-mails:user-hour:{$user->id}";
    }
}
