<?php

use App\Enums\ContactStatus;
use App\Enums\ImportMode;
use App\Enums\LeadSource;
use App\Jobs\ExportContactsJob;
use App\Jobs\ProcessContactImportJob;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\User;
use App\Services\Imports\TextPreservingExcelReader;
use Database\Seeders\ItConsultingSeeder;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * What the import has to give back for a contact: the stored fields, the tag names, the companies and the custom field values.
 *
 * @return array<string, mixed>
 */
function roundTripSnapshot(Contact $contact): array
{
    return [
        'name' => $contact->name,
        'email' => $contact->email,
        'phone' => $contact->phone,
        'status' => $contact->status,
        'lead_source' => $contact->lead_source,
        'tags' => $contact->tags()->pluck('name')->sort()->values()->all(),
        'companies' => $contact->companies()->pluck('name')->sort()->values()->all(),
        'owner_id' => $contact->owner_id,
        'do_not_email' => $contact->do_not_email,
        'custom_field_values' => collect($contact->custom_field_values)->sortKeys()->all(),
    ];
}

beforeEach(function () {
    Storage::fake('local');

    $this->seed(ItConsultingSeeder::class);

    $this->user = User::query()->where('email', 'test@example.com')->firstOrFail();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->exportAll = function (string $format = 'xlsx'): string {
        Storage::disk('local')->deleteDirectory('exports');
        $ids = Contact::forOrganization($this->org->id)->orderBy('id')->pluck('id')->all();

        ExportContactsJob::dispatchSync($ids, $this->org->id, $this->user->id, $format, "contacts-2026-10-06.{$format}");

        return Storage::disk('local')->get(Storage::disk('local')->files('exports')[0]);
    };

    $this->removeFromDatabase = function (Contact $contact): void {
        DB::transaction(function () use ($contact): void {
            foreach (['contact_tag', 'company_contact', 'contact_segment'] as $pivot) {
                DB::table($pivot)->where('contact_id', $contact->id)->delete();
            }

            DB::table('contacts')->where('id', $contact->id)->delete();
        });
    };

    $this->importFile = function (string $contents, string $extension = 'xlsx'): DatabaseNotification {
        Storage::disk('local')->put("contact-imports/round-trip.{$extension}", $contents);
        DatabaseNotification::query()->delete();

        ProcessContactImportJob::dispatchSync("contact-imports/round-trip.{$extension}", $this->org->id, $this->user->id);

        return DatabaseNotification::where('notifiable_id', $this->user->id)->sole();
    };
});

it('recreates a deleted contact from the exported file, and refuses the others as existing', function (string $format) {
    $contact = Contact::forOrganization($this->org->id)
        ->whereNotNull('phone')
        ->whereHas('tags')
        ->whereHas('companies')
        ->orderBy('id')
        ->get()
        ->first(fn (Contact $contact): bool => count($contact->custom_field_values) >= 3);

    expect($contact)->not->toBeNull();

    $contact->update(['status' => ContactStatus::ActiveClient, 'lead_source' => LeadSource::Referral]);
    $before = roundTripSnapshot($contact->fresh());
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)($format);

    expect($before['owner_id'])->toBe($this->user->id);

    ($this->removeFromDatabase)($contact);
    expect(Contact::forOrganization($this->org->id)->count())->toBe($total - 1);

    $notification = ($this->importFile)($file, $format);
    $after = roundTripSnapshot(Contact::forOrganization($this->org->id)->where('email', $contact->email)->sole());

    expect($notification->data['body'])->toContain('Imported: 1 | Failed: '.($total - 1))
        ->and($notification->data['body'])->toContain('already exists.')
        ->and($after)->toEqual($before);
})->with(['xlsx', 'csv']);

it('recreates an email-less contact removed from the database from the exported file', function (string $format) {
    $contact = Contact::forOrganization($this->org->id)->whereNotNull('phone')->whereHas('tags')->orderBy('id')->firstOrFail();
    $contact->update(['email' => null]);
    $before = roundTripSnapshot($contact->fresh());
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)($format);

    ($this->removeFromDatabase)($contact);

    $notification = ($this->importFile)($file, $format);
    $after = roundTripSnapshot(Contact::forOrganization($this->org->id)->whereNull('email')->sole());

    expect($before['email'])->toBeNull()
        ->and($notification->data['body'])->toContain('Imported: 1 | Failed: '.($total - 1))
        ->and($after)->toEqual($before)
        ->and(Contact::forOrganization($this->org->id)->count())->toBe($total);
})->with(['xlsx', 'csv']);

it('refuses an existing email-less contact of the exported file instead of duplicating it', function () {
    $contact = Contact::forOrganization($this->org->id)->orderBy('id')->firstOrFail();
    $contact->update(['email' => null]);
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)('xlsx');

    $notification = ($this->importFile)($file);

    expect($notification->data['body'])->toContain('Imported: 0 | Failed: '.$total)
        ->and($notification->data['body'])->toContain("A contact with id {$contact->id} already exists.")
        ->and(Contact::forOrganization($this->org->id)->count())->toBe($total);
});

it('changes nothing for an email-less contact when its csv export is imported back in update only', function () {
    Contact::forOrganization($this->org->id)->orderBy('id')->firstOrFail()->update(['email' => null]);
    $snapshots = fn (): array => Contact::forOrganization($this->org->id)->orderBy('id')->get()->mapWithKeys(fn (Contact $contact): array => [$contact->id => roundTripSnapshot($contact)])->all();
    $before = $snapshots();
    Storage::disk('local')->put('contact-imports/email-less.csv', ($this->exportAll)('csv'));
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync('contact-imports/email-less.csv', $this->org->id, $this->user->id, ImportMode::UpdateOnly);

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toStartWith('Created: 0 | Updated: '.count($before).' | Failed: 0')
        ->and($snapshots())->toEqual($before);
});

it('gives back an unowned contact as unowned, and fails the same rows again from the failed rows file', function (string $format) {
    $owned = Contact::forOrganization($this->org->id)->where('owner_id', $this->user->id)->orderBy('id')->firstOrFail();
    $unowned = Contact::forOrganization($this->org->id)->where('email', 'amara.diallo@innotech-sa.com')->firstOrFail();
    $owned->update(['status' => ContactStatus::ActiveClient, 'lead_source' => LeadSource::Referral]);
    $unowned->update(['status' => ContactStatus::Lead, 'lead_source' => LeadSource::Referral]);
    $before = [roundTripSnapshot($owned), roundTripSnapshot($unowned)];
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)($format);

    ($this->removeFromDatabase)($owned);
    ($this->removeFromDatabase)($unowned);

    $notification = ($this->importFile)($file, $format);
    $after = [
        roundTripSnapshot(Contact::forOrganization($this->org->id)->where('email', $owned->email)->sole()),
        roundTripSnapshot(Contact::forOrganization($this->org->id)->where('email', $unowned->email)->sole()),
    ];

    expect($before[1]['owner_id'])->toBeNull()
        ->and($notification->data['body'])->toContain('Imported: 2 | Failed: '.($total - 2))
        ->and($after)->toEqual($before);

    $failedFiles = fn (): array => collect(Storage::disk('local')->files('contact-imports'))->filter(fn (string $path): bool => str_contains($path, 'failed-'))->values()->all();
    $errors = fn (string $path): array => SimpleExcelReader::create(Storage::disk('local')->path($path), 'csv')->getRows()->map(fn (array $row): array => [$row['email'], $row['_error']])->sortBy(0)->values()->all();
    [$firstFailed] = $failedFiles();
    $firstErrors = $errors($firstFailed);
    $failedContents = Storage::disk('local')->get($firstFailed);
    Storage::disk('local')->delete($firstFailed);

    $second = ($this->importFile)($failedContents, 'csv');
    [$secondFailed] = $failedFiles();

    expect($second->data['body'])->toContain('Imported: 0 | Failed: '.($total - 2))
        ->and($errors($secondFailed))->toBe($firstErrors)
        ->and($firstErrors)->toHaveCount($total - 2);
})->with(['xlsx', 'csv']);

it('gives back a contact whose name starts with an equals sign', function () {
    $contact = Contact::forOrganization($this->org->id)->whereNotNull('phone')->orderBy('id')->firstOrFail();
    $contact->update(['name' => '=1+1']);
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)();

    ($this->removeFromDatabase)($contact);

    $notification = ($this->importFile)($file);
    $after = Contact::forOrganization($this->org->id)->where('email', $contact->email)->sole();

    expect($notification->data['body'])->toContain('Imported: 1 | Failed: '.($total - 1))
        ->and($after->name)->toBe('=1+1')
        ->and($after->phone)->toBe($contact->phone);
});

it('updates only the contact whose phone was changed in the exported file, in update only', function () {
    Storage::disk('local')->put('contact-imports/exported.xlsx', ($this->exportAll)());
    $rows = TextPreservingExcelReader::create(Storage::disk('local')->path('contact-imports/exported.xlsx'), 'xlsx')->noHeaderRow()->getRows()->values()->all();
    $phoneColumn = array_search('phone', $rows[0], true);
    $target = Contact::forOrganization($this->org->id)->findOrFail($rows[1][0]);
    $before = Contact::forOrganization($this->org->id)->orderBy('id')->get()->mapWithKeys(fn (Contact $contact): array => [$contact->id => roundTripSnapshot($contact)])->all();
    $rows[1][$phoneColumn] = '+33 9 99 99 99 99';
    $path = makeXlsx($rows);
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync($path, $this->org->id, $this->user->id, ImportMode::UpdateOnly);

    $after = Contact::forOrganization($this->org->id)->orderBy('id')->get()->mapWithKeys(fn (Contact $contact): array => [$contact->id => roundTripSnapshot($contact)])->all();
    $before[$target->id]['phone'] = '+33 9 99 99 99 99';

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toStartWith('Created: 0 | Updated: '.count($before).' | Failed: 0')
        ->and($after)->toEqual($before);
});

it('changes nothing when its csv export, with joined tags and multi-select values, is imported back in update only', function () {
    $snapshots = fn (): array => Contact::forOrganization($this->org->id)->orderBy('id')->get()->mapWithKeys(fn (Contact $contact): array => [$contact->id => roundTripSnapshot($contact)])->all();
    $before = $snapshots();
    $file = ($this->exportAll)('csv');
    Storage::disk('local')->put('contact-imports/joined.csv', $file);
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync('contact-imports/joined.csv', $this->org->id, $this->user->id, ImportMode::UpdateOnly);

    expect(collect($before)->filter(fn (array $snapshot): bool => count($snapshot['tags']) >= 2)->isNotEmpty())->toBeTrue()
        ->and(collect($before)->filter(fn (array $snapshot): bool => collect($snapshot['custom_field_values'])->contains(fn (mixed $value): bool => is_array($value) && count($value) >= 2))->isNotEmpty())->toBeTrue()
        ->and($file)->toContain('; ')
        ->and(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toStartWith('Created: 0 | Updated: '.count($before).' | Failed: 0')
        ->and($snapshots())->toEqual($before)
        ->and(Contact::forOrganization($this->org->id)->count())->toBe(count($before));
});

it('changes nothing when its csv export, re-saved with a semicolon delimiter, is imported back in update only', function () {
    $snapshots = fn (): array => Contact::forOrganization($this->org->id)->orderBy('id')->get()->mapWithKeys(fn (Contact $contact): array => [$contact->id => roundTripSnapshot($contact)])->all();
    $before = $snapshots();
    $source = fopen('php://temp', 'r+');
    fwrite($source, substr(($this->exportAll)('csv'), 3));
    rewind($source);
    $european = fopen('php://temp', 'r+');

    while (($row = fgetcsv($source, escape: '')) !== false) {
        fputcsv($european, $row, ';', escape: '');
    }

    rewind($european);
    $contents = stream_get_contents($european);
    Storage::disk('local')->put('contact-imports/european.csv', $contents);
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync('contact-imports/european.csv', $this->org->id, $this->user->id, ImportMode::UpdateOnly);

    expect($contents)->toContain('; ')
        ->and(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toStartWith('Created: 0 | Updated: '.count($before).' | Failed: 0')
        ->and($snapshots())->toEqual($before);
});

it('gives back the flag, and fails the same rows again from the failed rows file', function (string $format) {
    $plan = CustomField::factory()->for($this->org)->create(['name' => 'Plan', 'type' => 'text', 'unique' => false, 'order' => 99]);
    $flagged = Contact::forOrganization($this->org->id)->orderBy('id')->firstOrFail();
    $plain = Contact::forOrganization($this->org->id)->where('id', '!=', $flagged->id)->orderBy('id')->firstOrFail();
    $flagged->update(['do_not_email' => true]);
    $plain->update(['do_not_email' => false, 'custom_field_values' => [...($plain->custom_field_values ?? []), $plan->key => '=SUM(1)']]);
    $before = [roundTripSnapshot($flagged->fresh()), roundTripSnapshot($plain->fresh())];
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)($format);

    ($this->removeFromDatabase)($flagged);
    ($this->removeFromDatabase)($plain);

    $notification = ($this->importFile)($file, $format);
    $after = [
        roundTripSnapshot(Contact::forOrganization($this->org->id)->where('email', $flagged->email)->sole()),
        roundTripSnapshot(Contact::forOrganization($this->org->id)->where('email', $plain->email)->sole()),
    ];

    $expected = $before;

    if ($format === 'csv') {
        $expected[1]['custom_field_values'][$plan->key] = "'=SUM(1)";
    }

    expect($before[0]['do_not_email'])->toBeTrue()
        ->and($before[1]['do_not_email'])->toBeFalse()
        ->and($notification->data['body'])->toContain('Imported: 2 | Failed: '.($total - 2))
        ->and($after)->toEqual($expected);

    $failedFiles = fn (): array => collect(Storage::disk('local')->files('contact-imports'))->filter(fn (string $path): bool => str_contains($path, 'failed-'))->values()->all();
    $firstFailed = $failedFiles();

    $again = ($this->importFile)($file, $format);

    expect($again->data['body'])->toContain('Imported: 0 | Failed: '.$total)
        ->and(Contact::forOrganization($this->org->id)->where('email', $flagged->email)->sole()->do_not_email)->toBeTrue();

    $contents = Storage::disk('local')->get(array_values(array_diff($failedFiles(), $firstFailed))[0]);
    $third = ($this->importFile)($contents, 'csv');

    expect($third->data['body'])->toContain('Imported: 0 | Failed: '.$total)
        ->and($third->data['body'])->toContain('already exists.')
        ->and(Contact::forOrganization($this->org->id)->where('email', $flagged->email)->sole()->do_not_email)->toBeTrue();
})->with(['xlsx', 'csv']);

it('gives back every money amount exactly, and a not set one stays not set', function (string $format) {
    $budget = CustomField::factory()->for($this->org)->create(['name' => 'Budget', 'type' => 'money', 'unique' => false, 'order' => 99]);
    $contacts = Contact::forOrganization($this->org->id)->orderBy('id')->take(4)->get()->all();

    foreach (['1250.50', '0.00', '99999999.99'] as $index => $amount) {
        $contacts[$index]->update(['custom_field_values' => [...($contacts[$index]->custom_field_values ?? []), $budget->key => $amount]]);
    }

    $contacts[3]->update(['custom_field_values' => array_diff_key($contacts[3]->custom_field_values ?? [], [$budget->key => true])]);
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)($format);

    foreach ($contacts as $contact) {
        ($this->removeFromDatabase)($contact);
    }

    $notification = ($this->importFile)($file, $format);
    $values = fn (Contact $contact): array => Contact::forOrganization($this->org->id)->where('email', $contact->email)->sole()->custom_field_values;

    expect($notification->data['body'])->toContain('Imported: 4 | Failed: '.($total - 4))
        ->and($values($contacts[0])[$budget->key])->toBe('1250.50')
        ->and($values($contacts[1])[$budget->key])->toBe('0.00')
        ->and($values($contacts[2])[$budget->key])->toBe('99999999.99')
        ->and($values($contacts[3]))->not->toHaveKey($budget->key);
})->with(['xlsx', 'csv']);

it('gives back a yes, a no and a not set yes/no answer exactly', function (string $format) {
    $newsletter = CustomField::factory()->for($this->org)->create(['name' => 'Newsletter', 'type' => 'boolean', 'unique' => false, 'order' => 99]);
    [$yes, $no, $unset] = Contact::forOrganization($this->org->id)->orderBy('id')->take(3)->get()->all();
    $yes->update(['custom_field_values' => [...($yes->custom_field_values ?? []), $newsletter->key => true]]);
    $no->update(['custom_field_values' => [...($no->custom_field_values ?? []), $newsletter->key => false]]);
    $unset->update(['custom_field_values' => array_diff_key($unset->custom_field_values ?? [], [$newsletter->key => true])]);
    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)($format);

    foreach ([$yes, $no, $unset] as $contact) {
        ($this->removeFromDatabase)($contact);
    }

    $notification = ($this->importFile)($file, $format);
    $values = fn (Contact $contact): array => Contact::forOrganization($this->org->id)->where('email', $contact->email)->sole()->custom_field_values;

    expect($notification->data['body'])->toContain('Imported: 3 | Failed: '.($total - 3))
        ->and($values($yes))->toHaveKey($newsletter->key)
        ->and($values($yes)[$newsletter->key])->toBeTrue()
        ->and($values($no))->toHaveKey($newsletter->key)
        ->and($values($no)[$newsletter->key])->toBeFalse()
        ->and($values($unset))->not->toHaveKey($newsletter->key);
})->with(['xlsx', 'csv']);

it('gives back every number exactly, also from the failed rows file', function (string $format) {
    $volume = CustomField::factory()->for($this->org)->create(['name' => 'Yearly volume', 'type' => 'number', 'unique' => false, 'order' => 99]);
    $numbers = [1250000.4, -1250000.4, 0.00003345, -0.0000001, 0, 100, -7, 1.0E15, 1.0E22];
    $contacts = Contact::forOrganization($this->org->id)->orderBy('id')->take(count($numbers))->get()->all();
    $stored = function () use ($contacts, $volume): array {
        return array_map(function (Contact $contact) use ($volume): float {
            $values = Contact::forOrganization($this->org->id)->where('email', $contact->email)->sole()->custom_field_values;

            return (float) $values[$volume->key];
        }, $contacts);
    };

    foreach ($numbers as $index => $number) {
        $contacts[$index]->update(['custom_field_values' => [...($contacts[$index]->custom_field_values ?? []), $volume->key => $number]]);
    }

    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)($format);
    Storage::disk('local')->put("number-cells.{$format}", $file);

    $cells = TextPreservingExcelReader::create(Storage::disk('local')->path("number-cells.{$format}"), $format)->getRows()
        ->take(count($numbers))->pluck('Yearly volume')->all();

    if ($format === 'xlsx') {
        expect($cells)->each(fn ($cell) => $cell->not->toBeString())
            ->and($cells[0])->toBe(1250000.4);
    } else {
        expect($cells)->toBe(['1250000.4', '-1250000.4', '0.00003345', '-0.0000001', '0', '100', '-7', '1000000000000000', '10000000000000000000000']);
    }

    foreach ($contacts as $contact) {
        ($this->removeFromDatabase)($contact);
    }

    $notification = ($this->importFile)($file, $format);

    expect($contacts)->toHaveCount(count($numbers))
        ->and($notification->data['body'])->toContain('Imported: '.count($numbers).' | Failed: '.($total - count($numbers)))
        ->and($stored())->toBe(array_map(floatval(...), $numbers));

    $failedFiles = fn (): array => collect(Storage::disk('local')->files('contact-imports'))->filter(fn (string $path): bool => str_contains($path, 'failed-'))->values()->all();
    $firstFailed = $failedFiles();

    expect(($this->importFile)($file, $format)->data['body'])->toContain('Imported: 0 | Failed: '.$total);

    $failed = Storage::disk('local')->get(array_values(array_diff($failedFiles(), $firstFailed))[0]);

    expect($failed)->toContain(',1250000.4')
        ->and($failed)->toContain(',-1250000.4')
        ->and($failed)->not->toContain('1250000.39999');

    foreach ($contacts as $contact) {
        ($this->removeFromDatabase)(Contact::forOrganization($this->org->id)->where('email', $contact->email)->sole());
    }

    expect(($this->importFile)($failed, 'csv')->data['body'])->toContain('Imported: '.count($numbers).' | Failed: '.($total - count($numbers)))
        ->and($stored())->toBe(array_map(floatval(...), $numbers));
})->with(['xlsx', 'csv']);

it('gives back a number with many digits or decimals exactly from a csv', function () {
    $volume = CustomField::factory()->for($this->org)->create(['name' => 'Yearly volume', 'type' => 'number', 'unique' => false, 'order' => 99]);
    $numbers = [12345.678901234567, 96426078954.90997, 1.0E-12, -1.0E-30, array_sum([0.1, 0.2])];
    $contacts = Contact::forOrganization($this->org->id)->orderBy('id')->take(count($numbers))->get()->all();

    foreach ($numbers as $index => $number) {
        $contacts[$index]->update(['custom_field_values' => [...($contacts[$index]->custom_field_values ?? []), $volume->key => $number]]);
    }

    $total = Contact::forOrganization($this->org->id)->count();
    $file = ($this->exportAll)('csv');

    foreach ($contacts as $contact) {
        ($this->removeFromDatabase)($contact);
    }

    $notification = ($this->importFile)($file, 'csv');
    $stored = array_map(
        fn (Contact $contact): float => (float) Contact::forOrganization($this->org->id)->where('email', $contact->email)->sole()->custom_field_values[$volume->key],
        $contacts,
    );

    expect($notification->data['body'])->toContain('Imported: '.count($numbers).' | Failed: '.($total - count($numbers)))
        ->and($stored)->toBe($numbers);
});
