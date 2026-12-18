<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\TurnstileHosts;
use App\Modules\Shared\Support\TurnstileVerifier;

/**
 * Whether the Cloudflare Turnstile challenge is ACTIVE on the login form. Three conditions:
 *   1. the CF keys are configured (TurnstileVerifier::isConfigured — both site + secret keys), AND
 *   2. the operator has left the system-wide toggle ON (platform_settings 'security'
 *      .turnstile_login_enabled — default ON, so it fails safe until explicitly disabled), AND
 *   3. the page's host is one the platform's widget serves (TurnstileHosts). On a customer's own
 *      domain the widget answers error 110200 and would refuse every sign-in, so there it is off;
 *      the per-address limits and the second step still guard the form.
 *
 * This login-specific policy lives in the Admin module — NOT baked into TurnstileVerifier, which the
 * storefront lead form also uses. Both login gate points (Login::login() + the turnstile-field partial)
 * call active() so render and enforcement never disagree.
 */
final class LoginTurnstile
{
    public const string GROUP = 'security';

    public const string KEY = 'turnstile_login_enabled';

    public static function active(): bool
    {
        return app(TurnstileVerifier::class)->isConfigured() && self::enabled() && TurnstileHosts::covers(self::host());
    }

    /**
     * The host a token must have been solved on: the host of this request (the sign-in page, or the
     * Livewire call it sends, which goes to the same host).
     */
    public static function host(): string
    {
        return rtrim(request()->getHost(), '.');
    }

    /**
     * The system-wide toggle. Absent (never saved) → ON; only an explicit `false` disables it.
     */
    public static function enabled(): bool
    {
        $security = app(PlatformSettings::class)->get(self::GROUP);

        return ! is_array($security) || ($security[self::KEY] ?? true) !== false;
    }
}
