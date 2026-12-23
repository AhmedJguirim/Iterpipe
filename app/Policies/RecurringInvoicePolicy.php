<?php

namespace App\Policies;

use App\Models\User;

/**
 * See TenantModelPolicy for what each role can do: every role sees recurring invoice templates, members, admins and the
 * owner create and update them, only admins and the owner delete them. Exporting is for admins and the owner.
 */
class RecurringInvoicePolicy extends TenantModelPolicy
{
    protected array $manageAbilities = ['delete', 'restore', 'deleteAny', 'restoreAny', 'export'];

    public function export(User $user): bool
    {
        return $this->can($user, 'export', null);
    }
}
