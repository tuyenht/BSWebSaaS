<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Support\ThirdPartyCode;
use App\Modules\Storefront\Tracking\AdPixels;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Http\Request;

/**
 * The consent banner of a public page (theme::partials.consent, board c-dong-y-cookie): the bar a
 * first-time visitor sees, the «Cài đặt cookie» dialog and the footer link that opens it again.
 *
 * Printed only where it has something to ask: the website switched on at least one tool that waits
 * for consent (TrackingProviders `consent`: analytics or marketing) and does not skip asking
 * (tracking setting `consent_mode` ≠ off), on a page of a website host (no preview, a GET). The bar
 * only where such tools may run at all (ThirdPartyCode: no session either). A visitor who brings a
 * session cookie — a member, someone who has just sent a form — gets no bar and no tags, but still
 * the dialog and the footer link, so they can take back a choice made before; their page is
 * `private, no-store` (StorefrontSession), so the edge never keeps that copy. Everywhere else the
 * page is exactly as before.
 *
 * The edge keeps one copy of a page for every visitor, so the page carries the banner hidden and
 * resources/js/sf-consent.js decides in the browser: it shows the bar to a visitor without a choice for
 * this notice, records the choice through RecordConsent, writes it into the `__Host-bs_consent` cookie
 * (ConsentCookie; over plain HTTP on a customer's own domain, `bs_consent`, never on a platform
 * subdomain: `platform`), tells the Google tag (GoogleTag) through a Consent Mode update and, once the
 * visitor allows ads, loads Meta Pixel and TikTok Pixel. Their ids (`pixels`, AdPixels) are named only on
 * a page with the bar and only on the website's own domain (AdPixels::runsOn()), as both write their
 * cookies on the parent domain. `clears` marks every page of such a website there, the bar or not: turning
 * ads off deletes those cookies on it too.
 *
 * A group shows only when one of the website's tools needs it, with the names of those tools («Đang
 * dùng»). The words and the tools make the notice (ConsentNotices::shown()), and a choice answers
 * that notice's version.
 *
 * Reads, once per request and only for a website whose «Tích hợp» screen was ever saved and that asks
 * for consent: the switched-on tools with the pixels' ids (one query), the notice (one query) and the privacy page
 * (PrivacyPolicyLink, up to three, and one more when the page the website chose can no longer be opened); on a `www.` host, whether the name without it is the website's too
 * (SiteResolver, from the shared cache, which keeps a found name 5 minutes and a missing one 60
 * seconds; up to three queries on a cold cache). Registered scoped: the decision is the request's.
 *
 * «Xem trước trên website» of the cookie notice (ConsentNoticePreviewController) is the one exception
 * to "no preview": on that preview only (marked by previewNotice(), on the request itself) the page
 * draws the bar in the words the member is still editing (ConsentNoticeDraft; the published words when
 * there is no draft), whatever the website asks, with the tools in use, and marks it inert (`i` in the
 * script's config): the script then sends nothing and writes no cookie, and its version
 * (PREVIEW_VERSION, a label of the platform's that no notice ever holds) would answer no notice anyway.
 */
final class ConsentBanner
{
    /** The version the preview's bar shows: in the platform's own labels, and never one of its notices. */
    public const string PREVIEW_VERSION = ConsentNotices::DEFAULT_PREFIX.'preview';

    private const string PREVIEW = 'storefront.consent-preview';

    /** @var array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string, bar: bool, cleanup: list<string>, platform: bool, inert: bool, clears: bool, pixels: array<string, array{string, bool}>}|false|null */
    private array|false|null $page = null;

    public function __construct(
        private readonly StorefrontSettings $settings,
        private readonly ConsentNotices $notices,
        private readonly PrivacyPolicyLink $policy,
        private readonly SiteResolver $sites,
        private readonly ConsentNoticeDraft $drafts,
    ) {}

    /**
     * Marks the request as the cookie notice's preview: drawn in preview mode (PreviewMode), the page
     * shows the inert bar in the member's draft. Kept on the request, so it never outlives it under Octane.
     */
    public static function previewNotice(Request $request): void
    {
        $request->attributes->set(self::PREVIEW, true);
    }

    /**
     * What the banner of a page in $locale shows, or null when the page has no banner.
     *
     * @return array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string, bar: bool, cleanup: list<string>, platform: bool, inert: bool, clears: bool, pixels: array<string, array{string, bool}>}|null
     */
    public function forPage(string $locale): ?array
    {
        $this->page ??= $this->decide($locale);

        return $this->page === false ? null : $this->page;
    }

    /** @return array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string, bar: bool, cleanup: list<string>, platform: bool, inert: bool, clears: bool, pixels: array<string, array{string, bool}>}|false */
    private function decide(string $locale): array|false
    {
        $request = request();
        if (PreviewMode::on() && $request->attributes->getBoolean(self::PREVIEW)) {
            return $this->preview($locale);
        }
        $bar = ThirdPartyCode::mayRun($request);
        if (! $bar && ! self::websitePage($request)) {
            return false;
        }
        $stored = $this->settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY);
        if (! is_array($stored) || ($stored['consent_mode'] ?? null) === 'off') {
            return false;
        }

        $on = $this->notices->switchedOn();
        $groups = $this->notices->tools($on);
        if ($groups === []) {
            return false;
        }
        $shown = $this->notices->shown($locale, $groups);
        $resolved = $request->attributes->get(ResolvedHost::class);
        $pixels = AdPixels::runsOn($resolved instanceof ResolvedHost ? $resolved : null, $request->getHost()) ? AdPixels::config($on) : [];

        return [
            'locale' => $locale,
            'version' => $shown['version'],
            'text' => $shown['text'],
            'groups' => $groups,
            'policy' => $this->policy->url($locale),
            'path' => RecordConsent::PATH,
            'bar' => $bar,
            'cleanup' => $this->cleanup($request),
            'platform' => self::platformSubdomain($request),
            'inert' => false,
            'clears' => $pixels !== [],
            'pixels' => $bar ? $pixels : [],
        ];
    }

    /**
     * The bar of the cookie notice's preview in $locale: the member's draft over the platform's default
     * words, or the words a page shows now when there is no draft; never a choice to keep.
     *
     * @return array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string, bar: bool, cleanup: list<string>, platform: bool, inert: bool, clears: bool, pixels: array<string, array{string, bool}>}
     */
    private function preview(string $locale): array
    {
        $groups = $this->notices->tools();
        $draft = $this->drafts->get($locale);
        if ($draft === null) {
            $text = $this->notices->shown($locale, $groups)['text'];
        } else {
            $text = ConsentNotices::defaultText($locale);
            foreach ($draft as $part => $value) {
                $value = mb_trim($value);   // as publishing writes them: the spaces of any keyboard are no words
                if ($value !== '') {
                    $text[$part] = $value;
                }
            }
        }

        return [
            'locale' => $locale,
            'version' => self::PREVIEW_VERSION,
            'text' => $text,
            'groups' => $groups,
            'policy' => $this->policy->url($locale),
            'path' => RecordConsent::PATH,
            'bar' => true,
            'cleanup' => [],
            'platform' => false,
            'inert' => true,
            'clears' => false,
            'pixels' => [],
        ];
    }

    /**
     * The parent domain of this page's host where the website's Google cookies may still be from
     * before the tag kept them to the host (GoogleTag::INIT's cookie_domain; Google's `auto` wrote them
     * on the domain above), so a refusal deletes them there too. Only a name that is provably the
     * website's own: the host is exactly `www.` + that name, and that name is a verified domain of the
     * same website (SiteResolver, the rule every request resolves by). Anything else may be shared with
     * other websites (a platform subdomain's base domain; `hanoi.edu.vn` above `thpt-a.hanoi.edu.vn`;
     * an agency's domain above its customers' subdomains) and is never named. Nothing either for a name
     * with no dot (`www.localhost`), or for a name that is, sits under or holds one of the platform's own
     * hosts (base domains, console, media…). An IP address cannot be the name: `www.` + an IPv4 address
     * ends in a number without being an address, a host the request refuses before any page is built.
     *
     * @return list<string>
     */
    private function cleanup(Request $request): array
    {
        $resolved = $request->attributes->get(ResolvedHost::class);
        $host = strtolower(rtrim($request->getHost(), '.'));
        if (! $resolved instanceof ResolvedHost || $resolved->isPlatformSubdomain || ! str_starts_with($host, 'www.')) {
            return [];
        }
        $apex = DomainName::pairKey($host);
        if (! str_contains($apex, '.') || DomainName::isReserved($host) || DomainName::isReserved($apex) || DomainName::holdsPlatformHost($apex)) {
            return [];
        }
        // the primary domain is known without a lookup; any other name is asked of the shared cache
        $same = $resolved->primaryHost === $apex || $this->sites->resolve($apex)?->siteId === $resolved->siteId;

        return $same ? [$apex] : [];
    }

    /**
     * Whether this page's host is a platform subdomain, under a base domain shared with every other
     * website on it: there the script keeps and reads the choice only in the `__Host-` cookie, even on
     * a page over plain HTTP (a sibling website could write the plain name for this one).
     */
    private static function platformSubdomain(Request $request): bool
    {
        $resolved = $request->attributes->get(ResolvedHost::class);

        return $resolved instanceof ResolvedHost && $resolved->isPlatformSubdomain;
    }

    /** A website's own page as anyone may open it: a website host, no preview, a GET or HEAD. */
    private static function websitePage(Request $request): bool
    {
        return ! PreviewMode::on()
            && $request->attributes->get(ResolvedHost::class) instanceof ResolvedHost
            && $request->isMethodCacheable();
    }
}
