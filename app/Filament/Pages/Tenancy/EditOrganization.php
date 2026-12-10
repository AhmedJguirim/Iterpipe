<?php

namespace App\Filament\Pages\Tenancy;

use App\Actions\Organization\DeleteOrganization;
use App\Filament\Actions\ExportEverythingAction;
use App\Filament\Support\BillingDocumentFields;
use App\Filament\Support\OrganizationCurrencySelect;
use App\Filament\Support\OrganizationNameInput;
use App\Filament\Support\OrganizationTimezoneSelect;
use App\Models\Organization;
use App\Models\User;
use App\Support\NotificationText;
use App\Support\Security\UploadIsVirusFree;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class EditOrganization extends EditTenantProfile
{
    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    public static function getLabel(): string
    {
        return 'Organization Settings';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                OrganizationNameInput::make(CurrentOrganization::find()),

                Textarea::make('description')
                    ->maxLength(1000)
                    ->rows(3),

                OrganizationTimezoneSelect::make(),
                OrganizationCurrencySelect::make(CurrentOrganization::find()),

                FileUpload::make('logo_path')
                    ->label('Logo')
                    ->image()
                    ->imageEditor()
                    ->directory('organization-logos')
                    ->maxSize(2048)
                    ->rule(new UploadIsVirusFree('organization_logo'))
                    ->helperText('PNG, JPEG, GIF or WebP logos are printed on your invoices.')
                    ->nullable(),

                Section::make('Billing details')
                    ->description('Printed on your invoices. Leave a field empty to leave it off the invoice.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('legal_name')
                            ->label('Legal name')
                            ->helperText('Leave empty to print the organization name.')
                            ->maxLength(255)
                            ->nullable()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        TextInput::make('address_line')
                            ->label('Street address')
                            ->maxLength(255)
                            ->nullable()
                            ->columnSpanFull()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        TextInput::make('zip')
                            ->label('Postal code')
                            ->maxLength(20)
                            ->nullable()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        TextInput::make('city')
                            ->label('City')
                            ->maxLength(100)
                            ->nullable()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        TextInput::make('country')
                            ->label('Country')
                            ->maxLength(100)
                            ->nullable()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        TextInput::make('tax_id')
                            ->label('Tax ID')
                            ->helperText('VAT number or company registration number.')
                            ->maxLength(50)
                            ->nullable()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        TextInput::make('default_tax_rate')
                            ->label('Default tax rate')
                            ->helperText('Prefilled on every new invoice and its lines. Each invoice and each line can change it.')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(100)
                            ->rules(['decimal:0,2'])
                            ->suffix('%')
                            ->validationMessages([
                                'required' => BillingDocumentFields::TAX_RATE_MESSAGE,
                                'numeric' => BillingDocumentFields::TAX_RATE_MESSAGE,
                                'min' => BillingDocumentFields::TAX_RATE_MESSAGE,
                                'max' => BillingDocumentFields::TAX_RATE_MESSAGE,
                                'decimal' => BillingDocumentFields::TAX_RATE_MESSAGE,
                            ]),
                        Textarea::make('tax_exempt_note')
                            ->label('Default VAT exempt note')
                            ->helperText('Prefilled on every new invoice and printed under its totals, e.g. "TVA non applicable, art. 293 B du CGI". Each invoice can change it.')
                            ->rows(2)
                            ->maxLength(500)
                            ->nullable()
                            ->columnSpanFull()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        Textarea::make('bank_details')
                            ->label('Bank details')
                            ->helperText('IBAN, BIC and bank name, as they should appear on the invoice.')
                            ->rows(3)
                            ->maxLength(500)
                            ->nullable()
                            ->columnSpanFull()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                        Textarea::make('invoice_footer')
                            ->label('Invoice footer')
                            ->helperText('Legal mentions or payment terms printed at the bottom of every invoice.')
                            ->rows(3)
                            ->maxLength(1000)
                            ->nullable()
                            ->columnSpanFull()
                            ->dehydrateStateUsing(self::trimmedOrNull(...)),
                    ]),
            ]);
    }

    /**
     * Blank or whitespace-only text is stored as NULL, anything else is trimmed.
     */
    private static function trimmedOrNull(?string $state): ?string
    {
        return filled(trim((string) $state)) ? trim((string) $state) : null;
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            ExportEverythingAction::make(),
            Action::make('deleteOrganization')
                ->label('Delete organization')
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->authorize('delete', CurrentOrganization::get())
                ->modalHeading('Delete organization')
                ->modalDescription(fn (): string => '"'.(CurrentOrganization::find()?->name ?? '').'" and all of its contacts, companies, deals, tasks, activities, invoices, payments, quotes and segments will be deleted for every member. It is kept for 30 days, then removed for good.')
                ->modalSubmitActionLabel('Delete organization')
                ->schema(fn (): array => [
                    TextInput::make('confirmation')
                        ->label('Type the organization name to confirm')
                        ->placeholder(CurrentOrganization::find()?->name)
                        ->required()
                        ->rules([
                            fn () => function (string $attribute, mixed $value, $fail): void {
                                if ($value !== CurrentOrganization::find()?->name) {
                                    $fail('The organization name does not match.');
                                }
                            },
                        ]),
                ])
                ->action(function (): void {
                    /** @var Organization|null $organization */
                    $organization = CurrentOrganization::find();
                    /** @var User $user */
                    $user = auth()->user();

                    if ($organization === null) {
                        return;
                    }

                    $refusal = app(DeleteOrganization::class)->handle($user, $organization);

                    if ($refusal !== null) {
                        Notification::make()
                            ->danger()
                            ->title(NotificationText::plain($refusal))
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title(NotificationText::plain($organization->name.' was deleted'))
                        ->body(NotificationText::plain('It will be removed for good in '.Organization::DELETION_GRACE_DAYS.' days.'))
                        ->send();

                    $this->redirect(Filament::getUrl($user->personalOrganization()));
                })
                ->visible(fn (): bool => CurrentOrganization::find()?->personal_team === false),
        ];
    }
}
