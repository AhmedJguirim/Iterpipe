<?php

namespace App\Services\Contacts;

use App\Enums\InvoiceStatus;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Task;
use App\Models\User;
use App\Support\Security\SecurityLog;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Erases the personal data of a contact (GDPR Art. 17) and of every contact merged into it, in one transaction. The contact row stays, anonymized
 * and in the trash for good; it is never hard-deleted.
 *
 * Erased: the name (replaced by "Erased contact #<id>"), email, phone, status, lead source, custom field values and merge snapshot; the links to tags
 * and companies; the subject and notes of the contact's activities and of the activities without a contact on its deals, and the title and notes of
 * its tasks and of the tasks without a contact on its deals; the sent-mail ledger rows to the contact and their Cc rows; and the bell messages
 * about the contact or about one of those tasks.
 * Kept: deals, activity and task rows without their text, the owner, the "do not email" flag, the merge links, and every issued invoice, which gets a
 * copy of the contact's name, email and phone first so that its PDF still shows who it was billed to. Draft invoices are not legal records and keep
 * pointing to the anonymized contact, and so do the quotes, which keep pointing to the anonymized contact and show its new name. The recurring invoice
 * templates are kept too, with their lines and notes; they create no draft while they bill the erased contact.
 *
 * The contact is locked and read again first, so two erasures at once write once, and the user's role is read again under the lock (admins and the owner
 * only). A merged contact is refused: its survivor is the one to erase.
 * Each contact is saved and deleted as a model, so the segments are resynced.
 */
class ContactEraser
{
    public const TASK_TITLE = 'Task of an erased contact';

    /**
     * @return bool False, with nothing written, when the contact no longer exists, was merged or was already erased, or the user may no longer erase it.
     */
    public function erase(Contact $contact, User $erasedBy): bool
    {
        $result = DB::transaction(function () use ($contact, $erasedBy): ?array {
            $locked = Contact::withTrashed()
                ->forOrganization($contact->organization_id)
                ->whereKey($contact->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->isMerged() || $locked->isErased()) {
                return null;
            }

            $erasedBy->forgetRoles();

            if (Gate::forUser($erasedBy)->denies('erase', $locked)) {
                return null;
            }

            $organizationId = $locked->organization_id;
            $mergedIds = $locked->mergedInIds();
            $ids = [...$mergedIds, $locked->id];

            $invoicesKept = $this->keepBillTo($organizationId, $ids);
            $this->deleteMailLedger($organizationId, $ids);
            $this->blankText($organizationId, $ids);

            $rows = Contact::withTrashed()->forOrganization($organizationId)->whereKey($ids)->get()->keyBy('id');

            foreach ($ids as $id) {
                $this->anonymize($rows->get($id), $erasedBy);
            }

            return ['merged' => count($mergedIds), 'invoices' => $invoicesKept];
        });

        if ($result === null) {
            return false;
        }

        SecurityLog::info('contact.erased', $erasedBy, [
            'contact_id' => $contact->id,
            'merged_contacts_erased' => $result['merged'],
            'invoices_kept' => $result['invoices'],
        ]);

        return true;
    }

    /**
     * How many contacts were merged into the contact, and how many issued invoices, quotes (every status) and recurring invoice templates of them and the contact itself are kept, for the confirmation text.
     *
     * @return array{merged: int, invoices: int, quotes: int, recurring: int}
     */
    public function preview(Contact $contact): array
    {
        $mergedIds = $contact->mergedInIds();

        return [
            'merged' => count($mergedIds),
            'invoices' => Invoice::forOrganization($contact->organization_id)
                ->whereIn('contact_id', [...$mergedIds, $contact->id])
                ->where('status', '!=', InvoiceStatus::Draft)
                ->count(),
            'quotes' => Quote::forOrganization($contact->organization_id)
                ->whereIn('contact_id', [...$mergedIds, $contact->id])
                ->count(),
            'recurring' => RecurringInvoice::forOrganization($contact->organization_id)
                ->whereIn('contact_id', [...$mergedIds, $contact->id])
                ->count(),
        ];
    }

    /**
     * Copies the name, email and phone of each contact onto its issued invoices that have no copy yet.
     *
     * @param  list<int>  $ids
     * @return int The number of issued invoices that now hold a copy.
     */
    private function keepBillTo(int $organizationId, array $ids): int
    {
        $kept = 0;

        foreach (Contact::withTrashed()->forOrganization($organizationId)->whereKey($ids)->get() as $contact) {
            $kept += Invoice::forOrganization($organizationId)
                ->where('contact_id', $contact->id)
                ->where('status', '!=', InvoiceStatus::Draft)
                ->whereNull('billing_contact_name')
                ->update([
                    'billing_contact_name' => $contact->name,
                    'billing_contact_email' => $contact->email,
                    'billing_contact_phone' => $contact->phone,
                ]);
        }

        return $kept;
    }

    /**
     * @param  list<int>  $ids
     */
    private function deleteMailLedger(int $organizationId, array $ids): void
    {
        OutboundEmailCc::forOrganization($organizationId)->whereIn('contact_id', $ids)->delete();
        OutboundEmail::forOrganization($organizationId)->whereIn('contact_id', $ids)->delete();
    }

    /**
     * @param  list<int>  $ids
     */
    private function blankText(int $organizationId, array $ids): void
    {
        Activity::forOrganization($organizationId)->whereIn('contact_id', $ids)->update(['subject' => null, 'notes' => null]);

        Activity::forOrganization($organizationId)
            ->whereNull('contact_id')
            ->whereIn('deal_id', Deal::forOrganization($organizationId)->select('id')->whereIn('contact_id', $ids))
            ->update(['subject' => null, 'notes' => null]);

        $tasksOfContacts = Task::withTrashed()->forOrganization($organizationId)->whereIn('contact_id', $ids);
        $tasksOfTheirDeals = Task::withTrashed()->forOrganization($organizationId)
            ->whereNull('contact_id')
            ->whereIn('deal_id', Deal::forOrganization($organizationId)->select('id')->whereIn('contact_id', $ids));

        $this->deleteBellMessages($ids, [...$tasksOfContacts->clone()->pluck('id'), ...$tasksOfTheirDeals->clone()->pluck('id')]);

        $tasksOfContacts->update(['title' => self::TASK_TITLE, 'notes' => null]);
        $tasksOfTheirDeals->update(['title' => self::TASK_TITLE, 'notes' => null]);
    }

    /**
     * Deletes every bell message, of any user, read or not, that is about one of the contacts or of the tasks whose title is blanked.
     *
     * @param  list<int>  $contactIds
     * @param  list<int>  $taskIds
     */
    private function deleteBellMessages(array $contactIds, array $taskIds): void
    {
        DatabaseNotification::query()->whereIn('data->contact_id', $contactIds)->orWhereIn('data->task_id', $taskIds)->delete();
    }

    private function anonymize(Contact $contact, User $erasedBy): void
    {
        $contact->tags()->detach();
        $contact->companies()->detach();

        $contact->name = 'Erased contact #'.$contact->id;
        $contact->email = null;
        $contact->phone = null;
        $contact->status = null;
        $contact->lead_source = null;
        $contact->custom_field_values = [];
        $contact->merge_snapshot = null;
        $contact->erased_at = now();
        $contact->erased_by_id = $erasedBy->id;
        $contact->save();

        if (! $contact->trashed()) {
            $contact->delete();
        }
    }
}
