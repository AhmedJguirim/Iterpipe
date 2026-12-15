<?php

namespace App\Policies;

use App\Models\User;

/**
 * The catalog items are offered on the lines of every invoice and quote of the organization, so changing them needs an
 * admin or the owner; every role can see them. See TenantModelPolicy.
 */
class CatalogItemPolicy extends TenantModelPolicy
{
    protected array $editAbilities = [];

    protected array $manageAbilities = ['create', 'update', 'updateAny', 'replicate', 'reorder', 'delete', 'restore', 'deleteAny', 'restoreAny', 'export'];

    /**
     * Exporting is for admins and the owner.
     */
    public function export(User $user): bool
    {
        return $this->can($user, 'export', null);
    }
}
