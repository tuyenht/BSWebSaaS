<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\SiteVerification;
use App\Modules\Theme\Theming\SiteSeo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * «Đưa website lên Google»: the short list of what puts a website on Google, shown on «Tổng quan»
 * and at the top of «Google & mạng xã hội». Its tasks:
 *   m — tell Google that the website changed its address: only for a website that moved from one
 *       domain name of its own to another (noteMove), and only while the old name is still its own,
 *       since Google's tool needs it to send visitors on. The member marks it, and the mark holds
 *       for the address Google was told of: a later change asks again;
 *   v — verify the website with Google Search Console: done once a Google code is saved and on in
 *       «Tích hợp & Theo dõi» (site_settings storefront / verification, SiteVerification);
 *   s — send the sitemap to Google, and g — see the website on Google: the member marks these;
 *   b — add the website to Bing (optional): done once a Bing code is saved and on there.
 * The member's marks and «Ẩn danh sách này» are kept per website (site_settings seo /
 * google_steps: {marks: {s: bool, g: bool}, hidden: bool, for?: hostname, moved?: {from: hostname,
 * at: ISO time in UTC, told?: hostname}}). The marks and «hidden» count only for the address they were
 * set on (`for`; a value kept without it counts for the current one); `moved` is there for a website
 * that moved, `told` being the address the member told Google of. The list may be put away only once
 * v, s, g and, while it shows, m are done, and comes back by itself if one of them is undone.
 *
 * What the list says, in order: the website runs only on the platform's address (no own domain
 * is its primary one) → «Cần tên miền riêng trước»; «Cho Google tìm thấy website» is off →
 * «Website đang ẩn với Google»; else the list. With «Tạo sitemap.xml tự động» off there is no
 * sitemap address to give: the sitemap task reads as not done (its mark is kept for when the
 * switch is on again) and asks for the switch instead. Two reads: the three settings rows in one
 * query, the website's own domains in another.
 *
 * @phpstan-type GoogleList array{state: 'nodom'|'hidden'|'list', domain: string|null, old: string|null, sitemap: bool, done: array{m: bool, v: bool, s: bool, g: bool, b: bool}, s_marked: bool, all: bool, n: int, t: int, put_away: bool, kept_away: bool}
 * @phpstan-type Kept array{marks: array{s: bool, g: bool}, hidden: bool, for?: string, moved?: array{from: string, at: string, told?: string}}
 */
final class GoogleSteps
{
    /** The tasks the member marks by hand. */
    public const array MARKABLE = ['m', 's', 'g'];

    /** The tasks that must be done before the list may be put away; m joins them while it shows. */
    public const array MAIN = ['v', 's', 'g'];

    public const string GROUP = 'seo';

    public const string KEY = 'google_steps';

    /**
     * The list for the current website, read in a savepoint of the request's transaction: null when
     * it cannot be read (the screen says so and offers «Thử lại»).
     *
     * @return GoogleList|null
     */
    public function read(): ?array
    {
        // Fail closed like the tenant scope: with no website resolved nothing is read (domains is a
        // platform table, so its query names the website itself).
        if (! app(CurrentSite::class)->hasId()) {
            return null;
        }

        try {
            return DB::transaction(fn (): array => $this->load());
        } catch (QueryException $e) {
            report($e);

            return null;
        }
    }

    /**
     * Where «Gắn tên miền» leads: the domains page, for a member who may add a name there on a
     * website that has the domains module; null otherwise (the state shows no button then).
     */
    public static function domainsLink(): ?string
    {
        if (! Gate::allows('domains.manage') || ! in_array('domains', app(Entitlement::class)->entitledModuleKeys(), true)) {
            return null;
        }

        return route('admin.settings.domains').'#add-domain';
    }

    /**
     * The Sitemaps page of the website's own property in Search Console. A website that carries a Google code was
     * verified by that code, which Google takes only for an address (`https://example.com/`); any other one is
     * opened as a whole domain, which is verified in its DNS and is named without `www.`.
     */
    public static function searchConsoleUrl(string $domain, bool $byCode): string
    {
        $property = $byCode ? 'https://'.$domain.'/' : 'sc-domain:'.DomainName::pairKey($domain);

        return 'https://search.google.com/search-console/sitemaps?resource_id='.rawurlencode($property);
    }

    /**
     * Mark task $step (one of MARKABLE) done or not done. $shown is the address the member's page
     * showed: when the website goes by another one meanwhile, nothing is marked for it.
     */
    public function mark(string $step, bool $done, ?string $shown = null): void
    {
        $this->write(static function (array $kept) use ($step, $done, $shown): array {
            ['primary' => $domain, 'others' => $others] = app(SiteDirectory::class)->ownDomainsOf(app(CurrentSite::class)->id());
            if ($shown !== null && ($domain === null || DomainName::pairKey($shown) !== DomainName::pairKey($domain))) {
                return $kept;
            }
            if ($step !== 'm') {
                $kept = self::on($kept, $domain);
                $kept['marks'][$step] = $done;

                return $kept;
            }
            $move = self::move($kept, $domain, $others);
            if ($move === null || $move['done'] === $done || ! isset($kept['moved'])) {
                return $kept;
            }
            $kept['moved'] = ['from' => $move['old'], 'at' => $kept['moved']['at']] + ($done ? ['told' => (string) $domain] : []);

            return $kept;
        });
    }

    /**
     * The website moved from its own domain $from to its own domain $to: Google is to be told, and what
     * was marked about the address it left (its sitemap, its results) is to be done again. The results
     * on Google are those of the address it was last told of, or, before the first telling, of the one
     * the move started from: that is the old address as long as it is the website's, and a return to
     * it leaves nothing to tell. Called inside the transaction of the change, with the site's row locked.
     */
    public function noteMove(string $from, string $to): void
    {
        $this->write(static function (array $kept) use ($from, $to): array {
            $fresh = ['marks' => ['s' => false, 'g' => false], 'hidden' => false];
            $known = $kept['moved']['told'] ?? $kept['moved']['from'] ?? null;
            if ($known !== null && DomainName::pairKey($known) === DomainName::pairKey($to)) {
                return $fresh;
            }
            if ($known !== null && in_array($known, app(SiteDirectory::class)->ownDomainsOf(app(CurrentSite::class)->id())['others'], true)) {
                $from = $known;
            }

            return $fresh + ['moved' => ['from' => $from, 'at' => now()->utc()->toIso8601ZuluString()]];
        });
    }

    /**
     * The move the member is asked to tell Google of, for the website's primary domain $domain and its
     * $others: the old address, and whether Google was told of $domain. Null when there is none, or its
     * old address is no longer the website's.
     *
     * @param  Kept  $kept
     * @param  list<string>  $others
     * @return array{old: string, done: bool}|null
     */
    private static function move(array $kept, ?string $domain, array $others): ?array
    {
        if (! isset($kept['moved']) || $domain === null) {
            return null;
        }
        $told = $kept['moved']['told'] ?? null;
        $done = $told !== null && DomainName::pairKey($told) === DomainName::pairKey($domain);
        $old = $done ? $kept['moved']['from'] : ($told ?? $kept['moved']['from']);

        return in_array($old, $others, true) && DomainName::pairKey($old) !== DomainName::pairKey($domain)
            ? ['old' => $old, 'done' => $done]
            : null;
    }

    /**
     * What is kept, as it counts for the address $domain: marks and «hidden» set on another address (a
     * website that came here by way of the platform's address) are not about this one.
     *
     * @param  Kept  $kept
     * @return Kept
     */
    private static function on(array $kept, ?string $domain): array
    {
        if ($domain === null) {
            return $kept;
        }
        if (isset($kept['for']) && DomainName::pairKey($kept['for']) !== DomainName::pairKey($domain)) {
            $kept['marks'] = ['s' => false, 'g' => false];
            $kept['hidden'] = false;
        }
        $kept['for'] = $domain;

        return $kept;
    }

    /** Put the list away («Ẩn danh sách này») or bring it back. */
    public function putAway(bool $away): void
    {
        $this->write(static function (array $kept) use ($away): array {
            $kept = self::on($kept, app(SiteDirectory::class)->ownDomainsOf(app(CurrentSite::class)->id())['primary']);
            $kept['hidden'] = $away;

            return $kept;
        });
    }

    /**
     * Rewrite the kept marks under the row's lock. Only the admin reads them: no page a visitor sees
     * changes, so nothing is purged at the edge (site_settings is a public table to the purge hook).
     *
     * The site's row comes first, as in a change of its primary domain (SetPrimaryDomain, which calls
     * noteMove with that row locked): a first mark, whose new row refers to the site, and a move made at
     * the same moment then wait for each other in one order.
     *
     * @param  callable(Kept): array<string, mixed>  $change
     */
    private function write(callable $change): void
    {
        Site::query()->whereKey(app(CurrentSite::class)->id())->lock('for key share')->value('id');
        app(EdgeCachePause::class)->during(static fn (): ?array => app(SettingsRepository::class)
            ->change(self::GROUP, self::KEY, static fn (?array $value): array => $change(self::stored($value))));
    }

    /**
     * @return GoogleList
     */
    private function load(): array
    {
        $rows = SiteSetting::query()
            ->where(static function ($q): void {
                $q->where(static fn ($w) => $w->where('group_name', self::GROUP)->whereIn('key', ['config', self::KEY]))
                    ->orWhere(static fn ($w) => $w->where('group_name', 'storefront')->where('key', 'verification'));
            })
            ->get(['group_name', 'key', 'value']);
        $value = static fn (string $group, string $key): mixed => $rows->first(static fn (SiteSetting $row): bool => $row->group_name === $group && $row->key === $key)?->value;

        $seo = SiteSeo::normalize($value(self::GROUP, 'config'));
        $kept = self::stored($value(self::GROUP, self::KEY));
        $codes = array_column(SiteVerification::tags($value('storefront', 'verification')), 'name');

        // Only a domain of the website's own counts; the platform's address is never on Google.
        ['primary' => $domain, 'others' => $others] = app(SiteDirectory::class)->ownDomainsOf(app(CurrentSite::class)->id());
        $move = self::move($kept, $domain, $others);
        $kept = self::on($kept, $domain);

        $done = [
            'm' => $move['done'] ?? false,
            'v' => in_array(SiteVerification::PROVIDERS['google']['meta'], $codes, true),
            's' => $kept['marks']['s'],
            'g' => $kept['marks']['g'],
            'b' => in_array(SiteVerification::PROVIDERS['bing']['meta'], $codes, true),
        ];

        return self::withIndexable(['state' => 'list', 'domain' => $domain, 'old' => $move['old'] ?? null, 'sitemap' => $seo['sitemap'], 'done' => $done, 's_marked' => $done['s'], 'all' => false, 'n' => 0, 't' => 0, 'put_away' => false, 'kept_away' => $kept['hidden']], $seo['indexable']);
    }

    /**
     * The list as it reads with «Cho Google tìm thấy website» on or off (and, when given,
     * «Tạo sitemap.xml tự động»): the settings page follows its switches as they stand in the draft,
     * before they are saved.
     *
     * @param  GoogleList  $read
     * @return GoogleList
     */
    public static function withIndexable(array $read, bool $indexable, ?bool $sitemap = null): array
    {
        $read['sitemap'] = $sitemap ?? $read['sitemap'];
        // No sitemap, nothing to have sent: the mark counts only while the switch is on.
        $read['done']['s'] = $read['sitemap'] && $read['s_marked'];
        $main = $read['old'] !== null ? ['m', ...self::MAIN] : self::MAIN;
        $read['t'] = count($main);
        $read['n'] = count(array_filter($main, static fn (string $k): bool => $read['done'][$k]));
        $state = match (true) {
            $read['domain'] === null => 'nodom',
            ! $indexable => 'hidden',
            default => 'list',
        };
        $all = $state === 'list' && $read['n'] === $read['t'];

        return ['state' => $state, 'all' => $all, 'put_away' => $all && $read['kept_away']] + $read;
    }

    /**
     * Any stored value in the checked shape (a missing or odd one reads as nothing marked, and no move).
     *
     * @return Kept
     */
    private static function stored(mixed $value): array
    {
        $value = Cast::arr($value);
        $marks = Cast::arr($value['marks'] ?? null);

        $moved = Cast::arr($value['moved'] ?? null);
        $from = Cast::string($moved['from'] ?? null);

        $kept = [
            'marks' => ['s' => ($marks['s'] ?? false) === true, 'g' => ($marks['g'] ?? false) === true],
            'hidden' => ($value['hidden'] ?? false) === true,
        ];
        $for = Cast::string($value['for'] ?? null);
        if ($for !== '') {
            $kept['for'] = $for;
        }
        if ($from !== '') {
            $told = Cast::string($moved['told'] ?? null);
            $kept['moved'] = ['from' => $from, 'at' => Cast::string($moved['at'] ?? null)] + ($told !== '' ? ['told' => $told] : []);
        }

        return $kept;
    }
}
