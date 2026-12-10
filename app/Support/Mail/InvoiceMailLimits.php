<?php

namespace App\Support\Mail;

use App\Enums\MailPriority;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Caps the invoice mails one organization and one user can send in 24 hours (FEAT-114), so the Send action cannot
 * be used as a spam relay. Same pattern as `InvitationLimits`: the counters live in the cache through the
 * RateLimiter and are incremented first, then compared, so parallel requests cannot pass the same count. The user
 * counter spans every organization of the user. The global mail budget (FEAT-184) is peeked before anything is counted.
 */
final class InvoiceMailLimits
{
    public const int ORGANIZATION_PER_DAY = 50;

    public const int USER_PER_DAY = 30;

    public const int WINDOW_SECONDS = 86400;

    /**
     * Counts one invoice mail against the organization and the user, unless the global budget is spent or a cap is
     * reached. A refused call gives back what it counted.
     *
     * @return string|null the text to show when the mail is refused, null when it was counted
     */
    public static function claim(Organization $organization, User $user): ?string
    {
        $window = MailBudget::roomFor(MailPriority::Standard);

        if ($window !== null) {
            return MailBudget::refusalMessage($window);
        }

        $organizationKey = self::organizationKey($organization);
        $userKey = self::userKey($user);

        if (RateLimiter::increment($organizationKey, self::WINDOW_SECONDS) > self::ORGANIZATION_PER_DAY) {
            RateLimiter::decrement($organizationKey, self::WINDOW_SECONDS);

            return 'This organization has sent '.self::ORGANIZATION_PER_DAY.' invoice and quote emails in the last 24 hours. Try again later.';
        }

        if (RateLimiter::increment($userKey, self::WINDOW_SECONDS) > self::USER_PER_DAY) {
            RateLimiter::decrement($userKey, self::WINDOW_SECONDS);
            RateLimiter::decrement($organizationKey, self::WINDOW_SECONDS);

            return 'You have sent '.self::USER_PER_DAY.' invoice and quote emails in the last 24 hours. Try again later.';
        }

        return null;
    }

    /**
     * Gives back one invoice mail counted by claim(), when the mail could not be queued after it was counted.
     */
    public static function release(Organization $organization, User $user): void
    {
        RateLimiter::decrement(self::organizationKey($organization), self::WINDOW_SECONDS);
        RateLimiter::decrement(self::userKey($user), self::WINDOW_SECONDS);
    }

    private static function organizationKey(Organization $organization): string
    {
        return "invoice-mails:organization:{$organization->id}";
    }

    private static function userKey(User $user): string
    {
        return "invoice-mails:user:{$user->id}";
    }
}
