<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Catalog\Support\ContactPageSetting;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Navigation\AreaGroups;
use App\Modules\Forms\Models\Form;
use App\Modules\Shared\Contracts\PageLinks;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Storefront\Support\DrawerProducts;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\RowsFromToday;
use App\Modules\Theme\Chrome\Rows\SiteFacts;
use App\Modules\Theme\Chrome\StorefrontChrome;

/**
 * What the rows of the current website's header and footer are made from: the facts a template is fitted to
 * (SiteFacts), and the header and footer of today written as rows (RowsFromToday), for a website that has
 * saved none. Reads what the pages read, as it is now, and writes nothing: no menu settles its codes here
 * (SetSiteChrome::saveRows() has that done).
 *
 * @phpstan-import-type Change from RowsFromToday
 */
final readonly class ChromeSiteFacts
{
    public function __construct(
        private CurrentSite $site,
        private SiteLocale $locales,
        private SiteIdentity $identity,
        private SiteDirectory $addresses,
        private AreaGroups $groups,
        private DrawerProducts $products,
        private PageLinks $pages,
    ) {}

    public function facts(): SiteFacts
    {
        return $this->factsOf($this->settings());
    }

    /**
     * The rows the website's header and footer of today come to.
     *
     * @return array{header: array<string, mixed>, footer: array<string, mixed>, copyright: array<array-key, mixed>, credit: array<array-key, mixed>, changes: list<Change>}
     */
    public function today(): array
    {
        $settings = $this->settings();
        $facts = $this->factsOf($settings);
        $company = $quote = [];
        foreach ($facts->languages as $locale) {
            $company[$locale] = $this->identity->for($locale) ?? [];
            $quote[$locale] = Cast::string(__('storefront.header_quote', [], $locale));
        }
        $areas = array_values(array_filter(
            ['primary', 'handheld'],
            fn (string $area): bool => ($this->groups->of($area, [$facts->default], $facts->default)[$facts->default] ?? []) !== [],
        ));

        return RowsFromToday::of(
            $settings['header'], $settings['footer'], $settings['notice'], $facts, $areas, SetSiteChrome::thisYear(), $company,
            $this->pagesOf($settings['header'], $facts->default), $this->address(), $quote,
        );
    }

    /** @param  array{header: mixed, footer: mixed, notice: mixed, contact_page: mixed}  $settings */
    private function factsOf(array $settings): SiteFacts
    {
        $default = $this->locales->default();
        $company = $this->identity->for($default) ?? [];
        $region = StorefrontChrome::footer($settings['footer'], $default, $default)['region'] ?? 'footer';
        $contact = ContactPageSetting::ulid($settings['contact_page']);

        return new SiteFacts(
            languages: array_values(array_unique([$default, ...$this->locales->public()])),
            default: $default,
            categories: $this->products->groups($default, $default, '/') !== null,
            tradeSeal: SafeLink::href($company['moit_url'] ?? null) !== null,
            apps: Cast::arr($company['apps'] ?? null) !== [],
            headquarters: trim(Cast::string($company['address'] ?? null)) !== '',
            branches: array_map(strval(...), array_column(StorefrontChrome::branches($settings['footer'], $default, $default), 'key')),
            menus: $this->groups->of($region, [$default], $default)[$default] ?? [],
            forms: array_values(array_map(Cast::string(...), Form::query()->where('status', 'active')->orderBy('id')->pluck('ulid')->all())),
            contactPage: $contact !== null && isset($this->pages->paths([$contact], $default)[$contact]) ? $contact : null,
            search: StorefrontChrome::searchOn($settings['header']),
        );
    }

    /**
     * The page each link of the top bar opens, by the link's address as it is stored. Only a link that is the
     * address of a page in the default language, to the letter, is one.
     *
     * @return array<string, string>
     */
    private function pagesOf(mixed $header, string $default): array
    {
        $urls = [];
        foreach (Cast::arr(Cast::arr(Cast::arr($header)['top_bar'] ?? null)['items'] ?? null) as $item) {
            $url = trim(Cast::string(Cast::arr($item)['url'] ?? null));
            if (str_starts_with($url, '/')) {
                $urls[] = $url;
            }
        }
        if ($urls === []) {
            return [];
        }
        $ulids = SiteRoute::query()->join('entries', 'entries.id', '=', 'routes.entry_id')
            ->where('routes.locale', $default)->whereIn('routes.path', $urls)->pluck('entries.ulid')->all();

        // what a link to that page prints today decides: a page nobody can open is none
        return array_intersect_key(array_flip($this->pages->paths(array_values(array_map(Cast::string(...), $ulids)), $default)), array_flip($urls));
    }

    /** The website's own address; while it is not open yet, the first name it has. */
    private function address(): string
    {
        $id = $this->site->id();
        $host = $this->addresses->addressInService($id)['host'] ?? $this->addresses->hostsOfMany([$id])[$id][0] ?? '';

        return $host === '' ? '' : 'https://'.$host;
    }

    /** @return array{header: mixed, footer: mixed, notice: mixed, contact_page: mixed} */
    private function settings(): array
    {
        $found = [];
        foreach (SiteSetting::query()->where(static fn ($query) => $query
            ->where(static fn ($q) => $q->where('group_name', 'storefront')->whereIn('key', ['header', 'footer', 'notice']))
            ->orWhere(static fn ($q) => $q->where('group_name', ContactPageSetting::GROUP)->where('key', ContactPageSetting::KEY)))
            ->get(['group_name', 'key', 'value']) as $row) {
            $found[$row->key] = $row->value;
        }

        return [
            'header' => $found['header'] ?? null, 'footer' => $found['footer'] ?? null, 'notice' => $found['notice'] ?? null,
            'contact_page' => $found[ContactPageSetting::KEY] ?? null,
        ];
    }
}
