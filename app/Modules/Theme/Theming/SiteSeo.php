<?php

declare(strict_types=1);

namespace App\Modules\Theme\Theming;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a site tells search engines (the `seo` site setting, key `config`, written by the admin
 * "Google & mạng xã hội" panel): per language a default Google title and description;
 * one title template for the pages without their own title; whether Google may find the site,
 * whether AI tools may read it (`ai_bots`: off keeps every AI crawler the AI check knows out through
 * robots.txt, while Google's search crawler keeps its access), whether the sitemap is made, and an
 * optional custom robots.txt.
 *
 * Stored shape (anything else reads as the defaults, which keep today's output):
 *   {titles: {locale: text}, descriptions: {locale: text}, template: text,
 *    indexable: bool (true), sitemap: bool (true), robots: text, ai_bots: bool (true)}
 *
 * Read without a new query on every path that serves it. A page already loads the site's
 * settings in one query (StorefrontSettings, whose groups include `seo`); /robots.txt and
 * /sitemap.xml load nothing else, so the value is also kept in the shared cache per site (never in
 * the worker: one Octane worker could not invalidate another). A write to the setting drops that
 * copy once committed (ThemeServiceProvider); the five-minute TTL is only the backstop (a read that
 * raced the write). If the cache is down the database answers.
 *
 * `indexable` is what the website is: its own setting AND its plan's `seo.indexable` (TrialRules: the
 * free trial is never found, whatever the setting says), read in the same settings query. So a trial
 * website's pages say noindex, its robots.txt closes it and it has no sitemap. A change of the
 * website's plan drops the shared copy (ThemeServiceProvider, on PublicSiteChanged); a change of a
 * plan's own grants reaches robots.txt and the sitemap within the TTL. The admin's «Cho Google tìm
 * thấy website» switch reads the stored setting (normalize()), never this answer.
 */
final class SiteSeo
{
    /** Bump when the SHAPE of the cached value changes — the old value outlives the deploy. */
    private const string KEY = 'site-seo:v2:';

    private const int TTL = 300;

    /** The longest custom robots.txt kept. */
    public const int ROBOTS_MAX = 10000;

    /** What a site without the setting has. */
    public const array DEFAULTS = ['titles' => [], 'descriptions' => [], 'template' => '', 'indexable' => true, 'sitemap' => true, 'robots' => '', 'ai_bots' => true];

    /** The meta robots value every page sends while the site is hidden from search engines. */
    public const string HIDDEN = 'noindex, nofollow';

    /** The title template of a site that has not set one: the page's title, then the brand. */
    public const string DEFAULT_TEMPLATE = '%tieu-de% | %ten-website%';

    /** @var array<int, array{titles: array<string, string>, descriptions: array<string, string>, template: string, indexable: bool, sitemap: bool, robots: string, ai_bots: bool}> */
    private array $memo = [];

    /** @var array<int, array{titles: array<string, string>, descriptions: array<string, string>, template: string, indexable: bool, sitemap: bool, robots: string, ai_bots: bool}> */
    private array $pageMemo = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly StorefrontSettings $settings,
        private readonly Cache $cache,
        private readonly TrialRules $trial,
    ) {}

    /**
     * The current site's settings in their checked shape; the defaults without a site.
     *
     * @return array{titles: array<string, string>, descriptions: array<string, string>, template: string, indexable: bool, sitemap: bool, robots: string, ai_bots: bool}
     */
    public function settings(): array
    {
        if (! $this->current->hasId()) {
            return self::normalize(null);
        }
        $siteId = $this->current->id();

        return $this->memo[$siteId] ??= $this->load($siteId);
    }

    /**
     * The settings a page reads: from the page's own site-settings query (StorefrontSettings,
     * fresh in this request), never from the shared copy that only /robots.txt and /sitemap.xml need.
     *
     * @return array{titles: array<string, string>, descriptions: array<string, string>, template: string, indexable: bool, sitemap: bool, robots: string, ai_bots: bool}
     */
    private function page(): array
    {
        if (! $this->current->hasId()) {
            return self::normalize(null);
        }

        return $this->pageMemo[$this->current->id()] ??= $this->read();
    }

    public function indexable(): bool
    {
        return $this->page()['indexable'];
    }

    /**
     * Whether the website is written out for AI tools (a page's Markdown reading, /llms.txt): only while
     * search engines may find it and its own switch lets AI tools read it.
     */
    public function readableByAi(): bool
    {
        $settings = $this->page();

        return $settings['indexable'] && $settings['ai_bots'];
    }

    /** Whether /sitemap.xml is served: only while Google may find the site and the sitemap is on. */
    public function sitemapOn(): bool
    {
        $settings = $this->settings();

        return $settings['indexable'] && $settings['sitemap'];
    }

    /**
     * A page's <title>: its own Google title when it has one; on the home page the site's default
     * title in that language; on any other page (and a home page without a default title) the
     * template, with %tieu-de% the page's title and %ten-website% the site's name in that language.
     * A site that has not set a template gets DEFAULT_TEMPLATE, so every page carries the brand
     * at the end; a site that wants bare page titles sets the template to %tieu-de%.
     */
    public function title(?string $own, string $pageTitle, bool $home, string $locale, string $siteName): string
    {
        if ($own !== null && trim($own) !== '') {
            return $own;
        }
        $settings = $this->page();
        $default = $settings['titles'][$locale] ?? '';
        if ($home && $default !== '') {
            return $default;
        }
        // A page named after the website ("An Vinh" on An Vinh's home) keeps its title rather than repeating the name.
        if ($settings['template'] === '' && mb_strtolower(trim($pageTitle)) === mb_strtolower(trim($siteName))) {
            return $pageTitle;
        }
        $template = $settings['template'] !== '' ? $settings['template'] : self::DEFAULT_TEMPLATE;
        // strtr replaces each placeholder once: a page title holding "%ten-website%" stays text.
        $title = strtr($template, ['%tieu-de%' => $pageTitle, '%ten-website%' => $siteName]);
        // An empty part leaves its separator dangling at an end ("Giới thiệu | ").
        // A pattern, not trim(): trim() strips bytes, and "–—·" share bytes with "ồ", "“" and CJK.
        $title = Cast::string(preg_replace('/^[\s|\-–—·:,]+|[\s|\-–—·:,]+$/u', '', $title));

        return $title !== '' ? $title : $pageTitle;
    }

    /** A page's description: its own when it has one, else the site's default in that language (null = none). */
    public function description(?string $own, string $locale): ?string
    {
        if ($own !== null && trim($own) !== '') {
            return $own;
        }
        $default = $this->page()['descriptions'][$locale] ?? '';

        return $default !== '' ? $default : null;
    }

    /**
     * The robots.txt body. Hidden from Google: everything is disallowed, whatever the custom text
     * says. Otherwise the custom text, or the safe default (everything allowed); with AI tools
     * turned away, one group per AI crawler the AI check knows (AiCrawlerCheck::bots()) is added
     * after it, each disallowing everything, so Google's search crawler is not touched; the
     * sitemap's address is added while the sitemap is served and the text names none. Added the
     * way the Sitemap line is: the custom text stays as written and comes first (a group it gives a
     * bot of its own merges with the added one, RFC 9309, and an `Allow` there still wins a tie).
     */
    public function robotsTxt(string $sitemapUrl): string
    {
        $settings = $this->settings();
        if (! $settings['indexable']) {
            return "User-agent: *\nDisallow: /";
        }
        $body = $settings['robots'] !== '' ? $settings['robots'] : "User-agent: *\nDisallow:";
        if (! $settings['ai_bots']) {
            $body .= "\n\n".implode("\n\n", array_map(static fn (string $bot): string => "User-agent: {$bot}\nDisallow: /", AiCrawlerCheck::bots()));
        }
        if (! $settings['sitemap']) {
            // The sitemap is off: a Sitemap line in the custom text would point at a 404.
            return trim(Cast::string(preg_replace('/^[ \t]*sitemap[ \t]*:.*(\n|$)/imu', '', $body)));
        }
        if (preg_match('/^\s*sitemap\s*:/im', $body) !== 1) {
            $body .= "\nSitemap: {$sitemapUrl}";
        }

        return $body;
    }

    /** Drop the request's memo (a writer that changed the setting within this request). */
    public function forgetMemo(): void
    {
        $this->memo = [];
        $this->pageMemo = [];
    }

    /** Drop the site's shared copy once the write is committed (at once outside a transaction). */
    public function forget(int $siteId): void
    {
        $this->memo = [];
        $this->pageMemo = [];
        DB::afterCommit(function () use ($siteId): void {
            try {
                $this->cache->forget(self::KEY.$siteId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * A custom robots.txt as it may be kept: plain text with line breaks and tabs, without any other
     * control character, at most ROBOTS_MAX characters, the ends trimmed.
     */
    public static function cleanRobots(string $value): string
    {
        return trim(mb_substr(PlainText::lines($value), 0, self::ROBOTS_MAX));
    }

    /**
     * Any stored value in the checked shape: unknown keys dropped, wrong types read as the defaults.
     *
     * @return array{titles: array<string, string>, descriptions: array<string, string>, template: string, indexable: bool, sitemap: bool, robots: string, ai_bots: bool}
     */
    public static function normalize(mixed $value): array
    {
        $value = Cast::arr($value);
        $texts = static function (mixed $map): array {
            $out = [];
            foreach (Cast::arr($map) as $locale => $text) {
                if (is_string($text) && trim($text) !== '') {
                    $out[$locale] = $text;
                }
            }

            return $out;
        };

        return [
            'titles' => $texts($value['titles'] ?? null),
            'descriptions' => $texts($value['descriptions'] ?? null),
            'template' => trim(Cast::string($value['template'] ?? null)),
            'indexable' => Cast::bool($value['indexable'] ?? null, true),
            'sitemap' => Cast::bool($value['sitemap'] ?? null, true),
            'robots' => self::cleanRobots(Cast::string($value['robots'] ?? null)),
            'ai_bots' => Cast::bool($value['ai_bots'] ?? null, true),
        ];
    }

    /**
     * The website's settings as it is found: its own, with `indexable` off when its plan does not let
     * search engines find it. From the one settings read (StorefrontSettings).
     *
     * @return array{titles: array<string, string>, descriptions: array<string, string>, template: string, indexable: bool, sitemap: bool, robots: string, ai_bots: bool}
     */
    private function read(): array
    {
        $settings = self::normalize($this->settings->get('seo', 'config'));
        $settings['indexable'] = $settings['indexable'] && $this->trial->indexableFrom($this->settings->plan(TrialRules::INDEXABLE));

        return $settings;
    }

    /** @return array{titles: array<string, string>, descriptions: array<string, string>, template: string, indexable: bool, sitemap: bool, robots: string, ai_bots: bool} */
    private function load(int $siteId): array
    {
        $key = self::KEY.$siteId;
        try {
            $cached = $this->cache->get($key);
            if (is_array($cached)) {
                return self::normalize($cached);
            }
        } catch (Throwable $e) {
            report($e);
        }

        $settings = $this->read();
        try {
            $this->cache->put($key, $settings, self::TTL);
        } catch (Throwable $e) {
            report($e);
        }

        return $settings;
    }
}
