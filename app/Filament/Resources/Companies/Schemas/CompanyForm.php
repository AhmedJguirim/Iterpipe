<?php

namespace App\Filament\Resources\Companies\Schemas;

use App\Enums\CompanyIndustry;
use App\Filament\Actions\MergeCompaniesAction;
use App\Filament\Resources\CompanyTypes\Schemas\CompanyTypeForm;
use App\Filament\Support\AbilityCheck;
use App\Filament\Support\CustomFields\CustomFieldValuesSection;
use App\Filament\Support\RecordKeyField;
use App\Filament\Support\StoredFormat;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Services\Companies\PossibleDuplicateCompanies;
use App\Services\Owners\OwnerOptions;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class CompanyForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Company')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->hint(fn (Get $get, ?Company $record): ?string => static::sameNameHint($get('name'), $record))
                            ->hintColor('warning')
                            ->hintIcon(fn (Get $get, ?Company $record): ?Heroicon => filled(static::sameNameHint($get('name'), $record)) ? Heroicon::ExclamationTriangle : null)
                            ->hintIconTooltip('Another company in this organization has the same name. This is only a warning: you can still save.')
                            ->hintAction(MergeCompaniesAction::forDuplicates('name')),

                        RecordKeyField::select('company_type_id')
                            ->label('Type')
                            ->relationship('companyType', 'name')
                            ->searchable()
                            ->preload()
                            ->getOptionLabelUsing(fn (mixed $value, ?Company $record): ?string => CompanyType::query()
                                ->when($record !== null && (int) $value === $record->company_type_id, fn (Builder $query): Builder => $query->withTrashed())
                                ->find($value)
                                ?->companyTypeLabel())
                            ->createOptionAction(fn (Action $action): Action => $action->authorize(AbilityCheck::for('create', CompanyType::class)))
                            ->createOptionForm([
                                CompanyTypeForm::nameInput(),
                            ]),

                        RecordKeyField::select('owner_id')
                            ->label('Company owner')
                            ->options(fn (?Company $record): array => OwnerOptions::forForm($record))
                            ->in(fn (?Company $record): array => array_keys(OwnerOptions::forForm($record)))
                            ->default(fn (): ?int => Auth::id())
                            ->searchable()
                            ->nullable()
                            ->placeholder('No owner'),

                        Select::make('industry')
                            ->options(CompanyIndustry::class)
                            ->searchable(),

                        TextInput::make('website')
                            ->placeholder('acme.com')
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (filled($value) && Company::domainFrom((string) $value) === null) {
                                    $fail('Enter a website like acme.com or https://acme.com.');
                                }
                            })
                            ->hint(fn (Get $get, ?Company $record): ?string => static::sharedDomainHint($get('website'), $record))
                            ->hintColor('warning')
                            ->hintIcon(fn (Get $get, ?Company $record): ?Heroicon => filled(static::sharedDomainHint($get('website'), $record)) ? Heroicon::ExclamationTriangle : null)
                            ->hintIconTooltip('Another company in this organization already uses this website\'s domain. This is only a warning: you can still save.')
                            ->hintAction(MergeCompaniesAction::forDuplicates('website')),

                        StoredFormat::phone(TextInput::make('phone'), fn (?Model $record): ?string => $record instanceof Company ? $record->phone : null)
                            ->maxLength(50),

                        TextInput::make('billing_email')
                            ->label('Billing email')
                            ->email()
                            ->maxLength(Company::BILLING_EMAIL_MAX_LENGTH)
                            ->mutateStateForValidationUsing(fn (mixed $state): mixed => is_string($state) ? mb_strtolower(trim($state)) : $state)
                            ->rules(Company::BILLING_EMAIL_RULES)
                            ->validationMessages(['not_regex' => 'Enter one email address.'])
                            ->helperText('Invoices billed to this company are sent here when they have no contact with an email.'),

                        TextInput::make('employees')
                            ->label('Employees')
                            ->integer()
                            ->minValue(0),

                        TextInput::make('annual_revenue')
                            ->label('Annual revenue')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue('9999999999999.99')
                            ->mutateStateForValidationUsing(static::exactAmount(...))
                            ->dehydrateStateUsing(static::exactAmount(...)),

                        Textarea::make('notes')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),

                Section::make('Address')
                    ->relationship(
                        'address',
                        condition: fn (Get $get, ?Company $record): bool => filled($record?->address_id)
                            || filled(array_filter($get('address') ?? [])),
                    )
                    ->columns(2)
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        TextInput::make('street')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        TextInput::make('city')
                            ->maxLength(255),

                        TextInput::make('zip')
                            ->label('ZIP / Postal code')
                            ->maxLength(255),

                        TextInput::make('country')
                            ->maxLength(255),
                    ]),

                CustomFieldValuesSection::make(
                    fn (): Collection => static::customFields(),
                    Company::class,
                ),
            ]);
    }

    /**
     * A warning, never an error: other non-trashed companies of the organization that already use the same domain.
     */
    protected static function sharedDomainHint(mixed $website, ?Company $record): ?string
    {
        $others = PossibleDuplicateCompanies::withSameDomain($website, $record)?->orderBy('name');

        if ($others === null) {
            return null;
        }

        $count = (clone $others)->count();

        if ($count === 0) {
            return null;
        }

        $names = (clone $others)->limit(3)->pluck('name')->implode(', ');

        return 'Also used by: '.$names.($count > 3 ? ' and '.($count - 3).' more' : '');
    }

    /**
     * A warning, never an error: other non-trashed companies of the organization with the same name, ignoring case and
     * spacing.
     */
    protected static function sameNameHint(mixed $name, ?Company $record): ?string
    {
        $others = PossibleDuplicateCompanies::withSameName($name, $record);

        if ($others === null) {
            return null;
        }

        $count = (clone $others)->count();

        if ($count === 0) {
            return null;
        }

        $names = (clone $others)
            ->orderBy('name')
            ->orderBy('id')
            ->limit(3)
            ->get(['id', 'name', 'domain'])
            ->map(fn (Company $company): string => $company->name.(filled($company->domain) ? ' ('.$company->domain.')' : ''))
            ->implode(', ');

        return 'Same name as: '.$names.($count > 3 ? ' and '.($count - 3).' more' : '');
    }

    /**
     * PHP writes a float as text with 14 digits, one less than the column holds. A typed text is left as it is, so the
     * rules check what the user typed.
     */
    private static function exactAmount(mixed $state): mixed
    {
        return is_float($state) ? number_format($state, 2, '.', '') : $state;
    }

    /** @return Collection<int, CompanyCustomField> */
    public static function customFields(): Collection
    {
        return CompanyCustomField::query()->orderBy('order')->get();
    }
}
