<?php

namespace App\Models;

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Models\Concerns\BelongsToOrganization;
use App\Observers\ActivityObserver;
use Database\Factories\ActivityFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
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
}
