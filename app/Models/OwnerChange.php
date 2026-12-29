<?php

namespace App\Models;

use App\Enums\OwnerChangeType;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\OwnerChangeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of the owner of a contact, a company or a deal: exactly one of `contact_id`, `company_id` and `deal_id` is
 * set. Written only by `OwnerChangeRecorder::record()`. A deleted user leaves their columns empty, the history stays.
 */
class OwnerChange extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<OwnerChangeFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'organization_id',
        'contact_id',
        'company_id',
        'deal_id',
        'type',
        'from_user_id',
        'to_user_id',
        'changed_by',
        'changed_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => OwnerChangeType::class,
            'changed_at' => 'datetime',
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
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Deal, $this>
     */
    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
