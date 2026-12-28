<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Tenancy\Context\ResolvedHost;
use Illuminate\Http\Request;

/**
 * Where code from outside the platform may run on a page: the website's extra embed code
 * (SiteEmbedCode) and its tracking tags (Tracking\GoogleTag, Tracking\AdPixels, Tracking\ChatWidget) share this one rule. The admin lives on
 * the same host (/admin), so a request that carries a session — a signed-in member, a visitor whose
 * form was just sent (StorefrontSession) — gets none of it, and neither does a preview, a request with
 * no resolved website host (the platform console, a job, a command) or anything but a GET/HEAD. Pages
 * the layout does not print it on (the 404, the website's state pages, maintenance) never ask.
 */
final class ThirdPartyCode
{
    public static function mayRun(Request $request): bool
    {
        // the cookie as well as the session: a request that brings a session cookie is a member's or
        // a form sender's even where no session was started for it
        return ! $request->hasSession()
            && ! $request->cookies->has(Cast::string(config('session.cookie')))
            && ! PreviewMode::on()
            && $request->attributes->get(ResolvedHost::class) instanceof ResolvedHost
            && $request->isMethodCacheable();
    }
}
