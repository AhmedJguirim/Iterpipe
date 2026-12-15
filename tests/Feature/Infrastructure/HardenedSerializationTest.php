<?php

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use App\Support\Security\LoginLimits;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Cache\ArrayStore;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;

/**
 * Makes the default cache repository serialize its values and read them back with the configured class list, like the
 * Redis store does. The test suite's own array store keeps raw values and never unserializes, so it cannot prove the rule.
 */
function useSerializingCache(): void
{
    Cache::store()->setStore(new ArrayStore(serializesValues: true, serializableClasses: config('cache.serializable_classes')));
}

/**
 * A session store on the configured serialization format, over an in-memory handler.
 */
function jsonSessionStore(ArraySessionHandler $handler, ?string $id = null): Store
{
    return new Store(config('session.cookie'), $handler, $id, config('session.serialization'));
}

test('a cached PHP object comes back unusable and is logged', function () {
    useSerializingCache();
    Log::spy();

    Cache::put('sec77-object', new HtmlString('<b>x</b>'), 60);
    $value = Cache::get('sec77-object');

    expect($value)->toBeInstanceOf(__PHP_Incomplete_Class::class);

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('A cache value held a PHP object and was refused.', ['key' => 'sec77-object', 'class' => HtmlString::class]);
});

test('arrays and scalars round-trip unchanged', function () {
    useSerializingCache();
    Log::spy();

    Cache::put('sec77-array', ['slot-a' => 1765800000, 'name' => 'Ann'], 60);
    Cache::put('sec77-int', 42, 60);

    expect(Cache::get('sec77-array'))->toBe(['slot-a' => 1765800000, 'name' => 'Ann'])
        ->and(Cache::get('sec77-int'))->toBe(42);

    Log::shouldNotHaveReceived('warning');
});

test('the serializing cache really serializes (the helper is not a no-op)', function () {
    useSerializingCache();

    Cache::put('sec77-probe', ['a' => 1], 60);

    $store = Cache::store()->getStore();

    expect($store->all(unserialize: false)['sec77-probe']['value'])->toBeString()
        ->and($store->all(unserialize: false)['sec77-probe']['value'])->toBe(serialize(['a' => 1]));
});

test('filament notifications survive the refusal through their own allow-list', function () {
    useSerializingCache();
    Log::spy();

    Notification::make()->title('Contact saved')->body(new HtmlString('<b>Bold</b>'))->success()->send();

    $sent = sentFilamentNotifications();

    expect($sent)->toHaveCount(1)
        ->and($sent->first()->getTitle())->toBe('Contact saved')
        ->and((string) $sent->first()->getBody())->toBe('<b>Bold</b>');

    Log::shouldNotHaveReceived('warning');
});

test('login rate limiting still counts and locks', function () {
    useSerializingCache();

    foreach (range(1, LoginLimits::MAX_FAILURES) as $attempt) {
        LoginLimits::recordFailure('ann@example.com');
    }

    expect(LoginLimits::isLocked('ann@example.com'))->toBeTrue()
        ->and(LoginLimits::isLocked('bob@example.com'))->toBeFalse();
});

test('import slots still count under the refusal', function () {
    useSerializingCache();

    expect(ImportExportLimits::claim(ImportExportLimits::IMPORTS, 1, 1, 'slot-a'))->toBeNull()
        ->and(ImportExportLimits::claim(ImportExportLimits::IMPORTS, 1, 1, 'slot-b'))->toBeNull()
        ->and(ImportExportLimits::claim(ImportExportLimits::IMPORTS, 1, 1, 'slot-c'))
        ->toBe('You already have 2 imports waiting or running. Try again when one of them has finished.');

    ImportExportLimits::release(ImportExportLimits::IMPORTS, 1, 1, 'slot-a');

    expect(ImportExportLimits::claim(ImportExportLimits::IMPORTS, 1, 1, 'slot-c'))->toBeNull();
});

test('panel login with an app code still works and a replayed code is refused', function () {
    useSerializingCache();
    $ann = User::factory()->onboardingCompleted()->withAppAuthentication()->create(['email' => 'ann@example.com']);
    $code = AppAuthentication::make()->getCurrentCode($ann);
    $this->freezeSecond();

    Livewire::test(Login::class)
        ->fillForm(['email' => $ann->email, 'password' => 'password'])
        ->call('authenticate')
        ->set('data.multiFactor.app.code', $code)
        ->call('authenticate')
        ->assertRedirect(Filament::getUrl());

    $this->assertAuthenticatedAs($ann);

    auth()->logout();
    $this->assertGuest();

    Livewire::test(Login::class)
        ->fillForm(['email' => $ann->email, 'password' => 'password'])
        ->call('authenticate')
        ->set('data.multiFactor.app.code', $code)
        ->call('authenticate')
        ->assertNoRedirect();

    $this->assertGuest();
});

test('a session is written as JSON and flash data and validation errors survive a reload', function () {
    $handler = new ArraySessionHandler(120);
    $store = jsonSessionStore($handler);
    $store->start();

    $store->flash('status', 'Please login to accept your invitation.');
    $store->put('errors', (new ViewErrorBag)->put('default', new MessageBag(['email' => ['The email field is required.']])));
    $store->save();

    expect(json_decode($handler->read($store->getId()), true))->toBeArray();

    $reloaded = jsonSessionStore($handler, $store->getId());
    $reloaded->start();

    expect($reloaded->get('status'))->toBe('Please login to accept your invitation.')
        ->and($reloaded->get('errors'))->toBeInstanceOf(ViewErrorBag::class)
        ->and($reloaded->get('errors')->first('email'))->toBe('The email field is required.');
});

test('a session saved by the old PHP format is dropped, not a crash', function () {
    $handler = new ArraySessionHandler(120);
    $id = str_repeat('a', 40);
    $handler->write($id, serialize(['login_web_x' => 5, '_token' => 'old']));

    $store = jsonSessionStore($handler, $id);
    $store->start();

    expect($store->has('login_web_x'))->toBeFalse()
        ->and($store->token())->toBeString()->toHaveLength(40)
        ->and($store->token())->not->toBe('old');
});
