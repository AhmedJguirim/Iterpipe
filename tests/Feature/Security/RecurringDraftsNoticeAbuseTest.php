<?php

use App\Enums\OrganizationRole;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\User;
use App\Services\Invoices\RecurringDraftsNotice;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));

    [$this->olivia, $this->adam, $this->mia, $this->gina] = User::factory()->count(4)->create()->all();

    $this->acme = Organization::factory()->create(['name' => 'Acme', 'timezone' => 'UTC', 'created_by' => $this->olivia->id]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'timezone' => 'UTC', 'created_by' => $this->gina->id]);

    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->adam, ['role' => OrganizationRole::Admin->value]);
    $this->acme->members()->attach($this->olivia, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->gina, ['role' => OrganizationRole::Owner->value]);

    $template = RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'next_issue_on' => '2027-02-01']);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id]);

    $this->membership = fn (User $user) => DB::table('organization_user')
        ->where('organization_id', $this->acme->id)
        ->where('user_id', $user->id);

    $this->whileCreating = function (Closure $change): void {
        Invoice::created(fn () => $change());
    };

    $this->run = function (): array {
        $code = Artisan::call('invoices:generate-recurring');

        return [$code, trim(Artisan::output())];
    };

    $this->rowCounts = fn (): array => collect(['olivia', 'adam', 'mia', 'gina'])
        ->mapWithKeys(fn (string $name): array => [$name => DatabaseNotification::query()->where('notifiable_id', $this->{$name}->id)->count()])
        ->filter()
        ->all();
});

test('the recipient is read again after the drafts were created', function (string $change, array $rows) {
    ($this->whileCreating)(function () use ($change): void {
        match ($change) {
            'nothing changes' => null,
            'ownership moves to Adam' => [
                ($this->membership)($this->adam)->update(['role' => OrganizationRole::Owner->value]),
                ($this->membership)($this->olivia)->update(['role' => OrganizationRole::Admin->value]),
            ],
            'Adam becomes owner and Olivia is removed' => [
                ($this->membership)($this->adam)->update(['role' => OrganizationRole::Owner->value]),
                ($this->membership)($this->olivia)->delete(),
            ],
            'Olivia is removed and nobody is owner' => ($this->membership)($this->olivia)->delete(),
            'Olivia becomes a viewer and nobody is owner' => ($this->membership)($this->olivia)->update(['role' => OrganizationRole::Viewer->value]),
            'Acme is deleted' => DB::table('organizations')->where('id', $this->acme->id)->update(['deleted_at' => now()]),
            'the owner may not see invoices' => Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $user->is($this->olivia) && $ability === 'viewAny' && ($arguments[0] ?? null) === Invoice::class ? false : null),
        };
    });

    [$code, $output] = ($this->run)();

    expect($code)->toBe(0)
        ->and($output)->toBe('Created 1 draft invoice, skipped 0, failed 0.')
        ->and(Invoice::query()->forOrganization($this->acme->id)->count())->toBe(1)
        ->and(($this->rowCounts)())->toBe($rows);
})->with([
    ['nothing changes', ['olivia' => 1]],
    ['ownership moves to Adam', ['adam' => 1]],
    ['Adam becomes owner and Olivia is removed', ['adam' => 1]],
    ['Olivia is removed and nobody is owner', []],
    ['Olivia becomes a viewer and nobody is owner', []],
    ['Acme is deleted', []],
    ['the owner may not see invoices', []],
]);

test('the name and the link are read again after the drafts were created', function () {
    ($this->whileCreating)(fn () => DB::table('organizations')->where('id', $this->acme->id)->update(['name' => 'Acme Studio', 'slug' => 'acme-studio-renamed']));

    ($this->run)();

    $data = DatabaseNotification::query()->where('notifiable_id', $this->olivia->id)->sole()->data;

    expect($data['body'])->toStartWith('Created from the recurring invoices of Acme Studio.')
        ->and($data['actions'][0]['url'])->toContain('/admin/acme-studio-renamed/invoices');
});

test('no draft means no notification', function () {
    app(RecurringDraftsNotice::class)->send($this->acme, 0, 0);

    expect(($this->rowCounts)())->toBe([]);
});

test('the founder who left is not told', function () {
    ($this->membership)($this->adam)->update(['role' => OrganizationRole::Owner->value]);
    ($this->membership)($this->olivia)->delete();

    ($this->run)();

    expect($this->acme->refresh()->created_by)->toBe($this->olivia->id)
        ->and(($this->rowCounts)())->toBe(['adam' => 1]);
});

test('the organization name is shown as typed', function () {
    $this->acme->update(['name' => '<a href="https://evil.test">Acme</a>']);

    [, $output] = ($this->run)();

    $body = DatabaseNotification::query()->where('notifiable_id', $this->olivia->id)->sole()->data['body'];

    expect($body)->toContain('&lt;a href="https://evil.test"&gt;Acme&lt;/a&gt;')
        ->and($body)->not->toContain('<a')
        ->and($output)->not->toContain('evil.test');
});

test('the context of another organization is not used and is given back', function () {
    app(TenantContext::class)->set($this->globex->id);

    app(RecurringDraftsNotice::class)->send($this->acme, 1, 0);

    expect(($this->rowCounts)())->toBe(['olivia' => 1])
        ->and(app(TenantContext::class)->id())->toBe($this->globex->id);
});
