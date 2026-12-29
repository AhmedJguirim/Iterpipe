<?php

namespace App\Policies;

use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * See TenantModelPolicy for what each role can do. Exporting activities is for admins and the owner.
 *
 * Editing and deleting: admins and the owner for every activity, a member only for the ones they logged, a viewer for
 * none. A stored Email is locked for everyone (it may be the only copy of a mail that was sent), and so is the activity
 * of a merged or erased contact.
 */
class ActivityPolicy extends TenantModelPolicy
{
    protected array $manageAbilities = ['delete', 'restore', 'deleteAny', 'restoreAny', 'export'];

    public function update(User $user, Model $record): bool
    {
        return $this->canChange($user, $record);
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->canChange($user, $record);
    }

    public function export(User $user): bool
    {
        return $this->can($user, 'export', null);
    }

    private function canChange(User $user, Model $record): bool
    {
        $role = $this->roleOf($user, $record);

        if (! $record instanceof Activity || $role === null) {
            return false;
        }

        $isAuthor = $record->user_id !== null && (int) $record->user_id === $user->getKey();

        if (! $role->canManage() && ! ($role->canEdit() && $isAuthor)) {
            return false;
        }

        if ($record->getRawOriginal('type') === ActivityType::Email->value) {
            return false;
        }

        $contact = $record->linkedContact;

        if ($contact === null) {
            return $record->contact_id === null;
        }

        return ! $contact->isMerged() && ! $contact->isErased();
    }
}
