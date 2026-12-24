<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The consent banner texts of the website in context (consent_notices, RLS-scoped). A notice is a
 * snapshot of everything the banner of one language shows: every named part (PARTS) and, under
 * `tools`, the names of the tools in use per group («Đang dùng»). A version names one snapshot for
 * good: a record would otherwise point at words the visitor never saw.
 *
 * Two kinds of version:
 *  - the website's own, published by the banner settings (publish(): any label but the reserved
 *    DEFAULT_PREFIX; publishAll(): every language under the website's next number, with the
 *    signed-in account as its author), holding the website's parts laid over the platform's
 *    default words and the tools in use when it was published;
 *  - the platform's (DEFAULT_PREFIX + a hash of the snapshot), for what a page shows when no
 *    published notice of the website matches it: the default words, or the website's words with
 *    another set of tools (a tool switched on or off since). Recorded on the first choice made
 *    under it (answered()).
 * shown() is what a page shows and the version a choice made on it answers: a new published text, a
 * new set of tools or new default words gives a new version, so every visitor is asked again.
 */
final class ConsentNotices
{
    /** A locale code as the website's languages hold it (vi, en, zh-Hant…); the table's CHECK. */
    public const string LOCALE = '/\A[a-z]{2,3}(-[A-Za-z0-9]{2,8})?\z/';

    /** A version label the banner settings choose (a date, a counter…); the table's CHECK. */
    public const string VERSION = '/\A[A-Za-z0-9._-]{1,64}\z/';

    /** Longest banner text kept, as JSON. */
    public const int MAX_TEXT = 65536;

    /** The start of every version label the platform makes, and of no label a website publishes. */
    public const string DEFAULT_PREFIX = 'default-';

    /** The advisory lock a publish of every language takes, with the website's id, before it reads the next number. */
    public const string PUBLISH_LOCK = 'consent-publish:';

    /**
     * The named parts of the banner and its «Cài đặt cookie» dialog, each a storefront translation
     * `storefront.cookie.<part>`: what a snapshot holds, and the parts a website's own published
     * text may replace. `accept` is the bar's button, `accept_all` the dialog's; `saved_choice` holds
     * `:groups`, where the page puts the names of the groups that are on.
     */
    public const array PARTS = [
        'region', 'title', 'body', 'policy_before', 'policy', 'policy_after', 'reject', 'options', 'accept',
        'accept_all', 'settings', 'close', 'intro', 'gpc', 'necessary', 'necessary_desc', 'analytics', 'analytics_desc',
        'ads', 'ads_desc', 'in_use', 'always_on', 'on', 'off', 'reject_all', 'save', 'saved_none',
        'saved_all', 'saved_choice',
    ];

    /**
     * The words around the policy link that notices published earlier hold and still show. The
     * platform has none of its own: the link follows the text by itself.
     */
    private const array AROUND_POLICY = ['policy_before', 'policy_after'];

    /**
     * The default words of the parts a website may type itself, as they read before today's, by language
     * and part. A published snapshot holds the default words of its day for the parts the website left
     * blank, so these tell such a part from words the website typed. When a default of one of these
     * parts changes, its old words are added here.
     */
    private const array EARLIER_DEFAULTS = [
        'vi' => [
            'body' => ['Cookie cần thiết giúp website chạy. Nếu bạn đồng ý, chúng tôi dùng thêm cookie để đếm lượt xem và hiện quảng cáo phù hợp. Đổi lựa chọn bất cứ lúc nào ở «Cài đặt cookie» cuối trang.'],
            'accept' => ['Đồng ý tất cả'],
        ],
        'en' => [
            'body' => ['Essential cookies keep the site working. With your consent we also use cookies to count visits and show relevant ads. Change your choice any time under “Cookie settings” at the bottom of the page.'],
            'accept' => ['Accept all'],
        ],
        'ja' => [
            'body' => ['必須の Cookie はサイトの動作に必要です。同意いただいた場合は、閲覧数の計測と関連する広告の表示のために追加の Cookie を使用します。ページ下部の「Cookie 設定」からいつでも選択を変更できます。'],
            'accept' => ['すべて同意'],
        ],
        'zh' => [
            'body' => ['必要的 Cookie 用于保证网站正常运行。如您同意，我们还会使用 Cookie 统计访问量并展示相关广告。您可随时在页面底部的“Cookie 设置”中更改选择。'],
            'accept' => ['全部同意'],
        ],
    ];

    /** The groups a visitor chooses on the banner, as TrackingProviders names a tool's consent group. */
    public const array GROUPS = ['analytics' => 'analytics', 'ads' => 'marketing'];

    public function __construct(private readonly SiteLocale $locales, private readonly EdgeCachePause $pause) {}

    /**
     * Records the banner text of $locale under $version, once; returns that notice. The snapshot is
     * the website's parts laid over the platform's default words, with the tools in use now. Needs
     * settings.manage, like every website-wide setting.
     *
     * @param  array<mixed>  $text  the website's own words, by named part (PARTS); a blank part keeps the default
     *
     * @throws InvalidArgumentException a malformed locale, version or text, a label of the platform's
     *                                  own (DEFAULT_PREFIX), a version already published with
     *                                  another snapshot, or one older than the newest
     */
    public function publish(string $locale, string $version, array $text): ConsentNotice
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        if (preg_match(self::LOCALE, $locale) !== 1 || preg_match(self::VERSION, $version) !== 1) {
            throw new InvalidArgumentException('A consent notice needs a locale code and a version label.');
        }
        if (self::isDefault($version)) {
            throw new InvalidArgumentException('A version label starting with ['.self::DEFAULT_PREFIX.'] is the platform’s own; choose another.');
        }
        $json = $this->snapshotJson($locale, $text, $this->tools());

        $siteId = app(CurrentSite::class)->id();
        DB::insert(
            'insert into consent_notices (site_id, locale, version, text) values (?, ?, ?, ?::jsonb) on conflict (site_id, locale, version) do nothing',
            [$siteId, $locale, $version, $json],
        );

        /** @var ConsentNotice|null $notice */
        $notice = ConsentNotice::query()
            ->select(['id', 'site_id', 'locale', 'version', 'text', 'created_at'])
            ->selectRaw('(text = ?::jsonb) as same_text', [$json])
            ->where('locale', $locale)
            ->where('version', $version)
            ->first();
        if ($notice === null) {
            throw new InvalidArgumentException('The consent notice could not be read back.');
        }
        if (! (bool) $notice->getAttribute('same_text')) {
            throw new InvalidArgumentException("Consent notice version [{$version}] of [{$locale}] already holds another text; publish a new version.");
        }
        $notice->offsetUnset('same_text');
        // only the newest version is current; going back to older words takes a new version label
        if ($this->current($locale)?->id !== $notice->id) {
            throw new InvalidArgumentException("Consent notice version [{$version}] of [{$locale}] is not the newest; publish the words again under a new version.");
        }

        return $notice;
    }

    /**
     * Publishes the banner text of every language in $byLocale at once, under one new version label:
     * the website's next number (one more than the highest all-digit label it has, from 2 — «Bản 1»
     * is the platform's own words), so the admin's «Bản N» names one publish of the whole website.
     * Each snapshot is built as publish() builds it, with the signed-in account as its author
     * (published_by; null when no one is signed in). Only languages the website has switched on for
     * its editors (SiteLocale::enabled()) are taken. All or nothing: every text is checked before
     * anything is written, and the rows are written in one transaction (a savepoint inside the
     * request's). Needs settings.manage. Returns the label.
     *
     * The website's publishes take turns (an advisory lock per website, held until the request's
     * transaction ends) from reading the next number on, whatever their languages, so one number
     * names one publish. A label written meanwhile without the lock (publish() of an all-digit label)
     * makes this publish refused, writing nothing.
     *
     * With $expected (the number the editor read from nextVersion() and was asked to confirm), a
     * publish whose next number is another one (the website published meanwhile) is refused with
     * ConsentNoticeConflict, naming the newest version, writing nothing.
     *
     * @param  array<mixed>  $byLocale  the website's own words of each language, by locale code, then by named part (PARTS)
     *
     * @throws InvalidArgumentException no language, a malformed locale or text, a language the website
     *                                  has not switched on, or a number taken at the same moment
     * @throws ConsentNoticeConflict the next number is not $expected
     */
    public function publishAll(array $byLocale, ?string $expected = null): string
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        if ($byLocale === [] || array_is_list($byLocale)) {
            throw new InvalidArgumentException('Publishing needs the text of at least one language, by locale code.');
        }
        // keys of one array: each language once, and only exactly as the website writes its code
        $enabled = $this->locales->enabled();
        $tools = $this->tools();
        $snapshots = [];
        foreach ($byLocale as $locale => $text) {
            if (! is_string($locale) || preg_match(self::LOCALE, $locale) !== 1 || ! is_array($text)) {
                throw new InvalidArgumentException('A consent notice needs a locale code and a text of named parts.');
            }
            if (! in_array($locale, $enabled, true)) {
                throw new InvalidArgumentException("The language [{$locale}] is not switched on for this website; switch it on in its languages first.");
            }
            $snapshots[$locale] = $this->snapshotJson($locale, $text, $tools);
        }

        $siteId = app(CurrentSite::class)->id();
        $author = Auth::id();

        return DB::transaction(function () use ($siteId, $snapshots, $author, $expected): string {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::PUBLISH_LOCK.$siteId]);
            $version = $this->nextVersion();
            if ($expected !== null && $version !== $expected) {
                $newest = $this->versions(1)[0] ?? null;
                throw new ConsentNoticeConflict($newest['version'] ?? $version, $newest['published_at'] ?? CarbonImmutable::now(), $newest['author'] ?? null);
            }
            foreach ($snapshots as $locale => $json) {
                $written = DB::affectingStatement(
                    'insert into consent_notices (site_id, locale, version, text, published_by) values (?, ?, ?, ?::jsonb, ?) on conflict (site_id, locale, version) do nothing',
                    [$siteId, $locale, $version, $json, $author],
                );
                if ($written !== 1) {
                    throw new InvalidArgumentException("Version {$version} was published at the same moment by someone else; publish again.");
                }
            }

            return $version;
        });
    }

    /**
     * The label publishAll() gives the website's next publish: one more than the highest all-digit
     * label it has, from 2. Read without the publish lock: publishAll() reads it again under it.
     */
    public function nextVersion(): string
    {
        return (string) Cast::int(DB::scalar(
            "select coalesce(max(version::bigint), 1) + 1 from consent_notices where site_id = ? and version ~ '^[0-9]{1,15}$'",
            [app(CurrentSite::class)->id()],
        ));
    }

    /**
     * The newest notice the website published itself of each of $locales (never one of the
     * platform's), by locale code in code order; a language with none (or a malformed code) is left
     * out. One query, whatever the number of languages.
     *
     * @param  list<string>  $locales
     * @return array<string, ConsentNotice>
     */
    public function currentMany(array $locales): array
    {
        $locales = array_values(array_filter($locales, fn (string $locale): bool => preg_match(self::LOCALE, $locale) === 1));
        if ($locales === []) {
            return [];
        }

        $current = [];
        $rows = ConsentNotice::query()
            ->selectRaw('distinct on (locale) id, site_id, locale, version, text, published_by, created_at')
            ->whereIn('locale', $locales)
            ->where('version', 'not like', self::DEFAULT_PREFIX.'%')
            ->orderBy('locale')
            ->orderByDesc('id')
            ->get();
        foreach ($rows as $notice) {
            $current[$notice->locale] = $notice;
        }

        return $current;
    }

    /**
     * The website's own versions (never the platform's), newest first, at most $limit: each label
     * once, with the languages published under it (in code order), when it was published and the
     * name of who published it (SitePersonName; null: none recorded, the account is gone, or the
     * person is not named). The versions named in $also are listed too, however old, in the same order. One query.
     *
     * @param  list<string>  $also
     * @return list<array{version: string, locales: list<string>, published_at: CarbonImmutable, author: string|null}>
     */
    public function versions(int $limit, array $also = []): array
    {
        $named = $also === [] ? '' : ' or g.version in ('.implode(',', array_fill(0, count($also), '?')).')';
        $site = app(CurrentSite::class)->id();
        $standing = SitePersonName::standing('u.id', $site);
        $rows = DB::select(
            'select g.version, g.locales, g.published_at, u.name as author, ('.$standing->toSql().') as author_standing
             from (
                 select version, max(id) as last_id, max(created_at) as published_at, max(published_by) as published_by,
                        json_agg(locale order by locale)::text as locales, row_number() over (order by max(id) desc) as position
                 from consent_notices
                 where site_id = ? and version not like ?
                 group by version
             ) g
             left join users u on u.id = g.published_by
             where g.position <= ?'.$named.'
             order by g.last_id desc',
            [...$standing->getBindings(), $site, self::DEFAULT_PREFIX.'%', max(1, $limit), ...$also],
        );

        $versions = [];
        foreach ($rows as $row) {
            $values = (array) $row;
            $versions[] = [
                'version' => Cast::string($values['version']),
                'locales' => Cast::strings(json_decode(Cast::string($values['locales']), true)),
                'published_at' => CarbonImmutable::parse(Cast::string($values['published_at'])),
                'author' => SitePersonName::say($values['author_standing'], Cast::string($values['author'])),
            ];
        }

        return $versions;
    }

    /**
     * The snapshot JSON of $text in $locale with $tools: the website's parts over the default words.
     *
     * @param  array<mixed>  $text
     * @param  array<string, list<string>>  $tools
     *
     * @throws InvalidArgumentException a text that is not named parts of text, or one over MAX_TEXT
     */
    private function snapshotJson(string $locale, array $text, array $tools): string
    {
        if ($text === [] || array_is_list($text)) {
            throw new InvalidArgumentException('A consent notice text is an object of named parts.');
        }
        foreach ($text as $part => $value) {
            if (! in_array($part, self::PARTS, true) || ! is_string($value)) {
                throw new InvalidArgumentException("A consent notice has no part [{$part}], or its value is not text.");
            }
        }
        $json = json_encode(self::snapshot(self::words(self::defaultText($locale), $text), $tools), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > self::MAX_TEXT) {
            throw new InvalidArgumentException('A consent notice text is at most '.self::MAX_TEXT.' bytes.');
        }

        return $json;
    }

    /**
     * The platform's default words in $locale, by part.
     *
     * @return array<string, string>
     */
    public static function defaultText(string $locale): array
    {
        $text = [];
        foreach (self::PARTS as $part) {
            $text[$part] = in_array($part, self::AROUND_POLICY, true) ? '' : (string) __('storefront.cookie.'.$part, [], $locale);
        }

        return $text;
    }

    /**
     * Every default the platform has or had in $locale, by part: today's, then the earlier ones. A
     * language without words of its own takes the fallback language's, as defaultText() does.
     *
     * @return array<string, list<string>>
     */
    public static function defaultsEver(string $locale): array
    {
        $earlier = self::EARLIER_DEFAULTS[$locale] ?? self::EARLIER_DEFAULTS[app()->getFallbackLocale()] ?? [];
        $ever = [];
        foreach (self::defaultText($locale) as $part => $word) {
            $ever[$part] = [$word, ...($earlier[$part] ?? [])];
        }

        return $ever;
    }

    /**
     * The version label of the platform's default words in $locale with $tools in use.
     *
     * @param  array<string, list<string>>  $tools
     */
    public static function defaultVersion(string $locale, array $tools = []): string
    {
        return self::versionOf(self::defaultText($locale), $tools);
    }

    public static function isDefault(string $version): bool
    {
        return str_starts_with($version, self::DEFAULT_PREFIX);
    }

    /**
     * The tools the website switched on that wait for consent, by key, each with its id (one
     * TrackingProviders accepts) and whether it loads with the page (its load strategy). None on a
     * website whose plan lacks `tracking.integrations`, as none of its tools is printed (read in the
     * same query). One query.
     *
     * @return array<string, array{id: string, now: bool}>
     */
    public function switchedOn(): array
    {
        $saved = $this->saved();

        return $saved['allowed'] ? $saved['on'] : [];
    }

    /**
     * switchedOn() as saved, whatever the plan, and whether the plan has those tools (true with none saved):
     * for a screen that names what was saved and does not run. One query.
     *
     * @return array{allowed: bool, on: array<string, array{id: string, now: bool}>}
     */
    public function saved(): array
    {
        if (! app(CurrentSite::class)->hasId()) {
            return ['allowed' => true, 'on' => []];
        }
        $asked = array_keys(array_filter(TrackingProviders::all(), fn (array $tool): bool => $tool['consent'] !== null));
        // the plan's tracking.integrations rides the same read: without it no tool is printed
        [$allowed, $bindings] = SiteIntegrations::allowedColumn();
        $rows = SiteIntegration::query()
            ->select(['id', 'provider', 'public_id', 'load_strategy'])
            ->selectRaw($allowed, $bindings)
            ->where('enabled', true)
            ->whereIn('provider', $asked)
            ->whereNotNull('public_id')
            ->get();
        $plan = true;
        $on = [];
        foreach ($rows as $row) {
            $plan = SiteIntegrations::allowedFrom($row->getAttribute('integrations_allowed'));
            // checked again here, as GoogleTag does: a hand-edited row never asks for anything
            $id = (string) $row->public_id;
            if (TrackingProviders::accepts($row->provider, $id)) {
                $on[$row->provider] = ['id' => $id, 'now' => ($row->load_strategy ?? TrackingProviders::recommendedStrategy($row->provider)) === 'now'];
            }
        }

        return ['allowed' => $plan, 'on' => $on];
    }

    /**
     * The names of the tools $on (switchedOn(), read now when not given) by banner group (GROUPS), in
     * catalog order; only groups with a tool.
     *
     * @param  array<string, array{id: string, now: bool}>|null  $on
     * @return array<string, list<string>>
     */
    public function tools(?array $on = null): array
    {
        $on ??= $this->switchedOn();
        $groups = [];
        foreach (self::GROUPS as $group => $consent) {
            $names = [];
            foreach (TrackingProviders::all() as $key => $tool) {
                if ($tool['consent'] === $consent && isset($on[$key])) {
                    $names[] = $tool['name'];
                }
            }
            if ($names !== []) {
                $groups[$group] = $names;
            }
        }

        return $groups;
    }

    /**
     * The words a page of $locale shows with $tools in use (tools()) and the version a choice made
     * on it answers: the website's newest published notice when its snapshot names these tools,
     * otherwise the platform's version of the same words with these tools. The words are the
     * website's newest own parts over the default words, or the default words alone. One query.
     *
     * @param  array<string, list<string>>  $tools
     * @return array{version: string, text: array<string, string>}
     */
    public function shown(string $locale, array $tools): array
    {
        $page = $this->page($locale, $tools);

        return ['version' => $page['version'], 'text' => $page['text']];
    }

    /**
     * The notice a visitor's choice of $locale under $version answers, or null when it answers none:
     *  - what a page of $locale shows now (shown()) when $version is its version: the website's
     *    published notice, or the platform's, recorded now when it is new and $locale is one of the
     *    website's public languages;
     *  - for a withdrawal (nothing granted), any notice of $locale under $version, so a visitor on a
     *    page opened before a newer notice can still take their consent back.
     */
    public function answered(string $locale, string $version, bool $withdrawal): ?ConsentNotice
    {
        $tools = $this->tools();
        $page = $this->page($locale, $tools);
        if ($page['version'] === $version) {
            return $page['notice'] ?? $this->ensure($locale, $version, self::snapshot($page['text'], $tools));
        }
        if (! $withdrawal) {
            return null;
        }

        /** @var ConsentNotice|null */
        return ConsentNotice::query()
            ->select(['id', 'site_id', 'locale', 'version', 'created_at'])
            ->where('locale', $locale)
            ->where('version', $version)
            ->first();
    }

    /**
     * The newest notice of $locale the website published itself (never one of the platform's), or
     * null: the words its pages lay over the defaults.
     */
    public function current(string $locale): ?ConsentNotice
    {
        if (preg_match(self::LOCALE, $locale) !== 1) {
            return null;
        }

        /** @var ConsentNotice|null */
        return ConsentNotice::query()
            ->select(['id', 'site_id', 'locale', 'version', 'text', 'created_at'])
            ->where('locale', $locale)
            ->where('version', 'not like', self::DEFAULT_PREFIX.'%')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * What a page of $locale shows with $tools, and the published notice that holds exactly that
     * (null when it is the platform's version).
     *
     * One exception to «a version names everything shown»: a notice published before a part existed
     * (`accept_all`, `saved_all`, `saved_choice`) does not hold that part. The page fills it (the
     * dialog's accept word from the notice's own `accept`, the lines said after a choice from today's
     * default words) and keeps the notice's version, so its visitors are not asked again over words
     * that do not change what they agreed to. Publishing again puts the part in the snapshot.
     *
     * @param  array<string, list<string>>  $tools
     * @return array{version: string, text: array<string, string>, notice: ConsentNotice|null}
     */
    private function page(string $locale, array $tools): array
    {
        $own = $this->current($locale);
        $words = self::words(self::defaultText($locale), $own === null ? [] : self::withDialogAccept($own->text));
        if ($own !== null && self::sameTools($own->text['tools'] ?? [], $tools)) {
            return ['version' => $own->version, 'text' => $words, 'notice' => $own];
        }

        return ['version' => self::versionOf($words, $tools), 'text' => $words, 'notice' => null];
    }

    /**
     * Records the platform's version $version of $locale with $snapshot, once, and returns it; null
     * for a language visitors cannot open on this website. The snapshot is built from the
     * translations and the website's own rows, never from the request. Pages already show it, so no
     * cached page is purged for it.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function ensure(string $locale, string $version, array $snapshot): ?ConsentNotice
    {
        if (! $this->locales->isPublic($locale)) {
            return null;
        }
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->pause->during(fn () => DB::insert(
            'insert into consent_notices (site_id, locale, version, text) values (?, ?, ?, ?::jsonb) on conflict (site_id, locale, version) do nothing',
            [app(CurrentSite::class)->id(), $locale, $version, $json],
        ));

        /** @var ConsentNotice|null */
        return ConsentNotice::query()
            ->select(['id', 'site_id', 'locale', 'version', 'created_at'])
            ->where('locale', $locale)
            ->where('version', $version)
            ->first();
    }

    /**
     * A published text that names one accept button (`accept` alone, no `accept_all`) said it on the bar
     * and in the dialog alike: the dialog keeps that word.
     *
     * @param  array<mixed>  $own
     * @return array<mixed>
     */
    private static function withDialogAccept(array $own): array
    {
        return isset($own['accept']) ? $own + ['accept_all' => $own['accept']] : $own;
    }

    /**
     * $own's non-blank parts laid over $default (a part of spaces only, of any keyboard, is blank).
     *
     * @param  array<string, string>  $default
     * @param  array<mixed>  $own
     * @return array<string, string>
     */
    private static function words(array $default, array $own): array
    {
        foreach (self::PARTS as $part) {
            $value = $own[$part] ?? null;
            if (is_string($value) && mb_trim($value) !== '') {
                $default[$part] = $value;
            }
        }

        return $default;
    }

    /**
     * Everything the banner shows: the words, and the tools in use.
     *
     * @param  array<string, string>  $words
     * @param  array<string, list<string>>  $tools
     * @return array<string, mixed>
     */
    private static function snapshot(array $words, array $tools): array
    {
        return [...$words, 'tools' => $tools];
    }

    /**
     * The platform's version label of $words with $tools.
     *
     * @param  array<string, string>  $words
     * @param  array<string, list<string>>  $tools
     */
    private static function versionOf(array $words, array $tools): string
    {
        $json = json_encode(self::snapshot($words, $tools), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return self::DEFAULT_PREFIX.substr(hash('sha256', $json), 0, 12);
    }

    /**
     * Whether a stored tool list (jsonb keeps its own key order) names exactly $tools.
     *
     * @param  array<string, list<string>>  $tools
     */
    private static function sameTools(mixed $stored, array $tools): bool
    {
        if (! is_array($stored)) {
            return false;
        }
        $ordered = [];
        foreach (array_keys(self::GROUPS) as $group) {
            if (array_key_exists($group, $stored)) {
                $ordered[$group] = $stored[$group];
            }
        }

        return count($ordered) === count($stored) && $ordered === $tools;
    }
}
