<?php

namespace App\Support\Mail;

use App\Enums\MailPriority;
use App\Enums\MailSender;
use App\Enums\OrganizationPlan;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Caps the quote emails and the invoice emails one organization and one user can send per UTC day (FEAT-114, FEAT-242),
 * so the Send actions cannot be used as a spam relay and a free organization cannot use up the mail budget of the app.
 * Quotes and invoices are counted separately, and the limits depend on the plan of the organization, read fresh from
 * the database when the instance is made. The counters live in the cache through the RateLimiter, hold integers only,
 * and are incremented first, then compared, so parallel requests cannot pass the same count. The user counter spans
 * every organization of the user that has the same plan. The mail budget of the sender that carries the mail (FEAT-184, FEAT-243: quotes the second
 * sender, invoices the main one) is peeked before anything is counted. Make one short-lived instance per use; never keep it in a Livewire property.
 */
final class BillingMailLimits
{
    private const int TTL_SECONDS = 172800;

    private const array LIMITS = [
        'quote' => [
            'free' => ['organization' => 3, 'user' => 3],
            'paid' => ['organization' => 50, 'user' => 30],
        ],
        'invoice' => [
            'free' => ['organization' => 20, 'user' => 20],
            'paid' => ['organization' => 50, 'user' => 30],
        ],
    ];

    /**
     * @var list<array{organization: string, user: string}>
     */
    private array $claims = [];

    private OrganizationPlan $plan;

    private function __construct(
        private readonly string $kind,
        private readonly int $organizationId,
        private readonly int $userId,
    ) {
        $this->plan = Organization::query()->whereKey($organizationId)->value('plan') ?? OrganizationPlan::Free;
    }

    public static function quotes(Organization $organization, User $user): self
    {
        return new self('quote', (int) $organization->getKey(), (int) $user->getKey());
    }

    public static function invoices(Organization $organization, User $user): self
    {
        return new self('invoice', (int) $organization->getKey(), (int) $user->getKey());
    }

    /**
     * Reads the counters without writing, in the same order as claim().
     *
     * @return string|null the text when no email can be sent now, null when one can
     */
    public function refusal(): ?string
    {
        $window = MailBudget::roomFor(MailPriority::Standard, 1, $this->budgetSender());

        if ($window !== null) {
            return MailBudget::refusalMessage($window);
        }

        if ($this->organizationCount() >= $this->organizationLimit()) {
            return $this->organizationRefusal();
        }

        if ($this->userCount() >= $this->userLimit()) {
            return $this->userRefusal();
        }

        return null;
    }

    /**
     * Reads the counters without writing: how many emails are left today, with the limit the number belongs to (the
     * smaller of the organization's and the user's, the organization's on a tie).
     */
    public function leftText(): string
    {
        $organizationLeft = max(0, $this->organizationLimit() - $this->organizationCount());
        $userLeft = max(0, $this->userLimit() - $this->userCount());

        if ($organizationLeft <= $userLeft) {
            return "Your organization has {$organizationLeft} of {$this->organizationLimit()} {$this->kind} emails left today (resets at midnight UTC).";
        }

        return "You have {$userLeft} of {$this->userLimit()} {$this->kind} emails left today across your {$this->plan->value} organizations (resets at midnight UTC).";
    }

    /**
     * Counts one email against the organization and the user, unless the global budget is spent or a limit is reached.
     * A refused call gives back what it counted.
     *
     * @return string|null the text to show when the email is refused, null when it was counted
     */
    public function claim(): ?string
    {
        $window = MailBudget::roomFor(MailPriority::Standard, 1, $this->budgetSender());

        if ($window !== null) {
            return MailBudget::refusalMessage($window);
        }

        $day = $this->day();
        $organizationKey = $this->organizationKey($day);
        $userKey = $this->userKey($day);

        if (RateLimiter::increment($organizationKey, self::TTL_SECONDS) > $this->organizationLimit()) {
            RateLimiter::decrement($organizationKey, self::TTL_SECONDS);

            return $this->organizationRefusal();
        }

        if (RateLimiter::increment($userKey, self::TTL_SECONDS) > $this->userLimit()) {
            RateLimiter::decrement($userKey, self::TTL_SECONDS);
            RateLimiter::decrement($organizationKey, self::TTL_SECONDS);

            return $this->userRefusal();
        }

        $this->claims[] = ['organization' => $organizationKey, 'user' => $userKey];

        return null;
    }

    /**
     * Gives back the email counted by the last claim() that was accepted, on the exact counters it incremented, when the
     * email could not be queued afterwards. Does nothing without such a claim.
     */
    public function release(): void
    {
        $claim = array_pop($this->claims);

        if ($claim === null) {
            return;
        }

        RateLimiter::decrement($claim['organization'], self::TTL_SECONDS);
        RateLimiter::decrement($claim['user'], self::TTL_SECONDS);
    }

    /**
     * What to do without the app, added after a refusal text by both Send windows.
     */
    public static function sendItYourself(bool $isDraft): string
    {
        return $isDraft
            ? 'To send it now, use Download PDF, email it yourself, then click Mark as Sent.'
            : 'To send it now, use Download PDF and email it yourself.';
    }

    private function budgetSender(): MailSender
    {
        return $this->kind === 'quote' ? MailSender::Secondary : MailSender::Main;
    }

    private function organizationRefusal(): string
    {
        return "Your organization has used its {$this->kind} emails for today. You can send more after midnight UTC.";
    }

    private function userRefusal(): string
    {
        return "You have used your {$this->userLimit()} {$this->kind} emails for today across your {$this->plan->value} organizations. You can send more after midnight UTC.";
    }

    private function organizationLimit(): int
    {
        return self::LIMITS[$this->kind][$this->plan->value]['organization'];
    }

    private function userLimit(): int
    {
        return self::LIMITS[$this->kind][$this->plan->value]['user'];
    }

    private function organizationCount(): int
    {
        return (int) RateLimiter::attempts($this->organizationKey($this->day()));
    }

    private function userCount(): int
    {
        return (int) RateLimiter::attempts($this->userKey($this->day()));
    }

    private function day(): string
    {
        return now()->utc()->format('Y-m-d');
    }

    private function organizationKey(string $day): string
    {
        return "{$this->kind}-mails:{$day}:organization:{$this->organizationId}";
    }

    private function userKey(string $day): string
    {
        return "{$this->kind}-mails:{$day}:user:{$this->userId}:{$this->plan->value}";
    }
}
