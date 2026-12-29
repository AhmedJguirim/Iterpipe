<?php

namespace App\Providers;

use App\Filament\Http\Responses\LogoutResponse;
use App\Filament\Support\FileUploadState;
use App\Filament\Support\RepeaterState;
use App\Filament\Support\SingleValueFieldState;
use App\Filament\Support\StateCasts\ScalarDateTimeStateCast;
use App\Http\Middleware\StartSession;
use App\Mail\SecuredMarkdown;
use App\Models\Organization;
use App\Models\User;
use App\Policies\SegmentPolicy;
use App\Services\Owners\AssignmentNotices;
use App\Services\Owners\OwnerChangeRecorder;
use App\Services\Segments\SegmentUsageIndex;
use App\Services\Tasks\StageTasks;
use App\Support\Auth\CaseInsensitiveEmailUserProvider;
use App\Support\Livewire\LoggedMethodAccess;
use App\Support\Livewire\RefuseInternalMethodCalls;
use App\Support\Livewire\RefuseInvalidTableRecordsPerPage;
use App\Support\Livewire\RefuseMalformedTableColumnStates;
use App\Support\Livewire\RefuseMistypedCallArguments;
use App\Support\Livewire\RefuseMistypedPropertyUpdates;
use App\Support\Livewire\RefuseNonArrayTableFilterStates;
use App\Support\Livewire\RefuseSubKeysBelowSnapshotStrings;
use App\Support\Livewire\RefuseSubKeyUpdatesOfScalars;
use App\Support\Mail\MailEventSubscriber;
use App\Support\Security\AtomicRateLimiter;
use App\Support\Security\LoginLimits;
use App\Support\Security\QueueWaitAlert;
use App\Support\Security\SecurityEventSubscriber;
use App\Support\Security\SecurityLog;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Livewire\MethodAccess;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiter as FrameworkRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Console\Seeds\SeedCommand;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Mail\Markdown;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Horizon\Events\LongWaitDetected;
use Spatie\LaravelTypeScriptTransformer\TypeScriptTransformerApplicationServiceProvider;

use function Livewire\before;
use function Livewire\on;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            \Filament\Auth\Http\Responses\Contracts\LogoutResponse::class,
            LogoutResponse::class,
        );

        $this->app->bind(MethodAccess::class, LoggedMethodAccess::class);

        $this->app->scoped(TenantContext::class);
        $this->app->scoped(SegmentUsageIndex::class);
        $this->app->scoped(SegmentPolicy::class);
        $this->app->scoped(OwnerChangeRecorder::class);
        $this->app->scoped(StageTasks::class);
        $this->app->scoped(AssignmentNotices::class);

        $this->registerSessionMiddleware();
        $this->registerMailMarkdown();
        $this->registerRateLimiter();
        $this->registerTypeScriptTransformer();
        $this->registerFilamentStateCasts();
    }

    /**
     * The `web` group and the panel both reference the framework session middleware; the app subclass takes its place so
     * the invitation link, whose path holds the plain token, is never stored as the previous URL (BUG-62). The arguments
     * are those of the framework's own binding.
     */
    protected function registerSessionMiddleware(): void
    {
        $this->app->singleton(FrameworkStartSession::class, fn ($app): StartSession => new StartSession(
            $app->make(SessionManager::class),
            fn () => $app->make(CacheFactory::class),
        ));
    }

    /**
     * User text (organization, user and task names) is interpolated into Markdown mails; the secured renderer keeps it
     * from turning into links or images. It keeps the theme, paths and extensions configured for the framework renderer.
     */
    protected function registerMailMarkdown(): void
    {
        $this->app->extend(Markdown::class, fn (Markdown $markdown, $app): Markdown => new SecuredMarkdown($app->make('view'), [
            'theme' => $app->make('config')->get('mail.markdown.theme', 'default'),
            'paths' => $app->make('config')->get('mail.markdown.paths', []),
            'extensions' => $app->make('config')->get('mail.markdown.extensions', []),
        ]));
    }

    /**
     * Every limiter of the app (the facade, `throttle:` routes, Filament, Livewire, Fortify and our own mail and sign-in
     * limits) resolves the framework limiter from the container; the atomic one takes its place so parallel requests
     * never overwrite a counter or leave it below zero (BUG-124). It extends the binding, as the framework's own provider
     * is deferred and would replace a singleton.
     */
    protected function registerRateLimiter(): void
    {
        $this->app->extend(FrameworkRateLimiter::class, fn (FrameworkRateLimiter $limiter, $app): AtomicRateLimiter => new AtomicRateLimiter(
            $app->make('cache')->driver($app->make('config')->get('cache.limiter')),
        ));
    }

    /**
     * The transformer is a dev dependency, so only register it when installed.
     */
    protected function registerTypeScriptTransformer(): void
    {
        if (! class_exists(TypeScriptTransformerApplicationServiceProvider::class)) {
            return;
        }

        $this->app->register(TypeScriptTransformerServiceProvider::class);
    }

    /**
     * Every date picker reads its state through the forged-state-safe cast (BUG-43).
     */
    protected function registerFilamentStateCasts(): void
    {
        $this->app->bind(DateTimeStateCast::class, ScalarDateTimeStateCast::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthUserProvider();
        $this->configurePanelTimezone();
        $this->configureLivewireUpdateGuard();
        $this->configureLivewireCallGuard();
        $this->configureLivewireChecksumLog();
        $this->configureSingleValueFormFields();
        $this->configureFileUploads();
        $this->configureRepeaters();
        $this->configureDatePickers();
        $this->configureSecurityLog();
        $this->configureMailLog();
        $this->configureLoginLimits();
        $this->configureUploadRateLimiting();
        $this->configureInvoicePdfRateLimiting();
        $this->configureCspReportRateLimiting();
        $this->configureTaskMailUnsubscribeRateLimiting();
        $this->configureCalendarFeedRateLimiting();
        $this->configureQueueWaitAlert();
        $this->configureCacheObjectReport();
    }

    /**
     * Sign-in and two-factor events are written to the `security` log channel (SEC-08).
     */
    protected function configureSecurityLog(): void
    {
        Event::subscribe(SecurityEventSubscriber::class);
    }

    /**
     * Every mail sent or failed writes one line without recipient, subject or error text to the `mail` log (FEAT-174).
     */
    protected function configureMailLog(): void
    {
        Event::subscribe(MailEventSubscriber::class);
    }

    /**
     * A completed password reset unlocks the email address locked by too many failed sign-ins (SEC-42): the reset needs
     * the mailbox, so it is the way out for a user someone locked on purpose.
     */
    protected function configureLoginLimits(): void
    {
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            /** @var User $user */
            $user = $event->user;

            LoginLimits::clear($user->email);
        });
    }

    /**
     * The Livewire temporary-upload route allows each signed-in user 10 uploads a minute, 30 an hour and 100 a day,
     * so one account cannot fill the disk (SEC-36). A refused upload answers 422 on the field with the wait in minutes.
     */
    protected function configureUploadRateLimiting(): void
    {
        RateLimiter::for('livewire-uploads', function (Request $request): array {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            $refuse = function (Request $request, array $headers): JsonResponse {
                $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));
                $message = 'Too many uploads in a short time. Please try again in '.$minutes.' '.Str::plural('minute', $minutes).'.';

                return response()->json(['message' => $message, 'errors' => ['files.0' => [$message]]], 422, $headers);
            };

            return [
                Limit::perMinute(10)->by('minute|'.$key)->response($refuse),
                Limit::perHour(30)->by('hour|'.$key)->response($refuse),
                Limit::perDay(100)->by('day|'.$key)->response($refuse),
            ];
        });
    }

    /**
     * Each signed-in user may render 20 invoice PDFs a minute and 200 an hour, so one account cannot hog the CPU or walk
     * invoice ids (SEC-57). A refused download answers 429 with a page that says how long to wait.
     */
    protected function configureInvoicePdfRateLimiting(): void
    {
        RateLimiter::for('invoice-pdf', function (Request $request): array {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            $refuse = function (Request $request, array $headers): Response {
                $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));
                $message = 'Too many PDF downloads in a short time. Please try again in '.$minutes.' '.Str::plural('minute', $minutes).'.';

                return response()->view('errors.invoice-pdf-throttled', ['message' => $message], 429, $headers);
            };

            return [
                Limit::perMinute(20)->by('minute|'.$key)->response($refuse),
                Limit::perHour(200)->by('hour|'.$key)->response($refuse),
            ];
        });
    }

    /**
     * Browsers post CSP violation reports without logging in, so the endpoint takes 30 a minute and 300 an hour per IP and
     * 2,000 an hour in all (SEC-69). A refused report is dropped silently: 429, no log line.
     */
    protected function configureCspReportRateLimiting(): void
    {
        RateLimiter::for('csp-reports', function (Request $request): array {
            $refuse = fn (): Response => response()->noContent(429);

            return [
                Limit::perMinute(30)->by('minute|'.$request->ip())->response($refuse),
                Limit::perHour(300)->by('hour|'.$request->ip())->response($refuse),
                Limit::perHour(2000)->by('global')->response($refuse),
            ];
        });
    }

    /**
     * The task mail unsubscribe link takes 20 requests a minute and 200 an hour per IP (SEC-73). A refused request answers
     * 429 with a page that says how long to wait.
     */
    protected function configureTaskMailUnsubscribeRateLimiting(): void
    {
        RateLimiter::for('task-mail-unsubscribe', function (Request $request): array {
            $refuse = function (Request $request, array $headers): Response {
                $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));
                $message = 'Too many requests in a short time. Please try again in '.$minutes.' '.Str::plural('minute', $minutes).'.';

                return response()->view('task-mails.unsubscribe', ['state' => 'throttled', 'message' => $message], 429, $headers);
            };

            return [
                Limit::perMinute(20)->by('minute|'.$request->ip())->response($refuse),
                Limit::perHour(200)->by('hour|'.$request->ip())->response($refuse),
            ];
        });
    }

    /**
     * A calendar feed URL takes 60 requests an hour per token and 1,000 an hour per IP (FEAT-245). The per-token budget comes first
     * because calendar services fetch many users' feeds from shared IPs; the per-IP budget bounds token guessing.
     */
    protected function configureCalendarFeedRateLimiting(): void
    {
        RateLimiter::for('calendar-feed', function (Request $request): array {
            $refuse = function (Request $request, array $headers): Response {
                $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));

                return response('Too many requests for this calendar feed. Try again in '.$minutes.' '.Str::plural('minute', $minutes).'.', 429, $headers + ['Content-Type' => 'text/plain; charset=utf-8']);
            };

            return [
                Limit::perHour(60)->by('token|'.hash('sha256', (string) $request->route('token')))->response($refuse),
                Limit::perHour(1000)->by('ip|'.$request->ip())->response($refuse),
            ];
        });
    }

    /**
     * Horizon's long-wait event mails the owner address, at most once per queue an hour (SEC-34).
     */
    protected function configureQueueWaitAlert(): void
    {
        Event::listen(LongWaitDetected::class, QueueWaitAlert::class);
    }

    /**
     * Logs a cache value that held a PHP object, which `cache.serializable_classes = false` refuses (SEC-77).
     */
    protected function configureCacheObjectReport(): void
    {
        CacheRepository::handleUnserializableClassUsing(function (string $key, ?string $class): void {
            Log::warning('A cache value held a PHP object and was refused.', ['key' => $key, 'class' => $class]);
        });
    }

    /**
     * The `case-insensitive-email` user provider finds users by email whatever the case (BUG-65).
     */
    protected function configureAuthUserProvider(): void
    {
        Auth::provider('case-insensitive-email', fn (Application $app, array $config): CaseInsensitiveEmailUserProvider => new CaseInsensitiveEmailUserProvider($app['hash'], $config['model']));
    }

    /**
     * Refuses a Livewire update below a scalar, null or model property, a forged array sent to a scalar-typed property, a non-array value sent to an `array`-typed property (BUG-121), a non-array whole filter state (BUG-120), or an update that would leave a malformed column manager state in `tableColumns` (BUG-122), an update of `tableRecordsPerPage` that is not one of the table's page options (BUG-123), with a 419 before Livewire applies it (BUG-45, BUG-46, BUG-68). The filter-state guard is registered first so a whole `tableFilters` string keeps its own guard name, and the column-state guard after the typed-property one so a whole scalar `tableColumns` keeps `mistyped_property`.
     * An update path that goes below a string of the snapshot, such as `tableSearch.0abc`, is refused even earlier, on `hydrate`, because Livewire reads it before the `update` hooks run (BUG-86).
     */
    protected function configureLivewireUpdateGuard(): void
    {
        before('hydrate', new RefuseSubKeysBelowSnapshotStrings);
        before('update', new RefuseSubKeyUpdatesOfScalars);
        before('update', new RefuseNonArrayTableFilterStates);
        before('update', new RefuseMistypedPropertyUpdates);
        before('update', new RefuseMalformedTableColumnStates);
        before('update', new RefuseInvalidTableRecordsPerPage);
    }

    /**
     * Refuses a forged Livewire call (wrong-typed or missing arguments, malformed `__dispatch`) with a 419 instead of a 500 (BUG-51, BUG-54), refuses a browser call to a public Filament getter that returns records (BUG-90), and refuses an `applyTableColumnManager` call with a malformed column state (BUG-122).
     */
    protected function configureLivewireCallGuard(): void
    {
        $guard = new RefuseMistypedCallArguments;

        on('exception', [$guard, 'refuseMistypedArgument']);
        on('exception', [$guard, 'refuseMissingArgument']);
        on('exception', [$guard, 'refuseUnbuildableArgument']);
        before('call', [$guard, 'refusePaginationArguments']);
        before('call', [new RefuseMalformedTableColumnStates, 'refuseMalformedApplyState']);
        before('call', [$guard, 'refuseMalformedDispatch']);
        before('call', new RefuseInternalMethodCalls);
    }

    /**
     * A Livewire snapshot whose checksum fails is logged as a forged payload (SEC-21); Livewire throws its own 419 right after.
     */
    protected function configureLivewireChecksumLog(): void
    {
        on('checksum.fail', function (): void {
            SecurityLog::refusal('request.forged_payload', ['guard' => 'checksum', 'component' => null, 'member' => null]);
        });
    }

    /**
     * A forged array in a single-value form field is refused with a validation error before the field's other rules and the save (BUG-50).
     */
    protected function configureSingleValueFormFields(): void
    {
        SingleValueFieldState::register();
    }

    /**
     * Every file upload refuses a forged path to a file already on the disk and logs it (SEC-76).
     */
    protected function configureFileUploads(): void
    {
        FileUploadState::register();
    }

    /**
     * Every date picker validates a forged number or boolean as empty instead of letting Laravel's date rules throw (BUG-115).
     */
    protected function configureDatePickers(): void
    {
        ScalarDateTimeStateCast::registerValidationGuard();
    }

    /**
     * Every repeater turns a forged state that is not a list into an empty one and logs it.
     */
    protected function configureRepeaters(): void
    {
        RepeaterState::register();
    }

    /**
     * Dates and times are picked and shown in the timezone of the current organization. The closure is evaluated on every
     * read, so a tenant switch never keeps the previous timezone; without a tenant the app timezone (UTC) applies.
     */
    protected function configurePanelTimezone(): void
    {
        FilamentTimezone::set(fn (): ?string => ($tenant = CurrentOrganization::find()) !== null
            ? Organization::validTimezoneOrUtc($tenant->timezone)
            : null);
    }

    /**
     * Configure default behaviors for production-ready applications. In production the destructive database commands
     * and db:seed (so also migrate --seed) are refused, because the dev seed creates logins with a known password;
     * demo data goes through demo:create-account. Outside production, lazy loading a relation on a model fetched with
     * others throws, so an N+1 query fails the suite (REF-36).
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        Model::preventLazyLoading(! app()->isProduction());

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        SeedCommand::prohibit(app()->isProduction());

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null
        );
    }
}
