<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\ExportFormat;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Exceptions\UnreadableImportFileException;
use App\Jobs\Middleware\ReleasesImportExportSlot;
use App\Jobs\Middleware\WithTenantContext;
use App\Jobs\ProcessDealImportJob;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\LostReason;
use App\Models\Organization;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\ContactImportFileReader;
use App\Services\DealExportWriter;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Spatie\SimpleExcel\SimpleExcelWriter;

beforeEach(function () {
    Storage::fake('local');
    Carbon::setTestNow('2026-12-18 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'owner@acme.test']);
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Eur, 'timezone' => 'Europe/Paris']);
    $this->sam = User::factory()->create(['email' => 'sam@acme.test']);
    $this->org->members()->attach($this->sam, ['role' => OrganizationRole::Member->value]);

    $this->makeDeal = fn (array $attributes = []): Deal => Deal::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->owner->id,
        'value' => null,
        'expected_close_date' => null,
        'notes' => null,
        ...$attributes,
    ]);

    $this->importDeals = function (string $content, ImportMode $mode = ImportMode::CreateOnly, bool $windows1252 = false, string $extension = 'csv'): DatabaseNotification {
        $path = 'deal-imports/test-'.uniqid().'.'.$extension;
        Storage::disk('local')->put($path, $windows1252 ? mb_convert_encoding($content, 'Windows-1252', 'UTF-8') : $content);

        DatabaseNotification::query()->delete();
        ProcessDealImportJob::dispatchSync($path, $this->org->id, $this->owner->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->owner->id)->sole();
    };

    $this->dealTitled = fn (string $title): ?Deal => Deal::forOrganization($this->org->id)->where('title', $title)->first();
    $this->stageName = fn (Deal $deal): string => PipelineStage::query()->withoutGlobalScopes()->whereKey($deal->pipeline_stage_id)->value('name');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates deals from a Pipedrive-shaped csv and keeps the failed row in a file to fix', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);

    $notification = ($this->importDeals)("title,value,stage,status,owner,contact email,expected close date\nWebsite redesign,12500.50,Proposal Sent,,sam@acme.test,ana@client.test,31-01-2027\nBad one,10,Pilot,,,,\n");

    $deal = ($this->dealTitled)('Website redesign');
    $failed = collect(Storage::disk('local')->files('contact-imports'))->first(fn (string $file): bool => str_starts_with(basename($file), 'failed-'));
    $header = strtok(Storage::disk('local')->get($failed), "\n");

    expect(($this->stageName)($deal))->toBe('Proposal Sent')
        ->and($deal->value)->toBe('12500.50')
        ->and($deal->owner_id)->toBe($this->sam->id)
        ->and($deal->contact_id)->toBe($ana->id)
        ->and($deal->created_by)->toBe($this->owner->id)
        ->and($deal->organization_id)->toBe($this->org->id)
        ->and(($this->dealTitled)('Bad one'))->toBeNull()
        ->and($notification->data['title'])->toBe('Import complete with errors')
        ->and($notification->data['body'])->toContain('Imported: 1 | Failed: 1')
        ->and($notification->data['body'])->toContain("Row 2: No stage named 'Pilot' in the pipeline.")
        ->and(json_encode($notification->data['actions']))->toContain('Download failed rows')
        ->and($header)->toContain('_row_number,_error,title,value,stage,status,owner')
        ->and(Storage::disk('local')->files('deal-imports'))->toBe([]);
});

it('reports a clean import', function () {
    $notification = ($this->importDeals)("title\nA\nB\n");

    expect($notification->data['title'])->toBe('Import complete')
        ->and($notification->data['body'])->toBe('Imported: 2 | Failed: 0')
        ->and(Deal::forOrganization($this->org->id)->count())->toBe(2);
});

it('re-imports an exported xlsx unchanged in update only mode', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana Ruiz', 'email' => 'ana@client.test']);
    $client = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client SA']);
    $reason = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Too expensive']);

    ($this->makeDeal)(['title' => 'Open deal', 'pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Negotiating')->id, 'value' => '1250.50', 'contact_id' => $ana->id, 'company_id' => $client->id, 'owner_id' => $this->sam->id, 'expected_close_date' => '2027-01-31']);
    ($this->makeDeal)(['title' => 'Won deal', 'pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Won')->id, 'status' => DealStatus::Won, 'won_at' => '2026-06-01 10:00:00']);
    ($this->makeDeal)(['title' => 'Lost deal', 'pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Lost')->id, 'status' => DealStatus::Lost, 'lost_at' => '2026-07-01 10:00:00', 'lost_reason_id' => $reason->id]);

    $deals = Deal::forOrganization($this->org->id)->orderBy('id')
        ->with(['pipelineStage', 'lostReason', 'owner', 'contact' => fn ($query) => $query->withTrashed(), 'companyWithTrashed'])
        ->get();
    Storage::disk('local')->put('deal-imports/export.xlsx', '');
    (new DealExportWriter('Europe/Paris', 'EUR'))->write(Storage::disk('local')->path('deal-imports/export.xlsx'), ExportFormat::Xlsx, [$deals]);

    $stageChanges = DealStageChange::query()->withoutGlobalScopes()->count();

    DatabaseNotification::query()->delete();
    ProcessDealImportJob::dispatchSync('deal-imports/export.xlsx', $this->org->id, $this->owner->id, ImportMode::UpdateOnly);
    $notification = DatabaseNotification::where('notifiable_id', $this->owner->id)->sole();

    expect($notification->data['title'])->toBe('Import complete')
        ->and($notification->data['body'])->toBe('Created: 0 | Updated: 3 | Failed: 0')
        ->and(DealStageChange::query()->withoutGlobalScopes()->count())->toBe($stageChanges)
        ->and(Deal::forOrganization($this->org->id)->count())->toBe(3);
});

it('counts created and updated deals apart in create and update mode', function () {
    $deal = ($this->makeDeal)(['title' => 'Old title']);

    $notification = ($this->importDeals)("id,title\n{$deal->id},Renamed\n,Fresh\n", ImportMode::CreateAndUpdate);

    expect($notification->data['body'])->toStartWith('Created: 1 | Updated: 1 | Failed: 0')
        ->and($deal->fresh()->title)->toBe('Renamed')
        ->and(($this->dealTitled)('Fresh'))->not->toBeNull();
});

it('lists the rows that were imported without a contact or company that was not found', function () {
    $notification = ($this->importDeals)("title,contact,company\nA,Zoe,\nB,,Nope Ltd\nC,Zoe,Nope Ltd\n");

    expect($notification->data['title'])->toBe('Import complete with warnings')
        ->and($notification->data['status'])->toBe('warning')
        ->and($notification->data['body'])->toBe(implode("\n", [
            'Imported: 3 | Failed: 0',
            '',
            'Rows imported without a contact or company that was not found: 3.',
            '',
            'Row 1: No contact named Zoe. The deal was imported without this contact.',
            'Row 2: No company named Nope Ltd. The deal was imported without this company.',
            'Row 3: No contact named Zoe. The deal was imported without this contact. No company named Nope Ltd. The deal was imported without this company.',
        ]))
        ->and(Deal::forOrganization($this->org->id)->whereNull('contact_id')->whereNull('company_id')->count())->toBe(3)
        ->and(Storage::disk('local')->files('contact-imports'))->toBe([])
        ->and(Contact::forOrganization($this->org->id)->count())->toBe(0)
        ->and(Company::forOrganization($this->org->id)->count())->toBe(0);
});

it('lists at most 5 warned rows and counts the rest', function () {
    $rows = implode('', array_map(fn (int $n): string => "D{$n},Zoe\n", range(1, 7)));

    $notification = ($this->importDeals)("title,contact\n{$rows}");

    expect($notification->data['body'])->toContain('Rows imported without a contact or company that was not found: 7. The first 5 are listed below.')
        ->and($notification->data['body'])->toContain('Row 5: No contact named Zoe.')
        ->and($notification->data['body'])->not->toContain('Row 6:')
        ->and(Deal::forOrganization($this->org->id)->count())->toBe(7);
});

it('puts the warnings after the errors when rows failed too', function () {
    $notification = ($this->importDeals)("title,contact,stage\nA,Zoe,\nB,,Pilot\n");
    $body = $notification->data['body'];

    expect($notification->data['title'])->toBe('Import complete with errors')
        ->and($body)->toContain('Imported: 1 | Failed: 1')
        ->and($body)->toContain("Row 2: No stage named 'Pilot' in the pipeline.")
        ->and($body)->toContain('Rows imported without a contact or company that was not found: 1.')
        ->and($body)->toContain('Row 1: No contact named Zoe.')
        ->and(strpos($body, "Row 2: No stage named 'Pilot'"))->toBeLessThan(strpos($body, 'Rows imported without a contact'))
        ->and(json_encode($notification->data['actions']))->toContain('Download failed rows')
        ->and(Storage::disk('local')->get(collect(Storage::disk('local')->files('contact-imports'))->sole()))->not->toContain('Zoe');
});

it('keeps the ignored columns line next to the warnings', function () {
    $notification = ($this->importDeals)("title,contact,Colour\nA,Zoe,red\n");

    expect($notification->data['title'])->toBe('Import complete with warnings')
        ->and($notification->data['body'])->toContain('Ignored columns (no matching field): "Colour"')
        ->and($notification->data['body'])->toContain('Rows imported without a contact or company that was not found: 1.');
});

it('counts a warned row as created or updated in create and update mode', function () {
    $deal = ($this->makeDeal)(['title' => 'Old']);

    $notification = ($this->importDeals)("id,title,contact\n{$deal->id},Old,Zoe\n,New,Zoe\n", ImportMode::CreateAndUpdate);

    expect($notification->data['body'])->toStartWith('Created: 1 | Updated: 1 | Failed: 0')
        ->and($notification->data['body'])->toContain('Rows imported without a contact or company that was not found: 2.');
});

it('shows the file text of a warning as plain text', function () {
    $notification = ($this->importDeals)("title,contact\nA,<b>Zoe</b>\n");

    expect($notification->data['body'])->toContain('No contact named &lt;b&gt;Zoe&lt;/b&gt;.')
        ->and($notification->data['body'])->not->toContain('<b>');
});

it('tells which columns were ignored, refuses duplicated columns and fails a row with the wrong cell count', function () {
    $notification = ($this->importDeals)("title,colour\nA,red\n");

    expect($notification->data['title'])->toBe('Import complete, some columns were ignored')
        ->and($notification->data['body'])->toContain('Ignored columns (no matching field): "colour"');

    $notification = ($this->importDeals)("title,Title\nDup,B\n");

    expect($notification->data['title'])->toBe('Import failed')
        ->and($notification->data['body'])->toBe(UnreadableImportFileException::duplicateColumn('title')->userMessage)
        ->and(($this->dealTitled)('Dup'))->toBeNull();

    $notification = ($this->importDeals)("title,value\nMismatch,1,extra\nB,2\n");

    expect($notification->data['body'])->toContain('Row 1: Column count mismatch.')
        ->and(($this->dealTitled)('Mismatch'))->toBeNull()
        ->and(($this->dealTitled)('B'))->not->toBeNull();
});

it('creates closed deals with their dates from an exported-shape csv and fails a future date', function () {
    $notification = ($this->importDeals)("title,status,won at (Africa/Tunis),lost at\nAlpha,Won,01-06-2026 10:00,\nBeta,Lost,,01-06-2026 10:00\nGamma,Won,01-06-2030 10:00,\n");

    $alpha = ($this->dealTitled)('Alpha');
    $beta = ($this->dealTitled)('Beta');

    expect($alpha->won_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
        ->and($beta->lost_at->toDateTimeString())->toBe('2026-06-01 08:00:00')
        ->and(DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $alpha->id)->sole()->changed_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
        ->and(($this->dealTitled)('Gamma'))->toBeNull()
        ->and($notification->data['body'])->toContain('Imported: 2 | Failed: 1')
        ->and($notification->data['body'])->toContain("Row 3: The won date can't be in the future.");
});

it('creates deals with their creation dates from an exported-shape csv and fails a won date before it', function () {
    $notification = ($this->importDeals)("title,status,created at (Africa/Tunis),won at (Africa/Tunis),updated at (Africa/Tunis)\nAlpha,Won,15-01-2026 09:00,01-06-2026 10:00,01-06-2026 10:00\nBeta,Open,15-01-2026 09:00,,\nGamma,Won,01-07-2026 10:00,01-06-2026 10:00,\n");

    $alpha = ($this->dealTitled)('Alpha');
    $beta = ($this->dealTitled)('Beta');

    expect($alpha->created_at->toDateTimeString())->toBe('2026-01-15 08:00:00')
        ->and($alpha->won_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
        ->and($alpha->updated_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
        ->and($beta->created_at->toDateTimeString())->toBe('2026-01-15 08:00:00')
        ->and($beta->updated_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
        ->and(DealStageChange::query()->withoutGlobalScopes()->where('deal_id', $beta->id)->sole()->changed_at->toDateTimeString())->toBe('2026-01-15 08:00:00')
        ->and(($this->dealTitled)('Gamma'))->toBeNull()
        ->and($notification->data['body'])->toContain('Imported: 2 | Failed: 1')
        ->and($notification->data['body'])->toContain("Row 3: The won date can't be before the creation date.");
});

it('refuses a file with two created at columns', function () {
    $notification = ($this->importDeals)("title,created at,created at (UTC)\nA,,\n");

    expect($notification->data['title'])->toBe('Import failed')
        ->and($notification->data['body'])->toBe(UnreadableImportFileException::duplicateColumn('created at')->userMessage)
        ->and($notification->data['body'])->toContain('Two columns are named "created at"')
        ->and(Deal::forOrganization($this->org->id)->count())->toBe(0);
});

it('refuses a file with two won at columns', function () {
    $notification = ($this->importDeals)("title,won at,won at (UTC)\nA,,\n");

    expect($notification->data['title'])->toBe('Import failed')
        ->and($notification->data['body'])->toBe(UnreadableImportFileException::duplicateColumn('won at')->userMessage)
        ->and($notification->data['body'])->toContain('Two columns are named "won at"')
        ->and(Deal::forOrganization($this->org->id)->count())->toBe(0);
});

it('reads a european windows-1252 csv', function () {
    ($this->importDeals)("title;value;expected close date\nCafé;1250,50;31/01/2027\n", ImportMode::CreateOnly, windows1252: true);

    $deal = ($this->dealTitled)('Café');

    expect($deal->value)->toBe('1250.50')
        ->and($deal->expected_close_date->toDateString())->toBe('2027-01-31');
});

it('refuses a file with too many rows before importing any', function () {
    $rows = collect(range(1, ContactImportFileReader::MAX_DATA_ROWS + 1))->map(fn (int $n): string => "Deal {$n}")->implode("\n");

    $notification = ($this->importDeals)("title\n{$rows}\n");

    expect($notification->data['title'])->toBe('Import failed')
        ->and($notification->data['body'])->toBe(UnreadableImportFileException::tooManyRows(ContactImportFileReader::MAX_DATA_ROWS)->userMessage)
        ->and(Deal::forOrganization($this->org->id)->count())->toBe(0);
});

it('keeps another organization untouched: its deal id is not found', function () {
    $globex = Organization::factory()->create(['currency' => Currency::Eur]);
    $secret = Deal::factory()->create(['organization_id' => $globex->id, 'title' => 'Globex secret']);

    $notification = ($this->importDeals)("id,title\n{$secret->id},Hijacked\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toContain("Row 1: No deal with id {$secret->id}.")
        ->and($secret->fresh()->title)->toBe('Globex secret')
        ->and(Deal::forOrganization($globex->id)->count())->toBe(1);
});

it('writes one security line for the import, counted as a deals import', function () {
    $log = fakeSecurityLog();

    ($this->importDeals)("title\nA\nB\n");

    $lines = collect(securityLogEntries($log))->where('event', 'data.import_finished')->values();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['list' => 'deals', 'mode' => 'create', 'outcome' => 'completed', 'created' => 2, 'updated' => 0, 'failed' => 0, 'import_organization_id' => $this->org->id])
        ->and(json_encode($lines[0]['context']))->not->toContain('"A"');
});

it('is wired like the other imports: queue, overlap lock, slot and tenant middleware', function () {
    $job = new ProcessDealImportJob('deal-imports/a.csv', $this->org->id, $this->owner->id);
    $lock = collect($job->middleware())->first(fn (object $middleware): bool => $middleware instanceof WithoutOverlapping);

    expect($job->queue)->toBe('imports')
        ->and($job->connection)->toBe(config('queue.long_running_connection'))
        ->and($job->timeout)->toBe(1740)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->maxExceptions)->toBe(1)
        ->and($lock->key)->toBe("organization-{$this->org->id}")
        ->and(collect($job->middleware())->map(fn (object $middleware): string => $middleware::class)->all())->toContain(ReleasesImportExportSlot::class, WithTenantContext::class);
});

it('tells the user, and deletes the file, when the job fails', function (ImportMode $mode, string $message) {
    Storage::disk('local')->put('deal-imports/crash.csv', 'title');
    DatabaseNotification::query()->delete();

    (new ProcessDealImportJob('deal-imports/crash.csv', $this->org->id, $this->owner->id, $mode))->failed(new RuntimeException('boom'));

    $notification = DatabaseNotification::where('notifiable_id', $this->owner->id)->sole();

    expect($notification->data['title'])->toBe('Import failed')
        ->and($notification->data['body'])->toBe($message)
        ->and(Storage::disk('local')->exists('deal-imports/crash.csv'))->toBeFalse();
})->with([
    'create only' => [ImportMode::CreateOnly, 'Something went wrong while importing your file. The deals imported so far were kept. Check the deals list before you upload the file again: rows without an id would be added a second time.'],
    'create and update' => [ImportMode::CreateAndUpdate, 'Something went wrong while importing your file. The deals imported so far were kept. Check the deals list before you upload the file again: rows without an id would be added a second time.'],
    'update only' => [ImportMode::UpdateOnly, 'Something went wrong while importing your file. The deals updated so far were kept; you can upload the file again.'],
]);

it('tells the user how far a file that becomes unreadable was imported', function () {
    $path = 'deal-imports/stopped.csv';
    Storage::disk('local')->put($path, "title\nA\nB\n");
    DatabaseNotification::query()->delete();

    $reader = Mockery::mock(ContactImportFileReader::class)->makePartial();
    $reader->shouldReceive('rows')->andReturnUsing(function () {
        yield ['title'];
        yield ['Before the break'];

        throw new UnreadableImportFileException;
    });
    app()->instance(ContactImportFileReader::class, $reader);

    ProcessDealImportJob::dispatchSync($path, $this->org->id, $this->owner->id, ImportMode::CreateOnly);

    $notification = DatabaseNotification::where('notifiable_id', $this->owner->id)->sole();

    expect($notification->data['title'])->toBe('Import stopped partway')
        ->and($notification->data['body'])->toContain('Imported: 1 | Failed: 0. The file could not be read after row 1, so the rest of it was not imported. The deals above were kept; import the remaining rows in a new file.')
        ->and(($this->dealTitled)('Before the break'))->not->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeFalse();
});

it('adds the warnings to the notification of a file that becomes unreadable', function () {
    $path = 'deal-imports/stopped-warned.csv';
    Storage::disk('local')->put($path, "title\nA\n");
    DatabaseNotification::query()->delete();

    $reader = Mockery::mock(ContactImportFileReader::class)->makePartial();
    $reader->shouldReceive('rows')->andReturnUsing(function () {
        yield ['title', 'contact'];
        yield ['Before the break', 'Zoe'];

        throw new UnreadableImportFileException;
    });
    app()->instance(ContactImportFileReader::class, $reader);

    ProcessDealImportJob::dispatchSync($path, $this->org->id, $this->owner->id, ImportMode::CreateOnly);

    $notification = DatabaseNotification::where('notifiable_id', $this->owner->id)->sole();

    expect($notification->data['title'])->toBe('Import stopped partway')
        ->and($notification->data['body'])->toContain('Rows imported without a contact or company that was not found: 1.')
        ->and($notification->data['body'])->toContain('Row 1: No contact named Zoe. The deal was imported without this contact.');
});

it('imports the valid rows but sends nothing to a user who lost the right to import meanwhile', function () {
    $this->org->members()->updateExistingPivot($this->owner->id, ['role' => OrganizationRole::Member->value]);

    Storage::disk('local')->put('deal-imports/a.csv', "title,stage\nValid,Lead\nBroken,Pilot\n");
    DatabaseNotification::query()->delete();

    ProcessDealImportJob::dispatchSync('deal-imports/a.csv', $this->org->id, $this->owner->id, ImportMode::CreateOnly);

    expect(DatabaseNotification::count())->toBe(0)
        ->and(Storage::disk('local')->files('contact-imports'))->toBe([])
        ->and(Storage::disk('local')->files('deal-imports'))->toBe([])
        ->and(($this->dealTitled)('Valid'))->not->toBeNull()
        ->and(($this->dealTitled)('Broken'))->toBeNull();
});

it('stores a spreadsheet formula as plain text and does not evaluate it', function () {
    ($this->importDeals)("title,value\n=1+1,5\n+cmd|' /c calc'!A0,abc\n");

    $failed = collect(Storage::disk('local')->files('contact-imports'))->first(fn (string $file): bool => str_starts_with(basename($file), 'failed-'));

    expect(($this->dealTitled)('=1+1'))->not->toBeNull()
        ->and(Storage::disk('local')->get($failed))->toContain("+cmd|' /c calc'!A0");
});

it('imports a clean file for a user who lost the right to import meanwhile, and sends nothing', function () {
    $this->org->members()->updateExistingPivot($this->owner->id, ['role' => OrganizationRole::Member->value]);

    Storage::disk('local')->put('deal-imports/clean.csv', "title\nValid\n");
    DatabaseNotification::query()->delete();

    ProcessDealImportJob::dispatchSync('deal-imports/clean.csv', $this->org->id, $this->owner->id, ImportMode::CreateOnly);

    expect(DatabaseNotification::count())->toBe(0)
        ->and(($this->dealTitled)('Valid'))->not->toBeNull()
        ->and(Storage::disk('local')->files('deal-imports'))->toBe([]);
});

it('pads an excel row whose empty trailing cells were dropped', function () {
    $path = Storage::disk('local')->path('deal-imports/short.xlsx');
    Storage::disk('local')->put('deal-imports/short.xlsx', '');
    SimpleExcelWriter::create($path, 'xlsx')->noHeaderRow()
        ->addRow(['title', 'value', 'notes'])
        ->addRow(['Short row', 5])
        ->close();

    DatabaseNotification::query()->delete();
    ProcessDealImportJob::dispatchSync('deal-imports/short.xlsx', $this->org->id, $this->owner->id, ImportMode::CreateOnly);
    $notification = DatabaseNotification::where('notifiable_id', $this->owner->id)->sole();

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(($this->dealTitled)('Short row')->value)->toBe('5.00');
});

it('fails only the row with a year 0000 expected close date and imports the rows after it', function () {
    $notification = ($this->importDeals)("title,expected close date\nOne,31-01-2027\nTwo,01-01-0000\nThree,01-06-1850\n");

    expect($notification->data['title'])->toBe('Import complete with errors')
        ->and($notification->data['body'])->toContain('Imported: 2 | Failed: 1')
        ->and($notification->data['body'])->toContain("Row 2: Invalid value for field 'expected close date': 01-01-0000")
        ->and(($this->dealTitled)('One')->expected_close_date->toDateString())->toBe('2027-01-31')
        ->and(($this->dealTitled)('Two'))->toBeNull()
        ->and(($this->dealTitled)('Three')->expected_close_date->toDateString())->toBe('1850-06-01');
});

it('keeps the stored deal when an update row has a year 0000 expected close date', function () {
    $deal = ($this->makeDeal)(['title' => 'Old', 'expected_close_date' => '2027-01-31']);

    $notification = ($this->importDeals)("id,title,expected close date\n{$deal->id},Renamed,0000-01-01\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toContain("Row 1: Invalid value for field 'expected close date': 0000-01-01")
        ->and($deal->fresh()->title)->toBe('Old')
        ->and($deal->fresh()->expected_close_date->toDateString())->toBe('2027-01-31');
});

it('keeps the 1970 message for a year 0000 creation date', function () {
    $notification = ($this->importDeals)("title,created at\nAlpha,01-01-0000\n");

    expect($notification->data['body'])->toContain("Row 1: The creation date can't be before 01-01-1970.")
        ->and(($this->dealTitled)('Alpha'))->toBeNull();
});
