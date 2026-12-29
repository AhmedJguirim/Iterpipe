<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Models\Activity;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\LostReason;
use App\Models\Organization;
use App\Models\PipelineStage;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Policies\CatalogItemPolicy;
use App\Policies\CompanyCustomFieldPolicy;
use App\Policies\CompanyPolicy;
use App\Policies\CompanyTypePolicy;
use App\Policies\ContactPolicy;
use App\Policies\CustomFieldPolicy;
use App\Policies\DealPolicy;
use App\Policies\EmailTemplatePolicy;
use App\Policies\InvoicePolicy;
use App\Policies\LostReasonPolicy;
use App\Policies\PipelineStagePolicy;
use App\Policies\QuotePolicy;
use App\Policies\RecurringInvoicePolicy;
use App\Policies\SegmentPolicy;
use App\Policies\TagPolicy;
use App\Policies\TaskPolicy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The model, whether its definition needs an admin for create and update, and its policy.
 *
 * @return array<string, array{0: class-string, 1: bool, 2: class-string}>
 */
function authorizationModels(): array
{
    return [
        'contact' => [Contact::class, false, ContactPolicy::class],
        'company' => [Company::class, false, CompanyPolicy::class],
        'company type' => [CompanyType::class, true, CompanyTypePolicy::class],
        'custom field' => [CustomField::class, true, CustomFieldPolicy::class],
        'company custom field' => [CompanyCustomField::class, true, CompanyCustomFieldPolicy::class],
        'pipeline stage' => [PipelineStage::class, true, PipelineStagePolicy::class],
        'lost reason' => [LostReason::class, true, LostReasonPolicy::class],
        'catalog item' => [CatalogItem::class, true, CatalogItemPolicy::class],
        'email template' => [EmailTemplate::class, true, EmailTemplatePolicy::class],
        'tag' => [Tag::class, false, TagPolicy::class],
        'segment' => [Segment::class, false, SegmentPolicy::class],
        'deal' => [Deal::class, false, DealPolicy::class],
        'task' => [Task::class, false, TaskPolicy::class],
        'invoice' => [Invoice::class, false, InvoicePolicy::class],
        'quote' => [Quote::class, false, QuotePolicy::class],
        'recurring invoice' => [RecurringInvoice::class, false, RecurringInvoicePolicy::class],
        'activity' => [Activity::class, false, ActivityPolicy::class],
    ];
}

function authorizationRecord(string $model, Organization $organization): Model
{
    $attributes = $model === Activity::class ? ['type' => ActivityType::Note] : [];

    return $model::factory()->create(['organization_id' => $organization->id, ...$attributes]);
}

/** @return Generator<string, array{0: string, 1: string, 2: OrganizationRole, 3: bool}> */
function authorizationMatrix(): Generator
{
    foreach (authorizationModels() as $name => [$model, $definition]) {
        foreach (OrganizationRole::cases() as $role) {
            $edit = $role->canEdit();
            $manage = $role->canManage();

            $expected = [
                'viewAny' => true,
                'view' => true,
                'create' => $definition ? $manage : $edit,
                'update' => $definition || $name === 'activity' ? $manage : $edit,
                'updateAny' => $definition ? $manage : $edit,
                'replicate' => $definition ? $manage : $edit,
                'reorder' => $definition ? $manage : $edit,
                'delete' => $manage,
                'deleteAny' => $manage,
                'restore' => $manage,
                'restoreAny' => $manage,
                'forceDelete' => false,
                'forceDeleteAny' => false,
            ];

            foreach ($expected as $ability => $allowed) {
                yield "{$role->value} {$ability} {$name}" => [$model, $ability, $role, $allowed];
            }
        }
    }
}

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = $this->owner->personalOrganization();
    app(TenantContext::class)->set($this->acme->id);

    $this->userWith = function (OrganizationRole $role, ?Organization $organization = null): User {
        $user = User::factory()->create();
        ($organization ?? $this->acme)->members()->attach($user, ['role' => $role->value]);

        return $user;
    };
});

describe('role capabilities', function () {
    it('are the ones of the matrix', function (OrganizationRole $role, bool $view, bool $edit, bool $manage) {
        expect($role->canView())->toBe($view)
            ->and($role->canEdit())->toBe($edit)
            ->and($role->canManage())->toBe($manage);
    })->with([
        'viewer' => [OrganizationRole::Viewer, true, false, false],
        'member' => [OrganizationRole::Member, true, true, false],
        'admin' => [OrganizationRole::Admin, true, true, true],
        'owner' => [OrganizationRole::Owner, true, true, true],
    ]);

    it('are read from the role of the user in the organization', function () {
        $member = ($this->userWith)(OrganizationRole::Member);

        expect($member->roleIn($this->acme->id))->toBe(OrganizationRole::Member)
            ->and($member->roleIn(Organization::factory()->create()->id))->toBeNull();
    });

    it('are looked up once for all the checks of a user', function () {
        $viewer = ($this->userWith)(OrganizationRole::Viewer);
        $contacts = Contact::factory()->count(20)->create(['organization_id' => $this->acme->id]);
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries += str_contains($query->sql, 'organization_user') ? 1 : 0;
        });

        $contacts->each(fn (Contact $contact) => Gate::forUser($viewer)->allows('update', $contact));

        expect($queries)->toBe(1);
    });

    it('can be forgotten after a role changed', function () {
        $member = ($this->userWith)(OrganizationRole::Member);
        expect(Gate::forUser($member)->allows('delete', Contact::factory()->create(['organization_id' => $this->acme->id])))->toBeFalse();

        $this->acme->members()->updateExistingPivot($member->id, ['role' => OrganizationRole::Admin->value]);
        $member->forgetRoles();

        expect($member->roleIn($this->acme->id))->toBe(OrganizationRole::Admin);
    });
});

describe('policies', function () {
    it('are found for every tenant model', function (string $model, bool $definition, string $policy) {
        expect(Gate::getPolicyFor($model))->toBeInstanceOf($policy);
    })->with(array_map(fn (array $row): array => $row, authorizationModels()));

    it('give every role the abilities of the matrix', function (string $model, string $ability, OrganizationRole $role, bool $allowed) {
        $user = ($this->userWith)($role);
        $argument = in_array($ability, ['viewAny', 'create', 'updateAny', 'deleteAny', 'restoreAny', 'forceDeleteAny', 'reorder'], true)
            ? $model
            : authorizationRecord($model, $this->acme);

        expect(Gate::forUser($user)->allows($ability, $argument))->toBe($allowed);
    })->with(authorizationMatrix());

    it('give the extra abilities to admins and the owner only', function (OrganizationRole $role, bool $allowed) {
        $user = ($this->userWith)($role);

        expect(Gate::forUser($user)->allows('import', Contact::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('import', Company::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', Contact::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', Company::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', Deal::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', Task::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', Activity::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', Invoice::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', Quote::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', RecurringInvoice::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('export', CatalogItem::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('import', CatalogItem::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('import', Deal::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('publish', authorizationRecord(Segment::class, $this->acme)))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('cancel', authorizationRecord(Invoice::class, $this->acme)))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('refund', authorizationRecord(Invoice::class, $this->acme)))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('exportReports', $this->acme))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('merge', authorizationRecord(Contact::class, $this->acme)))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('mergeAny', Contact::class))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('erase', authorizationRecord(Contact::class, $this->acme)))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('exportData', authorizationRecord(Contact::class, $this->acme)))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('merge', authorizationRecord(Company::class, $this->acme)))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('mergeAny', Company::class))->toBe($allowed);
    })->with([
        'viewer' => [OrganizationRole::Viewer, false],
        'member' => [OrganizationRole::Member, false],
        'admin' => [OrganizationRole::Admin, true],
        'owner' => [OrganizationRole::Owner, true],
    ]);

    it('lets members, admins and the owner export the team activity, and nobody else', function (OrganizationRole $role, bool $allowed) {
        $user = ($this->userWith)($role);

        expect(Gate::forUser($user)->allows('exportTeamActivity', $this->acme))->toBe($allowed);
    })->with([
        'viewer' => [OrganizationRole::Viewer, false],
        'member' => [OrganizationRole::Member, true],
        'admin' => [OrganizationRole::Admin, true],
        'owner' => [OrganizationRole::Owner, true],
    ]);

    it('refuses the team activity export to a user of another organization', function () {
        $stranger = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();

        expect(Gate::forUser($stranger)->allows('exportTeamActivity', $this->acme))->toBeFalse();
    });

    it('lets only the owner export everything, and nobody without a tenant', function (OrganizationRole $role, bool $allowed) {
        $user = ($this->userWith)($role);

        expect(Gate::forUser($user)->allows('export', Organization::class))->toBe($allowed);

        app(TenantContext::class)->set(null);

        expect(Gate::forUser($user)->allows('export', Organization::class))->toBeFalse();
    })->with([
        'viewer' => [OrganizationRole::Viewer, false],
        'member' => [OrganizationRole::Member, false],
        'admin' => [OrganizationRole::Admin, false],
        'owner' => [OrganizationRole::Owner, true],
    ]);

    it('refuses a stranger of the organization to export everything', function () {
        $stranger = User::factory()->create();

        expect(Gate::forUser($stranger)->allows('export', Organization::class))->toBeFalse();
    });

    it('refuses to erase, edit or restore an erased contact, to erase a merged one, and to export either, for every role', function (OrganizationRole $role) {
        $user = ($this->userWith)($role);
        $erased = Contact::factory()->erased()->create(['organization_id' => $this->acme->id]);
        $merged = Contact::factory()->mergedInto(authorizationRecord(Contact::class, $this->acme))->create();

        expect(Gate::forUser($user)->allows('erase', $erased))->toBeFalse()
            ->and(Gate::forUser($user)->allows('update', $erased))->toBeFalse()
            ->and(Gate::forUser($user)->allows('restore', $erased))->toBeFalse()
            ->and(Gate::forUser($user)->allows('erase', $merged))->toBeFalse()
            ->and(Gate::forUser($user)->allows('exportData', $erased))->toBeFalse()
            ->and(Gate::forUser($user)->allows('exportData', $merged))->toBeFalse();
    })->with(OrganizationRole::cases());

    it('refuses to erase a contact to a member of another organization', function () {
        $stranger = ($this->userWith)(OrganizationRole::Owner, Organization::factory()->create());

        expect(Gate::forUser($stranger)->allows('erase', authorizationRecord(Contact::class, $this->acme)))->toBeFalse();
    });

    it('refuses to export a contact\'s data to a member of another organization', function () {
        $stranger = ($this->userWith)(OrganizationRole::Owner, Organization::factory()->create());

        expect(Gate::forUser($stranger)->allows('exportData', authorizationRecord(Contact::class, $this->acme)))->toBeFalse();
    });

    it('refuses to merge contacts to a member of another organization', function () {
        $stranger = ($this->userWith)(OrganizationRole::Owner, Organization::factory()->create());

        expect(Gate::forUser($stranger)->allows('merge', authorizationRecord(Contact::class, $this->acme)))->toBeFalse()
            ->and(Gate::forUser($stranger)->allows('mergeAny', Contact::class))->toBeFalse();
    });

    it('refuses to merge companies to a member of another organization', function () {
        $stranger = ($this->userWith)(OrganizationRole::Owner, Organization::factory()->create());

        expect(Gate::forUser($stranger)->allows('merge', authorizationRecord(Company::class, $this->acme)))->toBeFalse()
            ->and(Gate::forUser($stranger)->allows('mergeAny', Company::class))->toBeFalse();
    });

    it('refuses to restore a merged company to every role, and still restores a plain trashed one for admins', function (OrganizationRole $role, bool $allowed) {
        $user = ($this->userWith)($role);
        $survivor = authorizationRecord(Company::class, $this->acme);
        $merged = Company::factory()->mergedInto($survivor)->create();
        $trashed = Company::factory()->create(['organization_id' => $this->acme->id, 'deleted_at' => now()]);

        expect(Gate::forUser($user)->allows('restore', $merged))->toBeFalse()
            ->and(Gate::forUser($user)->allows('restore', $trashed))->toBe($allowed);
    })->with([
        'viewer' => [OrganizationRole::Viewer, false],
        'member' => [OrganizationRole::Member, false],
        'admin' => [OrganizationRole::Admin, true],
        'owner' => [OrganizationRole::Owner, true],
    ]);

    it('refuses to restore a merged contact to every role, and still restores a plain trashed one for admins', function (OrganizationRole $role, bool $allowed) {
        $user = ($this->userWith)($role);
        $survivor = authorizationRecord(Contact::class, $this->acme);
        $merged = Contact::factory()->mergedInto($survivor)->create();
        $trashed = Contact::factory()->create(['organization_id' => $this->acme->id, 'deleted_at' => now()]);

        expect(Gate::forUser($user)->allows('restore', $merged))->toBeFalse()
            ->and(Gate::forUser($user)->allows('restore', $trashed))->toBe($allowed);
    })->with([
        'viewer' => [OrganizationRole::Viewer, false],
        'member' => [OrganizationRole::Member, false],
        'admin' => [OrganizationRole::Admin, true],
        'owner' => [OrganizationRole::Owner, true],
    ]);

    it('refuses to update a merged company or contact to every role, and still updates a plain trashed one by the matrix', function (OrganizationRole $role, bool $allowed) {
        $user = ($this->userWith)($role);
        $companySurvivor = authorizationRecord(Company::class, $this->acme);
        $contactSurvivor = authorizationRecord(Contact::class, $this->acme);
        $mergedCompany = Company::factory()->mergedInto($companySurvivor)->create();
        $mergedContact = Contact::factory()->mergedInto($contactSurvivor)->create();
        $trashedCompany = Company::factory()->create(['organization_id' => $this->acme->id, 'deleted_at' => now()]);
        $trashedContact = Contact::factory()->create(['organization_id' => $this->acme->id, 'deleted_at' => now()]);

        expect(Gate::forUser($user)->allows('update', $mergedCompany))->toBeFalse()
            ->and(Gate::forUser($user)->allows('update', $mergedContact))->toBeFalse()
            ->and(Gate::forUser($user)->allows('update', $trashedCompany))->toBe($allowed)
            ->and(Gate::forUser($user)->allows('update', $trashedContact))->toBe($allowed);
    })->with([
        'viewer' => [OrganizationRole::Viewer, false],
        'member' => [OrganizationRole::Member, true],
        'admin' => [OrganizationRole::Admin, true],
        'owner' => [OrganizationRole::Owner, true],
    ]);

    it('lets only admins, the owner and the creator change the status of an invoice', function () {
        $carl = ($this->userWith)(OrganizationRole::Member);
        $mia = ($this->userWith)(OrganizationRole::Member);
        $ada = ($this->userWith)(OrganizationRole::Admin);
        $vic = ($this->userWith)(OrganizationRole::Viewer);
        $stranger = ($this->userWith)(OrganizationRole::Owner, Organization::factory()->create());
        $invoice = Invoice::factory()->create(['organization_id' => $this->acme->id, 'created_by' => $carl->id]);

        foreach (['changeStatus', 'cancel'] as $ability) {
            expect(Gate::forUser($this->owner)->allows($ability, $invoice))->toBeTrue("owner {$ability}")
                ->and(Gate::forUser($ada)->allows($ability, $invoice))->toBeTrue("admin {$ability}")
                ->and(Gate::forUser($carl)->allows($ability, $invoice))->toBeTrue("creator {$ability}")
                ->and(Gate::forUser($mia)->allows($ability, $invoice))->toBeFalse("other member {$ability}")
                ->and(Gate::forUser($vic)->allows($ability, $invoice))->toBeFalse("viewer {$ability}")
                ->and(Gate::forUser($stranger)->allows($ability, $invoice))->toBeFalse("other organization {$ability}");
        }

        $this->acme->members()->updateExistingPivot($carl->id, ['role' => OrganizationRole::Viewer->value]);
        expect(Gate::forUser($carl->fresh())->allows('changeStatus', $invoice))->toBeFalse('creator demoted to viewer');

        $this->acme->members()->detach($carl->id);
        expect(Gate::forUser($carl->fresh())->allows('changeStatus', $invoice))->toBeFalse('creator removed');
    });

    it('lets only admins and the owner change the status of an invoice without a creator', function () {
        $carl = ($this->userWith)(OrganizationRole::Member);
        $ada = ($this->userWith)(OrganizationRole::Admin);
        $invoice = Invoice::factory()->create(['organization_id' => $this->acme->id, 'created_by' => null]);

        expect(Gate::forUser($this->owner)->allows('changeStatus', $invoice))->toBeTrue()
            ->and(Gate::forUser($ada)->allows('changeStatus', $invoice))->toBeTrue()
            ->and(Gate::forUser($carl)->allows('changeStatus', $invoice))->toBeFalse();
    });

    it('lets only admins, the owner and the creator change the status of a quote', function () {
        $carl = ($this->userWith)(OrganizationRole::Member);
        $mia = ($this->userWith)(OrganizationRole::Member);
        $ada = ($this->userWith)(OrganizationRole::Admin);
        $vic = ($this->userWith)(OrganizationRole::Viewer);
        $stranger = ($this->userWith)(OrganizationRole::Owner, Organization::factory()->create());
        $quote = Quote::factory()->create(['organization_id' => $this->acme->id, 'created_by' => $carl->id]);

        expect(Gate::forUser($this->owner)->allows('changeStatus', $quote))->toBeTrue('owner')
            ->and(Gate::forUser($ada)->allows('changeStatus', $quote))->toBeTrue('admin')
            ->and(Gate::forUser($carl)->allows('changeStatus', $quote))->toBeTrue('creator')
            ->and(Gate::forUser($mia)->allows('changeStatus', $quote))->toBeFalse('other member')
            ->and(Gate::forUser($vic)->allows('changeStatus', $quote))->toBeFalse('viewer')
            ->and(Gate::forUser($stranger)->allows('changeStatus', $quote))->toBeFalse('other organization');

        $this->acme->members()->updateExistingPivot($carl->id, ['role' => OrganizationRole::Viewer->value]);
        expect(Gate::forUser($carl->fresh())->allows('changeStatus', $quote))->toBeFalse('creator demoted to viewer');

        $this->acme->members()->detach($carl->id);
        expect(Gate::forUser($carl->fresh())->allows('changeStatus', $quote))->toBeFalse('creator removed');
    });

    it('lets only admins and the owner change the status of a quote without a creator', function () {
        $carl = ($this->userWith)(OrganizationRole::Member);
        $ada = ($this->userWith)(OrganizationRole::Admin);
        $quote = Quote::factory()->create(['organization_id' => $this->acme->id, 'created_by' => null]);

        expect(Gate::forUser($this->owner)->allows('changeStatus', $quote))->toBeTrue()
            ->and(Gate::forUser($ada)->allows('changeStatus', $quote))->toBeTrue()
            ->and(Gate::forUser($carl)->allows('changeStatus', $quote))->toBeFalse();
    });

    it('deny everything to a member of another organization', function (string $model, bool $definition, string $policy) {
        $globex = Organization::factory()->create();
        $stranger = ($this->userWith)(OrganizationRole::Owner, $globex);
        $record = authorizationRecord($model, $this->acme);

        foreach (['view', 'update', 'replicate', 'delete', 'restore', 'forceDelete'] as $ability) {
            expect(Gate::forUser($stranger)->allows($ability, $record))->toBeFalse("{$ability} {$model}");
        }

        foreach (['viewAny', 'create', 'updateAny', 'deleteAny', 'restoreAny', 'reorder'] as $ability) {
            expect(Gate::forUser($stranger)->allows($ability, $model))->toBeFalse("{$ability} {$model}");
        }
    })->with(authorizationModels());

    it('deny everything to a user who belongs to no organization', function () {
        $nobody = User::factory()->create();

        expect(Gate::forUser($nobody)->allows('viewAny', Contact::class))->toBeFalse()
            ->and(Gate::forUser($nobody)->allows('view', authorizationRecord(Contact::class, $this->acme)))->toBeFalse();
    });

    it('use the organization being worked in for abilities without a record', function () {
        $globex = Organization::factory()->create();
        $adminOfBoth = ($this->userWith)(OrganizationRole::Admin);
        $globex->members()->attach($adminOfBoth, ['role' => OrganizationRole::Viewer->value]);

        expect(Gate::forUser($adminOfBoth)->allows('create', Contact::class))->toBeTrue();

        app(TenantContext::class)->set($globex->id);

        expect(Gate::forUser($adminOfBoth)->allows('create', Contact::class))->toBeFalse();
    });

    it('deny the abilities without a record when no organization is being worked in', function () {
        $admin = ($this->userWith)(OrganizationRole::Admin);
        app(TenantContext::class)->set(null);

        expect(Gate::forUser($admin)->allows('viewAny', Contact::class))->toBeFalse();
    });
});
