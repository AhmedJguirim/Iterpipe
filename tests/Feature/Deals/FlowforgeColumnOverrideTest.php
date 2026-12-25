<?php

test('the overridden Flowforge column view is the one Laravel resolves', function () {
    expect(view()->getFinder()->find('flowforge::livewire.column'))
        ->toBe(resource_path('views/vendor/flowforge/livewire/column.blade.php'));
});

test('the vendor column view has not changed since the override was copied', function () {
    expect(hash_file('sha256', base_path('vendor/relaticle/flowforge/resources/views/livewire/column.blade.php')))
        ->toBe(
            '8c95c42f3633b9d14f3e1c66af58f0f5a5717b0bc200f2a273328802946d0c35',
            "Flowforge's column view changed. Copy the new vendor/relaticle/flowforge/resources/views/livewire/column.blade.php over resources/views/vendor/flowforge/livewire/column.blade.php, re-apply the FEAT-63 summary block and the FEAT-268 phone attributes, then update this hash.",
        );
});
