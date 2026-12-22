<?php

namespace App\Services\Invoices;

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use App\Models\Organization;
use App\Support\NotificationText;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Tells the owner of an organization, in the panel bell only, that a run of the recurring invoices created drafts to
 * review.
 */
class RecurringDraftsNotice
{
    /**
     * Notifies the current owner of the organization, the member with the Owner role, never `created_by`. Everything is
     * read again from the database at this moment and the row is written at once, not queued, so those checks can't go
     * stale. Nothing is sent when there is no draft, the organization is gone, nobody is its owner or the owner may not
     * see its invoices.
     *
     * @param  int  $created  the drafts this run created
     * @param  int  $late  how many of them have a date already past
     */
    public function send(Organization $organization, int $created, int $late): void
    {
        if ($created === 0) {
            return;
        }

        app(TenantContext::class)->run($organization->getKey(), function () use ($organization, $created, $late): void {
            $current = Organization::query()->find($organization->getKey());

            if ($current === null) {
                return;
            }

            $owner = $current->members()->wherePivot('role', OrganizationRole::Owner->value)->first();

            if ($owner === null || Gate::forUser($owner)->denies('viewAny', Invoice::class)) {
                return;
            }

            $owner->notifyNow($this->notification($current, $created, $late)->toDatabase());
        });
    }

    private function notification(Organization $organization, int $created, int $late): Notification
    {
        $title = "{$created} draft ".Str::plural('invoice', $created).' ready to review';
        $body = "Created from the recurring invoices of {$organization->name}. Nothing was sent to your clients.";

        if ($late === 1) {
            $body .= ' 1 has a past date and is marked "Created late".';
        }

        if ($late > 1) {
            $body .= " {$late} have a past date and are marked \"Created late\".";
        }

        return Notification::make()
            ->info()
            ->icon(Heroicon::OutlinedArrowPath)
            ->title(NotificationText::plain($title))
            ->body(NotificationText::plain($body))
            ->actions([
                Action::make('reviewDrafts')
                    ->label('Review drafts')
                    ->url(InvoiceResource::getUrl('index', ['filters' => [
                        'status' => ['values' => [InvoiceStatus::Draft->value]],
                        'recurring' => ['isActive' => 1],
                    ]], panel: 'admin', tenant: $organization)),
            ]);
    }
}
