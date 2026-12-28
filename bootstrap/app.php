<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\OmitEntryFile;
use App\Http\Middleware\ValidatePostSize;
use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Errors\ErrorReference;
use App\Modules\Admin\Http\Middleware\ConsoleFrontPage;
use App\Modules\Admin\Http\Middleware\HoldSessionToHost;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Mcp\Http\Middleware\RequireConnectionsOn;
use App\Modules\Mcp\Support\McpConnections;
use App\Modules\Monitoring\ErrorReporter;
use App\Modules\Rbac\Http\Middleware\EnsurePlatformAccess;
use App\Modules\Rbac\Http\Middleware\EnsureTenantMember;
use App\Modules\Signup\Http\Middleware\GuardSignupHost;
use App\Modules\Tenancy\Http\Middleware\EnsureModuleEnabled;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

// PHP's built-in defaults put a call's arguments in an exception's trace and, since 8.5, build such a
// trace for a fatal error too. Collecting the arguments while a magic method (a facade) is being entered
// can read freed memory holding request bytes (CVE-2026-129474, fixed in PHP 8.5.13). Without arguments
// no exception or fatal-error trace reads them, whatever raises it; without a trace for
// fatal errors the published path is closed a second time. Set before the application is built: a worker
// keeps both for every request it serves, and artisan, Horizon and the scheduler load this file too.
// Fatal-error traces may return once PHP is 8.5.13 or newer; arguments stay off, as they can hold
// personal data.
ini_set('zend.exception_ignore_args', '1');
ini_set('fatal_error_backtraces', '0');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust the loopback AND the Docker-internal reverse proxy (prod's edge Caddy is a separate
        // container on a private bridge IP), but ONLY for the visitor's IP (X-Forwarded-For) and the
        // scheme (X-Forwarded-Proto). Caddy forwards the visitor's own Host header unchanged, so the
        // host comes from Host alone: Caddy keeps an X-Forwarded-Host that arrives through
        // Cloudflare (a trusted proxy for Caddy) as the client wrote it, and trusting it here let any
        // visitor pick which site a request resolves to. Port and prefix are never trusted either.
        // Signed URLs still validate: the scheme comes from X-Forwarded-Proto and the host and
        // standard port from Host.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );

        // A signed-in session holds on the host it was signed in on: compared right after the session
        // starts, before any middleware that asks who is signed in (`auth`, the limiters, `auth.session`).
        $middleware->web(append: [HoldSessionToHost::class]);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: HoldSessionToHost::class);

        // The console host's front page answers a visitor with the public intro, before `auth` would ask them
        // to sign in; once the session is known to belong to this host (above).
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ConsoleFrontPage::class);

        // While connections are off, the consent address is "not found" for a guest too, not a way to sign in.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: RequireConnectionsOn::class);

        // First in the group, so the last to see the answer: every answer of a web route carries the
        // security headers, whichever middleware gave it (a guest sent to the sign-in, a refused form
        // token, a throttled request). Laravel's priority list only moves a middleware up to the place
        // of another one on that list, never ahead of these.
        // Then every page's one address, without the name of the PHP file the server runs, on every host.
        // Then the customer sign-up host only: closed while sign-up is off, sign-up routes only, __Host-
        // session and XSRF cookies, decided before any session starts.
        $middleware->web(prepend: [AddSecurityHeaders::class, OmitEntryFile::class, GuardSignupHost::class]);

        // Storefront lead capture (POST /forms/{key}) is a public, session-less endpoint defended
        // by Turnstile (on hosts the platform's widget serves) + honeypot + per-address and per-site
        // limits + a refusal of posts another website sends (Sec-Fetch-Site / Origin, checked by
        // PostOrigin), not the session CSRF token — which can't ride along on
        // edge/full-page-cacheable storefront HTML. Exempt it so the public form submits cleanly;
        // every authenticated admin/platform POST keeps CSRF protection.
        // Meta's data-deletion callback is posted by Meta's servers and proven by its signed_request.
        $middleware->validateCsrfTokens(except: ['forms/*', 'oauth/facebook/data-deletion']);

        // «Không hỏi lại trên máy này» after the second step keeps a plain "1" on the device: nothing
        // about anyone, and changing it can only bring the passkey offer back or keep it away.
        $middleware->encryptCookies(except: [TwoFactorChallenge::NO_OFFER_COOKIE]);

        // A lead whose attached files add up past post_max_size comes back to its form with a plain
        // message (StoreLeadRequest) rather than Laravel's 413 page; every other POST keeps it.
        $middleware->replace(Illuminate\Http\Middleware\ValidatePostSize::class, ValidatePostSize::class);

        // Defense layer #1 (entitlement). Apply after SetCurrentSite has resolved
        // the tenant: 'site.active' gates lifecycle, 'module:<key>' gates modules.
        $middleware->alias([
            'site.active' => EnsureSiteActive::class,
            'module' => EnsureModuleEnabled::class,
            'platform' => EnsurePlatformAccess::class,
            'tenant.member' => EnsureTenantMember::class,
        ]);

        // Guests on the tenant admin plane land on the admin login; elsewhere the
        // platform/global login (P0.8 stub until its UI).
        $middleware->redirectGuestsTo(function (Request $request): string {
            // Platform console (operator host) lives at root paths on its own host, so it
            // matches neither admin branch — send its guests to the platform login instead
            // of the global 401 JSON stub.
            if ($request->getHost() === config('tenancy.platform_host')) {
                return route('platform.login');
            }

            $prefix = (string) config('admin.prefix', 'admin');

            return $request->is($prefix, $prefix.'/*') ? route('admin.login') : route('login');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Livewire's upload endpoint is called by its script, which reads a refused file's reasons
        // from a 422 JSON answer (a redirect back would reach it as a page, not as the refusal).
        // An application connecting to a website reads JSON whatever its Accept header says.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->routeIs('livewire.upload-file') || McpConnections::answersProgram($request),
        );

        // Livewire refuses a start-upload call on a screen that takes no files. Only a request we did
        // not build sends one (scanners probe the sign-in screens), so it is a bad request from
        // outside, not our fault: answered 400, never counted or mailed as an error. One warning
        // line per probe keeps them visible in the log (render runs once per request; report
        // skips HTTP exceptions).
        $exceptions->map(
            MissingFileUploadsTraitException::class,
            fn (MissingFileUploadsTraitException $e): BadRequestHttpException => new BadRequestHttpException(previous: $e),
        );
        $exceptions->render(function (BadRequestHttpException $e, Request $request): null {
            if ($e->getPrevious() instanceof MissingFileUploadsTraitException) {
                Log::warning('Refused a file upload sent to a screen that takes no files', [
                    'refused' => $e->getPrevious()->getMessage(),
                    'host' => $request->getHost(),
                ]);
            }

            return null;
        });

        // Production error notices (app/Modules/Monitoring): count the fault and tell the operator.
        // Runs after Laravel's own ignore list (404, validation…); never returns false, so the
        // normal log entry is still written; never lets its own failure out.
        $exceptions->report(function (Throwable $e): void {
            // A short reference in the log context before the fault's log line is written: the
            // admin's error page shows the same one, so support finds the fault from it.
            ErrorReference::assign($e);

            try {
                app(ErrorReporter::class)->report($e);
            } catch (Throwable) {
                // the reporter guards itself; this only catches a failure to build it
            }
        });

        // The admin's own error pages (no permission, not found, session ended, too fast, our
        // fault, maintenance, a site not open): /admin…, the platform console and Livewire updates
        // only — everything else (the storefront, JSON callers) keeps Laravel's handling (null).
        $exceptions->render(fn (Throwable $e, Request $request) => McpConnections::answersProgram($request)
            ? null
            : app(AdminErrorPages::class)->render($e, $request));
    })->create();
