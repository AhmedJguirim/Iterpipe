<?php

namespace App\Console\Commands;

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Services\Companies\PossibleDuplicateCompanies;
use App\Services\Contacts\PossibleDuplicateContacts;
use App\Support\NotificationText;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReportDuplicateCustomFieldValuesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'custom-fields:report-duplicates';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tell each organization owner about duplicate values in unique custom fields and about possible duplicate contacts and companies';

    /**
     * Execute the console command.
     *
     * Saving through the models refuses duplicates (see EnforcesUniqueCustomFieldValues), so what this finds comes from
     * before that check existed or from writes that skip it. Nothing is fixed here, and the values are not listed.
     *
     * Each organization is handled on its own: when one fails, the exception is reported, the others are still handled
     * and the exit code is 1.
     */
    public function handle(): int
    {
        $failed = 0;

        foreach (Organization::query()->lazyById() as $organization) {
            try {
                $this->reportOrganization($organization);
            } catch (Throwable $exception) {
                report($exception);
                $this->error("Organization #{$organization->getKey()}: the duplicate report failed, see the log.");
                $failed++;
            }
        }

        $this->info('Duplicate custom field values reported.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Print what one organization holds and tell its owner.
     *
     * The recipient is the member with the Owner role, never `created_by`, read with the organization after the counts.
     * The notifications are written at once, not queued, so that answer can't go stale before delivery.
     */
    private function reportOrganization(Organization $organization): void
    {
        $lines = app(TenantContext::class)->run($organization->getKey(), fn (): array => $this->duplicateLines());
        $possibleKeyedLines = app(TenantContext::class)->run($organization->getKey(), fn (): array => $this->possibleDuplicateLines());
        $possibleLines = array_values($possibleKeyedLines);

        if ($lines !== []) {
            $this->info("Organization #{$organization->getKey()}: ".implode('; ', $lines));
        }

        if ($possibleLines !== []) {
            $this->info("Organization #{$organization->getKey()}: ".implode('; ', $possibleLines));
        }

        if ($lines === [] && $possibleLines === []) {
            return;
        }

        $current = Organization::query()->find($organization->getKey());

        if ($current === null) {
            return;
        }

        $owner = $current->currentOwner();

        if ($owner === null) {
            $this->warn("Organization #{$organization->getKey()} has no owner to tell.");

            return;
        }

        if ($lines !== []) {
            $owner->notifyNow(Notification::make()
                ->warning()
                ->title('Duplicate values in unique fields')
                ->body(NotificationText::plain(implode("\n", $lines)))
                ->toDatabase());
        }

        if ($possibleLines !== []) {
            $owner->notifyNow(Notification::make()
                ->warning()
                ->title('Possible duplicate contacts and companies')
                ->body(NotificationText::plain(implode("\n", [...$possibleLines, 'Open a contact or company to see its possible duplicates. Nothing was merged.'])))
                ->actions($this->possibleDuplicateActions($current, array_keys($possibleKeyedLines)))
                ->toDatabase());
        }
    }

    /**
     * One line per unique field of the current organization that holds a value more than once.
     *
     * @return array<int, string>
     */
    private function duplicateLines(): array
    {
        $lines = [];

        foreach (CustomField::query()->where('unique', true)->orderBy('order')->get() as $field) {
            $lines[] = $this->duplicateLine($field->name, Contact::query(), $field->key);
        }

        foreach (CompanyCustomField::query()->where('unique', true)->orderBy('order')->get() as $field) {
            $lines[] = $this->duplicateLine($field->name, Company::query(), $field->key);
        }

        return array_values(array_filter($lines));
    }

    /**
     * One line per kind of possible duplicate the current organization holds (shared phone numbers, shared names at a
     * common company, shared company names), counted as groups; empty when there are none. Never lists a value.
     *
     * @return array<string, string> the lines, keyed by the possible-duplicates filter value they correspond to
     */
    private function possibleDuplicateLines(): array
    {
        $lines = [];

        if (($phones = PossibleDuplicateContacts::samePhoneGroupCount()) > 0) {
            $lines[PossibleDuplicateContacts::FILTER_SAME_PHONE] = "Same phone number: {$phones} numbers shared by more than one contact";
        }

        if (($names = PossibleDuplicateContacts::sameNameAndCompanyGroupCount()) > 0) {
            $lines[PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY] = "Same name at the same company: {$names} names shared by more than one contact";
        }

        if (($companies = PossibleDuplicateCompanies::sameNameGroupCount()) > 0) {
            $lines[PossibleDuplicateCompanies::FILTER_SAME_NAME] = "Same company name: {$companies} names shared by more than one company";
        }

        return $lines;
    }

    /**
     * One button per kind of possible duplicate found, in the order of the notification body, each opening the contacts
     * or companies list already filtered on that kind.
     *
     * @param  array<int, string>  $keys  the filter values of the kinds found
     * @return array<int, Action>
     */
    private function possibleDuplicateActions(Organization $organization, array $keys): array
    {
        $actions = [];

        foreach ($keys as $key) {
            $actions[] = match ($key) {
                PossibleDuplicateContacts::FILTER_SAME_PHONE => Action::make('sameContactPhones')
                    ->label('Contacts with the same phone')
                    ->url(ContactResource::getUrl('index', ['filters' => ['possible_duplicates' => ['value' => $key]]], panel: 'admin', tenant: $organization)),
                PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY => Action::make('sameContactNames')
                    ->label('Contacts with the same name')
                    ->url(ContactResource::getUrl('index', ['filters' => ['possible_duplicates' => ['value' => $key]]], panel: 'admin', tenant: $organization)),
                PossibleDuplicateCompanies::FILTER_SAME_NAME => Action::make('sameCompanyNames')
                    ->label('Companies with the same name')
                    ->url(CompanyResource::getUrl('index', ['filters' => ['possible_duplicates' => ['value' => $key]]], panel: 'admin', tenant: $organization)),
            };
        }

        return $actions;
    }

    /**
     * @param  Builder<Contact|Company>  $records
     */
    private function duplicateLine(string $fieldName, Builder $records, string $key): ?string
    {
        $duplicates = $records
            ->selectRaw('custom_field_values->>? as used_value', [$key])
            ->whereRaw("coalesce(custom_field_values->>?, '') not in ('', '[]')", [$key])
            ->groupBy('used_value')
            ->havingRaw('count(*) > 1')
            ->toBase();

        $count = DB::query()->fromSub($duplicates, 'duplicate_values')->count();

        return $count === 0 ? null : "{$fieldName}: {$count} values used more than once";
    }
}
