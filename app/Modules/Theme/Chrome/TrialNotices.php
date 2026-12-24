<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Theming\StorefrontSettings;
use Carbon\CarbonImmutable;

/**
 * What a free-trial website's public pages say about the platform: the footer's «trial» line while the plan
 * grants `trial.footer_notice`, and the platform's ad block from the trial's ad day on. Neither is a setting
 * of the website. The plan's answers come from the storefront's one settings read, the platform's name,
 * address and ad from configuration; no query of its own.
 */
final readonly class TrialNotices
{
    public function __construct(
        private StorefrontSettings $settings,
        private TrialRules $rules,
        private Entitlement $entitlement,
        private CurrentSite $current,
    ) {}

    /**
     * `line`: the footer line (the platform's name, and its address when one is set), or null. `ad`: the ad
     * block's words and link, or null. `adFrom`: the moment the ad block starts showing on a page that does
     * not have it yet, which no kept copy of the page may outlive; null when none is coming.
     *
     * @return array{line: array{name: string, url: ?string}|null, ad: array{name: string, url: string}|null, adFrom: ?CarbonImmutable}
     */
    public function forPage(): array
    {
        $none = ['line' => null, 'ad' => null, 'adFrom' => null];
        $name = trim(Cast::string(config('admin.brand.name')));
        if (! $this->current->hasId() || $name === '') {
            return $none;
        }

        $line = (bool) $this->entitlement->valueFrom($this->settings->plan(TrialRules::FOOTER_NOTICE), TrialRules::FOOTER_NOTICE)
            ? ['name' => $name, 'url' => self::webAddress(config('admin.brand.url'))]
            : null;

        $url = self::adAddress();
        $from = $url === null ? null : $this->rules->adsFromOf($this->settings->plan(TrialRules::ADS), $this->settings->plan(StorefrontSettings::CREATED));
        if ($url === null || $from === null) {
            return ['line' => $line] + $none;
        }

        return $from->isFuture()
            ? ['line' => $line, 'ad' => null, 'adFrom' => $from]
            : ['line' => $line, 'ad' => ['name' => $name, 'url' => $url], 'adFrom' => null];
    }

    /** Where the ad's button leads: the configured address, else the open sign-up host's page; null = no ad. */
    private static function adAddress(): ?string
    {
        if (! config('signup.trial_ad.enabled')) {
            return null;
        }
        $configured = config('signup.trial_ad.url');
        if ($configured !== null && $configured !== '') {
            return self::webAddress($configured);
        }
        $host = SignupHost::host();

        return config('signup.enabled') && $host !== null ? 'https://'.$host.'/dang-ky' : null;
    }

    /** $url when it is a full http(s) address, else null. */
    private static function webAddress(mixed $url): ?string
    {
        $href = SafeLink::href($url);

        return $href !== null && preg_match('~\Ahttps?://~i', $href) === 1 ? $href : null;
    }
}
