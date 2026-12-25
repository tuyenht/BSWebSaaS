<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Overview;

use App\Modules\Admin\Support\Customers\CustomerDirectory;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Admin\Support\Sites\SiteNearLimits;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\Site;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The figures of the console's «Tổng quan». `tenants`, `sites` and `domains` are platform-wide tables (D6,
 * no RLS): the console reads across every customer by design, behind its own permissions, and never enters
 * a tenant context. The websites near a limit are kept in a tenant table, read through the one database
 * function that may look across it (sites_near_limit()). Five statements at most, whatever the number of
 * customers and websites, each kept in the cache for SECONDS and shared by everyone who may see it; a change
 * shows at the latest that much later.
 *
 * The caller checks who may see which figure: nothing here is filtered by permission.
 *
 * @phpstan-type Row array{ulid: string, site: string, customer: string, host: string, since: int}
 * @phpstan-type NearRow array{ulid: string, site: string, host: string, customer: string, customer_ulid: string, feature: string, used: int, limit: int}
 */
final readonly class PlatformOverview
{
    /** How long each figure is reused, the same as the customer list's own totals. */
    public const int SECONDS = CustomerDirectory::BASE_COUNTS_SECONDS;

    /** «Website mới»: the last 30 days, today included. */
    public const int NEW_DAYS = 30;

    /** The most websites listed in one group of «Cần chú ý»; the group's count is always the whole one. */
    public const int LISTED = 20;

    /** The domain groups of «Cần chú ý», in the board's order. */
    public const array DOMAIN_GROUPS = ['wait', 'broken', 'stopped'];

    public function __construct(private CustomerDirectory $customers, private SiteTime $time, private PlatformSettings $platform) {}

    /** @return array{all: int, active: int, suspended: int} */
    public function customers(): array
    {
        return $this->customers->baseCounts();
    }

    /**
     * The websites not in the trash by status, and those created in the last NEW_DAYS days: one GROUP BY.
     *
     * @return array<string, int> `all`, each of SiteDirectory::STATUSES, `new`
     */
    public function websites(): array
    {
        $from = $this->newSince();
        $read = $this->kept('websites:v1:'.$from->format('Ymd'), fn (): array => Site::query()->toBase()
            ->selectRaw('sites.status, count(*) as n, count(*) filter (where sites.created_at >= ?) as fresh', [$from->utc()->toIso8601String()])
            ->groupBy('sites.status')->get()
            ->map(fn (object $row): array => (array) $row)->all());

        $out = ['all' => 0] + array_fill_keys(SiteDirectory::STATUSES, 0) + ['new' => 0];
        foreach ($read as $row) {
            $row = Cast::arr($row);
            $n = Cast::int($row['n'] ?? 0);
            $status = Cast::string($row['status'] ?? '');
            if (in_array($status, SiteDirectory::STATUSES, true)) {
                $out[$status] += $n;
            }
            $out['all'] += $n;
            $out['new'] += Cast::int($row['fresh'] ?? 0);
        }

        return $out;
    }

    /** The first day counted in «Website mới», at its midnight in the console's clock. */
    public function newSince(): CarbonImmutable
    {
        return $this->time->now()->startOfDay()->subDays(self::NEW_DAYS - 1);
    }

    /**
     * The websites whose own domain name needs a look, each once, under its most urgent name, by the rule
     * of the website list's badge (SiteDirectory::domainState): no longer served, else failing its daily
     * check, else waiting to be pointed; a spelling that only redirects is not one. One pass over the
     * customers' own names, LISTED websites of each group kept: the longest waiting, the longest failing
     * and the most recently stopped.
     *
     * @return array<string, array{n: int, rows: list<Row>}> by DOMAIN_GROUPS, a group with no website left out
     */
    public function domains(): array
    {
        $read = $this->kept('domains:v2', fn (): array => array_map(fn (mixed $row): array => (array) $row, DB::select(<<<'SQL'
            with named as (
                select distinct on (d.site_id) d.site_id, d.hostname::text as host, d.state, d.since
                from (
                    select site_id, hostname, id,
                        case when failing_since is null then 'wait' when verified_at is null then 'stopped' else 'broken' end as state,
                        case when failing_since is null then 3 when verified_at is null then 1 else 2 end as urgency,
                        coalesce(failing_since, created_at, now()) as since
                    from domains
                    where kind = 'custom' and not is_redirect and (verified_at is null or failing_since is not null)
                ) as d
                order by d.site_id, d.urgency, case when d.state = 'stopped' then d.since end desc, d.since, d.id
            ), ranked as (
                select n.state, n.host, n.since, s.ulid, s.name as site, s.tenant_id,
                    row_number() over (partition by n.state order by case when n.state = 'stopped' then n.since end desc, n.since, n.site_id) as place,
                    count(*) over (partition by n.state) as total
                from named as n join sites as s on s.id = n.site_id and s.deleted_at is null
            )
            select r.state, r.total, r.ulid, r.site, r.host, coalesce(t.name, '') as customer, extract(epoch from r.since)::bigint as since
            from ranked as r left join tenants as t on t.id = r.tenant_id
            where r.place <= ?
            order by r.state, r.place
            SQL, [self::LISTED])));

        $found = [];
        foreach ($read as $row) {
            $row = Cast::arr($row);
            $state = Cast::string($row['state'] ?? '');
            $found[$state] ??= ['n' => Cast::int($row['total'] ?? 0), 'rows' => []];
            $found[$state]['rows'][] = [
                'ulid' => Cast::string($row['ulid'] ?? ''),
                'site' => Cast::string($row['site'] ?? ''),
                'customer' => Cast::string($row['customer'] ?? ''),
                'host' => Cast::string($row['host'] ?? ''),
                'since' => Cast::int($row['since'] ?? 0),
            ];
        }

        $out = [];
        foreach (self::DOMAIN_GROUPS as $state) {
            if (isset($found[$state])) {
                $out[$state] = $found[$state];
            }
        }

        return $out;
    }

    /**
     * The open websites that had used 80 % or more of a limit of their plan when they were last measured
     * (`sites:measure-limits`, every night; a use of one is never near), each once with its most used limit:
     * the LISTED most used ones, and how many there are. `host` is the name the website list shows, or the
     * website's code without one. `measured_at` is when the websites were last measured, in the console's
     * clock; null before the first measuring of them all, whatever rows there are.
     *
     * @return array{n: int, rows: list<NearRow>, measured_at: CarbonImmutable|null}
     */
    public function nearLimits(): array
    {
        $kept = $this->kept('near:v2', fn (): array => [
            'at' => $this->platform->get(SiteNearLimits::MEASURED_GROUP, SiteNearLimits::MEASURED_KEY)['at'] ?? null,
            'rows' => array_map(fn (mixed $row): array => (array) $row, DB::select(<<<'SQL'
            select n.total, n.feature_key, n.used, n.limit_value, s.ulid, s.name as site, coalesce(d.hostname::text, s.code) as host,
                coalesce(t.name, '') as customer, coalesce(t.ulid, '') as customer_ulid
            from public.sites_near_limit(?::integer) with ordinality as n (site_id, feature_key, used, limit_value, total, place)
            join sites as s on s.id = n.site_id
            left join tenants as t on t.id = s.tenant_id
            left join lateral (
                select hostname from domains where domains.site_id = s.id order by domains.is_primary desc, domains.id limit 1
            ) as d on true
            order by n.place
            SQL, [self::LISTED])),
        ]);
        $at = Cast::string($kept['at'] ?? '');

        $total = 0;
        $rows = [];
        foreach (Cast::arr($kept['rows'] ?? []) as $row) {
            $row = Cast::arr($row);
            $total = Cast::int($row['total'] ?? 0);
            $rows[] = [
                'ulid' => Cast::string($row['ulid'] ?? ''),
                'site' => Cast::string($row['site'] ?? ''),
                'host' => Cast::string($row['host'] ?? ''),
                'customer' => Cast::string($row['customer'] ?? ''),
                'customer_ulid' => Cast::string($row['customer_ulid'] ?? ''),
                'feature' => Cast::string($row['feature_key'] ?? ''),
                'used' => Cast::int($row['used'] ?? 0),
                'limit' => Cast::int($row['limit_value'] ?? 0),
            ];
        }

        return ['n' => $total, 'rows' => $rows, 'measured_at' => $at === '' ? null : $this->time->forDisplay(CarbonImmutable::parse($at))];
    }

    /**
     * What $read yields, kept for SECONDS. A cache that does not answer costs a live read, not the page;
     * a failed database read is the caller's to show.
     *
     * @param  Closure(): array<array-key, mixed>  $read
     * @return array<array-key, mixed>
     */
    private function kept(string $key, Closure $read): array
    {
        try {
            return Cast::arr(Cache::remember('admin:overview:'.$key, self::SECONDS, $read));
        } catch (QueryException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return $read();
        }
    }
}
