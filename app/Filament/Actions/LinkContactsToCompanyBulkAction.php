<?php

namespace App\Filament\Actions;

use App\Filament\Support\RecordKeyField;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Jobs\ResyncContactSegments;
use App\Models\Company;
use App\Models\Contact;
use App\Support\NotificationText;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The bulk "Link to company" of the contacts list. It only adds links: the other companies of a contact and the links
 * that already exist stay as they are. It refuses the whole run above `MAX_CONTACTS` selected contacts, counted before
 * any contact is loaded. Deleted, merged and erased contacts are not linked.
 *
 * The write locks the contacts in id order and then the company, the order of the contact merger, and reads both again,
 * so a contact erased or a company merged in the meantime gets no link. The contact lock is "for no key update": it
 * blocks an erasure, a merge, a deletion and a second run, but not the foreign key check of a company merge, which
 * locks the company first and would otherwise deadlock and fail.
 *
 * `attach()` fires no model event, so the segment resync of the newly linked contacts is queued here by hand.
 */
final class LinkContactsToCompanyBulkAction
{
    public const int MAX_CONTACTS = 200;

    private const int MAX_OPTIONS = 50;

    public static function make(): BulkAction
    {
        return BulkAction::make('linkToCompany')
            ->authorize('updateAny')
            ->authorizeIndividualRecords('update')
            ->label('Link to company')
            ->icon(Heroicon::OutlinedBuildingOffice2)
            ->modalHeading('Link contacts to a company')
            ->modalDescription('The selected contacts are linked to the chosen company. Their links to other companies stay. Segments that use companies are updated. To undo this, detach the contacts on the company\'s page.')
            ->modalSubmitActionLabel('Link contacts')
            ->schema([
                RecordKeyField::select('company_id')
                    ->label('Company')
                    ->options(fn (): array => self::labels(self::companies()))
                    ->getSearchResultsUsing(fn (string $search): array => self::labels(self::matching($search)))
                    ->getOptionLabelUsing(function (mixed $value): ?string {
                        $id = RecordKeyStateCast::toKey($value);

                        return $id === null ? null : (self::labels(self::companies()->whereKey($id))[$id] ?? null);
                    })
                    ->searchable()
                    ->required()
                    ->helperText('Type a name or a website to search all companies.')
                    ->validationMessages([
                        'required' => 'Choose a company.',
                        'in' => 'This company is no longer available. Choose again.',
                    ]),
            ])
            ->action(function (BulkAction $action, array $data): void {
                $selectedCount = $action->getSelectedRecordsQuery()->count();

                if ($selectedCount > self::MAX_CONTACTS) {
                    self::warn('Too many contacts selected', 'Select at most '.self::MAX_CONTACTS." contacts at a time. You selected {$selectedCount}. Nothing was changed.");

                    return;
                }

                $contactIds = $action->getIndividuallyAuthorizedSelectedRecords()->pluck('id')->all();
                $totalCount = $action->getTotalSelectedRecordsCount();

                $result = self::link($contactIds, (int) $data['company_id']);

                if ($result === null) {
                    self::warn('No contact was linked', 'This company was deleted or merged in the meantime. Nothing was changed.');

                    return;
                }

                ResyncContactSegments::dispatchForContacts(CurrentOrganization::find()?->id, $result['newIds']);

                self::report($result['company'], count($result['newIds']), $result['alreadyLinked'], $totalCount);
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @param  array<int, int>  $contactIds
     * @return array{company: string, newIds: array<int, int>, alreadyLinked: int}|null Null when the company is no longer available.
     */
    private static function link(array $contactIds, int $companyId): ?array
    {
        return DB::transaction(function () use ($contactIds, $companyId): ?array {
            $liveIds = Contact::query()
                ->whereKey($contactIds)
                ->whereNull('merged_into_id')
                ->whereNull('erased_at')
                ->orderBy('id')
                ->lockForNoKeyUpdate()
                ->pluck('id')
                ->all();

            $company = self::companies()->whereKey($companyId)->sharedLock()->first();

            if ($company === null) {
                return null;
            }

            $linkedIds = DB::table('company_contact')
                ->where('company_id', $company->id)
                ->whereIn('contact_id', $liveIds)
                ->pluck('contact_id')
                ->all();

            $newIds = array_values(array_diff($liveIds, $linkedIds));

            if ($newIds !== []) {
                $company->contacts()->attach($newIds);
            }

            return ['company' => $company->name, 'newIds' => $newIds, 'alreadyLinked' => count($linkedIds)];
        }, attempts: 3);
    }

    /**
     * The companies a contact can be linked to: live ones of the current organization that were not merged.
     *
     * @return Builder<Company>
     */
    private static function companies(): Builder
    {
        return Company::query()->whereNull('merged_into_id');
    }

    /**
     * The companies whose name or domain contains the typed text, taken literally, in any letter case.
     *
     * @return Builder<Company>
     */
    private static function matching(string $search): Builder
    {
        $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        return self::companies()->where(fn (Builder $query): Builder => $query->whereLike('name', $term)->orWhereLike('domain', $term));
    }

    /**
     * The first `MAX_OPTIONS` companies of the query by name, labelled with the domain when they have one.
     *
     * @param  Builder<Company>  $query
     * @return array<int, string>
     */
    private static function labels(Builder $query): array
    {
        return $query
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::MAX_OPTIONS)
            ->get(['id', 'name', 'domain'])
            ->mapWithKeys(fn (Company $company): array => [
                $company->id => $company->domain === null ? $company->name : "{$company->name} ({$company->domain})",
            ])
            ->all();
    }

    private static function report(string $companyName, int $linkedCount, int $alreadyLinkedCount, int $totalCount): void
    {
        $sentences = [];

        if ($alreadyLinkedCount > 0) {
            $sentences[] = $alreadyLinkedCount === 1
                ? '1 contact was already linked.'
                : "{$alreadyLinkedCount} contacts were already linked.";
        }

        $skippedCount = $totalCount - $linkedCount - $alreadyLinkedCount;

        if ($skippedCount > 0) {
            $sentences[] = $skippedCount === 1
                ? '1 contact was left unchanged: it is deleted, merged or erased.'
                : "{$skippedCount} contacts were left unchanged: they are deleted, merged or erased.";
        }

        if ($linkedCount === 0) {
            self::warn('No contact was linked', $totalCount === 0
                ? 'The selected contacts are no longer in this list.'
                : implode(' ', $sentences));

            return;
        }

        $notification = Notification::make()
            ->title(NotificationText::plain("Linked {$linkedCount} ".Str::plural('contact', $linkedCount)." to {$companyName}"))
            ->success();

        if ($sentences !== []) {
            $notification->body(NotificationText::plain(implode(' ', $sentences)));
        }

        $notification->send();
    }

    private static function warn(string $title, string $body): void
    {
        Notification::make()
            ->title(NotificationText::plain($title))
            ->body(NotificationText::plain($body))
            ->warning()
            ->send();
    }
}
