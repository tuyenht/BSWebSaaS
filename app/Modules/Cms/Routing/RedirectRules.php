<?php

declare(strict_types=1);

namespace App\Modules\Cms\Routing;

use App\Modules\Cms\Models\Redirect;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Routing\Router;

/**
 * What a stored redirect may do, checked the same way where a row is written («Chuyển hướng») and
 * where it is followed (the storefront):
 *
 *  - its old address is never one the application's own routes use on a website's host — the sign-in
 *    pages, /admin, Livewire, file and health routes… (reservedFrom): a redirect there would either
 *    never run or put a sign-in address under the website's control. The list is read from the
 *    route definitions, never written down: every route not bound to the platform's own host, by the
 *    first part of its address;
 *  - it leads to a path on this website (SafeLink::isSitePath), or — only while the website's
 *    `redirects.external` switch is on — to another website's address in the one form
 *    SafeLink::externalHttps() gives. A row that is neither is never followed.
 */
final class RedirectRules
{
    /** @var list<string>|null the route list, read once per instance (routes are fixed after boot) */
    private ?array $segments = null;

    /** The files the server may run a request through: public/index.php and the workers' own. */
    private const array ENTRY_FILES = ['index.php', 'frankenphp-worker.php'];

    /** The website switch a super_admin turns on to let redirects lead to another website. */
    public const string EXTERNAL_FEATURE = 'redirects.external';

    // Only the router (one per worker) is held: the entitlement is request-scoped, so it is asked
    // for each time — a storefront controller holding this class outlives a request under Octane.
    public function __construct(private readonly Router $router) {}

    /** Whether the current website may send visitors to another website. */
    public function externalOn(): bool
    {
        return app(Entitlement::class)->featureEnabled(self::EXTERNAL_FEATURE);
    }

    /**
     * Whether $path (as stored: "/…", lower-case, no language prefix) is under an address the
     * application's routes own. The path is decoded once before it is split, as the router reads it
     * (`/%4Cogin` is `/login`, `/admin%2Flogin` is `/admin/login`), then lower-cased; a segment that
     * is checked and still holds a "%" after that one decoding is refused outright (`/%254cogin`).
     * A first segment shaped like a language code that is not a public language reaches the
     * storefront as a path of the default language, so the segment after it counts too
     * (`/fr/login`, `/en/admin/…`). Empty segments are skipped (`/fr//login` counts as `/fr/login`).
     */
    public function reservedFrom(string $path): bool
    {
        $parts = preg_split('~/+~', mb_strtolower(rawurldecode($path)), 3, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = $parts[0] ?? '';
        if ($this->reservedSegment($first)) {
            return true;
        }

        return isset($parts[1]) && SiteLocale::looksLikeCode($first) && $this->reservedSegment($parts[1]);
    }

    /** Whether one decoded, lower-cased segment is a route's first part, or still encoded. */
    private function reservedSegment(string $segment): bool
    {
        return str_contains($segment, '%') || ($segment !== '' && in_array($segment, $this->reservedSegments(), true));
    }

    /**
     * $path without the language code $code in front of it: each of them with $every (the default language's code
     * changes nothing however often it stands there), else the first one only, as the storefront reads another
     * language's address. Read from the start once, so a very long path costs no more than its length.
     */
    public static function withoutCode(string $path, string $code, bool $every): string
    {
        $prefix = '/'.strtolower($code);
        $length = strlen($prefix);
        $at = 0;
        do {
            $start = $at + max(0, strspn($path, '/', $at) - 1);   // "/vi//vi/x": empty parts between the codes
            $next = $path[$start + $length] ?? '';
            if (strtolower(substr($path, $start, $length)) !== $prefix || ! in_array($next, ['', '/', '?', '#'], true)) {
                break;
            }
            $at = $start + $length;
        } while ($every);

        $rest = substr($path, $at);

        return match (true) {
            $at === 0 => $path,
            $every => '/'.ltrim($rest, '/'),
            default => str_starts_with($rest, '/') ? $rest : '/'.$rest,
        };
    }

    /**
     * $path without the name of the server's PHP file in front of a page: "/index.php/bai-cu" is "/bai-cu". Told
     * exactly as the server tells it (OmitEntryFile): decoded, in lower case only. "/index.php" alone stays.
     */
    public static function withoutEntryFile(string $path): string
    {
        while (preg_match('~\A/+([^/?#]+)/+(?=[^/?#])~', $path, $m) === 1 && self::isEntryFile($m[1])) {
            $path = '/'.substr($path, strlen($m[0]));
        }

        return $path;
    }

    /**
     * Where a visitor sent to $path in the default language $default comes to rest: the server takes its file off the
     * front (the file alone is the home page), then the storefront the language's codes, once each and in that order.
     */
    public static function restsAt(string $path, string $default): string
    {
        $path = self::withoutEntryFile($path);

        return self::isEntryFile($path) ? '/' : self::withoutCode($path, $default, every: true);
    }

    /** Whether $path is the server's PHP file alone, naming no page behind it. */
    public static function isEntryFile(string $path): bool
    {
        return in_array(rawurldecode(trim((string) preg_replace('/[?#].*\z/s', '', $path), '/')), self::ENTRY_FILES, true);
    }

    /**
     * A path of this site as the storefront looks it up and an old address is stored: no query, no anchor, letters
     * outside ASCII percent-encoded, lower case, no "/" at the end.
     */
    public static function lookupPath(string $path): string
    {
        $path = strtolower(self::encoded((string) preg_replace('/[?#].*\z/s', '', $path)));

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** $value with every character outside printable ASCII percent-encoded, as a browser sends it. */
    public static function encoded(string $value): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7E]/u', static fn (array $c): string => rawurlencode($c[0]), $value);
    }

    /** Whether the storefront follows $row. */
    public function follows(Redirect $row): bool
    {
        if ($this->reservedFrom($row->from_path)) {
            return false;
        }
        if (SafeLink::isSitePath($row->to_path)) {
            return true;
        }

        return SafeLink::isExternalHttps($row->to_path) && $this->externalOn();
    }

    /** Whether $row leads to another website (whatever the switch says). */
    public static function isExternal(Redirect $row): bool
    {
        return SafeLink::isExternalHttps($row->to_path);
    }

    /**
     * The first parts of the addresses the routes answer on any host: "admin", "login", "livewire"…
     * A route bound to a host (the platform console) answers only there, so it reserves nothing on a
     * website; the storefront's catch-all and routes that start with a parameter ("{locale}/…")
     * name no fixed part.
     *
     * @return list<string>
     */
    public function reservedSegments(): array
    {
        if ($this->segments !== null) {
            return $this->segments;
        }
        $segments = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if ($route->isFallback || $route->getDomain() !== null) {
                continue;
            }
            $first = strtolower(explode('/', trim($route->uri(), '/'), 2)[0]);
            if ($first !== '' && ! str_contains($first, '{')) {
                $segments[$first] = true;
            }
        }

        return $this->segments = array_keys($segments);
    }
}
