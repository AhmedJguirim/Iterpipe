<?php

namespace App\Filament\Pages\Auth;

use App\Actions\Account\ChangePassword;
use App\Actions\Account\DeleteUserAccount;
use App\Filament\Support\GuardedRichEditor;
use App\Models\CalendarFeed;
use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\EmailChanges;
use App\Support\Auth\UniqueUserEmail;
use App\Support\Mail\EmailSignature;
use App\Support\NotificationText;
use App\Support\Security\ClaimedCount;
use App\Support\Security\SecurityLog;
use Closure;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use LogicException;
use SensitiveParameter;
use Throwable;

/**
 * The panel profile page: name, email (SEC-56 pending change), task reminder mails, email signature (FEAT-192), password, the second factor, one private calendar feed URL per organization (FEAT-246) and account deletion (SEC-27); an unverified user only gets the profile, notification, signature and pending-change sections (FEAT-151).
 */
class EditProfile extends BaseEditProfile
{
    protected ?string $requestedEmail = null;

    /**
     * The plain feed URL of the last create / regenerate, kept only for this page view (never stored, logged or notified).
     */
    #[Locked]
    public ?string $calendarFeedUrl = null;

    #[Locked]
    public ?int $calendarFeedUrlOrganizationId = null;

    /** @var Collection<int, CalendarFeed>|null */
    protected ?Collection $calendarFeedsByOrganization = null;

    /**
     * Unverified users may open the profile to fix a mistyped address (FEAT-151); every other panel page still requires a verified email.
     */
    public static function isEmailVerificationRequired(Panel $panel): bool
    {
        return false;
    }

    /**
     * Narrows Filament's `Authenticatable&Model` to the app's {@see User}, the only model the panel authenticates.
     */
    public function getUser(): User
    {
        $user = parent::getUser();

        if (! $user instanceof User) {
            throw new LogicException('The profile page expects an '.User::class.' to be signed in.');
        }

        return $user;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Profile')
                ->description('Update your name and email address')
                ->schema([
                    $this->getNameFormComponent(),
                    $this->getEmailFormComponent(),
                    $this->getCurrentPasswordFormComponent(),
                ]),
            Section::make('Email notifications')
                ->description('Choose which emails you get from '.config('app.name'))
                ->schema([
                    Toggle::make('task_reminder_mails')
                        ->label('Task reminder emails')
                        ->helperText('Due-tomorrow and overdue reminders, and the daily task digest, in every organization you belong to. Notifications in the app are not affected.'),
                ]),
            Section::make('Email signature')
                ->description('Added to the end of the emails you write from a contact, deal or company page, in every organization you belong to. You can change it in each email before sending. Leave it empty for no signature.')
                ->schema([
                    GuardedRichEditor::make('email_signature')
                        ->label('Signature')
                        ->toolbarButtons([['bold', 'italic', 'underline', 'link'], ['undo', 'redo']])
                        ->fileAttachments(false)
                        ->linkProtocols(['http', 'https', 'mailto'])
                        ->rule(fn (GuardedRichEditor $component): Closure => function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                            if ($value === null) {
                                return;
                            }

                            $problem = EmailSignature::problem($component->getTipTapEditor()->setContent($value)->getHTML());

                            if ($problem !== null) {
                                $fail($problem);
                            }
                        }),
                ]),
        ]);
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('Email address')
            ->email()
            ->validationAttribute('email')
            ->required()
            ->maxLength(255)
            ->rule(new UniqueUserEmail($this->getUser()->getKey()))
            ->live(debounce: 500);
    }

    protected function getCurrentPasswordFormComponent(): Component
    {
        return parent::getCurrentPasswordFormComponent()
            ->visible(function (Get $get): bool {
                $email = $get('email');

                return ! is_string($email) || Str::lower(trim($email)) !== Str::lower((string) $this->getUser()->email);
            });
    }

    /**
     * Changes the name, and for a new address only asks for the SEC-56 pending change: `users.email` is never written.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        $newEmail = Str::lower(trim((string) $data['email']));

        if ($newEmail === Str::lower((string) $record->getAttribute('email'))) {
            $record->forceFill(['name' => $data['name'], 'email' => $newEmail, 'task_reminder_mails' => (bool) $data['task_reminder_mails'], 'email_signature' => $data['email_signature'] ?? null])->save();

            return $record;
        }

        $refusal = EmailChanges::request($record, $newEmail);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['data.email' => $refusal]);
        }

        $record->forceFill(['name' => $data['name'], 'task_reminder_mails' => (bool) $data['task_reminder_mails'], 'email_signature' => $data['email_signature'] ?? null])->save();

        $this->requestedEmail = $newEmail;

        return $record;
    }

    /**
     * The typed current password never outlives one save attempt, whether it succeeded, failed validation or was refused.
     */
    public function save(): void
    {
        try {
            parent::save();
        } finally {
            $this->data['currentPassword'] = null;
        }
    }

    protected function afterSave(): void
    {
        $this->data['email'] = $this->getUser()->email;
    }

    protected function getSavedNotification(): ?Notification
    {
        if ($this->requestedEmail === null) {
            return parent::getSavedNotification();
        }

        return Notification::make()
            ->success()
            ->title(NotificationText::plain('Check '.$this->requestedEmail.' for a link to confirm your new email address.'));
    }

    public function content(Schema $schema): Schema
    {
        $isVerified = $this->getUser()->hasVerifiedEmail();

        return $schema->components([
            $this->getFormContentComponent(),
            $this->getPendingEmailChangeComponent(),
            ...($isVerified ? [
                $this->getPasswordComponent(),
                ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
                $this->getCalendarFeedComponent(),
                $this->getDeleteAccountComponent(),
            ] : []),
        ]);
    }

    protected function getPasswordComponent(): Component
    {
        return Section::make('Password')
            ->key('passwordSection')
            ->description('Ensure your account is using a long, random password to stay secure')
            ->schema([
                TextEntry::make('passwordNotice')
                    ->hiddenLabel()
                    ->state('Changing your password signs you out on your other devices.'),
            ])
            ->footerActions([$this->getChangePasswordAction()]);
    }

    /**
     * Asks for the current password, is throttled per IP and per user before validating, and changes only the
     * signed-in user's own password through the shared `ChangePassword` action.
     */
    protected function getChangePasswordAction(): Action
    {
        return Action::make('changePassword')
            ->label('Change password')
            ->modalHeading('Change password')
            ->modalSubmitActionLabel('Update password')
            ->rateLimit(5)
            ->beforeFormValidated(function (Action $action): void {
                $key = 'profile-password-change:'.$this->getUser()->getKey();

                if (RateLimiter::tooManyAttempts($key, maxAttempts: 5)) {
                    $action->sendRateLimitedNotification(new TooManyRequestsException(
                        static::class,
                        'changePassword',
                        request()->ip(),
                        RateLimiter::availableIn($key),
                    ));

                    $action->halt();
                }

                RateLimiter::hit($key);
            })
            ->schema([
                TextInput::make('currentPassword')
                    ->label('Current password')
                    ->validationAttribute('current password')
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->autocomplete('current-password')
                    ->required()
                    ->currentPassword(guard: Filament::getAuthGuard()),
                TextInput::make('password')
                    ->label('New password')
                    ->validationAttribute('new password')
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->autocomplete('new-password')
                    ->required()
                    ->rule(Password::default())
                    ->showAllValidationMessages()
                    ->same('passwordConfirmation'),
                TextInput::make('passwordConfirmation')
                    ->label('Confirm new password')
                    ->validationAttribute('new password confirmation')
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->autocomplete('new-password')
                    ->required()
                    ->dehydrated(false),
            ])
            ->action(function (array $data): void {
                app(ChangePassword::class)->handle($this->getUser(), $data['password']);

                Notification::make()->success()->title('Password updated. You are signed out on your other devices.')->send();
            });
    }

    /**
     * The signed-in user's feeds keyed by organization id, read once per request and forgotten after every write.
     *
     * @return Collection<int, CalendarFeed>
     */
    protected function calendarFeeds(): Collection
    {
        return $this->calendarFeedsByOrganization ??= CalendarFeed::query()
            ->where('user_id', $this->getUser()->getKey())
            ->get()
            ->keyBy('organization_id');
    }

    /**
     * One block per organization the user belongs to: each has its own private feed URL (FEAT-246).
     */
    protected function getCalendarFeedComponent(): Component
    {
        $organizations = $this->getUser()->organizations()->orderBy('organizations.name')->get();

        return Section::make('Calendar feed')
            ->key('calendarFeedSection')
            ->description('See your open tasks with a due date in Google Calendar, Apple Calendar or Outlook. Each organization has its own private URL. Only the task title and a link back to the task are shared.')
            ->schema($organizations->map(fn (Organization $organization): Component => $this->getCalendarFeedOrganizationComponent($organization))->all());
    }

    protected function getCalendarFeedOrganizationComponent(Organization $organization): Component
    {
        return Section::make($organization->name)
            ->key('calendarFeedOrganization'.$organization->id)
            ->compact()
            ->schema([
                TextEntry::make('calendarFeedStatus'.$organization->id)
                    ->hiddenLabel()
                    ->state(function () use ($organization): string {
                        $feed = $this->calendarFeeds()->get($organization->id);

                        if ($feed === null) {
                            return 'No feed URL yet.';
                        }

                        $lastRead = $feed->last_used_at === null
                            ? 'never'
                            : $feed->last_used_at->copy()->setTimezone(Organization::validTimezoneOrUtc($organization->timezone))->format('M j, Y g:i A');

                        return 'A feed URL is active. Last read by a calendar app: '.$lastRead.'.';
                    }),
                TextEntry::make('calendarFeedUrl'.$organization->id)
                    ->label('Your feed URL')
                    ->state(fn (): ?string => $this->calendarFeedUrl)
                    ->copyable()
                    ->helperText('Copy it now and add it to your calendar app as a calendar from a URL. It is shown only once: we keep no copy of it. Anyone who has this URL can see your task titles.')
                    ->visible(fn (): bool => $this->calendarFeedUrl !== null && $this->calendarFeedUrlOrganizationId === $organization->id),
            ])
            ->footerActions([
                $this->getIssueCalendarFeedAction($organization),
                $this->getDeleteCalendarFeedAction($organization),
            ]);
    }

    /**
     * Creates or replaces the signed-in user's own feed in an organization the server captured from their memberships
     * (no action arguments): the issues are capped per user and hour, the membership is re-read and the feed written under
     * the organization row lock that Leave and Remove take (so a removal can never slip in between), and the plain URL only
     * goes into the locked page property.
     */
    protected function getIssueCalendarFeedAction(Organization $organization): Action
    {
        $hasFeed = fn (): bool => $this->calendarFeeds()->has($organization->id);

        return Action::make('issueCalendarFeed')
            ->label(fn (): string => $hasFeed() ? 'Regenerate URL' : 'Create feed URL')
            ->requiresConfirmation($hasFeed)
            ->modalHidden(fn (): bool => ! $hasFeed())
            ->modalHeading('Regenerate the feed URL?')
            ->modalDescription('The current URL stops working at once. Calendar apps that use it stop updating until you give them the new URL.')
            ->modalSubmitActionLabel('Regenerate URL')
            ->action(function () use ($organization): void {
                $user = $this->getUser();

                $notMember = function () use ($organization): void {
                    Notification::make()
                        ->danger()
                        ->title('Feed URL not created')
                        ->body(NotificationText::plain('You are no longer a member of '.$organization->name.'.'))
                        ->send();
                };

                if (! $user->unsetRelation('organizations')->isMemberOf($organization->id)) {
                    $notMember();

                    return;
                }

                $claim = ClaimedCount::take('calendar-feed-issue:'.$user->getKey(), 3600);

                if ($claim->count > CalendarFeed::MAX_ISSUES_PER_HOUR) {
                    $claim->giveBack();
                    $minutes = max(1, (int) ceil(RateLimiter::availableIn('calendar-feed-issue:'.$user->getKey()) / 60));

                    Notification::make()
                        ->danger()
                        ->title('Feed URL not created')
                        ->body(NotificationText::plain('You created too many feed URLs in the last hour. Try again in '.$minutes.' '.Str::plural('minute', $minutes).'.'))
                        ->send();

                    return;
                }

                try {
                    $issued = DB::transaction(function () use ($user, $organization): ?array {
                        $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->first();

                        $isMember = $locked !== null && DB::table('organization_user')
                            ->where('organization_id', $locked->getKey())
                            ->where('user_id', $user->getKey())
                            ->exists();

                        if (! $isMember) {
                            return null;
                        }

                        $existed = CalendarFeed::query()->where('user_id', $user->getKey())->where('organization_id', $locked->getKey())->exists();

                        return ['existed' => $existed, 'token' => CalendarFeed::issueFor($user, $locked)];
                    });
                } catch (Throwable $exception) {
                    $claim->giveBack();

                    throw $exception;
                }

                if ($issued === null) {
                    $claim->giveBack();
                    $notMember();

                    return;
                }

                ['existed' => $existed, 'token' => $token] = $issued;

                $this->calendarFeedsByOrganization = null;
                $this->calendarFeedUrl = CalendarFeed::feedUrl($token);
                $this->calendarFeedUrlOrganizationId = $organization->id;

                SecurityLog::info($existed ? 'calendar_feed.regenerated' : 'calendar_feed.created', $user, ['feed_organization_id' => $organization->id]);

                Notification::make()
                    ->success()
                    ->title(NotificationText::plain($existed ? 'New feed URL created. The old URL no longer works.' : 'Feed URL created. Copy it now: it is shown only once.'))
                    ->send();
            });
    }

    /**
     * Deletes only the signed-in user's own feed row in the organization; a second delete says it is already gone.
     */
    protected function getDeleteCalendarFeedAction(Organization $organization): Action
    {
        return Action::make('deleteCalendarFeed')
            ->label('Delete feed URL')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete the feed URL?')
            ->modalDescription(fn (): string => 'The URL stops working at once and your calendar app stops showing tasks from '.$organization->name.'.')
            ->modalSubmitActionLabel('Delete feed URL')
            ->visible(fn (): bool => $this->calendarFeeds()->has($organization->id))
            ->action(function () use ($organization): void {
                $user = $this->getUser();

                $deleted = CalendarFeed::deleteFor($user->getKey(), $organization->getKey());

                $this->calendarFeedsByOrganization = null;

                if ($deleted === 0) {
                    Notification::make()->info()->title('This feed URL was already deleted.')->send();

                    return;
                }

                SecurityLog::info('calendar_feed.deleted', $user, ['feed_organization_id' => $organization->id]);

                if ($this->calendarFeedUrlOrganizationId === $organization->id) {
                    $this->calendarFeedUrl = null;
                    $this->calendarFeedUrlOrganizationId = null;
                }

                Notification::make()
                    ->success()
                    ->title(NotificationText::plain('Feed URL deleted. Your calendar app gets no more tasks from '.$organization->name.'.'))
                    ->send();
            });
    }

    protected function getDeleteAccountComponent(): Component
    {
        return Section::make('Delete account')
            ->key('deleteAccountSection')
            ->description('Delete your account and your personal workspace')
            ->schema([
                TextEntry::make('deleteAccountNotice')
                    ->hiddenLabel()
                    ->state('This cannot be undone. If you own an organization other people work in, transfer it or delete it first.'),
            ])
            ->footerActions([$this->getDeleteAccountAction()]);
    }

    /**
     * Asks for the current password, is throttled per IP and per user before validating, and deletes only the
     * signed-in user's own account through the shared `DeleteUserAccount` action (SEC-27).
     */
    protected function getDeleteAccountAction(): Action
    {
        return Action::make('deleteAccount')
            ->label('Delete account')
            ->color('danger')
            ->modalHeading('Are you sure you want to delete your account?')
            ->modalDescription('Your personal workspace and any organization where you are the only member are deleted with all their data. What you created in organizations other people still use stays there. Enter your password to confirm.')
            ->modalSubmitActionLabel('Delete account')
            ->rateLimit(5)
            ->beforeFormValidated(function (Action $action): void {
                $key = 'profile-account-delete:'.$this->getUser()->getKey();

                if (RateLimiter::tooManyAttempts($key, maxAttempts: 5)) {
                    $action->sendRateLimitedNotification(new TooManyRequestsException(
                        static::class,
                        'deleteAccount',
                        request()->ip(),
                        RateLimiter::availableIn($key),
                    ));

                    $action->halt();
                }

                RateLimiter::hit($key);
            })
            ->schema([
                TextInput::make('password')
                    ->label('Password')
                    ->validationAttribute('password')
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->autocomplete('current-password')
                    ->required()
                    ->currentPassword(guard: Filament::getAuthGuard()),
            ])
            ->action(function (): void {
                $user = $this->getUser();

                $refusal = app(DeleteUserAccount::class)->handle($user, function (): void {
                    Filament::auth()->logout();
                    session()->invalidate();
                    session()->regenerateToken();
                });

                if ($refusal !== null) {
                    Notification::make()->danger()->title(NotificationText::plain($refusal))->persistent()->send();

                    return;
                }

                $this->redirect(route('home'));
            });
    }

    protected function getPendingEmailChangeComponent(): Component
    {
        return Section::make('Email change pending')
            ->key('pendingEmailChange')
            ->schema([
                TextEntry::make('pendingEmailNotice')
                    ->hiddenLabel()
                    ->state(fn (): string => 'We sent a link to '.$this->getUser()->pending_email.' to confirm your new email address. Your email stays '.$this->getUser()->email.' until you open it.'),
            ])
            ->footerActions([
                Action::make('resendEmailChangeLink')
                    ->label('Send the link again')
                    ->link()
                    ->action(function (): void {
                        $user = $this->getUser();
                        $refusal = EmailChanges::resend($user);

                        if ($refusal !== null) {
                            Notification::make()->danger()->title(NotificationText::plain($refusal))->send();

                            return;
                        }

                        if ($user->pending_email !== null) {
                            Notification::make()->success()->title(NotificationText::plain('A new link has been sent to '.$user->pending_email.'.'))->send();
                        }
                    }),
                Action::make('cancelEmailChange')
                    ->label('Cancel the change')
                    ->link()
                    ->color('gray')
                    ->action(function (): void {
                        $user = $this->getUser();

                        if ($user->pending_email === null) {
                            return;
                        }

                        EmailChanges::cancel($user);

                        Notification::make()->success()->title(NotificationText::plain('The email change was cancelled. Your email stays '.$user->email.'.'))->send();
                    }),
            ])
            ->visible(fn (): bool => $this->getUser()->fresh()?->pending_email !== null);
    }
}
