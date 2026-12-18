<?php

namespace App\Models;

use Database\Factories\CalendarFeedFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A user's private calendar feed of open tasks in one organization. Only the SHA-256 hash of the token is stored.
 * It has no organization scope: it is looked up by token before any tenant is known.
 *
 * @property int $id
 * @property int $user_id
 * @property int $organization_id
 * @property string $token_hash
 * @property Carbon|null $last_used_at
 */
class CalendarFeed extends Model
{
    /** @use HasFactory<CalendarFeedFactory> */
    use HasFactory;

    public const MAX_EVENTS = 1000;

    public const PAST_DAYS = 90;

    public const FUTURE_DAYS = 365;

    public const MAX_ISSUES_PER_HOUR = 10;

    protected $fillable = [
        'user_id',
        'organization_id',
        'token_hash',
        'last_used_at',
    ];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Generate a unique, unguessable 64-character token (plain: it only lives in the feed URL). */
    public static function generateToken(): string
    {
        return Str::random(64);
    }

    /** The SHA-256 hex digest (64 characters) of a plain token: the only form stored in the table. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Find the feed whose stored hash matches the plain token of a feed URL. */
    public static function findByToken(string $token): ?self
    {
        return static::query()->where('token_hash', static::hashToken($token))->first();
    }

    /**
     * Create or replace the user's feed in the organization and return the plain token.
     * One atomic upsert, so two tabs never hit the unique index; the old URL is dead at once.
     */
    public static function issueFor(User $user, Organization $organization): string
    {
        $token = static::generateToken();

        static::query()->upsert(
            [[
                'user_id' => $user->getKey(),
                'organization_id' => $organization->getKey(),
                'token_hash' => static::hashToken($token),
                'last_used_at' => null,
            ]],
            ['user_id', 'organization_id'],
            ['token_hash', 'last_used_at'],
        );

        return $token;
    }

    /** The full feed URL for a plain token. */
    public static function feedUrl(string $token): string
    {
        return route('calendar.feed', ['token' => $token]);
    }

    /** Delete the user's feed in the organization (the URL stops working at once) and return how many rows went. */
    public static function deleteFor(int $userId, int $organizationId): int
    {
        return static::query()->where('user_id', $userId)->where('organization_id', $organizationId)->delete();
    }
}
