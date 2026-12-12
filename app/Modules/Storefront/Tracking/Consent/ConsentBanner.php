<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Support\ThirdPartyCode;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * The consent banner of a public page (theme::partials.consent, board c-dong-y-cookie): the bar a
 * first-time visitor sees, the «Cài đặt cookie» dialog and the footer link that opens it again.
 *
 * Printed only where it has something to ask: the website switched on at least one tool that waits
 * for consent (TrackingProviders `consent`: analytics or marketing) and does not skip asking
 * (tracking setting `consent_mode` ≠ off), and only where such tools may run at all (ThirdPartyCode:
 * no session, no preview, a website host, a GET). Everywhere else the page is exactly as before.
 *
 * The edge keeps one copy of a page for every visitor, so the page carries the banner hidden and
 * resources/js/sf-consent.js decides in the browser: it shows the bar to a visitor without a choice for
 * this notice, writes the choice into the `bs_consent` cookie (ConsentCookie), sends it to
 * RecordConsent and tells the Google tag (GoogleTag) through a Consent Mode update.
 *
 * A group shows only when one of the website's tools needs it, with the names of those tools («Đang
 * dùng»). The words are the website's own newest notice or the platform's default
 * (ConsentNotices::shown()), and a choice answers that notice's version.
 *
 * Reads, once per request and only for a website whose «Tích hợp» screen was ever saved and that asks
 * for consent: the switched-on tools (one query), the notice (one query) and the privacy page
 * (PrivacyPolicyLink, up to three). Registered scoped: the decision is the request's.
 */
final class ConsentBanner
{
    /** The groups a visitor chooses on the banner, as TrackingProviders names a tool's group. */
    private const array GROUPS = ['analytics' => 'analytics', 'ads' => 'marketing'];

    /** @var array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string}|false|null */
    private array|false|null $page = null;

    public function __construct(
        private readonly StorefrontSettings $settings,
        private readonly ConsentNotices $notices,
        private readonly PrivacyPolicyLink $policy,
    ) {}

    /**
     * What the banner of a page in $locale shows, or null when the page has no banner.
     *
     * @return array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string}|null
     */
    public function forPage(string $locale): ?array
    {
        $this->page ??= $this->decide($locale);

        return $this->page === false ? null : $this->page;
    }

    /** @return array{locale: string, version: string, text: array<string, string>, groups: array<string, list<string>>, policy: string|null, path: string}|false */
    private function decide(string $locale): array|false
    {
        if (! ThirdPartyCode::mayRun(request())) {
            return false;
        }
        $stored = $this->settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY);
        if (! is_array($stored) || ($stored['consent_mode'] ?? null) === 'off') {
            return false;
        }

        $groups = $this->groups();
        if ($groups === []) {
            return false;
        }
        $shown = $this->notices->shown($locale);

        return [
            'locale' => $locale,
            'version' => $shown['version'],
            'text' => $shown['text'],
            'groups' => $groups,
            'policy' => $this->policy->url($locale),
            'path' => RecordConsent::PATH,
        ];
    }

    /**
     * The groups the website's switched-on tools need, each with their names in catalog order;
     * only groups with a tool.
     *
     * @return array<string, list<string>>
     */
    private function groups(): array
    {
        $byGroup = [];
        foreach (TrackingProviders::all() as $key => $tool) {
            if ($tool['consent'] !== null) {
                $byGroup[$key] = $tool['consent'];
            }
        }

        $on = [];
        $rows = SiteIntegration::query()
            ->select(['id', 'provider', 'public_id'])
            ->where('enabled', true)
            ->whereIn('provider', array_keys($byGroup))
            ->whereNotNull('public_id')
            ->get();
        foreach ($rows as $row) {
            // checked again here, as GoogleTag does: a hand-edited row never asks for anything
            if (TrackingProviders::accepts($row->provider, (string) $row->public_id)) {
                $on[$row->provider] = true;
            }
        }

        $groups = [];
        foreach (self::GROUPS as $group => $consent) {
            $names = [];
            foreach ($byGroup as $key => $toolGroup) {
                if ($toolGroup === $consent && isset($on[$key])) {
                    $names[] = TrackingProviders::all()[$key]['name'];
                }
            }
            if ($names !== []) {
                $groups[$group] = $names;
            }
        }

        return $groups;
    }
}
