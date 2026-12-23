<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\InviteStatus;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Observers\OrganizationObserver;
use Carbon\CarbonImmutable;
use Database\Factories\OrganizationFactory;
use DateTimeZone;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy([OrganizationObserver::class])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    use SoftDeletes;

    /** Days a deleted organization is kept before `organizations:purge` removes it for good. */
    public const int DELETION_GRACE_DAYS = 30;

    /**
     * The database default, so a model that was not read back from the database still has a rate to show.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'default_tax_rate' => '0.00',
        'plan' => 'free',
    ];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'logo_path',
        'personal_team',
        'created_by',
        'timezone',
        'currency',
        'legal_name',
        'address_line',
        'zip',
        'city',
        'country',
        'tax_id',
        'bank_details',
        'invoice_footer',
        'tax_exempt_note',
        'default_tax_rate',
    ];

    protected function casts(): array
    {
        return [
            'personal_team' => 'boolean',
            'currency' => Currency::class,
            'default_tax_rate' => 'decimal:2',
            'plan' => OrganizationPlan::class,
        ];
    }

    /**
     * Whether the organization is on the paid plan (FEAT-241). The plan is not fillable: only the operator changes it
     * (`organizations:set-plan`), so no form or request can write it.
     */
    public function isPaid(): bool
    {
        return $this->plan === OrganizationPlan::Paid;
    }

    /**
     * The IANA identifiers an organization timezone can take.
     *
     * @return array<int, string>
     */
    public static function timezoneIdentifiers(): array
    {
        return DateTimeZone::listIdentifiers();
    }

    /**
     * The timezone when it is a valid identifier, UTC otherwise (a missing or invalid value is never an error).
     */
    public static function validTimezoneOrUtc(?string $timezone): string
    {
        return in_array($timezone, self::timezoneIdentifiers(), true) ? $timezone : 'UTC';
    }

    /**
     * The ISO code of the currency every amount of the organization is shown in (USD while it is not set).
     */
    public function currencyCode(): string
    {
        return ($this->currency ?? Currency::Usd)->value;
    }

    /**
     * The name printed as the seller on invoices: the legal name when set, else the organization name.
     */
    public function sellerName(): string
    {
        return filled($this->legal_name) ? $this->legal_name : $this->name;
    }

    /**
     * The filled lines of the seller address, in print order: street, "zip city", country.
     *
     * @return list<string>
     */
    public function sellerAddressLines(): array
    {
        return array_values(array_filter([
            filled($this->address_line) ? $this->address_line : null,
            trim(($this->zip ?? '').' '.($this->city ?? '')),
            filled($this->country) ? $this->country : null,
        ], fn (?string $line): bool => filled($line)));
    }

    /** The current time in the organization's timezone. */
    public function localNow(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone);
    }

    /**
     * True during the configured local hour, or, on a day a DST change skips it, during the first hour after the gap.
     */
    public function isLocalHour(int $hour): bool
    {
        $now = $this->localNow();

        return $now->hour === $now->setTime($hour, 0)->hour;
    }

    /**
     * The user who created the organization (created_by), not updated when the ownership is transferred. For the
     * current owner use currentOwner().
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The member with the Owner role, read from the database at each call; null when nobody has it. Use this to tell or
     * mail the owner, never owner().
     */
    public function currentOwner(): ?User
    {
        return $this->members()->wherePivot('role', OrganizationRole::Owner->value)->first();
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function getMemberRole(User|int $user): ?OrganizationRole
    {
        $member = $this->members()->where('user_id', $user instanceof User ? $user->id : $user)->first();

        return $member ? OrganizationRole::from($member->pivot->getAttribute('role')) : null;
    }

    public function isOwner(User|int $user): bool
    {
        return $this->getMemberRole($user) === OrganizationRole::Owner;
    }

    public function isAdminOrOwner(User $user): bool
    {
        $role = $this->getMemberRole($user);

        return $role === OrganizationRole::Owner || $role === OrganizationRole::Admin;
    }

    /** Check whether the given user is a member of this organization. */
    public function hasMember(User $user): bool
    {
        return $this->members()->where('user_id', $user->id)->exists();
    }

    /**
     * Whether an invoice of this organization has left Draft: its exchange rate is relative to the current currency, so the currency is locked.
     */
    public function hasIssuedInvoices(): bool
    {
        return Invoice::forOrganization($this->getKey())->where('status', '!=', InvoiceStatus::Draft->value)->exists();
    }

    /**
     * All invitations (any status) sent for this organization.
     *
     * @return HasMany<OrganizationInvite, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvite::class);
    }

    /**
     * @return HasMany<Deal, $this>
     */
    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    /**
     * @return HasMany<Pipeline, $this>
     */
    public function pipelines(): HasMany
    {
        return $this->hasMany(Pipeline::class);
    }

    /**
     * The pipeline the board and new deals use until several pipelines exist (P3): the oldest one.
     *
     * @return HasOne<Pipeline, $this>
     */
    public function defaultPipeline(): HasOne
    {
        return $this->hasOne(Pipeline::class)->oldestOfMany();
    }

    /**
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /**
     * @return HasMany<Company, $this>
     */
    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    /**
     * @return HasMany<CompanyType, $this>
     */
    public function companyTypes(): HasMany
    {
        return $this->hasMany(CompanyType::class);
    }

    /**
     * @return HasMany<Segment, $this>
     */
    public function segments(): HasMany
    {
        return $this->hasMany(Segment::class);
    }

    /**
     * Check if a pending (non-expired) invite already exists for the given email.
     * Used to prevent duplicate invitations.
     */
    public function hasPendingInviteFor(string $email): bool
    {
        return $this->invitations()
            ->whereEmailIgnoringCase($email)
            ->where('status', InviteStatus::Pending)
            ->where('expires_at', '>', now())
            ->exists();
    }

    /**
     * Marks this organization's pending invitations to the address whose expiry has passed as expired, so a new invitation can be created.
     */
    public function expireStalePendingInvitesFor(string $email): void
    {
        $this->invitations()
            ->whereEmailIgnoringCase($email)
            ->where('status', InviteStatus::Pending)
            ->where('expires_at', '<=', now())
            ->update(['status' => InviteStatus::Expired]);
    }

    /**
     * Delete every invitation of this organization sent to the user's email, whatever the case.
     */
    public function deleteInvitesFor(User $user): void
    {
        $this->invitations()->whereEmailIgnoringCase($user->email)->get()->each->delete();
    }
}
