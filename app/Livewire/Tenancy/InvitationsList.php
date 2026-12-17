<?php

namespace App\Livewire\Tenancy;

use App\Enums\InviteStatus;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Mail\OrganizationInvitationMail;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Tenancy\InvitationLimits;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Livewire\Component;

class InvitationsList extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions, InteractsWithTable, ResolvesReadableTableRecordKeys {
        InteractsWithTable::getTableRecord as protected getFilamentTableRecord;
        InteractsWithActions::resolveTableAction as protected resolveFilamentTableAction;
    }
    use InteractsWithSchemas;
    use SanitizesTableSearch;

    /**
     * @return Model|array<string, mixed>|null
     */
    public function getTableRecord(mixed $key): Model|array|null
    {
        return $this->getFilamentTableRecord($this->readableTableRecordKey($key));
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<Action>  $parentActions
     */
    protected function resolveTableAction(array $action, array $parentActions): Action
    {
        $this->refuseUnreadableActionRecordKey($action);

        return $this->resolveFilamentTableAction($action, $parentActions);
    }

    public function mount(): void
    {
        abort_unless($this->canManageInvitations(), 403);
    }

    public function hydrate(): void
    {
        abort_unless($this->canManageInvitations(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getPendingInvites())
            ->columns([
                TextColumn::make('email'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (InviteStatus $state): string => $state->color())
                    ->formatStateUsing(fn (InviteStatus $state): string => $state->label()),
                TextColumn::make('expires_at')
                    ->label('Expires At')
                    ->dateTime(),
            ])
            ->filters([
                // ...
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon('heroicon-o-x-circle')
                    ->requiresConfirmation()
                    ->color('danger')
                    ->authorize(fn (): bool => $this->canManageInvitations())
                    ->action(function (OrganizationInvite $invite) {
                        $invite->revoke();

                        SecurityLog::info('organization.invitation_revoked', auth()->user(), ['invite_id' => $invite->id]);

                        Notification::make()
                            ->success()
                            ->title('Invitation revoked')
                            ->body(NotificationText::plain("The invitation to {$invite->email} has been revoked."))
                            ->send();
                        $this->resetTable();
                    }),
                Action::make('resend')
                    ->label('Resend')
                    ->icon('heroicon-o-envelope')
                    ->authorize(fn (): bool => $this->canManageInvitations())
                    ->action(function (OrganizationInvite $invite) {
                        if (! InvitationLimits::claimResend($invite)) {
                            Notification::make()
                                ->warning()
                                ->title('Invitation already resent')
                                ->body('Wait 10 minutes before resending this invitation.')
                                ->send();

                            return;
                        }

                        /** @var Organization $organization */
                        $organization = CurrentOrganization::find();

                        /** @var User $sender */
                        $sender = auth()->user();

                        $refusal = InvitationLimits::for($organization, $sender)->claim();

                        if ($refusal !== null) {
                            InvitationLimits::releaseResend($invite);

                            Notification::make()
                                ->danger()
                                ->title('Too many invitations')
                                ->body(NotificationText::plain($refusal))
                                ->send();

                            return;
                        }

                        // Regenerate token and extend expiry by 7 days
                        $token = $invite->regenerateToken(7);

                        SecurityLog::info('organization.invitation_resent', $sender, ['invite_id' => $invite->id]);

                        // Re-send the invitation email with the new token
                        Mail::to($invite->email)->send(new OrganizationInvitationMail($invite->fresh(), $token));

                        Notification::make()
                            ->success()
                            ->title('Invitation resent')
                            ->body(NotificationText::plain("A new invitation email has been sent to {$invite->email}."))
                            ->send();

                        $this->resetTable();
                    }),
            ])
            ->toolbarActions([
                // ...
            ]);
    }

    /**
     * This nested component is not covered by the page's canAccess(), so every request re-checks the admin/owner role itself.
     */
    private function canManageInvitations(): bool
    {
        $organization = CurrentOrganization::find();

        return $organization !== null && Gate::allows('manageMembers', $organization);
    }

    private function getPendingInvites(): Builder
    {
        /** @var Organization $organization */
        $organization = CurrentOrganization::find();

        return $organization->invitations()
            ->whereIn('status', [InviteStatus::Pending->value])
            ->orderByDesc('created_at')
            ->getQuery();
    }

    public function render(): View
    {
        return view('filament.pages.tenancy.invitations-list');
    }
}
