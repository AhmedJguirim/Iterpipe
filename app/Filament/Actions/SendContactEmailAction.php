<?php

namespace App\Filament\Actions;

use App\Filament\Support\GuardedRichEditor;
use App\Filament\Support\RecordKeyField;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\EmailTemplate;
use App\Models\Organization;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\ContactMailAttachments;
use App\Support\Mail\ContactMailBody;
use App\Support\Mail\ContactMailBodyRule;
use App\Support\Mail\ContactMailLimits;
use App\Support\Mail\EmailSignature;
use App\Support\Mail\EmailSuppression;
use App\Support\Mail\MailtoLink;
use App\Support\Mail\MergeFields;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Throwable;

/**
 * The Send email action shared by View contact (FEAT-176), View deal (FEAT-189) and Edit company (FEAT-194): a
 * rich-text mail (sanitised on the server, FEAT-190) queued to a contact's own address, with up to `MAX_CC` other contacts copied (FEAT-195 on the
 * company page, FEAT-196 on View contact and View deal: contacts sharing a company with the contact, or contacts of
 * the deal's company). The recipients are never taken from the form data. Up to `ContactMailAttachments::MAX_FILES`
 * files can be attached (FEAT-193): the field keeps them as temporary uploads, and `send()` checks them again on the
 * server before anything is written or counted. Attachments are scanned by ClamAV after the mail limits are claimed
 * (FEAT-199). Sending is part of the paid plan (FEAT-241): on a free organization the modal shows the contact's address and
 * a link to the user's own mail app instead of the form, and every entry point refuses on the server (the plan is read
 * fresh from the database, before anything is written, counted, scanned or stored).
 */
final class SendContactEmailAction
{
    private const int MAX_COMPANY_RECIPIENTS = 200;

    public const int MAX_CC = 5;

    private const string FREE_DESCRIPTION = 'Your organization is on the free plan. Sending email from here is part of the paid plan, so write this one in your own mail app. Use Log Activity afterwards to keep it in the history.';

    private const string FREE_REFUSAL = 'Your organization is on the free plan, so this email was not sent. Click Send email again to write it in your own mail app.';

    /**
     * The action of View contact: hidden for a merged or deleted contact, disabled while the address cannot be mailed.
     */
    public static function forContact(): Action
    {
        return Action::make('sendEmail')
            ->authorize('update')
            ->label('Send email')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->visible(fn (Contact $record): bool => ! $record->isMerged() && ! $record->trashed())
            ->disabled(fn (Contact $record): bool => ! ContactEmails::isSendableAddress($record->email))
            ->tooltip(fn (Contact $record): ?string => match (true) {
                blank($record->email) => 'Add an email address to this contact first.',
                ! ContactEmails::isSendableAddress($record->email) => "Correct this contact's email address first.",
                default => null,
            })
            ->modalHeading(fn (Contact $record): string => 'Email '.$record->name)
            ->modalDescription(fn (Contact $record): string => self::isPaid($record)
                ? 'To '.$record->email.'. Replies go to your email address. The email is logged on each contact.'
                : self::FREE_DESCRIPTION)
            ->modalSubmitActionLabel('Send')
            ->modalSubmitAction(fn (Contact $record): ?bool => self::isPaid($record) ? null : false)
            ->modalCancelActionLabel(fn (Contact $record): string => self::isPaid($record) ? 'Cancel' : 'Close')
            ->schema(fn (Contact $record): array => self::isPaid($record)
                ? [
                    self::ccField(fn (Contact $record): array => self::contactCcOptions($record), 'A contact in Cc no longer shares a company with this contact. Remove it.')
                        ->helperText('Only contacts that share a company with this contact can be copied.'),
                    self::templateField(fn (Contact $record, Get $get): array => self::contactMergeValues($record)),
                    ...self::fields(),
                ]
                : self::freeFields(fn (Model $record, Get $get): ?Contact => $record instanceof Contact ? $record : null))
            ->fillForm(fn (Contact $record): array => self::isPaid($record) ? self::defaults($record) + ['cc_contact_ids' => []] : [])
            ->action(fn (array $data, Contact $record) => self::sendForContact($record->refresh(), $data));
    }

    /**
     * The action of View deal: mails the deal's contact, read on the server. A hidden `contact_id` only detects a
     * contact swapped under the open modal.
     */
    public static function forDeal(): Action
    {
        return Action::make('sendEmail')
            ->authorize('update')
            ->label('Send email')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->disabled(fn (Deal $record): bool => self::dealRecipientProblem($record) !== null)
            ->tooltip(fn (Deal $record): ?string => self::dealRecipientProblem($record))
            ->modalHeading(fn (Deal $record): string => 'Email '.$record->contact?->name)
            ->modalDescription(fn (Deal $record): string => self::isPaid($record)
                ? 'To '.$record->contact?->email.'. Replies go to your email address. The email is logged on each contact and on this deal.'
                : self::FREE_DESCRIPTION)
            ->modalSubmitActionLabel('Send')
            ->modalSubmitAction(fn (Deal $record): ?bool => self::isPaid($record) ? null : false)
            ->modalCancelActionLabel(fn (Deal $record): string => self::isPaid($record) ? 'Cancel' : 'Close')
            ->schema(fn (Deal $record): array => self::isPaid($record)
                ? [
                    self::ccField(fn (Deal $record): array => self::dealCcOptions($record), "A contact in Cc is no longer linked to this deal's company. Remove it.")
                        ->helperText(fn (Deal $record): string => $record->company()->exists() ? "Only contacts of this deal's company can be copied." : 'Link a company to this deal to copy its contacts.'),
                    self::templateField(fn (Deal $record, Get $get): array => self::dealMergeValues($record)),
                    ...self::fields(),
                    RecordKeyField::hidden('contact_id'),
                ]
                : self::freeFields(fn (Model $record, Get $get): ?Contact => $record instanceof Deal ? $record->contact()->first() : null))
            ->fillForm(fn (Deal $record): array => ! self::isPaid($record) ? [] : ($record->contact === null
                ? ['contact_id' => $record->contact_id, 'cc_contact_ids' => []]
                : self::defaults($record->contact) + ['contact_id' => $record->contact_id, 'cc_contact_ids' => []]))
            ->action(fn (array $data, Deal $record) => self::sendForDeal($record->refresh(), $data));
    }

    /**
     * The action of Edit company: mails one picked contact of the company, read again on the server through the
     * company's contacts. The form's `contact_id` only names which one; the address is never taken from the form.
     */
    public static function forCompany(): Action
    {
        return Action::make('sendEmail')
            ->authorize('update')
            ->label('Send email')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->visible(fn (Company $record): bool => ! $record->trashed() && ! $record->isMerged())
            ->disabled(fn (Company $record): bool => self::companyRecipientOptions($record) === [])
            ->tooltip(fn (Company $record): ?string => self::companyRecipientOptions($record) === [] ? 'Link a contact with an email address to this company first.' : null)
            ->modalHeading(fn (Company $record): string => 'Email a contact of '.$record->name)
            ->modalDescription(fn (Company $record): string => self::isPaid($record)
                ? 'Replies go to your email address. The email is logged on each contact and on this company.'
                : self::FREE_DESCRIPTION)
            ->modalSubmitActionLabel('Send')
            ->modalSubmitAction(fn (Company $record): ?bool => self::isPaid($record) ? null : false)
            ->modalCancelActionLabel(fn (Company $record): string => self::isPaid($record) ? 'Cancel' : 'Close')
            ->schema(fn (Company $record): array => self::isPaid($record)
                ? [
                    self::companyToField(),
                    self::ccField(fn (Company $record): array => self::companyRecipientOptions($record), 'A contact in Cc can no longer be emailed from this company. Remove it.')
                        ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if (is_array($value) && is_numeric($get('contact_id')) && in_array((int) $get('contact_id'), array_map('intval', $value), true)) {
                                $fail('The contact in To cannot also be in Cc.');
                            }
                        }),
                    self::templateField(fn (Company $record, Get $get): array => self::companyMergeValues($record, $get), needsContact: true),
                    ...self::fields(),
                ]
                : [
                    self::companyToField(),
                    ...self::freeFields(fn (Model $record, Get $get): ?Contact => self::pickedCompanyContact($record, $get)),
                ])
            ->fillForm(function (Company $record): array {
                $options = self::companyRecipientOptions($record);
                $picked = count($options) === 1 ? array_key_first($options) : null;

                if (! self::isPaid($record)) {
                    return ['contact_id' => $picked];
                }

                return [
                    'contact_id' => $picked,
                    'cc_contact_ids' => [],
                    'subject' => '',
                    'message' => '<p>Hello,</p><p></p>'.self::closing(),
                ];
            })
            ->action(fn (array $data, Company $record) => self::sendForCompany($record->refresh(), $data));
    }

    /**
     * Queues a rich-text mail to the contact's own address (FEAT-176, body FEAT-190: refused here when the sanitised body is empty or too long). The contact is refused, with a notification and
     * nothing written, when it was merged or deleted, has no address, the address is marked "Do not email" or a mail
     * cap is reached. The counters are given back if queuing fails. Authorization is the action's `update` check,
     * re-run by Filament when the action is called. A deal or company, when given, is linked to the logged Email activity.
     * Copied contacts (FEAT-195) get the same checks as the To contact, each by name, and every person in To or Cc counts
     * as one email against the caps.
     *
     * @param  array<string, mixed>  $data
     * @param  list<Contact>  $ccContacts
     */
    public static function send(Contact $contact, array $data, ?Deal $deal = null, ?Company $company = null, array $ccContacts = []): void
    {
        /** @var User $user */
        $user = auth()->user();
        $context = ['contact_id' => $contact->getKey()]
            + ($deal === null ? [] : ['deal_id' => $deal->getKey()])
            + ($company === null ? [] : ['company_id' => $company->getKey()])
            + ($ccContacts === [] ? [] : ['cc_count' => count($ccContacts)]);

        if (self::refusedForFreePlan($contact->organization_id, $context)) {
            return;
        }

        if ($contact->isMerged()) {
            self::refuse('Email not sent', 'This contact was merged. Email the contact it was merged into.');

            return;
        }

        if ($contact->trashed()) {
            self::refuse('Email not sent', 'This contact is deleted. Restore it before emailing them.');

            return;
        }

        if (blank($contact->email)) {
            self::refuse('Email not sent', 'This contact has no email address. Add one before emailing them.');

            return;
        }

        if (! ContactEmails::isSendableAddress($contact->email)) {
            self::refuse('Email not sent', "This contact's email address cannot receive mail from the app. Correct it on the contact first.");

            return;
        }

        $suppressing = EmailSuppression::suppressingContact($contact->organization_id, $contact->email);

        if ($suppressing !== null) {
            SecurityLog::refusal('contact_mail.refused', $context + ['reason' => 'suppressed']);
            self::refuse('Email not sent', EmailSuppression::refusalMessage($suppressing));

            return;
        }

        $seen = [mb_strtolower(trim($contact->email)) => true];

        foreach ($ccContacts as $ccContact) {
            if ($ccContact->isMerged()) {
                self::refuse('Email not sent', "{$ccContact->name} was merged. Remove them from Cc and copy the contact they were merged into.");

                return;
            }

            if ($ccContact->trashed()) {
                self::refuse('Email not sent', "{$ccContact->name} is deleted. Remove them from Cc.");

                return;
            }

            if (blank($ccContact->email) || ! ContactEmails::isSendableAddress($ccContact->email)) {
                self::refuse('Email not sent', "{$ccContact->name} has no email address the app can mail. Remove them from Cc.");

                return;
            }

            $ccSuppressing = EmailSuppression::suppressingContact($ccContact->organization_id, $ccContact->email);

            if ($ccSuppressing !== null) {
                SecurityLog::refusal('contact_mail.refused', $context + ['reason' => 'suppressed']);
                self::refuse('Email not sent', EmailSuppression::refusalMessage($ccSuppressing));

                return;
            }

            $address = mb_strtolower(trim($ccContact->email));

            if (isset($seen[$address])) {
                self::refuse('Email not sent', "{$ccContact->name} has the same email address as another contact in To or Cc. Remove one of them.");

                return;
            }

            $seen[$address] = true;
        }

        $bodyProblem = ContactMailBody::problem((string) $data['message']);

        if ($bodyProblem !== null) {
            self::refuse('Email not sent', $bodyProblem);

            return;
        }

        $attachments = array_values(Arr::wrap($data['attachments'] ?? []));

        if (ContactMailAttachments::problem($attachments) !== null) {
            SecurityLog::refusal('contact_mail.refused', $context + ['reason' => 'attachment']);
            self::refuse('Email not sent', (string) ContactMailAttachments::problem($attachments));

            return;
        }

        $recipients = 1 + count($ccContacts);
        $refusal = ContactMailLimits::claim($contact->organization, $user, $recipients);

        if ($refusal !== null) {
            SecurityLog::refusal('contact_mail.refused', $context + ['reason' => 'limit']);
            self::refuse('Too many emails', $refusal);

            return;
        }

        $scanProblem = $attachments === [] ? null : ContactMailAttachments::scanProblem($attachments);

        if ($scanProblem !== null) {
            ContactMailLimits::release($contact->organization, $user, $recipients);
            SecurityLog::refusal('contact_mail.refused', $context + ['reason' => $scanProblem['reason']] + ($scanProblem['signature'] === null ? [] : ['signature' => $scanProblem['signature']]));
            self::refuse('Email not sent', $scanProblem['message']);

            return;
        }

        try {
            app(ContactEmails::class)->queue($contact, $user, (string) $data['subject'], (string) $data['message'], $deal, $company, $ccContacts, $attachments);
        } catch (Throwable $exception) {
            ContactMailLimits::release($contact->organization, $user, $recipients);

            throw $exception;
        }

        Notification::make()
            ->success()
            ->title('Email sent')
            ->body(NotificationText::plain('It is on its way to '.mb_strtolower(trim($contact->email)).self::copiedText(count($ccContacts)).'.'))
            ->send();
    }

    /**
     * Mails the deal's current contact, read again on the server (FEAT-189). Refused with a notification, nothing
     * written or counted, when the deal has no contact, the contact is deleted, or the form's `contact_id` is not the
     * deal's contact (the contact changed while the modal was open, or the value was forged); then `send()` applies
     * the contact checks.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sendForDeal(Deal $deal, array $data): void
    {
        if (self::refusedForFreePlan($deal->organization_id, ['deal_id' => $deal->getKey()])) {
            return;
        }

        $contact = $deal->contact()->first();

        if ($deal->contact_id === null) {
            self::refuse('Email not sent', 'This deal has no contact. Link one before emailing.');

            return;
        }

        if ($contact === null) {
            self::refuse('Email not sent', "This deal's contact is deleted. Restore it or link another contact before emailing.");

            return;
        }

        $shown = $data['contact_id'] ?? null;

        if (! is_numeric($shown) || (int) $shown !== $deal->contact_id) {
            self::refuse('Email not sent', "This deal's contact changed while you were writing. Check the recipient and send again.");

            return;
        }

        $ccIds = self::pickedCcIds($data, $contact->getKey());

        if ($ccIds === null) {
            return;
        }

        if ($ccIds === []) {
            self::send($contact, $data, $deal);

            return;
        }

        $company = $deal->company()->first();

        if ($company === null) {
            self::refuse('Email not sent', 'This deal has no company any more, so no one can be copied. Remove the contacts in Cc and send again.');

            return;
        }

        $ccContacts = $company->contacts()->whereKey($ccIds)->orderBy('contacts.name')->orderBy('contacts.id')->get();

        if ($ccContacts->count() !== count($ccIds)) {
            self::refuse('Email not sent', "A contact in Cc is no longer linked to this deal's company. Remove it and send again.");

            return;
        }

        self::send($contact, $data, $deal, null, $ccContacts->all());
    }

    /**
     * Mails the contact with other contacts copied (FEAT-196). The Cc ids must be a list of at most `MAX_CC` ids of
     * other contacts that still share a live company with the contact; otherwise a notification refuses, nothing is
     * written or counted. A merged or deleted Cc contact is not found and lands in the same refusal. Then `send()`
     * applies the contact checks to the To and each Cc contact.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sendForContact(Contact $contact, array $data): void
    {
        if (self::refusedForFreePlan($contact->organization_id, ['contact_id' => $contact->getKey()])) {
            return;
        }

        $ccIds = self::pickedCcIds($data, $contact->getKey());

        if ($ccIds === null) {
            return;
        }

        if ($ccIds === []) {
            self::send($contact, $data);

            return;
        }

        $companyIds = $contact->companies()->pluck('companies.id');
        $ccContacts = Contact::query()
            ->whereKey($ccIds)
            ->whereHas('companies', fn (Builder $companies): Builder => $companies->whereIn('companies.id', $companyIds))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        if ($ccContacts->count() !== count($ccIds)) {
            self::refuse('Email not sent', 'A contact in Cc no longer shares a company with this contact. Remove it and send again.');

            return;
        }

        self::send($contact, $data, null, null, $ccContacts->all());
    }

    /**
     * The Cc ids of the form: a list of unique ids, at most `MAX_CC`, not the To contact. A refusal is notified and
     * returns null (nothing written); the caller then stops.
     *
     * @param  array<string, mixed>  $data
     * @return list<int>|null
     */
    private static function pickedCcIds(array $data, int $toId): ?array
    {
        $ccIds = $data['cc_contact_ids'] ?? [];

        if (! is_array($ccIds) || collect($ccIds)->contains(fn (mixed $id): bool => ! is_numeric($id))) {
            self::refuse('Email not sent', 'Pick the contacts to copy again.');

            return null;
        }

        $ccIds = array_values(array_unique(array_map('intval', $ccIds)));

        if (count($ccIds) > self::MAX_CC) {
            self::refuse('Email not sent', 'You can copy at most 5 contacts.');

            return null;
        }

        if (in_array($toId, $ccIds, true)) {
            self::refuse('Email not sent', 'The contact in To cannot also be in Cc.');

            return null;
        }

        return $ccIds;
    }

    /**
     * The Cc picker shared by the four send email actions: ids only, at most `MAX_CC`.
     *
     * @param  Closure(): array<int, string>  $options
     */
    private static function ccField(Closure $options, string $notReachableMessage): Select
    {
        return RecordKeyField::multiSelect('cc_contact_ids')
            ->label('Cc')
            ->options($options)
            ->searchable()
            ->maxItems(self::MAX_CC)
            ->placeholder('Copy other contacts (optional)')
            ->validationMessages([
                'max' => 'You can copy at most 5 contacts.',
                '*.in' => $notReachableMessage,
            ]);
    }

    /**
     * Mails one contact of the company, read again on the server (FEAT-194). Refused with a notification, nothing
     * written or counted, when the company is deleted or merged, no contact was picked, or the picked contact is not
     * (or no longer) one of the company's contacts, or the Cc ids (FEAT-195) are not a list of at most `MAX_CC` ids of
     * other, still linked contacts of the company; then `send()` applies the contact checks to the To and each Cc contact.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sendForCompany(Company $company, array $data): void
    {
        if (self::refusedForFreePlan($company->organization_id, ['company_id' => $company->getKey()])) {
            return;
        }

        if ($company->trashed() || $company->isMerged()) {
            self::refuse('Email not sent', 'This company is deleted or merged. Email from a live company.');

            return;
        }

        $picked = $data['contact_id'] ?? null;

        if (! is_numeric($picked)) {
            self::refuse('Email not sent', 'Pick a contact to email.');

            return;
        }

        $contact = $company->contacts()->whereKey((int) $picked)->first();

        if ($contact === null) {
            self::refuse('Email not sent', 'This contact is no longer linked to this company. Pick another one.');

            return;
        }

        $ccIds = self::pickedCcIds($data, $contact->getKey());

        if ($ccIds === null) {
            return;
        }

        $ccContacts = $ccIds === []
            ? collect()
            : $company->contacts()->whereKey($ccIds)->orderBy('contacts.name')->orderBy('contacts.id')->get();

        if ($ccContacts->count() !== count($ccIds)) {
            self::refuse('Email not sent', 'A contact in Cc is no longer linked to this company. Remove it and send again.');

            return;
        }

        self::send($contact, $data, null, $company, $ccContacts->all());
    }

    /**
     * The tail of the success sentence: nothing without Cc, else " and {n} contact(s) in Cc".
     */
    private static function copiedText(int $count): string
    {
        return match (true) {
            $count === 0 => '',
            $count === 1 => ' and 1 contact in Cc',
            default => " and {$count} contacts in Cc",
        };
    }

    /**
     * Whether the record's organization is on the paid plan, read from the record at this request (FEAT-241). It only
     * picks which modal to show; the server rules in `refusedForFreePlan()` and `ContactEmails::queue()` decide a send.
     */
    private static function isPaid(Model $record): bool
    {
        return $record->organization?->isPaid() === true;
    }

    /**
     * Server rule of FEAT-241: the plan is read fresh from the database, before anything else is checked, written,
     * counted, scanned or stored. A free organization gets one `contact_mail.refused` line (reason `plan`) and the
     * notification; the caller stops.
     *
     * @param  array<string, scalar|null>  $context
     */
    private static function refusedForFreePlan(int $organizationId, array $context): bool
    {
        if (Organization::query()->find($organizationId)?->isPaid() === true) {
            return false;
        }

        SecurityLog::refusal('contact_mail.refused', $context + ['reason' => 'plan']);
        self::refuse('Email not sent', self::FREE_REFUSAL);

        return true;
    }

    /**
     * The "To" select of the company modal, on both plans.
     */
    private static function companyToField(): Select
    {
        return RecordKeyField::select('contact_id')
            ->label('To')
            ->options(fn (Company $record): array => self::companyRecipientOptions($record))
            ->searchable()
            ->required()
            ->placeholder('Pick a contact')
            ->live()
            ->afterStateUpdated(function (Get $get, Set $set): void {
                if ($get('email_template_id') === null) {
                    return;
                }

                $set('email_template_id', null);

                Notification::make()
                    ->warning()
                    ->title('Check the message')
                    ->body('The template was filled in for the previous contact. Pick the template again to fill it in for this one.')
                    ->send();
            })
            ->validationMessages([
                'required' => 'Pick a contact to email.',
                'in' => 'This contact can no longer be emailed from this company. Pick another one.',
            ]);
    }

    /**
     * The contact picked in the company modal, only when its id is one of the company's mailable contacts (a forged or
     * other-organization id gives null), read through the company's own contacts.
     */
    private static function pickedCompanyContact(Model $record, Get $get): ?Contact
    {
        $id = RecordKeyStateCast::toKey($get('contact_id'));

        if (! $record instanceof Company || $id === null || ! array_key_exists($id, self::companyRecipientOptions($record))) {
            return null;
        }

        return $record->contacts()->whereKey($id)->first();
    }

    /**
     * What the free plan's modal shows instead of the form (FEAT-241): the contact's address (copyable) and a link that
     * opens the user's own mail app, or the "Do not email" sentence. `$contactFor` gives the contact to write to, or
     * null. No address and no link while there is no mailable contact or the contact is marked "Do not email".
     *
     * @param  Closure(Model, Get): ?Contact  $contactFor
     * @return list<TextEntry|Actions>
     */
    private static function freeFields(Closure $contactFor): array
    {
        $mailable = function (Model $record, Get $get) use ($contactFor): ?Contact {
            $contact = $contactFor($record, $get);

            if ($contact === null || $contact->isMerged() || $contact->trashed() || ! ContactEmails::isSendableAddress($contact->email)) {
                return null;
            }

            return $contact;
        };
        $suppressing = function (Model $record, Get $get) use ($mailable): ?Contact {
            $contact = $mailable($record, $get);

            return $contact === null ? null : EmailSuppression::suppressingContact($contact->organization_id, $contact->email);
        };

        return [
            TextEntry::make('mail_app_to')
                ->label('To')
                ->state(fn (Model $record, Get $get): ?string => ($contact = $mailable($record, $get)) === null ? null : mb_strtolower(trim($contact->email)))
                ->copyable()
                ->visible(fn (Model $record, Get $get): bool => $mailable($record, $get) !== null && $suppressing($record, $get) === null),
            Actions::make([
                Action::make('openMailApp')
                    ->label('Open my mail app')
                    ->icon(Heroicon::OutlinedEnvelope)
                    ->url(fn (Model $record, Get $get): ?string => ($contact = $mailable($record, $get)) === null ? null : MailtoLink::to($contact->email)),
            ])
                ->visible(fn (Model $record, Get $get): bool => $mailable($record, $get) !== null && $suppressing($record, $get) === null),
            TextEntry::make('mail_app_blocked')
                ->hiddenLabel()
                ->state(fn (Model $record, Get $get): ?string => ($contact = $suppressing($record, $get)) === null ? null : EmailSuppression::refusalMessage($contact))
                ->visible(fn (Model $record, Get $get): bool => $suppressing($record, $get) !== null),
        ];
    }

    /**
     * The contacts of the company that can be picked: live, not merged, with an address the app can mail, by name,
     * at most `MAX_COMPANY_RECIPIENTS`. Contacts marked "Do not email" are listed and refused at submit.
     *
     * @return array<int, string>
     */
    private static function companyRecipientOptions(Company $company): array
    {
        return self::recipientOptions($company->contacts()
            ->whereNull('contacts.merged_into_id')
            ->whereNotNull('contacts.email')
            ->orderBy('contacts.name')
            ->orderBy('contacts.id')
            ->limit(self::MAX_COMPANY_RECIPIENTS)
            ->get(['contacts.id', 'contacts.name', 'contacts.email']));
    }

    /**
     * The contacts that can be copied from View contact (FEAT-196): other live, not merged contacts that share a live
     * company with this contact, same shape and cap as the company page.
     *
     * @return array<int, string>
     */
    private static function contactCcOptions(Contact $contact): array
    {
        $companyIds = $contact->companies()->pluck('companies.id');

        return self::recipientOptions(Contact::query()
            ->whereKeyNot($contact->getKey())
            ->whereNull('merged_into_id')
            ->whereNotNull('email')
            ->whereHas('companies', fn (Builder $companies): Builder => $companies->whereIn('companies.id', $companyIds))
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::MAX_COMPANY_RECIPIENTS)
            ->get(['id', 'name', 'email']));
    }

    /**
     * The contacts that can be copied from View deal (FEAT-196): the contacts of the deal's live company other than the
     * deal's contact; none when the deal has no live company.
     *
     * @return array<int, string>
     */
    private static function dealCcOptions(Deal $deal): array
    {
        $company = $deal->company()->first();

        if ($company === null) {
            return [];
        }

        return Arr::except(self::companyRecipientOptions($company), [$deal->contact_id]);
    }

    /**
     * The select options of the contacts whose address the app can mail: "name — address".
     *
     * @param  iterable<Contact>  $contacts
     * @return array<int, string>
     */
    private static function recipientOptions(iterable $contacts): array
    {
        $options = [];

        foreach ($contacts as $contact) {
            if (ContactEmails::isSendableAddress($contact->email)) {
                $options[$contact->id] = $contact->name.' — '.mb_strtolower(trim($contact->email));
            }
        }

        return $options;
    }

    /**
     * Why the deal's contact cannot be mailed now, as a tooltip with no user text, or null when it can.
     */
    private static function dealRecipientProblem(Deal $deal): ?string
    {
        if ($deal->contact_id === null) {
            return 'Link a contact to this deal first.';
        }

        $contact = $deal->contact()->first();

        return match (true) {
            $contact === null => "This deal's contact is deleted. Restore it or link another contact first.",
            $contact->isMerged() => "This deal's contact was merged. Link the contact it was merged into first.",
            blank($contact->email) => "Add an email address to this deal's contact first.",
            ! ContactEmails::isSendableAddress($contact->email) => "Correct the email address of this deal's contact first.",
            default => null,
        };
    }

    /**
     * The template picker of the three send email actions (FEAT-198): picking one replaces the subject and the message
     * with the template, every merge field that has a value filled in (message values escaped as text). The id is never
     * part of the submitted data and never validated (a template deleted under the open modal does not block the send);
     * the lookup is scoped to the organization, so another organization's id finds nothing.
     *
     * @param  Closure(Model, Get): array<string, ?string>  $values
     */
    private static function templateField(Closure $values, bool $needsContact = false): Select
    {
        return RecordKeyField::select('email_template_id')
            ->label('Template')
            ->placeholder('No template')
            ->options(fn (): array => EmailTemplate::query()
                ->orderBy('name')
                ->orderBy('id')
                ->limit(EmailTemplate::MAX_PER_ORGANIZATION)
                ->pluck('name', 'id')
                ->all())
            ->searchable()
            ->live()
            ->dehydrated(false)
            ->validatedWhenNotDehydrated(false)
            ->visible(fn (): bool => EmailTemplate::query()->exists())
            ->disabled(fn (Get $get): bool => $needsContact && RecordKeyStateCast::toKey($get('contact_id')) === null)
            ->helperText($needsContact
                ? fn (Get $get): string => RecordKeyStateCast::toKey($get('contact_id')) === null
                    ? 'Pick a contact first. Picking a template replaces the subject and the message.'
                    : 'Picking a template replaces the subject and the message.'
                : 'Picking a template replaces the subject and the message.')
            ->afterStateUpdated(function (?int $state, Set $set, Get $get, Model $record) use ($values): void {
                if ($state === null) {
                    return;
                }

                $template = EmailTemplate::query()->find($state);

                if ($template === null) {
                    Notification::make()
                        ->warning()
                        ->title('Template not found')
                        ->body('This template no longer exists. Pick another one.')
                        ->send();
                    $set('email_template_id', null);

                    return;
                }

                $fieldValues = $values($record, $get);
                $subject = MergeFields::fill($template->subject, $fieldValues, asHtml: false);
                $message = MergeFields::fill($template->body, $fieldValues, asHtml: true);

                $set('subject', $subject);
                $set('message', EmailSignature::append($message, EmailSignature::of(auth()->user())));

                $unfilled = MergeFields::knownIn($subject.' '.$message);

                if ($unfilled === []) {
                    return;
                }

                $listed = implode(', ', array_map(fn (string $name): string => '{{'.$name.'}}', $unfilled));

                Notification::make()
                    ->warning()
                    ->title('Some merge fields are not filled in')
                    ->body(NotificationText::plain('Replace '.$listed.' with your own words before sending.'))
                    ->send();
            });
    }

    /**
     * The merge values on View contact: the contact, and its company when it has exactly one live company.
     *
     * @return array<string, ?string>
     */
    private static function contactMergeValues(Contact $contact): array
    {
        $companies = $contact->companies()->limit(2)->get();

        return self::mergeValues($contact, $companies->count() === 1 ? $companies->first() : null, null);
    }

    /**
     * The merge values on View deal: the deal, its live contact and its live company.
     *
     * @return array<string, ?string>
     */
    private static function dealMergeValues(Deal $deal): array
    {
        return self::mergeValues($deal->contact()->first(), $deal->company()->first(), $deal);
    }

    /**
     * The merge values on Edit company: the company and the picked To contact, found only among the company's own
     * contacts (a forged id of another contact gives no contact).
     *
     * @return array<string, ?string>
     */
    private static function companyMergeValues(Company $company, Get $get): array
    {
        $key = RecordKeyStateCast::toKey($get('contact_id'));
        $contact = $key === null ? null : $company->contacts()->whereKey($key)->first();

        return self::mergeValues($contact, $company, null);
    }

    /**
     * @return array<string, ?string>
     */
    private static function mergeValues(?Contact $contact, ?Company $company, ?Deal $deal): array
    {
        /** @var User $user */
        $user = auth()->user();
        /** @var Organization $organization */
        $organization = CurrentOrganization::get();

        return MergeFields::valuesFor($contact, $company, $deal, $user, $organization);
    }

    /**
     * @return list<TextInput|GuardedRichEditor|FileUpload>
     */
    private static function fields(): array
    {
        return [
            TextInput::make('subject')
                ->label('Subject')
                ->required()
                ->maxLength(ContactEmails::MAX_SUBJECT_LENGTH)
                ->rules(['not_regex:/[\r\n]/'])
                ->validationMessages(['not_regex' => 'The subject must be one line.'])
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    $unfilled = MergeFields::knownIn((string) $value);

                    if ($unfilled !== []) {
                        $fail(MergeFields::unfilledMessage($unfilled));
                    }
                }),
            GuardedRichEditor::make('message')
                ->label('Message')
                ->markAsRequired()
                ->toolbarButtons([['bold', 'italic', 'underline', 'link'], ['bulletList', 'orderedList', 'blockquote'], ['undo', 'redo']])
                ->fileAttachments(false)
                ->linkProtocols(['http', 'https', 'mailto'])
                ->rule(fn (GuardedRichEditor $component): ContactMailBodyRule => new ContactMailBodyRule($component))
                ->rule(fn (GuardedRichEditor $component): Closure => function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                    if ($value === null) {
                        return;
                    }

                    $html = $component->getTipTapEditor()->setContent($value)->getHTML();
                    $unfilled = MergeFields::knownIn(ContactMailBody::sanitize($html));

                    if ($unfilled !== []) {
                        $fail(MergeFields::unfilledMessage($unfilled));
                    }
                }),
            FileUpload::make('attachments')
                ->label('Attachments')
                ->multiple()
                ->maxFiles(ContactMailAttachments::MAX_FILES)
                ->storeFiles(false)
                ->previewable(false)
                ->acceptedFileTypes(ContactMailAttachments::acceptedFileTypes())
                ->validationMessages(['max' => 'You can attach at most 5 files.', 'mimetypes' => ContactMailAttachments::typeMessage()])
                ->rule(fn (FileUpload $component): Closure => function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                    $files = Arr::wrap($component->getRawState());
                    $totalBytes = ContactMailAttachments::totalBytes($files);
                    $problem = ContactMailAttachments::fileProblem($value, $totalBytes);

                    if ($problem !== null) {
                        $fail($problem);
                    }
                })
                ->helperText('Up to 5 files, 10 MB each and 15 MB in total: PDF, images, Word, Excel, PowerPoint, OpenDocument, CSV or text.'),
        ];
    }

    /**
     * The prefill of the modal (a wording the user can change; nothing of it is stored).
     *
     * @return array<string, string>
     */
    private static function defaults(Contact $contact): array
    {
        return [
            'subject' => '',
            'message' => '<p>Hello '.e($contact->name).',</p><p></p>'.self::closing(),
        ];
    }

    /**
     * The end of a prefilled message: the signed-in user's signature (FEAT-192) after "Kind regards,", or today's
     * "Kind regards," with their name when they have none.
     */
    private static function closing(): string
    {
        $signature = EmailSignature::of(auth()->user());

        if ($signature === null) {
            return '<p>Kind regards,<br>'.e(auth()->user()->name).'</p>';
        }

        return '<p>Kind regards,</p>'.$signature;
    }

    private static function refuse(string $title, string $body): void
    {
        Notification::make()->danger()->title(NotificationText::plain($title))->body(NotificationText::plain($body))->send();
    }
}
