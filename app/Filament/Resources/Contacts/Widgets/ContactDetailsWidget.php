<?php

namespace App\Filament\Resources\Contacts\Widgets;

use App\Models\Contact;
use App\Models\CustomField;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

class ContactDetailsWidget extends Widget
{
    public ?Model $record = null;

    protected string $view = 'filament.resources.contacts.widgets.contact-details-widget';

    protected int|string|array $columnSpan = 1;

    /**
     * Re-renders the card so its "Activities" number follows the feed.
     */
    #[On('activityLogged')]
    #[On('activityDeleted')]
    public function refreshActivityCount(): void {}

    protected function getViewData(): array
    {
        $contact = $this->record;

        if (! $contact instanceof Contact) {
            return ['customFields' => collect(), 'segments' => collect()];
        }

        $resolvedFields = $contact->customFieldDefinitions()
            ->map(fn (CustomField $field): array => [
                'label' => $field->name,
                'value' => $field->formatValue($contact->customFieldValue($field->key)),
            ])
            ->filter(fn (array $field): bool => $field['value'] !== null);

        return [
            'customFields' => $resolvedFields,
            'segments' => $contact->segments()->orderBy('name')->get(),
        ];
    }
}
