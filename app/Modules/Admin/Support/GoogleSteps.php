<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\SiteVerification;
use App\Modules\Theme\Theming\SiteSeo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * «Đưa website lên Google»: the short list of what puts a website on Google, shown on «Tổng quan»
 * and at the top of «Google & mạng xã hội». Four tasks:
 *   v — verify the website with Google Search Console: done once a Google code is saved and on in
 *       «Tích hợp & Theo dõi» (site_settings storefront / verification, SiteVerification);
 *   s — send the sitemap to Google, and g — see the website on Google: the member marks these;
 *   b — add the website to Bing (optional): done once a Bing code is saved and on there.
 * The member's marks and «Ẩn danh sách này» are kept per website (site_settings seo /
 * google_steps: {marks: {s: bool, g: bool}, hidden: bool}); the list may be put away only once
 * v, s and g are done, and comes back by itself if one of them is undone.
 *
 * What the list says, in order: the website runs only on the platform's address (no own domain
 * is its primary one) → «Cần tên miền riêng trước»; «Cho Google tìm thấy website» is off →
 * «Website đang ẩn với Google»; else the list. With «Tạo sitemap.xml tự động» off there is no
 * sitemap address to give, so the sitemap task keeps its words but shows no address to copy. Two reads: the three settings rows in one query
 * and the primary domain in another.
 */
final class GoogleSteps
{
    /** The tasks the member marks by hand. */
    public const array MARKABLE = ['s', 'g'];

    /** The three tasks that must be done before the list may be put away. */
    public const array MAIN = ['v', 's', 'g'];

    public const string GROUP = 'seo';

    public const string KEY = 'google_steps';

    /**
     * The list for the current website, read in a savepoint of the request's transaction: null when
     * it cannot be read (the screen says so and offers «Thử lại»).
     *
     * @return array{state: 'nodom'|'hidden'|'list', domain: string|null, sitemap: bool, done: array{v: bool, s: bool, g: bool, b: bool}, all: bool, n: int, put_away: bool, kept_away: bool}|null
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

        return route('admin.settings.domains');
    }

    /** Mark task $step (s or g) done or not done. */
    public function mark(string $step, bool $done): void
    {
        $this->write(static function (array $kept) use ($step, $done): array {
            $kept['marks'][$step] = $done;

            return $kept;
        });
    }

    /** Put the list away («Ẩn danh sách này») or bring it back. */
    public function putAway(bool $away): void
    {
        $this->write(static function (array $kept) use ($away): array {
            $kept['hidden'] = $away;

            return $kept;
        });
    }

    /**
     * Rewrite the kept marks under the row's lock. Only the admin reads them: no page a visitor sees
     * changes, so nothing is purged at the edge (site_settings is a public table to the purge hook).
     *
     * @param  callable(array{marks: array{s: bool, g: bool}, hidden: bool}): array<string, mixed>  $change
     */
    private function write(callable $change): void
    {
        app(EdgeCachePause::class)->during(static fn (): ?array => app(SettingsRepository::class)
            ->change(self::GROUP, self::KEY, static fn (?array $value): array => $change(self::stored($value))));
    }

    /**
     * @return array{state: 'nodom'|'hidden'|'list', domain: string|null, sitemap: bool, done: array{v: bool, s: bool, g: bool, b: bool}, all: bool, n: int, put_away: bool, kept_away: bool}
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

        // The primary domain, by the rule the website is served on (SiteResolver::primaryOf): verified and
        // not failing. Only one of the website's own counts; the platform's address is never on Google.
        $primary = Domain::query()
            ->where('site_id', app(CurrentSite::class)->id())
            ->where('is_primary', true)
            ->whereNotNull('verified_at')
            ->whereNull('failing_since')
            ->first(['hostname', 'kind']);
        $domain = $primary !== null && $primary->kind !== 'subdomain' ? $primary->hostname : null;

        $done = [
            'v' => in_array(SiteVerification::PROVIDERS['google']['meta'], $codes, true),
            's' => $kept['marks']['s'],
            'g' => $kept['marks']['g'],
            'b' => in_array(SiteVerification::PROVIDERS['bing']['meta'], $codes, true),
        ];
        $n = count(array_filter(self::MAIN, static fn (string $k): bool => $done[$k]));

        return self::withIndexable(['state' => 'list', 'domain' => $domain, 'sitemap' => $seo['sitemap'], 'done' => $done, 'all' => false, 'n' => $n, 'put_away' => false, 'kept_away' => $kept['hidden']], $seo['indexable']);
    }

    /**
     * The list as it reads with «Cho Google tìm thấy website» on or off (and, when given,
     * «Tạo sitemap.xml tự động»): the settings page follows its switches as they stand in the draft,
     * before they are saved.
     *
     * @param  array{state: 'nodom'|'hidden'|'list', domain: string|null, sitemap: bool, done: array{v: bool, s: bool, g: bool, b: bool}, all: bool, n: int, put_away: bool, kept_away: bool}  $read
     * @return array{state: 'nodom'|'hidden'|'list', domain: string|null, sitemap: bool, done: array{v: bool, s: bool, g: bool, b: bool}, all: bool, n: int, put_away: bool, kept_away: bool}
     */
    public static function withIndexable(array $read, bool $indexable, ?bool $sitemap = null): array
    {
        $read['sitemap'] = $sitemap ?? $read['sitemap'];
        $state = match (true) {
            $read['domain'] === null => 'nodom',
            ! $indexable => 'hidden',
            default => 'list',
        };
        $all = $state === 'list' && $read['n'] === count(self::MAIN);

        return ['state' => $state, 'all' => $all, 'put_away' => $all && $read['kept_away']] + $read;
    }

    /**
     * Any stored value in the checked shape (a missing or odd one reads as nothing marked).
     *
     * @return array{marks: array{s: bool, g: bool}, hidden: bool}
     */
    private static function stored(mixed $value): array
    {
        $value = Cast::arr($value);
        $marks = Cast::arr($value['marks'] ?? null);

        return [
            'marks' => ['s' => ($marks['s'] ?? false) === true, 'g' => ($marks['g'] ?? false) === true],
            'hidden' => ($value['hidden'] ?? false) === true,
        ];
    }
}
