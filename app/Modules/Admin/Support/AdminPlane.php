<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use Closure;
use DateTimeInterface;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Log;

/**
 * Resolves which admin plane the current request is on so the shared auth components/views
 * (login, 2FA + email-OTP challenges) can redirect within the right plane:
 *  - 'platform' — the Bảo Sơn operator console on the platform host (no tenant context).
 *  - 'admin'    — a tenant's admin on the tenant's own host (default).
 *
 * Route names mirror per plane (admin.login ↔ platform.login, …), so prefix() picks the set.
 * Defaulting to 'admin' keeps every existing tenant route untouched.
 */
final class AdminPlane
{
    public static function prefix(): string
    {
        return request()->getHost() === config('tenancy.platform_host') ? 'platform' : 'admin';
    }

    public static function isPlatform(): bool
    {
        return self::prefix() === 'platform';
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function route(string $name, array $parameters = []): string
    {
        return route(self::prefix().'.'.$name, $parameters);
    }

    /**
     * A mailed link that carries a secret for the shared sign-in account (a reset token). The
     * account opens every website, so on a website the link is built on the site's platform
     * subdomain, never on the host the request came in on: a customer's own domain is pointed by
     * its owner, who could point it at another server and read the secret when the member clicks.
     * The subdomain serves the same website, so the page there checks the same membership. On the
     * platform console it is the console's own link.
     *
     * $siteId names the website from elsewhere (the console inviting a new website's owner): the link
     * is then that website's admin page, on that website's platform subdomain, whatever the request.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function accountRoute(string $name, array $parameters = [], ?int $siteId = null): string
    {
        if ($siteId !== null) {
            return self::onHost(self::subdomainOf($siteId), fn (UrlGenerator $url): string => $url->route('admin.'.$name, $parameters));
        }

        return self::onAccountHost(fn (UrlGenerator $url): string => $url->route(self::prefix().'.'.$name, $parameters));
    }

    /**
     * accountRoute() for a signed link that expires (the email verification), signed for the host
     * it is built on.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function accountSignedRoute(string $name, DateTimeInterface $expiration, array $parameters = []): string
    {
        return self::onAccountHost(fn (UrlGenerator $url): string => $url->temporarySignedRoute(self::prefix().'.'.$name, $expiration, $parameters));
    }

    /**
     * Whether account links can be built here: always on the console; on a website once it has a
     * verified platform subdomain. Ask it before writing anything a link would carry (a token).
     */
    public static function hasAccountHost(): bool
    {
        $site = app(CurrentSite::class);

        return ! $site->hasId() || app(SiteResolver::class)->platformSubdomainFor($site->id()) !== null;
    }

    /**
     * @param  Closure(UrlGenerator): string  $build
     */
    private static function onAccountHost(Closure $build): string
    {
        $site = app(CurrentSite::class);

        if (! $site->hasId()) {
            return $build(app(UrlGenerator::class));
        }

        return self::onHost(self::subdomainOf($site->id()), $build);
    }

    /** The website's platform subdomain, the only host an account link of it is built on. */
    private static function subdomainOf(int $siteId): string
    {
        $host = app(SiteResolver::class)->platformSubdomainFor($siteId);

        if ($host === null) {
            // Should not happen (the subdomain is made with the site and cannot be removed). Every
            // other host of a website is its owner's own domain, so no link is built on it: the ask
            // fails rather than send the secret there.
            Log::error('Account link refused: the website has no verified platform subdomain.', [
                'site_id' => $siteId,
                'host' => request()->getHost(),
            ]);

            throw new AccountHostMissing('No platform host to build an account link on.');
        }

        return $host;
    }

    /**
     * @param  Closure(UrlGenerator): string  $build
     */
    private static function onHost(string $host, Closure $build): string
    {
        // A copy that builds on the subdomain, so the origin never reaches the URLs the rest of
        // this request (one Octane worker) builds. setRequest() gives the copy its own route
        // generator: the shared one reads the root of the original.
        $onSubdomain = clone app(UrlGenerator::class);
        $onSubdomain->setRequest(request());
        $onSubdomain->useOrigin(request()->getScheme().'://'.$host);

        return $build($onSubdomain);
    }
}
