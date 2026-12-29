<?php

namespace App\Models;

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Models\Concerns\BelongsToOrganization;
use App\Observers\ActivityObserver;
use Database\Factories\ActivityFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([ActivityObserver::class])]
class Activity extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<ActivityFactory> */
    use HasFactory;

    protected $table = 'contact_activities';

    protected $fillable = [
        'organization_id',
        'contact_id',
        'user_id',
        'type',
        'occurred_at',
        'duration_minutes',
        'subject',
        'notes',
        'outcome',
        'call_result',
        'deal_id',
        'company_id',
    ];

    protected function casts(): array
    {
        return [
            'type' => ActivityType::class,
            'outcome' => ActivityOutcome::class,
            'call_result' => CallResult::class,
            'occurred_at' => 'datetime',
            'duration_minutes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * The contact even when it is deleted, merged or erased; `contact()` only gives a live one.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function linkedContact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id')->withTrashed();
    }

    /**
     * The company even when it is deleted; `company()` only gives a live one.
     *
     * @return BelongsTo<Company, $this>
     */
    public function linkedCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Deal, $this>
     */
    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * The name shown for a linked contact or company, followed by " (deleted)" when it was deleted. An erased contact
     * is deleted too, but shows its stored placeholder name alone.
     */
    public static function linkedName(Contact|Company $record): string
    {
        if ($record instanceof Contact && $record->isErased()) {
            return $record->name;
        }

        return $record->trashed() ? "{$record->name} (deleted)" : $record->name;
    }

    public function contactLabel(): ?string
    {
        return $this->linkedContact === null ? null : self::linkedName($this->linkedContact);
    }

    public function companyLabel(): ?string
    {
        return $this->linkedCompany === null ? null : self::linkedName($this->linkedCompany);
    }

    /**
     * The author's name, marked when they are no longer a member of the activity's organization; null without an author.
     */
    public function authorLabel(): ?string
    {
        if ($this->user === null) {
            return null;
        }

        return $this->user->isMemberOf($this->organization_id)
            ? $this->user->name
            : "{$this->user->name} (no longer a member)";
    }

    /**
     * The company's own activities, its deals' and those of its live linked contacts.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeConcerningCompany(Builder $query, int $companyId): void
    {
        $query->where(function (Builder $query) use ($companyId): void {
            $query->where('company_id', $companyId)
                ->orWhereIn('deal_id', Deal::query()->select('id')->where('company_id', $companyId))
                ->orWhereIn('contact_id', Contact::query()->select('contacts.id')->whereHas('companies', fn (Builder $companies): Builder => $companies->withTrashed()->whereKey($companyId)));
        });
    }
}
