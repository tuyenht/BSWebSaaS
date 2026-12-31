<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * Where the footer's «Điều khoản sử dụng» points: the page the website chose (site setting
 * SETTING_GROUP.SETTING_KEY, `{"ulid": …}`, written by the admin's SetTermsPage), in the visitor's
 * language when that translation is published, else in the site's default language. Unlike the privacy
 * page, no page is looked for by its slug. No choice → null and no query (the choice rides the
 * storefront's one settings read); a choice that is gone, unpublished, past its end time, in the trash,
 * a post or another website's → null too, and the footer shows no link.
 */
final readonly class TermsPageLink
{
    public const string SETTING_GROUP = 'storefront';

    public const string SETTING_KEY = 'terms_page';

    public function __construct(
        private CurrentSite $current,
        private SiteLocale $locales,
        private StorefrontSettings $settings,
        private PublishedPageUrl $pages,
    ) {}

    public function url(string $locale): ?string
    {
        $stored = $this->settings->get(self::SETTING_GROUP, self::SETTING_KEY);
        $ulid = is_array($stored) ? ($stored['ulid'] ?? null) : null;
        if (! $this->current->hasId() || ! is_string($ulid) || $ulid === '') {
            return null;
        }
        $locales = array_values(array_unique([$locale, $this->locales->default()]));

        return $this->pages->first(PrivacyPolicyLink::showable(Entry::query()->where('ulid', $ulid), $locales), $locales);
    }
}
