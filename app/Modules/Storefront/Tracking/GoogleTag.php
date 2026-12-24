<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Storefront\Support\ThirdPartyCode;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * The website's Google measurement tags on its public pages: Google Analytics 4 and Google Ads, both
 * through ONE load of Google's gtag.js. Nothing is printed unless the website switched one on, and
 * never where outside code may not run (ThirdPartyCode: a session, a preview, no website host; the
 * 404, state and maintenance pages do not include the partial).
 *
 * The edge keeps one page for every visitor, so consent is decided in the browser, by INIT: a fixed
 * script (the same bytes for every website and setting, allowed by its sha256 hash in the page's
 * policy, never a nonce) that reads the ids from its own data-sf-gtag attribute and
 *  - for a visitor whose browser asks not to be tracked — Global Privacy Control
 *    (navigator.globalPrivacyControl) or Do Not Track (navigator.doNotTrack / window.doNotTrack
 *    '1') — loads nothing and configures nothing, and drops any later consent update that grants a
 *    signal, so no consent banner can switch tracking on for them; the signal is read again at each
 *    update, so one switched on after the page loaded still stops the next grant;
 *  - for everyone else, sets Google Consent Mode v2 to `denied` for all four signals before any tag
 *    runs, waiting 500 ms for an update;
 *  - grants `analytics_storage` only where the website chose «Tắt hỏi» (consent_mode off), which
 *    exempts non-identifying measurement alone; the ad signals stay denied there too;
 *  - configures Google Analytics at once, and loads gtag.js with the page (`now`) or once the page
 *    has loaded and the browser is idle (`idle`, the recommended strategy);
 *  - tells Google Analytics, and it alone (`send_to`), of a tap on a floating contact button
 *    (`bs:contact-click`, storefront.js) where the website chose «Tắt hỏi», unless the browser asks not
 *    to be tracked by then; where the website asks, resources/js/sf-consent.js does it, as it knows
 *    what the visitor's newest choice allows;
 *  - keeps Google's cookies on this website's own host (`cookie_domain`, for Analytics and Ads alike):
 *    by default gtag.js writes them on the highest parent domain it may, where every website under
 *    the same platform domain would share — and the consent banner delete — one another's;
 *  - holds Google Ads back entirely (basic mode: nothing loads, no id is sent) until a consent
 *    update grants ad_storage — which the website's consent banner (Consent\ConsentBanner) sends
 *    when the visitor allows ads.
 *
 * Nothing either where the website's plan lacks `tracking.integrations` (the free trial): its tools stay
 * stored, unprinted (SiteIntegrations::FEATURE_INTEGRATIONS, read in the same query as the tools).
 *
 * Reads the website's switched-on Google tools, and its live chats (chats(), printed by ChatWidget), in one query, once per request, only when the partial
 * asks and only for a website whose «Tích hợp» screen was ever saved: that save writes the tools and
 * the `tracking`/`config` setting in one transaction, and the setting rides the page's one settings
 * read, so most websites never pay a query for tags they do not have. A writer of site_integrations
 * other than that screen must write the setting too; that screen's «Khôi phục mặc định» puts the
 * setting back to its defaults and never removes it (Admin SettingsSections).
 *
 * Registered scoped (StorefrontServiceProvider): take() remembers that this response printed a tag,
 * which adds the tags' sources to its Content-Security-Policy (Support\PageCsp) and keeps a browser
 * from showing its copy without asking first (EdgeCacheHeaders).
 */
final class GoogleTag
{
    /** The tools printed through gtag.js, in the order their ids name the loader. */
    public const array TOOLS = ['ga4', 'gads'];

    /**
     * The website setting that holds its consent mode, written with its tools on every save of the
     * «Tích hợp» screen (IntegrationsSettings). No setting = no tool was ever saved = nothing to read.
     */
    public const string SETTINGS_GROUP = 'tracking';

    public const string SETTINGS_KEY = 'config';

    /**
     * The init script, printed as is. Any change to it changes its hash, which the policy follows
     * (initHash()); its input is the data-sf-gtag JSON: {"ga4"?: id, "ads"?: id, "a": analytics
     * granted by default, "now": load gtag.js with the page}.
     */
    public const string INIT = "(function(w,d){var s=d.currentScript,c=JSON.parse(s.getAttribute('data-sf-gtag')),n=w.navigator,g=p(),l=0,a=0,q=w.dataLayer=w.dataLayer||[],o={cookie_domain:w.location.hostname};"
        ."function p(){return n.globalPrivacyControl===true||n.doNotTrack==='1'||w.doNotTrack==='1'}"
        ."function gtag(){var u=arguments[0]==='consent'&&arguments[1]==='update'&&arguments[2];if(u&&(g=g||p()))for(var k in u)if(u[k]==='granted')return;q.push(arguments);if(u&&u.ad_storage==='granted')ads()}"
        ."function load(){if(l||g)return;l=1;var e=d.createElement('script');e.async=true;e.src='https://www.googletagmanager.com/gtag/js?id='+encodeURIComponent(c.ga4||c.ads);d.head.appendChild(e)}"
        ."function ads(){if(a||g||!c.ads)return;a=1;gtag('config',c.ads,o);load()}"
        .'w.gtag=gtag;'
        ."gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:c.a&&!g?'granted':'denied',wait_for_update:500});"
        ."gtag('set','ads_data_redaction',true);gtag('js',new Date());"
        ."if(c.ga4&&!g){gtag('config',c.ga4,o);if(c.now)load();else w.addEventListener('load',function(){'requestIdleCallback' in w?w.requestIdleCallback(load,{timeout:5000}):setTimeout(load,1)});"
        ."if(c.a)d.addEventListener('bs:contact-click',function(e){if(!p())try{gtag('event','contact_click',Object.assign({},e.detail,{send_to:c.ga4,transport_type:'beacon'}))}catch(x){}})}"
        .'})(window,document);';

    /**
     * The tools INIT never loads until a consent update grants them (Google Ads, basic mode). Only
     * the website's consent banner sends that update, and it is printed exactly where the website
     * asks for consent (consent mode not «Tắt hỏi»), as this page's tags are: there, their sources
     * are in the enforced policy like any tool's. Where the website does not ask, nothing can grant
     * them, so their sources are named only in the Report-Only policy: no script host is allowed for
     * code that cannot run.
     */
    private const array HELD = ['gads'];

    private bool $printed = false;

    /** Whether the website asks its visitors for consent (its tracking setting is not «Tắt hỏi»). */
    private bool $asks = false;

    /** @var array{ga4?: string, ads?: string, a: bool, now: bool}|false|null the tags for this response, once decided (false = none) */
    private array|false|null $forPage = null;

    /** @var list<string> the tools this response printed */
    private array $tools = [];

    /** @var array<string, string> the website's switched-on live chats, tool => accepted id (ChatWidget) */
    private array $chats = [];

    public function __construct(private readonly StorefrontSettings $settings) {}

    /** The CSP source that allows INIT and nothing else. */
    public static function initHash(): string
    {
        return "'sha256-".base64_encode(hash('sha256', self::INIT, true))."'";
    }

    /**
     * The data-sf-gtag value for the tags of one place, or '' when there are none — and, when there
     * are, remember that this response printed them. Only the head prints anything today.
     */
    public function take(string $slot): string
    {
        if ($slot !== 'head') {
            return '';
        }
        $this->forPage ??= $this->decide();
        if ($this->forPage === false || $this->printed) {
            return '';
        }
        $this->printed = true;

        return json_encode($this->forPage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The website's switched-on live chats, read with its tags in the same query: filled only once a page
     * asked for its tags (take()), so empty on every page that takes none and wherever outside code may not run.
     *
     * @return array<string, string> tool => accepted id
     */
    public function chats(): array
    {
        return $this->chats;
    }

    /**
     * chats() of the website in context as a public page where outside code may run gets them, through a
     * fresh instance as visitorStatus() does.
     *
     * @return array<string, string> tool => accepted id
     */
    public static function savedChats(StorefrontSettings $settings): array
    {
        $reader = new self($settings);
        $reader->tagsFor($settings->get(self::SETTINGS_GROUP, self::SETTINGS_KEY));

        return $reader->chats;
    }

    /** Whether this response printed a Google tag. */
    public function printed(): bool
    {
        return $this->printed;
    }

    /**
     * The sources the printed tags need in the page's policy, per directive (the tools' hosts plus
     * INIT's hash); empty when none was printed. $enforced leaves out the tools held back until a
     * consent update (HELD) on a website that never asks for consent, as nothing can grant them
     * there: what the enforced policy may allow, where the Report-Only one names all.
     *
     * @return array<string, list<string>>
     */
    public function sources(bool $enforced = false): array
    {
        if (! $this->printed) {
            return [];
        }

        $sources = ['script-src' => [self::initHash()]];
        foreach ($this->tools as $tool) {
            if ($enforced && ! $this->asks && in_array($tool, self::HELD, true)) {
                continue;
            }
            foreach (TrackingProviders::cspSources($tool) as $directive => $hosts) {
                $sources[$directive] = array_values(array_unique([...$sources[$directive] ?? [], ...$hosts]));
            }
        }

        return $sources;
    }

    /**
     * What a visitor of the website in context gets for $tool (one of TOOLS) on a public page where
     * outside code may run, decided by the same rules as the page (tagsFor()): `printed`, `held`
     * (written into the page, loaded only once a consent update grants it — HELD) or `absent`. Read
     * through a fresh instance, so the response's own take() and printed() are untouched. Null for a
     * tool this printer does not handle.
     */
    public static function visitorStatus(string $tool, StorefrontSettings $settings): ?string
    {
        if (! in_array($tool, self::TOOLS, true)) {
            return null;
        }
        $tags = (new self($settings))->tagsFor($settings->get(self::SETTINGS_GROUP, self::SETTINGS_KEY));
        if ($tags === false || ! isset($tags[$tool === 'ga4' ? 'ga4' : 'ads'])) {
            return 'absent';
        }

        return in_array($tool, self::HELD, true) ? 'held' : 'printed';
    }

    /** @return array{ga4?: string, ads?: string, a: bool, now: bool}|false */
    private function decide(): array|false
    {
        return $this->tagsFor(ThirdPartyCode::mayRun(request()) ? $this->settings->get(self::SETTINGS_GROUP, self::SETTINGS_KEY) : null);
    }

    /**
     * The tags for a page of a website whose tracking setting is $stored (null = none was ever saved,
     * or this request may not run outside code).
     *
     * @return array{ga4?: string, ads?: string, a: bool, now: bool}|false
     */
    private function tagsFor(mixed $stored): array|false
    {
        if (! is_array($stored) || ! app(CurrentSite::class)->hasId()) {
            return false;
        }

        // the plan's tracking.integrations rides the same read (SiteIntegrations::allowedColumn())
        [$allowed, $bindings] = SiteIntegrations::allowedColumn();
        $rows = SiteIntegration::query()
            ->select(['id', 'provider', 'public_id', 'load_strategy'])
            ->selectRaw($allowed, $bindings)
            ->where('enabled', true)
            ->whereIn('provider', [...self::TOOLS, ...ChatWidget::TOOLS])
            ->whereNotNull('public_id')
            ->orderBy('provider')
            ->get();

        $config = [];
        $now = false;
        foreach ($rows as $row) {
            // a website without the feature keeps its tools but prints none of them
            if (! SiteIntegrations::allowedFrom($row->getAttribute('integrations_allowed'))) {
                return false;
            }
            $id = (string) $row->public_id;
            // checked again here: a hand-edited row can put nothing but a well-formed id into a page
            if (! TrackingProviders::accepts($row->provider, $id)) {
                continue;
            }
            if (in_array($row->provider, ChatWidget::TOOLS, true)) {
                $this->chats[$row->provider] = $id;

                continue;
            }
            if ($row->provider === 'ga4') {
                $config['ga4'] = $id;
                $now = ($row->load_strategy ?? TrackingProviders::recommendedStrategy('ga4')) === 'now';
            } else {
                $config['ads'] = $id;
            }
            $this->tools[] = $row->provider;
        }
        if ($config === []) {
            return false;
        }
        sort($this->tools);

        $config['a'] = ($stored['consent_mode'] ?? null) === 'off';
        $this->asks = ! $config['a'];
        $config['now'] = $now;

        return $config;
    }
}
