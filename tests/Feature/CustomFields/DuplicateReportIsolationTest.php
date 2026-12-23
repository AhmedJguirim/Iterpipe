<?php

use App\Enums\OrganizationRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

beforeEach(function () {
    [$this->olivia, $this->gina, $this->uma] = User::factory()->count(3)->create()->all();

    [$this->acme, $this->globex, $this->umbrella] = collect(['Acme' => $this->olivia, 'Globex' => $this->gina, 'Umbrella' => $this->uma])
        ->map(function (User $owner, string $name): Organization {
            $organization = Organization::factory()->create(['name' => $name, 'created_by' => $owner->id]);
            $organization->members()->attach($owner, ['role' => OrganizationRole::Owner->value]);

            foreach (['Initech', 'initech'] as $companyName) {
                Company::factory()->create(['organization_id' => $organization->id, 'name' => $companyName]);
            }

            return $organization;
        })
        ->values()
        ->all();

    $salaryBand = CustomField::factory()->for($this->globex)->create(['name' => 'Salary band', 'type' => 'text', 'unique' => true]);

    foreach (range(1, 2) as $copy) {
        DB::table('contacts')->insert(storedRowOf(Contact::factory()->make([
            'organization_id' => $this->globex->id,
            'name' => 'Contact '.$copy,
            'phone' => null,
            'custom_field_values' => [$salaryBand->key => 'B2'],
        ])));
    }

    Exceptions::fake();

    $this->run = fn (): array => [Artisan::call('custom-fields:report-duplicates'), Artisan::output()];

    $this->rowCounts = fn (): array => collect(['olivia', 'gina', 'uma'])
        ->mapWithKeys(fn (string $name): array => [$name => DatabaseNotification::query()->where('notifiable_id', $this->{$name}->id)->count()])
        ->filter()
        ->all();

    $this->titlesOf = fn (string $name): array => DatabaseNotification::query()
        ->where('notifiable_id', $this->{$name}->id)
        ->get()
        ->map(fn (DatabaseNotification $notification): string => $notification->data['title'])
        ->sort()
        ->values()
        ->all();

    $this->failWriting = function (array $recipients, ?string $title = null, ?Closure $while = null): void {
        DatabaseNotification::creating(function (DatabaseNotification $notification) use ($recipients, $title, $while): void {
            if (! in_array($notification->notifiable_id, $recipients, false)) {
                return;
            }

            if (($title !== null && $notification->data['title'] !== $title) || ($while !== null && ! $while())) {
                return;
            }

            throw new RuntimeException('boom');
        });
    };

    $this->failCounting = function (Organization $organization): void {
        DB::listen(function (QueryExecuted $query) use ($organization): void {
            if (app(TenantContext::class)->id() === $organization->id && str_contains($query->sql, 'from "companies"')) {
                throw new RuntimeException('boom');
            }
        });
    };

    $this->failureLine = fn (Organization $organization): string => "Organization #{$organization->id}: the duplicate report failed, see the log.";
});

test('every organization is told and the exit code is 0 when nothing fails', function () {
    [$code, $output] = ($this->run)();

    expect($code)->toBe(0)
        ->and(($this->rowCounts)())->toBe(['olivia' => 1, 'gina' => 2, 'uma' => 1])
        ->and($output)->not->toContain('the duplicate report failed');

    Exceptions::assertNothingReported();
});

test('one failing organization does not stop the others', function (string $moment, array $rows) {
    match ($moment) {
        'counting' => ($this->failCounting)($this->globex),
        'first notification' => ($this->failWriting)([$this->gina->id], 'Duplicate values in unique fields'),
        'second notification' => ($this->failWriting)([$this->gina->id], 'Possible duplicate contacts and companies'),
    };

    [$code, $output] = ($this->run)();

    expect($code)->toBe(1)
        ->and(($this->rowCounts)())->toBe($rows)
        ->and(($this->titlesOf)('olivia'))->toBe(['Possible duplicate contacts and companies'])
        ->and(($this->titlesOf)('uma'))->toBe(['Possible duplicate contacts and companies'])
        ->and($output)->toContain(($this->failureLine)($this->globex))
        ->and(substr_count($output, 'the duplicate report failed'))->toBe(1)
        ->and($output)->toContain('Duplicate custom field values reported.')
        ->and($output)->not->toContain('boom')
        ->and($output)->not->toContain('Globex');

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'boom');
})->with([
    'the duplicates are counted' => ['counting', ['olivia' => 1, 'uma' => 1]],
    'the unique fields row is written' => ['first notification', ['olivia' => 1, 'uma' => 1]],
    'the possible duplicates row is written' => ['second notification', ['olivia' => 1, 'gina' => 1, 'uma' => 1]],
]);

test('two failing organizations get one line and one report each', function () {
    ($this->failWriting)([$this->olivia->id, $this->gina->id]);

    [$code, $output] = ($this->run)();

    expect($code)->toBe(1)
        ->and(($this->rowCounts)())->toBe(['uma' => 1])
        ->and($output)->toContain(($this->failureLine)($this->acme))
        ->and($output)->toContain(($this->failureLine)($this->globex))
        ->and(substr_count($output, 'the duplicate report failed'))->toBe(2);

    Exceptions::assertReportedCount(2);
});

test('the next run reports the organization that failed', function () {
    $firstRun = true;

    ($this->failWriting)([$this->gina->id], while: function () use (&$firstRun): bool {
        return $firstRun;
    });

    [$code] = ($this->run)();

    expect($code)->toBe(1)
        ->and(($this->rowCounts)())->not->toHaveKey('gina');

    $firstRun = false;

    [$code] = ($this->run)();

    expect($code)->toBe(0)
        ->and(($this->rowCounts)()['gina'])->toBe(2);
});

test('the tenant context does not stay on the failed organization', function () {
    ($this->failCounting)($this->umbrella);

    [$code] = ($this->run)();

    expect($code)->toBe(1)
        ->and(app(TenantContext::class)->id())->toBeNull();
});
