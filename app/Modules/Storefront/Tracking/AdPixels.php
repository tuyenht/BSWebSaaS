<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * The website's Meta Pixel and TikTok Pixel on its public pages. The page itself carries only their ids
 * and when to load them, in the consent dialog's script config (theme::partials.consent, key `x`); in the
 * browser resources/js/sf-consent.js loads resources/js/sf-ad-pixels.js, and that the platforms' scripts,
 * only once the visitor allows ads, and never for a browser that asks not to be tracked. Each sends one page
 * view and, where the website sends taps on its contact buttons to its tools (ContactEvents), a `Contact`
 * with the channel's name; nothing else: a lead is sent from the server (Leads\LeadConversions).
 *
 * Only on a page that:
 *  - has the consent bar (Consent\ConsentBanner decides that: no session, no preview, a website that asks
 *    for consent, a plan with `tracking.integrations`), so nothing loads where nothing asks;
 *  - is on the website's own domain (runsOn()). Both platforms write their cookies on the highest parent
 *    domain the browser accepts, with no setting to keep them to one host, so on a platform subdomain
 *    every website under the same base domain would share them, and on a domain that is, or shares, the
 *    parent of one of the platform's own hosts, that host would receive them;
 *  - is a content page: theme::partials.tracking, which the 404 page does not include, says so (place());
 *  - is not printed for a search (`q` in its address: the search page, a list searched by its box). Both
 *    scripts send the page's full address, and what a visitor typed is not theirs to have. They also send
 *    the referrer, so the page opened from the results still carries the words once: accepted.
 *
 * A website that pasted the platform's own tag in its extra embed code keeps that one (sf-ad-pixels.js):
 * the pixel saved here then stands aside and sends no view, also when the pasted tag names another id.
 *
 * Every page of such a domain with the consent dialog, also one that takes no pixel, carries a flag without
 * ids (key `t`, ConsentBanner's `clears`): a visitor who turns ads off there gets the platforms' cookies
 * deleted all the same.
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

    /** visitorStatus() of a website whose main address is no domain of its own (runsOn()): its pages never carry a pixel. */
    public const string NEEDS_OWN_DOMAIN = 'needs_own_domain';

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
     * Whether a page of $host, resolved to $resolved, may run a pixel: the website's own domain, whose
     * registrable name (where both platforms write their cookies) is no name of the platform's and holds
     * none of its hosts.
     */
    public static function runsOn(?ResolvedHost $resolved, string $host): bool
    {
        if ($resolved === null || $resolved->isPlatformSubdomain) {
            return false;
        }
        $shared = DomainName::registrable(strtolower(rtrim($host, '.')));

        return ! DomainName::isReserved($shared) && ! DomainName::holdsPlatformHost($shared);
    }

    /**
     * runsOn() for the main address of the website in context, where its visitors land; false when it has none
     * verified. $here, what the request's own host resolved to (read from the request when not given),
     * already names that address when it is this website's: no query then.
     */
    public static function runsOnMainAddress(?ResolvedHost $here = null): bool
    {
        $sites = app(SiteResolver::class);
        $siteId = app(CurrentSite::class)->id();
        $request = request()->attributes->get(ResolvedHost::class);
        $here ??= $request instanceof ResolvedHost ? $request : null;
        $host = $here?->siteId === $siteId ? $here->primaryHost : $sites->primaryHostFor($siteId);

        return $host !== null && self::runsOn($sites->resolve($host), $host);
    }

    /**
     * Why a saved pixel does not run for the visitors of the website in context: `domain` (runsOnMainAddress()
     * says no, asked through $ownDomain), `consent` (the website does not ask them, so nothing loads), or null.
     *
     * @param  callable(): bool  $ownDomain
     */
    public static function waitsFor(mixed $consentMode, callable $ownDomain): ?string
    {
        return match (true) {
            ! $ownDomain() => 'domain',
            $consentMode === 'off' => 'consent',
            default => null,
        };
    }

    /**
     * What the page writes into the script's config: $config, remembered as printed; nothing on a page that
     * takes no tracking tags or is printed for a search.
     *
     * @param  array<string, array{string, bool}>  $config
     * @return array<string, array{string, bool}>
     */
    public function take(array $config): array
    {
        if (! $this->placed || request()->query->has('q')) {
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
     * saved), or NEEDS_OWN_DOMAIN. Null for a tool this class does not handle; $runs (runsOnMainAddress())
     * is asked only for one it does.
     *
     * @param  callable(): bool  $runs
     */
    public static function visitorStatus(string $tool, StorefrontSettings $settings, callable $runs): ?string
    {
        return match (true) {
            ! in_array($tool, self::TOOLS, true) => null,
            ! $runs() => self::NEEDS_OWN_DOMAIN,
            ! is_array($settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY)) => 'absent',
            default => 'held',
        };
    }
}
