<?php

namespace App\Policies;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

class OrganizationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Organization $organization): bool
    {
        return $organization->hasMember($user);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Organization $organization): bool
    {
        return $organization->isOwner($user);
    }

    public function delete(User $user, Organization $organization): bool
    {
        return $organization->isOwner($user) && ! $organization->personal_team;
    }

    public function manageMembers(User $user, Organization $organization): bool
    {
        return $organization->isAdminOrOwner($user);
    }

    /**
     * Export the tables of the Reports page: admins and the owner (PO, Q3).
     */
    public function exportReports(User $user, Organization $organization): bool
    {
        return $organization->isAdminOrOwner($user);
    }

    /**
     * Export the Team activity table: admins and the owner get the global report, a member only their own row (PO, 2026-12-19).
     */
    public function exportTeamActivity(User $user, Organization $organization): bool
    {
        return in_array($organization->getMemberRole($user), [OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member], true);
    }

    /**
     * Exporting everything in the organization as one archive: the owner only (FEAT-221).
     */
    public function export(User $user): bool
    {
        $id = app(TenantContext::class)->id();

        return $id !== null && $user->roleIn($id) === OrganizationRole::Owner;
    }

    public function transferOwnership(User $user, Organization $organization): bool
    {
        return $organization->isOwner($user);
    }

    public function removeMember(User $user, Organization $organization, User $member): bool
    {
        if ($member->id === $user->id) {
            return false;
        }

        if ($organization->isOwner($member)) {
            return false;
        }

        return $organization->isAdminOrOwner($user);
    }

    public function changeRole(User $user, Organization $organization, User $member): bool
    {
        if ($member->id === $user->id) {
            return false;
        }

        if ($organization->isOwner($member)) {
            return false;
        }

        return $organization->isAdminOrOwner($user);
    }
}
