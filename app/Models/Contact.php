<?php

namespace App\Models;

use App\Enums\ContactStatus;
use App\Enums\LeadSource;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\EnforcesUniqueCustomFieldValues;
use App\Models\Concerns\HasCustomFieldValues;
use App\Models\Concerns\HasOwner;
use App\Models\Concerns\PreventsForceDeletion;
use App\Models\Concerns\RecordsOwnerChanges;
use App\Observers\AssignmentObserver;
use App\Observers\ContactObserver;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

#[ObservedBy([ContactObserver::class, AssignmentObserver::class])]
class Contact extends Model
{
    use BelongsToOrganization;
    use EnforcesUniqueCustomFieldValues;
    use HasCustomFieldValues;

    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    use HasOwner;
    use PreventsForceDeletion;
    use RecordsOwnerChanges;
    use SoftDeletes;

    protected $fillable = [
        'organization_id',
        'name',
        'email',
        'do_not_email',
        'status',
        'phone',
        'lead_source',
        'owner_id',
        'custom_field_values',
    ];

    protected function casts(): array
    {
        return [
            'do_not_email' => 'boolean',
            'status' => ContactStatus::class,
            'lead_source' => LeadSource::class,
            'merged_at' => 'datetime',
            'erased_at' => 'datetime',
            'merge_snapshot' => 'array',
        ];
    }

    public function isMerged(): bool
    {
        return $this->merged_into_id !== null;
    }

    public function isErased(): bool
    {
        return $this->erased_at !== null;
    }

    /**
     * The user who erased this contact's personal data (null when it was not erased or that user was deleted).
     *
     * @return BelongsTo<User, $this>
     */
    public function erasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'erased_by_id');
    }

    /**
     * The contact this one was merged into.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function mergedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merged_by_id');
    }

    /**
     * Emails are optional; a blank one is stored as null. Others are stored trimmed and in lowercase, so letter case
     * can't create duplicate contacts.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => blank($value) ? null : mb_strtolower(trim($value)),
        );
    }

    public function scopeActiveClients(Builder $query): Builder
    {
        return $query->where('status', ContactStatus::ActiveClient->value);
    }

    /** @return Collection<int, CustomField> */
    public function customFieldDefinitions(): Collection
    {
        return CustomField::query()
            ->withoutGlobalScopes()
            ->withoutTrashed()
            ->where('organization_id', $this->organization_id)
            ->orderBy('order')
            ->get();
    }

    /**
     * @return BelongsToMany<Company, $this>
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)->withTimestamps();
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'contact_tag');
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /**
     * @return HasMany<Deal, $this>
     */
    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * @return BelongsToMany<Segment, $this>
     */
    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(Segment::class)->withTimestamps();
    }

    /**
     * The ids of every contact merged into this one, directly or through a chain, deepest first.
     *
     * @return list<int>
     */
    public function mergedInIds(): array
    {
        $visited = [$this->id => true];
        $levels = [];
        $frontier = [$this->id];

        while ($frontier !== []) {
            $next = self::withTrashed()
                ->forOrganization($this->organization_id)
                ->whereIn('merged_into_id', $frontier)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->reject(fn (int $id): bool => isset($visited[$id]))
                ->all();

            foreach ($next as $id) {
                $visited[$id] = true;
            }

            if ($next !== []) {
                $levels[] = $next;
            }

            $frontier = $next;
        }

        return array_merge(...array_reverse($levels ?: [[]]));
    }
}
