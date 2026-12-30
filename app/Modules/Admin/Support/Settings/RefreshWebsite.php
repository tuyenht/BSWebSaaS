<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\SiteOwner;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * «Làm mới website ngay»: announces that the current website's public pages changed (PublicSiteChanged),
 * so that the storefront refreshes them the way it does after any such change. Only the website's owner
 * (or a platform operator, SiteOwner) may ask. The pace of purges is shared by every website, so one
 * website asks once per EVERY seconds, whoever presses; a press before that sends and records nothing.
 */
final class RefreshWebsite
{
    /** Seconds between two refreshes of one website. */
    public const int EVERY = 300;

    /**
     * @return int|null null when the refresh was sent; else the whole minutes until it may be asked again
     *
     * @throws AuthorizationException for anyone but the owner or a platform operator
     */
    public function handle(User $actor): ?int
    {
        if (! SiteOwner::is($actor)) {
            throw new AuthorizationException;
        }

        $siteId = app(CurrentSite::class)->id();
        $key = self::limiterKey($siteId);
        // counted first and compared after: of two presses at the same moment only one is the first
        if (RateLimiter::hit($key, self::EVERY) > 1) {
            return max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
        }

        // the announcement and the record go with the request's transaction, so the count does too
        DB::afterRollBack(static fn () => rescue(static fn () => RateLimiter::clear($key)));
        event(new PublicSiteChanged($siteId));
        Audit::record('settings.website_refreshed');

        return null;
    }

    public static function limiterKey(int $siteId): string
    {
        return 'website-refresh:'.$siteId;
    }
}
