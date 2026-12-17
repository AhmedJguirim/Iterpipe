<?php

namespace App\Support\Tenancy;

use App\Enums\MailPriority;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Support\Mail\MailBudget;
use App\Support\Security\ClaimedCount;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Caps the invitation mails one organization and one user can send, and how often one invitation can be resent (SEC-04),
 * so invitations cannot be used as a spam relay. The counters live in the cache through the RateLimiter and are
 * incremented first, then compared, so parallel requests cannot pass the same count; a window starts at the first
 * mail counted. The counts of `claim()` go through `ClaimedCount`, so a give-back after the window it was counted in
 * ended leaves the new window alone (BUG-125). Make one short-lived instance per use and release on the same instance
 * that claimed; never keep it in a Livewire property.
 */
final class InvitationLimits
{
    public const int ORGANIZATION_PER_DAY = 20;

    public const int USER_PER_DAY = 50;

    public const int WINDOW_SECONDS = 86400;

    public const int RESEND_COOLDOWN_SECONDS = 600;

    public const int ORGANIZATIONS_PER_USER = 10;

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
     * Counts one invitation mail (new or resent) against the organization and the user, unless a cap is reached.
     * Each counter is incremented first and the returned count is compared, so parallel requests never pass on the
     * same count. A refused call gives back what it counted. Before anything is counted, the global mail budget is
     * peeked (FEAT-184): while it is spent for invitations the call is refused with the budget's own text, so no
     * invitation is created whose mail would be skipped.
     *
     * @return string|null the text to show when the mail is refused, null when it was counted
     */
    public function claim(): ?string
    {
        $window = MailBudget::roomFor(MailPriority::Standard);

        if ($window !== null) {
            return MailBudget::refusalMessage($window);
        }

        $organization = ClaimedCount::take("invitations:organization:{$this->organizationId}", self::WINDOW_SECONDS);

        if ($organization->count > self::ORGANIZATION_PER_DAY) {
            $organization->giveBack();

            return 'This organization has sent '.self::ORGANIZATION_PER_DAY.' invitations in the last 24 hours. Try again later.';
        }

        $user = ClaimedCount::take("invitations:user:{$this->userId}", self::WINDOW_SECONDS);

        if ($user->count > self::USER_PER_DAY) {
            $user->giveBack();
            $organization->giveBack();

            return 'You have sent '.self::USER_PER_DAY.' invitations in the last 24 hours. Try again later.';
        }

        $this->claims[] = [$organization, $user];

        return null;
    }

    /**
     * Gives back the last claim of this instance that was accepted, once, when the invitation could not be created
     * after it was counted. A counter whose window ended since is left alone. Does nothing without an accepted claim.
     */
    public function release(): void
    {
        foreach (array_pop($this->claims) ?? [] as $count) {
            $count->giveBack();
        }
    }

    /**
     * Claims the resend cooldown of this invitation: true for the one caller whose increment created the counter,
     * false when it was resent less than 10 minutes ago (or a parallel request claimed it first). The counter keeps
     * the lifetime of its first increment, so refused calls do not extend the cooldown.
     */
    public static function claimResend(OrganizationInvite $invite): bool
    {
        return RateLimiter::increment(self::resendKey($invite), self::RESEND_COOLDOWN_SECONDS) === 1;
    }

    /**
     * Gives the resend cooldown of this invitation back, when the resend was refused after it was claimed.
     */
    public static function releaseResend(OrganizationInvite $invite): void
    {
        RateLimiter::clear(self::resendKey($invite));
    }

    /**
     * Whether the user already created the most organizations they may. Organizations in their deletion grace period
     * still count, so creating and deleting organizations does not get round the cap.
     */
    public static function organizationLimitReached(User $user): bool
    {
        return Organization::query()
            ->withTrashed()
            ->where('created_by', $user->id)
            ->where('personal_team', false)
            ->count() >= self::ORGANIZATIONS_PER_USER;
    }

    private static function resendKey(OrganizationInvite $invite): string
    {
        return "invitations:resend:{$invite->id}";
    }
}
