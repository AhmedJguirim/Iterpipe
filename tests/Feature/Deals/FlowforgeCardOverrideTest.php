<?php

test('the overridden Flowforge card view is the one Laravel resolves', function () {
    expect(view()->getFinder()->find('flowforge::livewire.card'))
        ->toBe(resource_path('views/vendor/flowforge/livewire/card.blade.php'));
});

test('the vendor card view has not changed since the override was copied', function () {
    expect(hash_file('sha256', base_path('vendor/relaticle/flowforge/resources/views/livewire/card.blade.php')))
        ->toBe(
            'a725882856d8307e974380fa36db8901b2820cf87be2bea2f5110cc3cd58a5fd',
            "Flowforge's card view changed. Copy the new vendor/relaticle/flowforge/resources/views/livewire/card.blade.php over resources/views/vendor/flowforge/livewire/card.blade.php, re-apply the BUG-27 edits and the FEAT-268 cursor class, then update this hash.",
        );
});
