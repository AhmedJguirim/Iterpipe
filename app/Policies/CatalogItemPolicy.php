<?php

namespace App\Policies;

/**
 * The catalog items are offered on the lines of every invoice and quote of the organization, so changing them needs an
 * admin or the owner; every role can see them. See TenantModelPolicy.
 */
class CatalogItemPolicy extends TenantModelPolicy
{
    protected array $editAbilities = [];

    protected array $manageAbilities = ['create', 'update', 'updateAny', 'replicate', 'reorder', 'delete', 'restore', 'deleteAny', 'restoreAny'];
}
