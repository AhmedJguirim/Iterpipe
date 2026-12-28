<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\SetTenantContextFromRoute;
use App\Http\Middleware\StripNullBytes;
use App\Support\Security\ProxyTrust;
use App\Support\Security\SecurityLog;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        $middleware->trustHosts(at: fn (): array => ProxyTrust::hostPatterns(config('app.url')), subdomains: false);
        $middleware->alias([
            'tenant.context' => SetTenantContextFromRoute::class,
        ]);
        $middleware->web(append: AuthenticateSession::class);
        $middleware->append(StripNullBytes::class);
        $middleware->append(AddSecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpExceptionInterface $e, Request $request): null {
            SecurityLog::forbiddenRequest($e, $request);

            return null;
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request): null {
            SecurityLog::throttledAuthRequest($request);

            return null;
        });

        $exceptions->render(function (InvalidSignatureException $e, Request $request): RedirectResponse|Response|null {
            if ($request->routeIs('task-mails.unsubscribe', 'task-mails.unsubscribe.store')) {
                return response()->view('task-mails.unsubscribe', ['state' => 'invalid'], 403);
            }

            if ($request->routeIs('user-email.confirm')) {
                Notification::make()->danger()->title('This link has expired or is not valid. Ask for a new one below.')->send();

                return redirect()->to(Filament::getPanel('admin')->getProfileUrl());
            }

            if ($request->routeIs('exports.download') && URL::hasCorrectSignature($request) && ! URL::signatureHasNotExpired($request)) {
                Notification::make()
                    ->warning()
                    ->title('This download link has expired.')
                    ->body('Export files can be downloaded for 24 hours. Export again to get a new file.')
                    ->send();

                return redirect()->to(Filament::getPanel('admin')->getUrl());
            }

            if (! $request->routeIs('filament.admin.auth.email-verification.verify')) {
                return null;
            }

            if ($request->user()?->hasVerifiedEmail()) {
                return redirect()->to(Filament::getPanel('admin')->getUrl());
            }

            Notification::make()
                ->danger()
                ->title('This verification link has expired or is not valid.')
                ->body('Use "Resend it" below to get a new one.')
                ->send();

            return redirect()->to(Filament::getPanel('admin')->getEmailVerificationPromptUrl());
        });
    })->create();
