<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Middleware;

use App\Http\Middleware\AddSecurityHeaders;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The customer sign-up host (tenancy.signup_host), first in the web group so it runs for every
 * request on that host before a session starts; every other host is left as it was.
 *
 * - While sign-up is switched off (config signup.enabled), every address on the host answers "not
 *   found", with no session and no cookie.
 * - The host serves only the sign-up routes (named `signup.…`). Everything else answers "not
 *   found", so nothing on it resolves a website or reads a tenant table (no tenant context here,
 *   as on the console host).
 * - That "not found" is answered here, before the rest of the group, so it is passed through
 *   AddSecurityHeaders itself (HSTS, the storefront CSP and the rest) like every other response.
 * - Its session and XSRF cookies carry the __Host- prefix: Secure, path "/", no Domain attribute,
 *   so no other host of the brand domain (a customer's website on a sibling subdomain included)
 *   can set or overwrite them.
 *
 * The session store is one object for the whole worker under Octane, and its cookie name is set
 * when it is built, so the name is switched for this request and put back afterwards, whatever
 * happens; the session config (Secure, path, Domain) is read per request and restored the same way.
 *
 * A page whose form ends on another host names where it may lead (FORM_TARGETS): its content policy is the
 * strict one with those origins added to form-action.
 *
 * Laravel names the XSRF cookie itself, so the one it sets is renamed on the way out. Its value is
 * only ever read back from the X-XSRF-TOKEN header, which does not depend on the cookie's name.
 *
 * A form post sets the session and XSRF cookies only when it gave the session a new id (a proved
 * code) or the browser sent none. Otherwise the browser already holds that id, and sending it back
 * could only undo a newer one: the late second press of «Xác minh» still carries the id the first
 * press replaced, and setting it again would move the browser off its proved session. Leaving a
 * cookie out never gives a browser an id it does not already have.
 */
final readonly class GuardSignupHost
{
    /**
     * On the request: the origins the page's own form may lead to besides this host (list<string>), for a
     * page with «Tiếp tục với Google» and for «Mở trang quản trị», which ends on the new website. Browsers
     * hold the redirects after a form post to form-action too.
     */
    public const string FORM_TARGETS = 'signup.form_targets';

    public function __construct(private SessionManager $sessions, private AddSecurityHeaders $headers) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! SignupHost::matches($request)) {
            return $next($request);
        }

        if (config('signup.enabled') !== true || ! str_starts_with((string) $request->route()?->getName(), 'signup.')) {
            return $this->headers->handle($request, $this->notFound(...));
        }

        $store = $this->sessions->driver();
        assert($store instanceof Session);
        $name = $store->getName();
        $config = ['session.secure' => config('session.secure'), 'session.path' => config('session.path'), 'session.domain' => config('session.domain')];

        $store->setName(SignupHost::SESSION_COOKIE);
        config(['session.secure' => true, 'session.path' => '/', 'session.domain' => null]);

        try {
            $response = $next($request);
        } finally {
            $store->setName($name);
            config($config);
        }

        if (! $request->isMethodSafe() && $this->keptId($request, $store)) {
            $this->dropSessionCookies($response);
        }
        $this->renameXsrfCookie($response);
        $targets = Cast::strings($request->attributes->get(self::FORM_TARGETS));
        if ($targets !== []) {
            $response->headers->set('Content-Security-Policy', StorefrontCsp::header(['form-action' => $targets]));
        }

        return $response;
    }

    /** Whether the request came with the session id it leaves with (read once the session middleware decrypted it). */
    private function keptId(Request $request, Session $store): bool
    {
        $sent = $request->cookies->get(SignupHost::SESSION_COOKIE);

        return is_string($sent) && $sent !== '' && $sent === $store->getId();
    }

    private function dropSessionCookies(Response $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (in_array($cookie->getName(), [SignupHost::SESSION_COOKIE, 'XSRF-TOKEN'], true)) {
                $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }

    /** The application's own "not found" page, as an abort(404) would have drawn it. */
    private function notFound(Request $request): Response
    {
        return app(ExceptionHandler::class)->render($request, new NotFoundHttpException);
    }

    private function renameXsrfCookie(Response $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== 'XSRF-TOKEN') {
                continue;
            }

            $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            $response->headers->setCookie(new Cookie(
                SignupHost::XSRF_COOKIE,
                $cookie->getValue(),
                $cookie->getExpiresTime(),
                '/',
                null,
                true,
                false,
                false,
                $cookie->getSameSite(),
                $cookie->isPartitioned(),
            ));
        }
    }
}
