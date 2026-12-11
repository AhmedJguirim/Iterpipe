<?php

use Filament\Facades\Filament;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;

test('the framework is Laravel 13', function () {
    expect(app()->version())->toStartWith('13.');
});

test('the csp report endpoint really runs without csrf and session middleware', function () {
    $router = app('router');
    $resolved = $router->gatherRouteMiddleware($router->getRoutes()->getByName('csp.report'));

    expect($resolved)->not->toContain(PreventRequestForgery::class)
        ->and($resolved)->not->toContain(StartSession::class)
        ->and($resolved)->not->toContain(AddQueuedCookiesToResponse::class);
});

test('the one-click unsubscribe post runs without csrf and the get keeps the web group', function () {
    $router = app('router');
    $routes = $router->getRoutes();

    expect($router->gatherRouteMiddleware($routes->getByName('task-mails.unsubscribe.store')))->not->toContain(PreventRequestForgery::class)
        ->and($router->gatherRouteMiddleware($routes->getByName('task-mails.unsubscribe')))->toContain(PreventRequestForgery::class)
        ->and($routes->getByName('task-mails.unsubscribe')->excludedMiddleware())->toBe([]);
});

test('other posts of the web group still check for request forgery', function () {
    $router = app('router');

    expect($router->gatherRouteMiddleware($router->getRoutes()->getByName('login.store')))->toContain(PreventRequestForgery::class);
});

test('the admin panel still checks for request forgery under the current class name', function () {
    $middleware = Filament::getPanel('admin')->getMiddleware();

    expect($middleware)->toContain(PreventRequestForgery::class)
        ->and($middleware)->not->toContain(VerifyCsrfToken::class)
        ->and($middleware)->not->toContain(ValidateCsrfToken::class);
});

test('session serialization and cache classes keep the Laravel 12 behaviour', function () {
    expect(config('session.serialization', 'php'))->toBe('php')
        ->and(config('cache.serializable_classes'))->toBeNull();
});
