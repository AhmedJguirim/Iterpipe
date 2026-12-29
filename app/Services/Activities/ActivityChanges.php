<?php

namespace App\Services\Activities;

use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\User;
use App\Support\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Edits and deletes a logged activity. The contact row is locked before the activity (same order as ContactEraser and ContactMerger), so an edit never
 * writes text back on a contact that was erased meanwhile. Returns false, with nothing written, when the activity is gone, may no longer be changed, or would become an Email.
 * An edit is also refused when the content of the activity changed since the edit window was opened.
 */
final class ActivityChanges
{
    /**
     * The only columns an edit writes: never the author, the organization or the links.
     *
     * @var list<string>
     */
    public const array EDITABLE = ['type', 'occurred_at', 'duration_minutes', 'subject', 'notes', 'outcome', 'call_result', 'meeting_result'];

    /**
     * Identifies the stored content of an activity, to detect a change made after an edit window was opened. The activity must come from the database.
     */
    public static function version(Activity $activity): string
    {
        $content = array_map(fn (string $column): mixed => $activity->getRawOriginal($column), self::EDITABLE);

        return hash('sha256', json_encode([$activity->getKey(), ...$content], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $data  A column left out (its field was hidden) is stored as null.
     * @param  string|null  $openedVersion  The version() of the activity when the edit window was opened. Null: the caller has no window, nothing is compared.
     */
    public function update(Activity $activity, array $data, User $user, ?string $openedVersion = null): bool
    {
        if (in_array($data['type'] ?? null, [ActivityType::Email, ActivityType::Email->value], true)) {
            return false;
        }

        return DB::transaction(function () use ($activity, $data, $user, $openedVersion): bool {
            $locked = $this->lock($activity, $user, 'update');

            if ($locked === null || ($openedVersion !== null && ! hash_equals(self::version($locked), $openedVersion))) {
                return false;
            }

            return $locked->update(collect(self::EDITABLE)->mapWithKeys(fn (string $column): array => [$column => $data[$column] ?? null])->all());
        });
    }

    public function delete(Activity $activity, User $user): bool
    {
        $deleted = DB::transaction(function () use ($activity, $user): ?Activity {
            $locked = $this->lock($activity, $user, 'delete');

            return $locked?->delete() ? $locked : null;
        });

        if ($deleted === null) {
            return false;
        }

        SecurityLog::info('activity.deleted', $user, [
            'activity_id' => $deleted->id,
            'type' => $deleted->type->value,
            'author_id' => $deleted->user_id,
            'contact_id' => $deleted->contact_id,
            'deal_id' => $deleted->deal_id,
            'company_id' => $deleted->company_id,
        ]);

        return true;
    }

    private function lock(Activity $activity, User $user, string $ability): ?Activity
    {
        if ($activity->contact_id !== null) {
            Contact::withTrashed()->forOrganization($activity->organization_id)->whereKey($activity->contact_id)->lockForUpdate()->first();
        }

        $locked = Activity::forOrganization($activity->organization_id)->whereKey($activity->getKey())->lockForUpdate()->first();

        if ($locked === null || $locked->contact_id !== $activity->contact_id) {
            return null;
        }

        $user->forgetRoles();

        return Gate::forUser($user)->allows($ability, $locked) ? $locked : null;
    }
}
