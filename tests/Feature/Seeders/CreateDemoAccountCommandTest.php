<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Hash;

/**
 * Runs the command with the password typed at the hidden prompts.
 *
 * @param  array<string, string>  $options
 */
function createDemoAccount(object $test, string $email, string $password = 'Demo-password-2026', ?string $confirmation = null, array $options = []): int
{
    return $test->artisan('demo:create-account', ['name' => 'Jane Demo', 'email' => $email, ...$options])
        ->expectsQuestion('Password', $password)
        ->expectsQuestion('Confirm the password', $confirmation ?? $password)
        ->run();
}

/**
 * Counts rows of a tenant-scoped model in one organization.
 *
 * @param  class-string<Contact|Deal>  $model
 */
function demoCount(Organization $organization, string $model): int
{
    return app(TenantContext::class)->run($organization->id, fn (): int => $model::query()->count());
}

test('it creates a verified login owning a workspace filled with the demo data', function () {
    expect(createDemoAccount($this, 'jane@acme.test'))->toBe(0);

    $user = User::query()->where('email', 'jane@acme.test')->sole();
    $organization = $user->personalOrganization();
    $roles = $organization->members()->pluck('organization_user.role', 'email');

    expect(Hash::check('Demo-password-2026', $user->password))->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->onboarding_completed)->toBeTrue()
        ->and(demoCount($organization, Contact::class))->toBe(20)
        ->and(demoCount($organization, Deal::class))->toBe(19)
        ->and($roles->sort()->values()->all())->toBe([OrganizationRole::Admin->value, OrganizationRole::Member->value, OrganizationRole::Owner->value])
        ->and($roles->keys()->reject(fn (string $email): bool => $email === 'jane@acme.test')->every(fn (string $email): bool => str_ends_with($email, '@demo.invalid')))->toBeTrue();
});

test('the workspace of a demo account is on the free plan', function () {
    createDemoAccount($this, 'jane@acme.test');

    expect(User::query()->where('email', 'jane@acme.test')->sole()->personalOrganization()->plan)->toBe(OrganizationPlan::Free);
});

test('it creates none of the dev seed accounts with known passwords', function () {
    createDemoAccount($this, 'jane@acme.test');

    expect(User::query()->where('email', 'like', '%@example.com')->count())->toBe(0)
        ->and(User::query()->where('email', 'like', '%@demo.invalid')->get()->every(fn (User $teammate): bool => ! Hash::check('password', $teammate->password)))->toBeTrue();
});

test('two demo accounts get their own copy of the demo data', function () {
    createDemoAccount($this, 'jane@acme.test');
    createDemoAccount($this, 'john@acme.test');

    $organizations = User::query()->whereIn('email', ['jane@acme.test', 'john@acme.test'])->get()->map->personalOrganization();

    expect($organizations->map(fn (Organization $organization): int => demoCount($organization, Contact::class))->all())->toBe([20, 20])
        ->and($organizations->map->id->unique())->toHaveCount(2);
});

test('it creates nothing when the input is invalid', function (string $email, string $password, string $confirmation) {
    User::factory()->create(['email' => 'taken@acme.test']);
    $users = User::query()->count();

    expect(createDemoAccount($this, $email, $password, $confirmation))->toBe(1)
        ->and(User::query()->count())->toBe($users)
        ->and(Organization::query()->count())->toBe(0);
})->with([
    'email taken' => ['taken@acme.test', 'Demo-password-2026', 'Demo-password-2026'],
    'not an email' => ['not-an-email', 'Demo-password-2026', 'Demo-password-2026'],
    'passwords differ' => ['jane@acme.test', 'Demo-password-2026', 'Other-password-2026'],
    'password too short' => ['jane@acme.test', 'short', 'short'],
]);

test('it stores the email lower-case and prints it that way', function () {
    expect(createDemoAccount($this, 'Jane@Acme.test'))->toBe(0);

    expect(User::query()->where('email', 'jane@acme.test')->count())->toBe(1)
        ->and(User::query()->where('email', 'Jane@Acme.test')->count())->toBe(0);
});

test('it refuses an address that is taken in another case', function () {
    User::factory()->create(['email' => 'taken@acme.test']);
    $users = User::query()->count();

    expect(createDemoAccount($this, 'TAKEN@acme.test'))->toBe(1)
        ->and(User::query()->count())->toBe($users);
});

test('it refuses an address stored with capitals and says so', function () {
    User::factory()->create(['email' => 'Ann.Lee@Example.com']);
    $users = User::query()->count();

    $this->artisan('demo:create-account', ['name' => 'Jane Demo', 'email' => 'ann.lee@example.com'])
        ->expectsQuestion('Password', 'Demo-password-2026')
        ->expectsQuestion('Confirm the password', 'Demo-password-2026')
        ->expectsOutputToContain('The email has already been taken.')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe($users);
});

test('it creates a TND demo workspace with every invoice in TND', function () {
    $this->artisan('demo:create-account', ['name' => 'Jane Demo', 'email' => 'jane@acme.test', '--currency' => 'TND'])
        ->expectsQuestion('Password', 'Demo-password-2026')
        ->expectsQuestion('Confirm the password', 'Demo-password-2026')
        ->expectsOutputToContain('owns the workspace "Jane Demo\'s Workspace" (currency TND).')
        ->assertExitCode(0);

    $organization = User::query()->where('email', 'jane@acme.test')->sole()->personalOrganization();
    $invoices = app(TenantContext::class)->run($organization->id, fn () => Invoice::query()->get());
    $issued = $invoices->where('status', '!=', InvoiceStatus::Draft);
    $drafts = $invoices->where('status', InvoiceStatus::Draft);

    expect($organization->fresh()->currency)->toBe(Currency::Tnd)
        ->and($invoices)->not->toBeEmpty()
        ->and($invoices->every(fn (Invoice $invoice): bool => $invoice->currency === Currency::Tnd))->toBeTrue()
        ->and($issued)->not->toBeEmpty()
        ->and($issued->every(fn (Invoice $invoice): bool => $invoice->exchange_rate === '1.00000000'))->toBeTrue()
        ->and($drafts->every(fn (Invoice $invoice): bool => $invoice->exchange_rate === null))->toBeTrue()
        ->and(demoCount($organization, Contact::class))->toBe(20)
        ->and(demoCount($organization, Deal::class))->toBe(19);
});

test('the currency option is case-insensitive and trimmed', function (string $given, Currency $stored) {
    expect(createDemoAccount($this, 'jane@acme.test', options: ['--currency' => $given]))->toBe(0)
        ->and(User::query()->where('email', 'jane@acme.test')->sole()->personalOrganization()->fresh()->currency)->toBe($stored);
})->with([
    'lower-case' => ['tnd', Currency::Tnd],
    'mixed case' => ['Eur', Currency::Eur],
    'padded' => [' gbp ', Currency::Gbp],
]);

test('without the option the workspace keeps the default currency', function () {
    $this->artisan('demo:create-account', ['name' => 'Jane Demo', 'email' => 'jane@acme.test'])
        ->expectsQuestion('Password', 'Demo-password-2026')
        ->expectsQuestion('Confirm the password', 'Demo-password-2026')
        ->expectsOutputToContain('(currency USD).')
        ->assertExitCode(0);

    $organization = User::query()->where('email', 'jane@acme.test')->sole()->personalOrganization();
    $invoices = app(TenantContext::class)->run($organization->id, fn () => Invoice::query()->get());

    expect($organization->fresh()->currency)->toBe(Currency::Usd)
        ->and($invoices->every(fn (Invoice $invoice): bool => $invoice->currency === Currency::Usd))->toBeTrue();
});

test('an unknown currency is refused before the password is asked and nothing is created', function (string $given) {
    $users = User::query()->count();

    $this->artisan('demo:create-account', ['name' => 'Jane Demo', 'email' => 'jane@acme.test', '--currency' => $given])
        ->expectsOutputToContain('The currency must be one of: USD, EUR, GBP, CAD, AUD, TND.')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe($users)
        ->and(Organization::query()->count())->toBe(0);
})->with([
    'unknown code' => ['XYZ'],
    'empty' => [''],
    'trailing junk' => ['TND1'],
    'sql' => ["TND'; DROP TABLE users; --"],
]);
