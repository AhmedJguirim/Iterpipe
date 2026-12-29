<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Contacts\ContactResource;
use App\Models\Contact;
use App\Services\Contacts\ContactEraser;
use App\Support\NotificationText;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * The "Erase personal data" button of a contact's pages (GDPR Art. 17): the admin or owner types the contact's name and
 * `ContactEraser` anonymizes the contact and every contact merged into it. The modal says what is erased and what is kept
 * (issued invoices, quotes, recurring invoices); the name is shown as plain text and the notification never carries it.
 */
class EraseContactAction
{
    private const NAME_MISMATCH = 'The name doesn\'t match. Type the contact\'s name exactly as shown above.';

    public static function make(): Action
    {
        return Action::make('erase')
            ->label('Erase personal data')
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->authorize('erase')
            ->requiresConfirmation()
            ->modalHeading('Erase this contact\'s personal data')
            ->modalSubmitActionLabel('Erase')
            ->modalDescription(fn (Contact $record): string => self::description($record))
            ->schema(fn (Contact $record): array => [
                TextInput::make('confirmation')
                    ->label('Contact name')
                    ->required()
                    ->maxLength(255)
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (! is_string($value) || mb_strtolower(trim($value)) !== mb_strtolower(trim($record->name))) {
                            $fail(self::NAME_MISMATCH);
                        }
                    }),
            ])
            ->action(function (Action $action, Contact $record, mixed $livewire): void {
                $user = Auth::user();

                if ($user === null || ! app(ContactEraser::class)->erase($record, $user)) {
                    Notification::make()
                        ->title('Not erased')
                        ->body(NotificationText::plain('This contact was already erased or merged.'))
                        ->warning()
                        ->send();

                    $action->cancel();

                    return;
                }

                Notification::make()
                    ->title('Contact erased')
                    ->body(NotificationText::plain("The personal data of contact #{$record->id} was erased."))
                    ->success()
                    ->send();

                $livewire->redirect(ContactResource::getUrl('view', ['record' => $record->id]));
            });
    }

    private static function description(Contact $contact): string
    {
        $preview = app(ContactEraser::class)->preview($contact);

        $text = 'This replaces the name with "Erased contact #'.$contact->id.'", removes the email, phone, status, lead source and custom fields, unlinks its tags and companies, blanks the text of its activities and tasks, blanks the text of the activities and tasks without a contact on its deals, deletes its sent-email history and moves it to the trash. It can\'t be restored and this can\'t be undone. Deals are kept.';

        if ($preview['invoices'] > 0) {
            $text .= $preview['invoices'] === 1
                ? ' 1 issued invoice is kept for your accounting records and still shows the original name, email and phone.'
                : " {$preview['invoices']} issued invoices are kept for your accounting records and still show the original name, email and phone.";
        }

        if ($preview['quotes'] > 0) {
            $text .= $preview['quotes'] === 1
                ? ' 1 quote is kept and shows "Erased contact #'.$contact->id.'" instead of the name.'
                : " {$preview['quotes']} quotes are kept and show \"Erased contact #{$contact->id}\" instead of the name.";
        }

        if ($preview['recurring'] > 0) {
            $text .= $preview['recurring'] === 1
                ? ' 1 recurring invoice is kept with its lines and notes, and creates no draft until you pick another contact.'
                : " {$preview['recurring']} recurring invoices are kept with their lines and notes, and create no draft until you pick another contact.";
        }

        if ($preview['merged'] > 0) {
            $text .= $preview['merged'] === 1
                ? ' 1 contact merged into this one is erased too.'
                : " {$preview['merged']} contacts merged into this one are erased too.";
        }

        return $text." To confirm, type the contact's name: {$contact->name}";
    }
}
