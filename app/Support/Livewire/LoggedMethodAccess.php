<?php

namespace App\Support\Livewire;

use Filament\Support\Livewire\MethodAccess;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Filament 5.12 refuses a browser call to any of its `#[Unexposed]` getters (about 690, among them `getTableRecord()`)
 * with a bare 403, in a `before('call')` listener that runs before the app's own (REF-60). This subclass keeps the
 * app's answer for those calls (BUG-90): a 419 and one `request.forged_payload` line with the guard `internal_method`.
 * A malformed `__dispatch` is refused first, because Filament reads its first parameter without checking it exists.
 */
class LoggedMethodAccess extends MethodAccess
{
    /**
     * @param  array<mixed>  $parameters
     */
    public function __invoke(Component $component, string $method, array $parameters): void
    {
        (new RefuseMistypedCallArguments)->refuseMalformedDispatch($component, $method, $parameters);

        try {
            parent::__invoke($component, $method, $parameters);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            ForgedPayload::refuse('internal_method', $component, $method);
        }
    }
}
