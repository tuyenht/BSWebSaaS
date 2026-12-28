<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Plans;

use App\Modules\Admin\Support\Sites\SiteFeatureRows;
use App\Modules\Admin\Support\Sites\SiteUsage;
use App\Modules\Billing\Support\PaidSitePlans;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainAllowance;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Whom a lower value in a plan's feature table touches (design 30, the line under a feature's row): the
 * customers and websites on the plan that already use more than the new value, or use a switch being
 * turned off. Read-only, and only for the features a website's usage is counted for (FEATURES).
 *
 * Who is on the plan follows Entitlement: `sites.max` belongs to the customer (`tenants.plan_id`), every
 * other feature here to the website (`sites.plan_id`, else its customer's plan). A website with its own
 * value for a feature keeps it, so the plan's change does not touch it. Websites and customers in the
 * trash never count, nor does an archived website, except toward `sites.max`, which counts websites
 * exactly as the limit itself does (SiteLimit::counted()).
 *
 * `tenants`, `sites`, `domains` and `subscriptions` are platform-wide, so the customers over `sites.max` and
 * the websites over `custom_domains.max` are found in one statement each, whatever the plan's size. The other
 * usage and the websites' own values live in tenant tables (RLS): each website is read inside its own
 * tenant context, one at a time, so at most $maxWebsites of them are read for one feature. For
 * `custom_domains.max` only the websites already found over the new limit are read (for their own value),
 * and the same most applies to them. Past it the feature gets no line: a part of the count is never shown
 * as the whole. So no line means «nobody, or too many to count», and never proves that nobody is touched;
 * only for `sites.max` does it mean nobody.
 *
 * A website's reading stays in the platform cache for CACHE_SECONDS under the plan and the website, so
 * typing in the table does not repeat it; which websites are on the plan is asked each time.
 *
 * The caller checks who may see this; the result names customers' websites and must not reach the browser
 * other than as the page's text.
 *
 * @phpstan-type Reading array{own: list<string>, extra: int, gift: int, used: array<string, int>}
 * @phpstan-type Found array{customers: int, sites: int, first: list<array{name: string, used: int}>}
 */
final readonly class PlanImpact
{
    /** The features a usage figure exists for (SiteFeatureRows). */
    public const array FEATURES = ['sites.max', 'custom_domains.max', 'locales.max', 'media.storage_mb', 'workflow.editorial', 'rbac.custom_roles'];

    /**
     * The most websites read one at a time for one feature. Each costs a few short statements in its own
     * tenant context, so 100 is a few hundred of them, once in CACHE_SECONDS: the most a page answering a
     * keystroke can carry.
     */
    public const int MAX_WEBSITES = 100;

    /** How many websites the line names before «…». */
    public const int NAMED = 3;

    public const int CACHE_SECONDS = 300;

    public function __construct(private Tenancy $tenancy, private int $maxWebsites = self::MAX_WEBSITES) {}

    /**
     * The line of each lowered feature that touches someone. Nothing is read when nothing was lowered. A
     * feature left out touches nobody, or (all but `sites.max`) more websites than can be read.
     *
     * @param  array<string, bool|int>  $lowered  feature → its new, lower value (false for a switch turned off)
     * @return array<string, string> feature → the sentence
     */
    public function lines(int $planId, array $lowered): array
    {
        $lowered = array_intersect_key($lowered, array_flip(self::FEATURES));
        $found = [];
        foreach (['sites.max' => $this->customersOver(...), 'custom_domains.max' => $this->domainsOver(...)] as $key => $over) {
            if (isset($lowered[$key])) {
                $found[$key] = $over($planId, (int) $lowered[$key]);
                unset($lowered[$key]);
            }
        }
        if ($lowered !== []) {
            $found += $this->websitesOver($planId, $lowered);
        }

        $lines = [];
        foreach ($found as $key => $hit) {
            if ($hit !== null && $hit['customers'] > 0) {
                $lines[$key] = self::sentence($key, $hit);
            }
        }

        return $lines;
    }

    /**
     * The customers on the plan with more websites counting toward `sites.max` than $limit, in one
     * statement: SiteLimit::counted() for all of them at once, through the one SQL form of its rule.
     *
     * @return Found
     */
    private function customersOver(int $planId, int $limit): array
    {
        /** @var literal-string&non-falsy-string $counted Billing's own SQL, built from its constants alone */
        $counted = 'not '.PaidSitePlans::held('s', PaidSitePlans::OUTSIDE_LIMIT);
        $over = DB::table('tenants as t')->join('sites as s', 's.tenant_id', '=', 't.id')
            ->where('t.plan_id', $planId)->whereNull('t.deleted_at')->whereNull('s.deleted_at')
            ->whereRaw($counted)
            ->groupBy('t.id', 't.name')->havingRaw('count(*) > ?', [$limit])
            ->select(['t.id', 't.name'])->selectRaw('count(*) as websites');
        $rows = DB::query()->fromSub($over, 'o')->orderBy('o.id')->limit(self::NAMED)
            ->select(['o.name', 'o.websites'])->selectRaw('count(*) over () as customers, (sum(o.websites) over ())::bigint as total')->get();

        $first = [];
        foreach ($rows as $row) {
            $first[] = ['name' => Cast::string($row->name), 'used' => Cast::int($row->websites)];
        }
        $any = $rows->first();

        return ['customers' => Cast::int($any->customers ?? null), 'sites' => Cast::int($any->total ?? null), 'first' => $first];
    }

    /**
     * The websites on the plan whose own domain names count for more than $limit (DomainAllowance) and that
     * have no value of their own for it; null when more than $maxWebsites are over, as their own values
     * cannot all be read.
     *
     * @return Found|null
     */
    private function domainsOver(int $planId, int $limit): ?array
    {
        $counted = DB::table('domains as d')->whereColumn('d.site_id', 'w.id')->where('d.kind', 'custom')
            ->selectRaw(DomainAllowance::usedSql('d.hostname', 'd.is_primary').' as used');
        $sites = $this->websites($planId)->joinLateral($counted, 'n')->where('n.used', '>', $limit)
            ->addSelect('n.used')->limit($this->maxWebsites + 1)->get();
        if ($sites->count() > $this->maxWebsites) {
            return null;
        }

        $readings = $this->readings($planId, self::ids($sites->all()));
        $hits = [];
        foreach ($sites as $site) {
            if (! in_array('custom_domains.max', $readings[Cast::int($site->id)]['own'], true)) {
                $hits[] = ['customer' => Cast::int($site->customer_id), 'name' => Cast::string($site->name), 'used' => Cast::int($site->used)];
            }
        }

        return self::found($hits);
    }

    /**
     * The websites on the plan over each of $lowered, features counted in the websites' own tables; null
     * for all of them when the plan has more than $maxWebsites websites.
     *
     * @param  array<string, bool|int>  $lowered
     * @return array<string, Found|null>
     */
    private function websitesOver(int $planId, array $lowered): array
    {
        $sites = $this->websites($planId)->limit($this->maxWebsites + 1)->get();
        if ($sites->count() > $this->maxWebsites) {
            return array_fill_keys(array_keys($lowered), null);
        }

        $readings = $this->readings($planId, self::ids($sites->all()));
        $out = [];
        foreach ($lowered as $key => $value) {
            $hits = [];
            foreach ($sites as $site) {
                $reading = $readings[Cast::int($site->id)];
                $used = $reading['used'][$key] ?? 0;
                // the languages bought for the website and given to it stay on top of any plan
                $limit = $key === 'locales.max' ? Entitlement::localeLimitOf((int) $value, $reading['extra'], $reading['gift']) : (int) $value;
                if (! in_array($key, $reading['own'], true) && $used > $limit) {
                    $hits[] = ['customer' => Cast::int($site->customer_id), 'name' => Cast::string($site->name), 'used' => $used];
                }
            }
            $out[$key] = self::found($hits);
        }

        return $out;
    }

    /**
     * The live websites whose features come from the plan, oldest first (id, name, customer_id): the ones
     * carrying it, and the ones carrying none whose customer is on it, each through its own index.
     */
    private function websites(int $planId): Builder
    {
        $live = fn (): Builder => DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->whereNull('s.deleted_at')->whereNull('t.deleted_at')->where('s.status', '<>', 'archived')
            ->select(['s.id', 's.name', 's.tenant_id as customer_id']);

        return DB::query()->fromSub(
            $live()->where('s.plan_id', $planId)->unionAll($live()->whereNull('s.plan_id')->where('t.plan_id', $planId)),
            'w',
        )->select(['w.id', 'w.name', 'w.customer_id'])->orderBy('w.id');
    }

    /**
     * What each website uses and which features it has its own value for: from the cache, else read inside
     * the website's own tenant context and stored at once, so a request cut short keeps what it read.
     *
     * @param  list<int>  $siteIds
     * @return array<int, Reading>
     */
    private function readings(int $planId, array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }
        $keys = [];
        foreach ($siteIds as $id) {
            $keys[$id] = "admin:plans:usage:v1:{$planId}:{$id}";
        }
        $stored = Cache::many(array_values($keys));

        $readings = [];
        foreach ($keys as $id => $key) {
            $reading = $stored[$key] ?? null;
            if (is_array($reading)) {
                $readings[$id] = [
                    'own' => Cast::strings($reading['own'] ?? []),
                    'extra' => Cast::int($reading['extra'] ?? null),
                    'gift' => Cast::int($reading['gift'] ?? null),
                    'used' => self::counts(Cast::arr($reading['used'] ?? [])),
                ];
            } else {
                $readings[$id] = $this->read($id);
                Cache::put($key, $readings[$id], self::CACHE_SECONDS);
            }
        }

        return $readings;
    }

    /** @return Reading */
    private function read(int $siteId): array
    {
        [$row, $bytes] = $this->tenancy->enter($siteId, fn (): array => [
            SiteUsage::query($siteId)->first(),
            app(MediaStorage::class)->usage()['used'],
        ]);
        $own = SiteUsage::own($row);
        [$extra, $gift] = SiteUsage::addedLocales($own);

        return ['own' => array_map(strval(...), array_keys($own)), 'extra' => $extra, 'gift' => $gift, 'used' => SiteUsage::used($row, $bytes)];
    }

    /**
     * @param  array<array-key, mixed>  $used
     * @return array<string, int>
     */
    private static function counts(array $used): array
    {
        $counts = [];
        foreach ($used as $key => $n) {
            $counts[(string) $key] = Cast::int($n);
        }

        return $counts;
    }

    /**
     * @param  array<array-key, object>  $rows
     * @return list<int>
     */
    private static function ids(array $rows): array
    {
        return array_values(array_map(static fn (object $row): int => Cast::int($row->id ?? null), $rows));
    }

    /**
     * @param  list<array{customer: int, name: string, used: int}>  $hits  one per website
     * @return Found
     */
    private static function found(array $hits): array
    {
        return [
            'customers' => count(array_unique(array_column($hits, 'customer'))),
            'sites' => count($hits),
            'first' => array_map(static fn (array $hit): array => ['name' => $hit['name'], 'used' => $hit['used']], array_slice($hits, 0, self::NAMED)),
        ];
    }

    /** @param  Found  $hit */
    private static function sentence(string $key, array $hit): string
    {
        $named = array_map(static fn (array $one): string => $one['name'].' — '.SiteFeatureRows::usedText(['key' => $key, 'used' => $one['used']]), $hit['first']);
        // for the website limit each name is a customer, for the others a website
        $all = $key === SiteLimit::KEY ? $hit['customers'] : $hit['sites'];

        return Cast::string(__(PlanFeatureText::isLimit($key) ? 'admin.plans_impact_limit' : 'admin.plans_impact_switch', [
            'customers' => PlanFeatureText::number($hit['customers']),
            'sites' => PlanFeatureText::number($hit['sites']),
            'list' => implode('; ', $named).($all > count($named) ? '; …' : ''),
        ]));
    }
}
