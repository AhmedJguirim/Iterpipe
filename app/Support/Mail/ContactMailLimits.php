<?php

namespace App\Support\Mail;

use App\Enums\MailPriority;
use App\Enums\MailSender;
use App\Models\Organization;
use App\Models\User;
use App\Support\Security\ClaimedCount;

/**
 * Caps the mails one organization and one user can send to contacts from a contact page (FEAT-176), so the Send email
 * action cannot be used as a spam relay. Same pattern as `BillingMailLimits`, with its own counters: the organization
 * and the user per 24 hours and the user per hour. The counters live in the cache through the RateLimiter and are
 * incremented first, then compared, so parallel requests cannot pass the same count. The user counters span every
 * organization of the user. The mail budget of the second sender (FEAT-184, FEAT-243; the main one while no second sender is set up) is peeked
 * before anything is counted. Every count goes
 * through `ClaimedCount`, so a give-back after the window it was counted in ended leaves the new window alone
 * (BUG-125). Make one short-lived instance per use and release on the same instance that claimed; never keep it in a
 * Livewire property.
 */
final class ContactMailLimits
{
    public const int ORGANIZATION_PER_DAY = 100;

    public const int USER_PER_DAY = 50;

    public const int USER_PER_HOUR = 20;

    public const int DAY_SECONDS = 86400;

    public const int HOUR_SECONDS = 3600;

    /**
     * @var list<list<ClaimedCount>>
     */
    private array $claims = [];

    private function __construct(
        private readonly int $organizationId,
        private readonly int $userId,
    ) {}

    public static function for(Organization $organization, User $user): self
    {
        return new self((int) $organization->getKey(), (int) $user->getKey());
    }

    /**
     * Counts one contact mail against the organization and the user, unless the second sender's budget is spent or a
     * cap is reached. A refused call gives back what it counted. Every person in To or Cc counts as one email (`$recipients`,
     * FEAT-195).
     *
     * @return string|null the text to show when the mail is refused, null when it was counted
     */
    public function claim(int $recipients = 1): ?string
    {
        $window = MailBudget::roomFor(MailPriority::Standard, $recipients, MailSender::Secondary);

        if ($window !== null) {
            return MailBudget::refusalMessage($window);
        }

        $suffix = $recipients > 1 ? ' Each person in To or Cc counts as one email.' : '';

        $organization = ClaimedCount::take("contact-mails:organization:{$this->organizationId}", self::DAY_SECONDS, $recipients);

        if ($organization->count > self::ORGANIZATION_PER_DAY) {
            $organization->giveBack();

            return 'This organization has sent '.self::ORGANIZATION_PER_DAY.' emails to contacts in the last 24 hours. Try again later.'.$suffix;
        }

        $userDay = ClaimedCount::take("contact-mails:user:{$this->userId}", self::DAY_SECONDS, $recipients);

        if ($userDay->count > self::USER_PER_DAY) {
            $userDay->giveBack();
            $organization->giveBack();

            return 'You have sent '.self::USER_PER_DAY.' emails to contacts in the last 24 hours. Try again later.'.$suffix;
        }

        $userHour = ClaimedCount::take("contact-mails:user-hour:{$this->userId}", self::HOUR_SECONDS, $recipients);

        if ($userHour->count > self::USER_PER_HOUR) {
            $userHour->giveBack();
            $userDay->giveBack();
            $organization->giveBack();

            return 'You have sent '.self::USER_PER_HOUR.' emails to contacts in the last hour. Try again later.'.$suffix;
        }

        $this->claims[] = [$organization, $userDay, $userHour];

        return null;
    }

    /**
     * Gives back the last claim of this instance that was accepted, once, when the mail could not be queued after it
     * was counted. A counter whose window ended since is left alone. Does nothing without an accepted claim.
     */
    public function release(): void
    {
        foreach (array_pop($this->claims) ?? [] as $count) {
            $count->giveBack();
        }
    }
}
