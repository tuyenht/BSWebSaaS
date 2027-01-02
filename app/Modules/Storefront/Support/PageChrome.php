<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Catalog\Support\ContactPageSetting;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Navigation\MenuResolver;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\EdgeCache\PageEndTime;
use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Storefront\Support\Rows\RowsData;
use App\Modules\Storefront\Support\Rows\RowsHeader;
use App\Modules\Storefront\Support\Rows\RowsNeeds;
use App\Modules\Storefront\Support\Rows\RowsView;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Theme\Chrome\FloatingContact;
use App\Modules\Theme\Chrome\Rows\ChromeDraft;
use App\Modules\Theme\Chrome\Rows\ChromeNotice;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\FrameRows;
use App\Modules\Theme\Chrome\SitePlaces;
use App\Modules\Theme\Chrome\SiteVerification;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Chrome\TrialNotices;
use App\Modules\Theme\Chrome\WebAnalytics;
use App\Modules\Theme\Rendering\PageFrame;
use App\Modules\Theme\Theming\StorefrontSettings;
use App\Modules\Theme\Theming\ThemeResolver;
use Carbon\CarbonImmutable;

/**
 * The page chrome of a storefront page — its header, footer, menus and business identity — read
 * inside the site's own context like every page. One place for the public pages and for the admin's
 * preview of a page, so the preview wears exactly the site's own header and footer.
 */
final readonly class PageChrome
{
    public function __construct(
        private MenuResolver $nav,
        private PathBuilder $paths,
        private SiteIdentity $identity,
        private BrandImages $brandImages,
        private StorefrontSettings $settings,
        private SiteLocale $siteLocale,
        private ContactIconImages $contactIcons,
        private TrialNotices $trialNotices,
    ) {}

    /**
     * The page chrome for the active locale: the optional rich header/footer (site settings,
     * normalized; null = the classic one, read through the same one-query settings reader the design
     * tokens use), the notice bar's text (null = no bar), the floating contact buttons, the analytics
     * token, the business identity, the menus, the <html lang> and the hreflang alternates the caller
     * worked out (none for a page that was not found).
     *
     * @param  string  $requestPath  the prefixed path of the page, for the menus' active state
     * @param  list<array{hreflang: string, href: string}>  $hreflang
     * @param  array{head: string, foot: string, ...}  $frame  the page's own frame (EntryPage::frameOf): a small header or footer stands in for the website's, and nothing only the website's would print is read
     * @param  ChromeDraft|null  $draft  a header and footer not saved yet, drawn in place of the stored ones with each part's address in `data-ch` (the admin's preview of them); null = the website as it is
     * @return array<string, mixed>
     */
    public function for(string $locale, string $default, string $requestPath, array $hreflang, array $frame = PageFrame::SITE, ?ChromeDraft $draft = null): array
    {
        $miniHead = $frame['head'] === 'mini';
        $miniFoot = $frame['foot'] === 'mini';
        /** @var list<string> $mapHosts */
        $mapHosts = config('cms.map_hosts', []);
        $headerRaw = $this->settings->get('storefront', 'header');
        $footerRaw = $this->settings->get('storefront', 'footer');
        $noticeRaw = $this->settings->get('storefront', 'notice');
        if ($draft !== null) {
            [$headerRaw, $footerRaw, $noticeRaw] = [$draft->headerValue($headerRaw), $draft->footerValue($footerRaw), $draft->noticeValue($noticeRaw)];
        }
        $header = StorefrontChrome::header($headerRaw, $locale, $default);
        $footer = StorefrontChrome::footer($footerRaw, $locale, $default, $mapHosts);
        // A footer saved as rows (null = not, and the footer is the one above): what its items point at is looked up once.
        $footerRows = $footer === null ? null : ChromeRows::footer($footerRaw, $locale, $default);
        // The header in the same way, with the notice above it: a page kept in a cache ends with the notice's last day.
        $headerRows = ChromeRows::header($headerRaw, $locale, $default);
        $ownHeader = $headerRows;
        if ($miniFoot) {
            $footerRows = FrameRows::footer($footerRows, $locale, $default);
        }
        if ($headerRows !== null && $frame['head'] === 'over') {
            $headerRows = FrameRows::over($headerRows);
        }
        if ($miniHead) {
            $headerRows = null; // made below, once the company's number is known
        }
        $zone = SiteTime::zoneFrom($this->settings->get('general', 'timezone'));
        $notice = $headerRows === null ? null : ChromeNotice::of($noticeRaw, $locale, $default, CarbonImmutable::now($zone)->format('Y-m-d'));
        if ($notice?->until !== null) {
            app(PageEndTime::class)->until(CarbonImmutable::parse($notice->until, $zone)->addDay());
        }
        $rowsNeeds = RowsNeeds::of($headerRows, $footerRows)->opening($notice?->do);
        // The floating contact buttons / phone bottom bar; the product list is looked up only when
        // the bar's "Mua hàng" button is switched on (it is shown only when the site has one).
        $floating = $this->settings->get('storefront', 'floating_contact');
        $shopHref = FloatingContact::wantsShop($floating) ? app(ProductIndexLink::class)->for($locale) : null;

        // Business identity in the page's language (site_profiles + translations, the legacy
        // general.brand setting keeping precedence in the default language — SiteIdentity). The
        // menu's special links (call, Zalo, email, map) read their addresses from it too. The brand
        // images' addresses come from their media ids (BrandImages: one query, none when unset).
        $identity = $this->identity->for($locale);
        if ($draft !== null) {
            $identity = $draft->identity($identity, $locale, $locale === $default || $draft->contact === [] ? null : $this->identity->for($default));
        }
        $brand = $this->brandImages->apply($identity);
        // The blocks of the page (the branch map's call button) read the hotline from here, with no read of their own.
        request()->attributes->set('sf_brand', $brand);
        if ($header !== null) {
            $header = StorefrontChrome::withBusiness($header, $brand);
        }

        // Header nav (active-state matches the prefixed request path; a missing per-locale
        // assignment falls back to the default-locale menu), the phone menu panel and, for the rich
        // footer, its link columns — all regions resolved together. The phone panel shows its own
        // menu, else the main one (whether it follows the main menu or was never set up).
        $linksRegion = match (true) {
            $footer === null => $rowsNeeds->menus === [] ? null : 'footer',
            default => $footerRows !== null && $rowsNeeds->menus === [] ? null : $footer['region'],
        };
        $regions = match (true) {
            ! $miniHead => ['primary', 'handheld'],
            // a small header has no menu, but the footer may list the main one's links
            $frame['foot'] === 'site' && ($footer === null || ($footer['columns_fallback'] ?? null) === 'primary') => ['primary'],
            default => [],
        };
        if ($linksRegion !== null) {
            $regions[] = $linksRegion;
        }
        $menus = $regions === [] ? [] : $this->nav->resolveMany($regions, $locale, $default, $requestPath, $brand ?? []);

        // The phone menu's product tab (null: no tab). Read only when the header has a phone menu to put it in.
        $hasDrawer = ! $miniHead && (($menus['handheld'] ?? []) !== [] || ($menus['primary'] ?? []) !== []);
        $wantsTab = $header !== null && $header['drawer_products'] && $hasDrawer;
        $drawerProducts = $wantsTab ? app(DrawerProducts::class)->tree($locale, $default, $requestPath) : null;
        // The same groups, read once for both, where a row of the header lists them or offers them beside its search box.
        $groups = $rowsNeeds->products ? app(DrawerProducts::class)->groups($locale, $default, $requestPath) : null;
        $mobileMenu = ($menus['handheld'] ?? []) !== [] ? $menus['handheld'] : ($menus['primary'] ?? []);
        if ($drawerProducts !== null) {
            // The "Sản phẩm" tab lists the product groups: the menu tab does not repeat them.
            $mobileMenu = DrawerProducts::withoutProductGroups($mobileMenu, $drawerProducts);
        }

        // The free trial's footer line and ad block. A page drawn before the ad day is kept no longer than that.
        $trial = $this->trialNotices->forPage();
        app(PageEndTime::class)->until($trial['adFrom']);

        $footerMenu = $footer === null ? [] : $menus[$footer['region']] ?? [];
        if (($footer['columns_fallback'] ?? null) === 'primary') {
            $footerMenu = StorefrontChrome::footerColumns($footerMenu, $menus['primary'] ?? [], Cast::string(__('storefront.nav_footer', [], $locale)));
        }

        // Every public language, links from PathBuilder (the page's own translation, else that language's home page).
        $languages = StorefrontChrome::languages($hreflang, $locale, $this->siteLocale->public(), fn (string $to): string => $this->paths->publicUrl('/', $to));
        // The contact page for the header's quote button, which stands there only while no menu is assigned:
        // looked up only then (null: not looked up; '': no such page in this language, the button calls the site's phone).
        $headerQuote = $header !== null && ! $hasDrawer && ! $miniHead
            ? (string) app(ProductDetail::class)->quoteLink($locale, ContactPageSetting::ulid($this->settings->get(ContactPageSetting::GROUP, ContactPageSetting::KEY)))
            : null;
        // null = off or no channel to show.
        // A channel's own icon picture costs one media query for the page (none when no channel has one).
        $floatingContact = FloatingContact::widget($floating, $locale, $shopHref, images: is_array($floating) && ($floating['enabled'] ?? false) === true ? $this->contactIcons->for($floating) : []);
        // The logo and footer home links stay in the page's language (/en for an English page).
        $homeUrl = $this->paths->publicUrl('/', $locale);
        // The site search page in the page's language, for the header button, the 404 page's box and the
        // search page itself; null while the site has search switched off ("Có tìm kiếm", on unless set off).
        $search = StorefrontChrome::searchOn($headerRaw) ? $this->paths->searchUrl($locale) : null;
        // The rows ready to print; null = this website's header or footer is not made of rows.
        $printedRows = $printedHeader = null;
        if ($headerRows !== null || $footerRows !== null || $miniHead) {
            $roles = app(ThemeResolver::class)->cssVariables();
            $view = new RowsView(
                RowsData::load($rowsNeeds, $locale), $brand ?? [], $roles, $locale,
                SitePlaces::of($footerRaw, $brand, 'allhq', $locale, $default, $mapHosts), $footer === null && $linksRegion !== null ? $menus[$linksRegion] ?? [] : $footerMenu, $languages, $footer['license_issuer'] ?? null, $draft !== null,
            );
            $printedRows = $footerRows === null ? null : $view->footer($footerRows) + ['mini' => $miniFoot];
            if ($miniHead) {
                // without a setting of its own the header is the plain one, which stays at the top
                $small = FrameRows::header($ownHeader, $header === null || $header['sticky'], $view->mainNumber());
                $printedHeader = ['size' => ($header['text_size'] ?? false) === true || ($ownHeader !== null && FrameRows::sizes($ownHeader))]
                    + (new RowsHeader($ownHeader === null ? $view->withOneLogo() : $view, $roles, home: $homeUrl))->print($small, null);
            }
            $printedHeader = $headerRows === null ? $printedHeader : (new RowsHeader(
                $view, $roles, $menus['primary'] ?? [], $hasDrawer, $homeUrl, $search, $groups,
                $headerQuote === '' ? null : $headerQuote,
                array_column(array_filter($floatingContact['buttons'] ?? [], static fn (array $button): bool => empty($button['pending'])), 'key'),
                $floatingContact !== null && $floatingContact['layout'] !== 'vertical' && in_array('phone', array_column($floatingContact['bar'], 'key'), true),
                ($header['text_size'] ?? false) === true,
                rtrim($requestPath, '/') === rtrim($homeUrl, '/'),
                $draft !== null,
            ))->print($headerRows, $notice);
        }

        return [
            'trial' => $trial,
            'menu' => $menus['primary'] ?? [],
            'mobileMenu' => $mobileMenu,
            // The rich footer's link columns (`columns_fallback` above: the main menu's links where its area has none).
            'footerMenu' => $footerMenu,
            // The copyright year where the website is (its time zone rides with the settings: no query of its own).
            'footerYear' => (int) CarbonImmutable::now($zone)->format('Y'),
            'header' => $header,
            'headerRows' => $printedHeader,
            // The notice bar above the header, in the page's language (read with the header's setting; null = none, or the rows above have their own).
            'noticeBar' => $printedHeader !== null ? null : StorefrontChrome::notice($noticeRaw, $locale),
            'drawerProducts' => $drawerProducts,
            'headerQuote' => $headerQuote,
            'footer' => $footer,
            'footerRows' => $printedRows,
            'floatingContact' => $floatingContact,
            'lang' => $locale,
            'hreflang' => $hreflang,
            'dir' => StorefrontChrome::dir($locale),
            'languages' => $languages,
            'brand' => $brand,
            // The first branches with an address or a position, for the business's structured data, whose own address is the head office's (every page carries it; no query: the footer setting is already read).
            'branchPlaces' => self::branchPlaces(SitePlaces::of(StorefrontChrome::located($footerRaw, $locale, $default), $brand, 'all', $locale, $default, $mapHosts, StorefrontChrome::MAX_LINKED_PLACES)),
            // Site-ownership meta tags (Google, Bing, Facebook), read with the other storefront settings.
            'verification' => SiteVerification::tags($this->settings->get('storefront', 'verification')),
            // The site's Cloudflare Web Analytics token, for the beacon that closes the page (null = none,
            // or the admin's preview, which is no visitor's page view). Like every tracking tool it runs only
            // while the plan has them (the plan's answer comes with the settings: no query of its own).
            'webAnalytics' => PreviewMode::on() || ! SiteIntegrations::allowedFrom($this->settings->plan(SiteIntegrations::FEATURE_INTEGRATIONS))
                ? null
                : WebAnalytics::token($this->settings->get('storefront', 'web_analytics')),
            'homeUrl' => $homeUrl,
            // The website's llms.txt in the page's language, named by the head of a page AI tools may read (PageReadings).
            'llmsUrl' => $this->paths->publicUrl(PageFormat::INDEX_PATH, $locale),
            'search' => $search,
            // Where the search boxes ask for suggestions while the visitor types (null with search off).
            'searchSuggest' => StorefrontChrome::searchOn($headerRaw) ? $this->paths->suggestUrl($locale) : null,
            // The scripts the main menu's large panels need (a shared block with a slider, a video…), as the
            // flags the head reads; every page path passes the chrome on, and a page adds its own to them.
            // Only the header bar draws large panels (the plain header lists the menu as links). The footer's blocks and map add theirs.
        ] + ($header !== null && ! $miniHead ? StorefrontChrome::panelScripts($menus['primary'] ?? []) : []) + ($printedRows['scripts'] ?? []);
    }

    /**
     * schema.org Place entries for the branches that give an address or a position.
     *
     * @param  list<array<string, mixed>>  $branches
     * @return list<array<string, mixed>>
     */
    private static function branchPlaces(array $branches): array
    {
        $places = [];
        foreach ($branches as $branch) {
            $address = is_string($branch['address'] ?? null) && $branch['address'] !== '' ? $branch['address'] : null;
            $hasGeo = is_float($branch['lat'] ?? null) && is_float($branch['lng'] ?? null) && empty($branch['approximate']);
            if ($address === null && ! $hasGeo) {
                continue;
            }
            $name = is_string($branch['full_name'] ?? null) && $branch['full_name'] !== '' ? $branch['full_name'] : $branch['title'];
            $locality = is_string($branch['locality'] ?? null) && $branch['locality'] !== '' ? $branch['locality'] : null;
            $place = ['@type' => 'Place', 'name' => $name];
            if ($address !== null) {
                $place['address'] = array_filter(['@type' => 'PostalAddress', 'streetAddress' => $address, 'addressLocality' => $locality, 'addressCountry' => 'VN'], fn ($v): bool => $v !== null);
            }
            if ($hasGeo) {
                $place['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => $branch['lat'], 'longitude' => $branch['lng']];
            }
            $places[] = $place;
        }

        return $places;
    }
}
