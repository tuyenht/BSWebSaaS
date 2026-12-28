<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Support\SignupHost;
use Illuminate\Support\Facades\Route;

/**
 * The public price page of the platform: whether it is open, the one place its addresses are built, where
 * its buttons lead, and the platform's own name on it. Everything comes from configuration and PlatformBrand,
 * never from the request, so no Host header reaches a link, the canonical address or a stored page.
 */
final class PricePage
{
    /** The languages the page is offered in → its route; the first is the one x-default names. */
    public const array ROUTES = ['vi' => 'platform.price-page', 'en' => 'platform.price-page.en'];

    /** The one switch (config billing.price_page.enabled); off, the addresses answer «not found». */
    public static function enabled(): bool
    {
        return config('billing.price_page.enabled') === true;
    }

    /** The page's own address in $locale, on the platform's host. */
    public static function url(string $locale): string
    {
        return self::onPlatform(self::ROUTES[$locale] ?? self::ROUTES['vi']);
    }

    /** @return array<string, string> language → address */
    public static function urls(): array
    {
        return array_map(self::onPlatform(...), self::ROUTES);
    }

    /** An address of the platform's host by its route name. */
    public static function onPlatform(string $route): string
    {
        return 'https://'.Cast::string(config('tenancy.platform_host')).route($route, [], false);
    }

    /**
     * The sign-up page, for a plan and a period when one is chosen; null while sign-up is closed.
     *
     * @param  'month'|'year'|null  $period
     */
    public static function signupUrl(?string $plan = null, ?string $period = null): ?string
    {
        $host = SignupHost::host();
        if ($host === null || config('signup.enabled') !== true || ! Route::has('signup.start')) {
            return null;
        }
        $query = http_build_query(array_filter(['goi' => $plan, 'ky' => $period], is_string(...)));

        return 'https://'.$host.route('signup.start', [], false).($query === '' ? '' : '?'.$query);
    }

    /** The platform's support desk: the first channel set (call, Zalo, email), null when none is. */
    public static function supportUrl(?string $about = null): ?string
    {
        $href = SupportChannels::links()[0]['href'] ?? null;

        return $href !== null && $about !== null && str_starts_with($href, 'mailto:')
            ? $href.'?subject='.rawurlencode($about)
            : $href;
    }

    /**
     * The platform as the page names it, read here only: the same settings the sign-up pages use.
     *
     * @return array{name: string, company: string, logo: string|null, color: mixed, privacy: string|null, terms: string|null}
     */
    public static function brand(): array
    {
        $name = app(PlatformBrand::class)->name();

        return [
            'name' => $name,
            'company' => Cast::string(config('admin.brand.company')) ?: $name,
            'logo' => PlatformLogo::url() ?? SafeLink::href(config('admin.brand.logo.light')),
            'color' => app(PlatformBrand::class)->color(),
            'privacy' => SafeLink::web(config('oauth.legal.privacy_url')),
            'terms' => SafeLink::web(config('oauth.legal.terms_url')),
        ];
    }
}
