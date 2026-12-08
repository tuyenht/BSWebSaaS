<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Http\Request;

/**
 * Where a website sends the support desk's browser back to the console (platform.support.back) when
 * it refuses a support link or ends a support session. The console only ever builds its links on the
 * website's platform subdomain, so only a request on that host goes back; on any other address (a
 * customer's own domain) the caller keeps the website's own sign-in page, and the console's address
 * is never shown there. The address carries the website's ulid, so the console reopens its box only
 * for the website it was starting a session on.
 */
final readonly class SupportBackLink
{
    public function __construct(
        private CurrentSite $current,
        private SiteResolver $sites,
    ) {}

    /** The console address with $code, or null when this request is not on the website's platform subdomain. */
    public function for(Request $request, string $code): ?string
    {
        if (! $this->current->hasId()) {
            return null;
        }
        $siteId = $this->current->id();
        $platformHost = $this->sites->platformSubdomainFor($siteId);
        if ($platformHost === null || strtolower($request->getHost()) !== strtolower($platformHost)) {
            return null;
        }
        $ulid = Site::query()->whereKey($siteId)->value('ulid');
        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        return route('platform.support.back', ['e' => $code, 's' => $ulid]);
    }
}
