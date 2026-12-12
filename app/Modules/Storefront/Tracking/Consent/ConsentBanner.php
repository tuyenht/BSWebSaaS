<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Support\ThirdPartyCode;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Tenancy\Context\ResolvedHost;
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
 * this notice, records the choice through RecordConsent, writes it into the `bs_consent` cookie
 * (ConsentCookie) and tells the Google tag (GoogleTag) through a Consent Mode update.
 *
 * A group shows only when one of the website's tools needs it, with the names of those tools («Đang
 * dùng»). The words and the tools make the notice (ConsentNotices::shown()), and a choice answers
 * that notice's version.
 *
 * Reads, once per request and only for a website whose «Tích hợp» screen was ever saved and that asks
 * for consent: the switched-on tools (one query), the notice (one query) and the privacy page
 * (PrivacyPolicyLink, up to three). Registered scoped: the decision is the request's.
 */
final class ConsentBanner
{
    /** @var array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string, bar: bool, cleanup: list<string>}|false|null */
    private array|false|null $page = null;

    public function __construct(
        private readonly StorefrontSettings $settings,
        private readonly ConsentNotices $notices,
        private readonly PrivacyPolicyLink $policy,
    ) {}

    /**
     * What the banner of a page in $locale shows, or null when the page has no banner.
     *
     * @return array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string, bar: bool, cleanup: list<string>}|null
     */
    public function forPage(string $locale): ?array
    {
        $this->page ??= $this->decide($locale);

        return $this->page === false ? null : $this->page;
    }

    /** @return array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string, bar: bool, cleanup: list<string>}|false */
    private function decide(string $locale): array|false
    {
        $request = request();
        $bar = ThirdPartyCode::mayRun($request);
        if (! $bar && ! self::websitePage($request)) {
            return false;
        }
        $stored = $this->settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY);
        if (! is_array($stored) || ($stored['consent_mode'] ?? null) === 'off') {
            return false;
        }

        $groups = $this->notices->tools();
        if ($groups === []) {
            return false;
        }
        $shown = $this->notices->shown($locale, $groups);

        return [
            'locale' => $locale,
            'version' => $shown['version'],
            'text' => $shown['text'],
            'groups' => $groups,
            'policy' => $this->policy->url($locale),
            'path' => RecordConsent::PATH,
            'bar' => $bar,
            'cleanup' => self::cleanup($request),
        ];
    }

    /**
     * The parent domain of this page's host where the website's Google cookies may still be from
     * before the tag kept them to the host (GoogleTag::INIT's cookie_domain; Google's `auto` wrote them
     * on the registrable domain), so a refusal deletes them there too: the website's own domain only.
     * Nothing for a platform subdomain, whose parent is shared by every website under it, nor for a
     * domain that is, holds or sits under a platform base domain. Empty when the host is the
     * registrable domain itself (the host is cleaned anyway).
     *
     * @return list<string>
     */
    private static function cleanup(Request $request): array
    {
        $resolved = $request->attributes->get(ResolvedHost::class);
        if (! $resolved instanceof ResolvedHost || $resolved->isPlatformSubdomain) {
            return [];
        }
        $host = strtolower(rtrim($request->getHost(), '.'));
        $apex = DomainName::registrable($host);
        if ($apex === $host || ! str_ends_with($host, '.'.$apex) || DomainName::isReserved($apex)) {
            return [];
        }
        $bases = [...Cast::strings(config('tenancy.base_domains')), ...Cast::strings([config('tenancy.primary_base')])];
        foreach ($bases as $base) {
            $base = strtolower(trim($base, ' .'));
            if ($base !== '' && ($base === $host || str_ends_with($host, '.'.$base) || str_ends_with($base, '.'.$apex))) {
                return [];
            }
        }

        return [$apex];
    }

    /** A website's own page as anyone may open it: a website host, no preview, a GET or HEAD. */
    private static function websitePage(Request $request): bool
    {
        return ! PreviewMode::on()
            && $request->attributes->get(ResolvedHost::class) instanceof ResolvedHost
            && $request->isMethodCacheable();
    }
}
