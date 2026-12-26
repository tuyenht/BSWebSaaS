<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome;

use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Support\AbuseReportPage;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Theming\StorefrontSettings;
use Carbon\CarbonImmutable;

/**
 * What a free-trial website's public pages say about the platform: the footer's «trial» line while the plan
 * grants `trial.footer_notice`, and the platform's ad block from the trial's ad day on. Neither is a setting
 * of the website. The plan's answers come from the storefront's one settings read, the platform's address
 * and ad from configuration, its name from PlatformBrand (a shared copy, read only by a page that prints it).
 */
final readonly class TrialNotices
{
    public function __construct(
        private StorefrontSettings $settings,
        private TrialRules $rules,
        private Entitlement $entitlement,
        private CurrentSite $current,
        private SiteResolver $sites,
        private AbuseReportPage $reportPage,
        private PlatformBrand $brand,
    ) {}

    /**
     * `line`: the footer line (the platform's name, its address when one is set, and the platform's page to
     * report this website when that page is there), or null. `ad`: the ad
     * block's words and link, or null. `adFrom`: the moment the ad block starts showing on a page that does
     * not have it yet, which no kept copy of the page may outlive; null when none is coming.
     *
     * @return array{line: array{name: string, url: ?string, report: ?string}|null, ad: array{name: string, url: string}|null, adFrom: ?CarbonImmutable}
     */
    public function forPage(): array
    {
        $none = ['line' => null, 'ad' => null, 'adFrom' => null];
        if (! $this->current->hasId()) {
            return $none;
        }

        $line = (bool) $this->entitlement->valueFrom($this->settings->plan(TrialRules::FOOTER_NOTICE), TrialRules::FOOTER_NOTICE);
        $url = self::adAddress();
        $from = $url === null ? null : $this->rules->adsFromOf($this->settings->plan(TrialRules::ADS), $this->settings->plan(StorefrontSettings::CREATED));
        // the platform's name is asked for only by a page that prints it
        $name = $line || $from !== null ? trim($this->brand->name()) : '';
        if ($name === '') {
            return $none;
        }

        $notices = $none;
        if ($line) {
            $notices['line'] = ['name' => $name, 'url' => SafeLink::web(config('admin.brand.company_url')), 'report' => $this->reportAddress()];
        }
        if ($url !== null && $from !== null) {
            $from->isFuture() ? $notices['adFrom'] = $from : $notices['ad'] = ['name' => $name, 'url' => $url];
        }

        return $notices;
    }

    /**
     * «Báo lạm dụng»: the page on the sign-up host that reports this website, in the page's language; null
     * while that page is not there (AbuseReportPage decides, for the page too; sign-up need not be open). The website is
     * named by its primary address, the one its pages are served and kept under, so a kept page never names
     * another website. That address came with this very request (ServeOnPrimaryDomain); only a page drawn off
     * the website's own address asks for it.
     */
    private function reportAddress(): ?string
    {
        $signup = $this->reportPage->host();
        if ($signup === null) {
            return null;
        }
        $found = request()->attributes->get(ResolvedHost::class);
        $host = $found instanceof ResolvedHost && $found->siteId === $this->current->id()
            ? $found->primaryHost
            : $this->sites->primaryHostFor($this->current->id());

        return $host === null ? null : 'https://'.$signup.'/bao-lam-dung?'.http_build_query(['website' => $host, 'lang' => app()->getLocale()]);
    }

    /** Whether the platform shows its ad on trial websites at all (when: TrialRules::ADS). */
    public static function showsAds(): bool
    {
        return self::adAddress() !== null;
    }

    /** Where the ad's button leads: the configured address, else the open sign-up host's page; null = no ad. */
    private static function adAddress(): ?string
    {
        if (! config('signup.trial_ad.enabled')) {
            return null;
        }
        $configured = config('signup.trial_ad.url');
        if ($configured !== null && $configured !== '') {
            return SafeLink::web($configured);
        }
        $host = SignupHost::host();

        return config('signup.enabled') && $host !== null ? 'https://'.$host.'/dang-ky' : null;
    }
}
