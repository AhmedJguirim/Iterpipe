<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));

    [$this->olivia, $this->adam, $this->mia, $this->vic, $this->gina] = User::factory()->count(5)->create()->all();

    $this->acme = Organization::factory()->create(['name' => 'Acme', 'timezone' => 'UTC', 'created_by' => $this->olivia->id]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'timezone' => 'UTC', 'created_by' => $this->gina->id]);

    $this->acme->members()->attach($this->vic, ['role' => OrganizationRole::Viewer->value]);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->adam, ['role' => OrganizationRole::Admin->value]);
    $this->acme->members()->attach($this->olivia, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->gina, ['role' => OrganizationRole::Owner->value]);

    $this->due = function (Organization $organization, array $attributes = []): RecurringInvoice {
        $template = RecurringInvoice::factory()->create([
            'organization_id' => $organization->id,
            'next_issue_on' => '2027-02-01',
            ...$attributes,
        ]);

        RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id]);

        return $template;
    };

    $this->run = function (): array {
        $code = Artisan::call('invoices:generate-recurring');

        return [$code, trim(Artisan::output())];
    };

    $this->rows = fn (User $user) => DatabaseNotification::query()
        ->where('notifiable_id', $user->id)
        ->orderBy('created_at')
        ->get();

    $this->invoicesOf = fn (Organization $organization) => Invoice::query()->forOrganization($organization->id)->get();

    $this->invoiced = function (RecurringInvoice $template, string $period, InvoiceStatus $status): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $template->organization_id,
            'contact_id' => $template->contact_id,
            'status' => $status,
        ]);

        $invoice->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => $period])->save();

        return $invoice;
    };
});

test('the title and the body count the drafts of the run', function (array $templates, int $created, string $title, string $extra) {
    foreach ($templates as $attributes) {
        ($this->due)($this->acme, $attributes);
    }

    ($this->run)();

    $row = ($this->rows)($this->olivia)->sole();

    expect(($this->invoicesOf)($this->acme))->toHaveCount($created)
        ->and($row->data['format'])->toBe('filament')
        ->and($row->data['title'])->toBe($title)
        ->and($row->data['body'])->toBe('Created from the recurring invoices of Acme. Nothing was sent to your clients.'.$extra)
        ->and($row->data['status'])->toBe('info')
        ->and($row->data['icon'])->toBe('heroicon-o-arrow-path')
        ->and(($this->rows)($this->adam))->toHaveCount(0)
        ->and(($this->rows)($this->mia))->toHaveCount(0)
        ->and(($this->rows)($this->vic))->toHaveCount(0)
        ->and(($this->rows)($this->gina))->toHaveCount(0);
})->with([
    'one due today' => [[[]], 1, '1 draft invoice ready to review', ''],
    'two templates' => [[[], []], 2, '2 draft invoices ready to review', ''],
    'one of them late' => [[['next_issue_on' => '2027-01-01']], 2, '2 draft invoices ready to review', ' 1 has a past date and is marked "Created late".'],
    'two of them late' => [[['starts_on' => '2026-12-01', 'next_issue_on' => '2026-12-01']], 3, '3 draft invoices ready to review', ' 2 have a past date and are marked "Created late".'],
]);

test('the button opens the recurring drafts of the organization', function () {
    ($this->due)($this->acme);
    $paused = ($this->due)($this->acme, ['paused_at' => now()]);
    $sent = ($this->invoiced)($paused, '2027-01-01', InvoiceStatus::Sent);
    $plain = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $paused->contact_id,
        'status' => InvoiceStatus::Draft,
    ]);

    ($this->run)();

    $actions = ($this->rows)($this->olivia)->sole()->data['actions'];
    $draft = ($this->invoicesOf)($this->acme)->whereNotIn('id', [$sent->id, $plain->id])->sole();

    expect($actions)->toHaveCount(1)
        ->and($actions[0]['name'])->toBe('reviewDrafts')
        ->and($actions[0]['label'])->toBe('Review drafts')
        ->and(urldecode($actions[0]['url']))->toEndWith("/admin/{$this->acme->slug}/invoices?filters[status][values][0]=draft&filters[recurring][isActive]=1");

    parse_str((string) parse_url($actions[0]['url'], PHP_URL_QUERY), $query);
    $this->actingAs($this->olivia);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->acme);

    Livewire::withQueryParams($query)->test(ListInvoices::class)
        ->assertCanSeeTableRecords([$draft])
        ->assertCanNotSeeTableRecords([$sent, $plain]);
});

test('each owner is told about their own organization', function () {
    ($this->due)($this->acme);
    ($this->due)($this->globex);
    ($this->due)($this->globex);

    ($this->run)();

    $ours = ($this->rows)($this->olivia)->sole()->data;
    $theirs = ($this->rows)($this->gina)->sole()->data;

    expect($ours['title'])->toBe('1 draft invoice ready to review')
        ->and($ours['body'])->toContain('Acme')->not->toContain('Globex')
        ->and($theirs['title'])->toBe('2 draft invoices ready to review')
        ->and($theirs['body'])->toContain('Globex')->not->toContain('Acme')
        ->and($theirs['actions'][0]['url'])->toContain("/admin/{$this->globex->slug}/invoices");
});

test('a draft is never announced twice', function () {
    ($this->due)($this->acme);

    ($this->run)();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 10:10', 'UTC'));
    ($this->run)();

    expect(($this->rows)($this->olivia))->toHaveCount(1);

    ($this->due)($this->acme);
    $this->travelTo(CarbonImmutable::parse('2027-02-01 11:10', 'UTC'));
    ($this->run)();

    $rows = ($this->rows)($this->olivia);

    expect($rows)->toHaveCount(2)
        ->and($rows->last()->data['title'])->toBe('1 draft invoice ready to review');
});

test('a run that creates no draft tells nobody', function (string $case) {
    Exceptions::fake();

    $template = ($this->due)($this->acme, match ($case) {
        'due tomorrow' => ['day_of_month' => 2, 'next_issue_on' => '2027-02-02'],
        'paused' => ['paused_at' => now()],
        default => [],
    });

    if ($case === 'blocked') {
        app(TenantContext::class)->run($this->acme->id, fn () => $template->contact->delete());
    }

    if ($case === 'month already invoiced') {
        ($this->invoiced)($template, '2027-02-01', InvoiceStatus::Sent);
    }

    if ($case === 'creation throws') {
        Invoice::creating(fn () => throw new RuntimeException('boom'));
    }

    [, $output] = ($this->run)();

    expect(DatabaseNotification::query()->count())->toBe(0)
        ->and($output)->toContain('Created 0 draft invoices')
        ->and($output)->not->toContain('the owner could not be told')
        ->and($template->refresh()->next_issue_on->toDateString())->toBe(match ($case) {
            'due tomorrow' => '2027-02-02',
            'month already invoiced' => '2027-03-01',
            default => '2027-02-01',
        });
})->with(['due tomorrow', 'paused', 'blocked', 'month already invoiced', 'creation throws']);

test('drafts are announced when another template of the run fails', function () {
    Exceptions::fake();
    $broken = ($this->due)($this->acme);
    ($this->due)($this->acme);
    Invoice::creating(function (Invoice $invoice) use ($broken): void {
        if ($invoice->recurring_invoice_id === $broken->id) {
            throw new RuntimeException('boom');
        }
    });

    [$code] = ($this->run)();

    expect($code)->toBe(1)
        ->and(($this->rows)($this->olivia)->sole()->data['title'])->toBe('1 draft invoice ready to review');
});

test('a failing notification changes nothing else', function () {
    Exceptions::fake();
    $ours = ($this->due)($this->acme);
    $theirs = ($this->due)($this->globex);
    $failing = true;
    DatabaseNotification::creating(function (DatabaseNotification $notification) use (&$failing): void {
        if ($failing && $notification->notifiable_id === $this->olivia->id) {
            throw new RuntimeException('boom');
        }
    });

    [$code, $output] = ($this->run)();

    $drafts = ($this->invoicesOf)($this->acme)->concat(($this->invoicesOf)($this->globex));

    expect($drafts)->toHaveCount(2)
        ->and($drafts->pluck('invoice_number')->all())->toBe(['INV-2027-001', 'INV-2027-001'])
        ->and(InvoiceLine::query()->forOrganization($this->acme->id)->count())->toBe(1)
        ->and(InvoiceLine::query()->forOrganization($this->globex->id)->count())->toBe(1)
        ->and($ours->refresh()->next_issue_on->toDateString())->toBe('2027-03-01')
        ->and($theirs->refresh()->next_issue_on->toDateString())->toBe('2027-03-01')
        ->and($code)->toBe(0)
        ->and($output)->toContain("Organization #{$this->acme->id}: the owner could not be told about the new drafts, see the log.")
        ->and($output)->toEndWith('Created 2 draft invoices, skipped 0, failed 0.')
        ->and($output)->not->toContain('boom')
        ->and($output)->not->toContain('Acme')
        ->and(($this->rows)($this->gina))->toHaveCount(1)
        ->and(($this->rows)($this->olivia))->toHaveCount(0);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'boom');

    $failing = false;
    [, $again] = ($this->run)();

    expect($again)->toBe('Created 0 draft invoices, skipped 0, failed 0.')
        ->and(($this->rows)($this->olivia))->toHaveCount(0);
});

test('the notification is written at once and never mailed', function () {
    Queue::fake();
    Mail::fake();
    ($this->due)($this->acme);

    ($this->run)();

    expect(($this->rows)($this->olivia))->toHaveCount(1);
    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
});
