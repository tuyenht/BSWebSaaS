<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Tenancy\Http\Middleware\ServeOnPrimaryDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page has one address, without the name of the PHP file the server starts. A server opens every page a
 * second time behind that file (`/index.php/gioi-thieu`, or the application server's own
 * `/frankenphp-worker.php/gioi-thieu`): the framework takes the file's name for the base of the address, finds the
 * page as usual, and builds the canonical link and every other link of the page on that base. Reading such an
 * address answers 301 to the one without the file, on the same host, the query string as it was sent.
 *
 * The base of an address holds a `.php` file only when it names the file that is running, however the visitor
 * encoded it, so an address that merely has such a name in it (`/bai/index.php`) is not touched. The name is taken
 * off the base itself: Request::getBasePath() leaves an encoded one (`/index%2Ephp`) in place, which would send the
 * visitor to the same address for ever. Each step is shorter than the one before, so there is no loop.
 *
 * The answer names a path that starts with exactly one slash, never `//host`. Only reading is redirected: a form
 * sent from a page opened behind the file would lose what it sent.
 */
final readonly class OmitEntryFile
{
    /** What a browser reads as a slash, or skips, at the start of an address. */
    private const string SLASHES = "/\\\t\n\r";

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $address = $request->isMethod('GET') || $request->isMethod('HEAD') ? self::withoutFile($request) : null;

        return $address === null
            ? $next($request)
            : new RedirectResponse($address, Response::HTTP_MOVED_PERMANENTLY, ['Cache-Control' => ServeOnPrimaryDomain::REDIRECT_CACHE]);
    }

    /** The address without the running file's name, or null when the name is not in it. */
    private static function withoutFile(Request $request): ?string
    {
        $base = $request->getBaseUrl();
        $slash = strrpos($base, '/');
        if ($slash === false || ! str_ends_with(rawurldecode(substr($base, $slash)), '.php')) {
            return null;
        }
        $uri = $request->getRequestUri();
        $query = strpos($uri, '?');

        return '/'.ltrim(substr($base, 0, $slash).'/'.ltrim($request->getPathInfo(), self::SLASHES), self::SLASHES)
            .($query === false ? '' : substr($uri, $query));
    }
}
