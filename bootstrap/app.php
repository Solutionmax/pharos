<?php

use App\Http\Middleware\ApiTokenAuth;
use App\Http\Middleware\BaselineHeaders;
use App\Http\Middleware\CentralAdministration;
use App\Http\Middleware\EnsurePageCapability;
use App\Http\Middleware\FeatureRequestLimits;
use App\Http\Middleware\MonitoringRequestLimits;
use App\Http\Middleware\RequireTwoFactorSetup;
use App\Http\Middleware\ResolveStatusPage;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ShareErrorsIfSession;
use App\Http\Middleware\StartSessionUnlessVisitor;
use App\Http\Middleware\UseLocale;
use App\Http\Middleware\ValidateCsrfTokenIfSession;
use App\Services\PrivatePass;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // Not Laravel's health: '/up', whose page loads fonts and a script from outside hosts.
        // The action on a line of its own: route:cache serializes closures by their source
        // line, and with two closures on one line it cached the outer one, so /up answered
        // 500 and a Docker container never turned healthy.
        then: function () {
            Route::get('/up', static function () {
                return response('OK', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The admin lives under /admin, so the framework's default "login" route
        // name does not exist here.
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.overview'));

        // Bound new feature API bodies before global JSON input parsing.
        $middleware->prepend(FeatureRequestLimits::class);
        $middleware->prepend(MonitoringRequestLimits::class);

        // nosniff and friends on every answer, also the API and /up.
        $middleware->append(BaselineHeaders::class);
        // First in the group, so that what the session, CSRF and binding steps
        // answer themselves (a 419, a 404 for a missing record) gets it too.
        $middleware->web(prepend: SecurityHeaders::class);
        // The status page, incidents and reports start no session for a visitor
        // who has none, so a CDN may cache them (StatelessRoutes::VISITOR_PAGES).
        $middleware->web(replace: [
            StartSession::class => StartSessionUnlessVisitor::class,
            ShareErrorsFromSession::class => ShareErrorsIfSession::class,
            ValidateCsrfToken::class => ValidateCsrfTokenIfSession::class,
        ]);
        $middleware->appendToGroup('web', UseLocale::class);
        $middleware->appendToGroup('web', CentralAdministration::class);
        // Invited with "two factor first": only the profile until it is on.
        $middleware->appendToGroup('web', RequireTwoFactorSetup::class);

        // Proxy trust is read by Laravel from config/trustedproxy.php after
        // environment/config loading, including when config is cached.

        // A password is what was typed, spaces included. The framework knows its own field names only.
        $middleware->trimStrings(except: ['details_password']);

        // One-click unsubscribe is a POST from a mail provider's server, with
        // no session and no form. The signed URL is its credential.
        $middleware->validateCsrfTokens(except: ['unsubscribe/*', 'status/*/unsubscribe/*']);

        // The pass to a private page is signed by PrivatePass itself, so routes
        // without EncryptCookies (the feed, the downloads, the API) read it too.
        $middleware->encryptCookies(except: [PrivatePass::COOKIE]);

        // The token check has to run before route-model binding, or a request
        // without a token gets a 404 that tells a stranger which ids exist.
        $middleware->prependToPriorityList(SubstituteBindings::class, ApiTokenAuth::class);
        $middleware->prependToPriorityList(ApiTokenAuth::class, ResolveStatusPage::class);
        $middleware->prependToPriorityList(ResolveStatusPage::class, UseLocale::class);
        $middleware->appendToPriorityList(ResolveStatusPage::class, EnsurePageCapability::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['details_password', 'setup_key', 'signal_token', 'telegram_token', 'pushover_token', 'pushover_user', 'ntfy_topic', 'ntfy_token', 'url', 'header_values', 'text_token', 'text_code', 'phone']);
        // A form posted after the session expired used to end on a bare "419 Page
        // Expired". Say what happened and put the person back at the door.
        // A visitor whose sign-up form went stale gets the 419 page instead
        // (errors/419): the admin sign in is no place to send them. The handler
        // has turned the mismatch into a 419 by the time this runs, so it is
        // recognised by what it wraps.
        $exceptions->render(function (HttpException $e, Request $request) {
            if (! $e->getPrevious() instanceof TokenMismatchException || $request->expectsJson() || ! $request->is('admin', 'admin/*')) {
                return null;
            }

            return redirect()->route('admin.login')->with('status', 'Your session had expired, so that was not saved. Sign in and try again.');
        });
        // One answer for every missing API record. A record of another page, a
        // hidden service and an id that never existed must read the same, and
        // the default message names the model class and the id it looked for.
        $exceptions->render(function (NotFoundHttpException|ModelNotFoundException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            return null;
        });
        $exceptions->shouldRenderJsonWhen(
            // cron/run is called by a job, never read in a browser.
            fn (Request $request) => $request->is('api/*', 'cron/run') || $request->expectsJson(),
        );
    })->create();

// Web installs keep the application outside a fixed hosting document root.
$marker = dirname(__DIR__).'/.pharos-public';
if (is_file($marker) && ($public = realpath(trim(file_get_contents($marker)))) && is_dir($public)) {
    $app->usePublicPath($public);
}

return $app;
