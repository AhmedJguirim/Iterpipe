<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\HasOwner;
use App\Observers\AssignmentObserver;
use App\Observers\TaskObserver;
use App\Support\LocalTime;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy([TaskObserver::class, AssignmentObserver::class])]
class Task extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    use HasOwner;
    use SoftDeletes;

    protected $fillable = [
        'organization_id',
        'contact_id',
        'deal_id',
        'title',
        'due_at',
        'type',
        'priority',
        'notes',
        'status',
        'completed_at',
        'created_by',
        'owner_id',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'deleted_at' => 'datetime',
            'type' => TaskType::class,
            'priority' => TaskPriority::class,
            'status' => TaskStatus::class,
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
     * @return BelongsTo<Deal, $this>
     */
    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    /**
     * The stage whose automatic task this is; null for a task written by a person.
     *
     * @return BelongsTo<PipelineStage, $this>
     */
    public function createdByStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'created_by_stage_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query
            ->where('status', TaskStatus::Pending)
            ->whereNotNull('due_at')
            ->where('due_at', '<', now());
    }

    public function scopeDueThisWeek(Builder $query): Builder
    {
        return $query->whereBetween('due_at', LocalTime::period('week'));
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', TaskStatus::Done);
    }

    public function isOverdue(): bool
    {
        return $this->status === TaskStatus::Pending
            && filled($this->due_at)
            && $this->due_at->isPast();
    }
}
