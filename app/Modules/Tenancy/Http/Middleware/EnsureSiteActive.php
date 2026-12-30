<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request is rejected unless the resolved site's lifecycle status is 'active'
 * (provisioning/suspended/archived/paused are not served: a 403 that carries which of them it is, for
 * the admin's error page). Runs after SetCurrentSite.
 *
 * `site.active:paused` also lets a `paused` site through (a free trial left idle, which its owner or an
 * admin opens again by signing in): the admin's sign-in pages, and the signed-in admin, where
 * Admin\Http\Middleware\ResumePausedSite then reopens it for its owner or an admin or refuses everyone
 * else with this same 403 (the list of its website switcher alone answers and leaves it paused). The
 * request then carries PAUSED, so that check costs nothing on an open site.
 * Every other status is refused as before.
 *
 * A Livewire update of a page behind this check passes it again, with the page's own parameter
 * (AdminServiceProvider makes it one of Livewire's persistent middleware): the status is read afresh, one
 * lookup by primary key per update.
 */
final readonly class EnsureSiteActive
{
    /** The request attribute set when a paused site was let through. */
    public const string PAUSED = 'site.paused';

    public function __construct(private Entitlement $entitlement) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?string $allow = null): Response
    {
        $status = $this->entitlement->siteStatus();
        if ($status === 'paused' && $allow === 'paused') {
            $request->attributes->set(self::PAUSED, true);

            return $next($request);
        }
        if ($status !== 'active') {
            throw new SiteNotActive($status ?? 'unknown');
        }

        return $next($request);
    }
}
