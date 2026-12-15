<?php

namespace App\Filament\Resources\CatalogItems\Schemas;

use App\Filament\Support\BillingDocumentFields;
use App\Models\CatalogItem;
use App\Support\MoneyLimit;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class CatalogItemForm
{
    public const NAME_TAKEN_MESSAGE = 'Another item already has this name.';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Name')
                    ->required()
                    ->maxLength(100)
                    ->dehydrateStateUsing(fn (?string $state): string => trim((string) $state))
                    ->rule(fn (?CatalogItem $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (! self::nameIsTaken(CurrentOrganization::get()->getKey(), (string) $value, $record?->getKey())) {
                            return;
                        }

                        $fail(self::NAME_TAKEN_MESSAGE);
                    }),

                TextInput::make('description')
                    ->label('Line description')
                    ->maxLength(255)
                    ->helperText('Printed on the invoice or quote line. Leave blank to use the name.')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled(trim((string) $state)) ? trim((string) $state) : null)
                    ->validationMessages([
                        'max' => "The description can't be longer than 255 characters.",
                    ]),

                TextInput::make('unit_price')
                    ->label('Unit price')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->maxValue(MoneyLimit::MAX)
                    ->rules(['decimal:0,2'])
                    ->prefix(fn (): string => CurrentOrganization::get()->currencyCode())
                    ->validationMessages([
                        'required' => BillingDocumentFields::UNIT_PRICE_MESSAGE,
                        'numeric' => BillingDocumentFields::UNIT_PRICE_MESSAGE,
                        'min' => BillingDocumentFields::UNIT_PRICE_MESSAGE,
                        'decimal' => BillingDocumentFields::UNIT_PRICE_MESSAGE,
                        'max' => "The unit price can't be more than 99,999,999.99.",
                    ]),

                TextInput::make('tax_rate')
                    ->label('Tax rate')
                    ->numeric()
                    ->nullable()
                    ->minValue(0)
                    ->maxValue(100)
                    ->rules(['decimal:0,2'])
                    ->suffix('%')
                    ->helperText('Leave blank to use the default rate of the invoice or quote.')
                    ->dehydrateStateUsing(fn (mixed $state): mixed => blank($state) ? null : $state)
                    ->validationMessages([
                        'numeric' => BillingDocumentFields::TAX_RATE_MESSAGE,
                        'min' => BillingDocumentFields::TAX_RATE_MESSAGE,
                        'max' => BillingDocumentFields::TAX_RATE_MESSAGE,
                        'decimal' => BillingDocumentFields::TAX_RATE_MESSAGE,
                    ]),
            ]);
    }

    /**
     * Whether another item of the organization that is not deleted already has this name, ignoring case and surrounding
     * spaces. Compared in PHP so no raw SQL is involved.
     */
    public static function nameIsTaken(int $organizationId, string $name, ?int $exceptId = null): bool
    {
        $wanted = mb_strtolower(trim($name));

        return CatalogItem::query()
            ->forOrganization($organizationId)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->pluck('name')
            ->contains(fn (string $existing): bool => mb_strtolower(trim($existing)) === $wanted);
    }

    /**
     * Saves the item inside a savepoint and, when the database refuses its name (the unique index on the live names of
     * an organization), tells the user and halts the action so the modal stays open. The savepoint is required: on
     * PostgreSQL a failed statement aborts the surrounding transaction, and Filament actions run without their own.
     */
    public static function saveUnlessNameTaken(CatalogItem $item, Action $action): CatalogItem
    {
        try {
            DB::transaction(fn (): bool => $item->save());
        } catch (UniqueConstraintViolationException) {
            Notification::make()->danger()->title(self::NAME_TAKEN_MESSAGE)->send();

            $action->halt();
        }

        return $item;
    }
}
