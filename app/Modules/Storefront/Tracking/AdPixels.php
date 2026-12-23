<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * The website's Meta Pixel and TikTok Pixel on its public pages. The page itself carries only their ids
 * and when to load them, in the consent dialog's script config (theme::partials.consent, key `x`); in the
 * browser resources/js/sf-consent.js loads resources/js/sf-ad-pixels.js, and that the platforms' scripts,
 * only once the visitor allows ads, and never for a browser that asks not to be tracked. Each sends one page
 * view and nothing else: a lead is sent from the server (Leads\LeadConversions).
 *
 * Only on a page that:
 *  - has the consent bar (Consent\ConsentBanner decides that: no session, no preview, a website that asks
 *    for consent, a plan with `tracking.integrations`), so nothing loads where nothing asks;
 *  - is on the website's own domain. Both platforms write their cookies on the highest parent domain
 *    the browser accepts, with no setting to keep them to one host, so on a platform subdomain every
 *    website under the same base domain would share them;
 *  - is a content page: theme::partials.tracking, which the 404 page does not include, says so (place()).
 *
 * The ids are read with the other switched-on tools (ConsentNotices::switchedOn()): no query of their own.
 *
 * Registered scoped (StorefrontServiceProvider): take() remembers that this response printed them, which
 * adds their hosts to its Content-Security-Policy (Support\PageCsp) and keeps a browser from showing its
 * copy without asking first (EdgeCacheHeaders), as for a Google tag.
 */
final class AdPixels
{
    /** The tools this class prints, in the order of the page's config. */
    public const array TOOLS = ['meta', 'tiktok'];

    /** visitorStatus() of a website whose main address is a platform subdomain: its pages never carry a pixel. */
    public const string ON_PLATFORM_SUBDOMAIN = 'platform_subdomain';

    private bool $placed = false;

    /** @var list<string> the tools this response printed */
    private array $printed = [];

    /** Says this response is a page that takes tracking tags (theme::partials.tracking). */
    public function place(): void
    {
        $this->placed = true;
    }

    /**
     * The pixels among the website's switched-on tools, each with its id and whether it loads with the page
     * (true) or once the page has loaded and the browser is idle, for a visitor who allowed ads before.
     *
     * @param  array<string, array{id: string, now: bool}>  $switchedOn  ConsentNotices::switchedOn(): accepted ids only
     * @return array<string, array{string, bool}>
     */
    public static function config(array $switchedOn): array
    {
        $config = [];
        foreach (self::TOOLS as $tool) {
            if (isset($switchedOn[$tool])) {
                $config[$tool] = [$switchedOn[$tool]['id'], $switchedOn[$tool]['now']];
            }
        }

        return $config;
    }

    /**
     * What the page writes into the script's config: $config, remembered as printed; nothing on a page that
     * takes no tracking tags.
     *
     * @param  array<string, array{string, bool}>  $config
     * @return array<string, array{string, bool}>
     */
    public function take(array $config): array
    {
        if (! $this->placed) {
            return [];
        }
        $this->printed = array_keys($config);

        return $config;
    }

    /** Whether this response carries a pixel's id. */
    public function printed(): bool
    {
        return $this->printed !== [];
    }

    /**
     * The sources the printed pixels need in the page's policy, per directive; empty when none was printed.
     * They are printed only where the website asks for consent, so the enforced policy may name them all.
     *
     * @return array<string, list<string>>
     */
    public function sources(): array
    {
        return TrackingProviders::mergeSources(...array_map(TrackingProviders::cspSources(...), $this->printed));
    }

    /**
     * What a visitor of the website in context gets for $tool, saved switched on with an accepted id: `held`
     * (loaded once they allow ads, as GoogleTag says of Google Ads), `absent` (the tracking setting was never
     * saved), or ON_PLATFORM_SUBDOMAIN. Null for a tool this class does not handle; $onPlatformSubdomain (of
     * the website's main address) is asked only for one it does.
     *
     * @param  callable(): bool  $onPlatformSubdomain
     */
    public static function visitorStatus(string $tool, StorefrontSettings $settings, callable $onPlatformSubdomain): ?string
    {
        return match (true) {
            ! in_array($tool, self::TOOLS, true) => null,
            $onPlatformSubdomain() => self::ON_PLATFORM_SUBDOMAIN,
            ! is_array($settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY)) => 'absent',
            default => 'held',
        };
    }
}
