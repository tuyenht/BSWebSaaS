<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Plans;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Domains\DomainGroups;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;

/**
 * The plan card of «Gói & mức dùng»: the current website's plan, how much of each limit it uses and which
 * switches the plan gives. Every value that holds is Entitlement's (the website's own value included) and
 * every use is counted as the code that refuses past the limit counts it: the media library's bytes
 * (MediaStorage), the switched-on languages against the plan's, bought and given ones (localeLimit()), the
 * website's own domain names (DomainGroups::used()).
 *
 * All of it is the current website's (explicit site id, and RLS where the table has it), except how many
 * trial websites its customer has (SiteLimit): a count only, never a name, read only while the website is on
 * the free plan (a paid plan is one website, so there is nothing to count) and when the caller asks for it
 * for a member who may read the customer's billing.
 *
 * Reads no price, no billing table, and none of the staff notes kept with a website's own values.
 */
final readonly class WebsitePlanUsage
{
    /** The switches the card lists, in the board's order: feature => [word key, icon]. */
    private const array SWITCHES = [
        'workflow.editorial' => ['workflow', 'ri-git-pull-request'],
        'rbac.custom_roles' => ['roles', 'ri-shield-user'],
    ];

    public function __construct(private Entitlement $entitlement, private MediaStorage $storage, private SiteLimit $sites, private DomainGroups $domains) {}

    /**
     * `plan` null: the website has no plan; `current` is its id, for the server's use, never for the page. A row's
     * `state`: null (room left), `low` (from 80 %), `full`, or `none` (the plan gives none of it).
     *
     * `words`: the AI words this plan gives this website alone, null when other websites share them.
     * `orders`: where the card leads to a further website while customers may order one themselves: `trial` in the
     * row of the customer's trial websites, `further` in a row of its own on a paid plan, null nowhere. Who of them
     * may is not asked here.
     *
     * @return array{plan: string|null, current: int|null, words: int|null, orders: 'trial'|'further'|null, limits: list<array{key: string, icon: string, text: string, pct: int, state: 'none'|'low'|'full'|null}>, switches: list<array{key: string, icon: string, on: bool}>}
     */
    public function read(bool $withWebsites): array
    {
        $siteId = app(CurrentSite::class)->id();
        $site = $this->site($siteId);
        $limits = [];

        $websites = $withWebsites && $site['trial'] && $site['customer'] !== null;
        if ($websites) {
            // one trial website of one is the rule, not a limit running out: never marked
            $limits[] = [...self::count('trial', 'ri-global', $this->sites->counted($site['customer']), $this->sites->max($site['customer'])), 'state' => null];
        }
        $bytes = $this->storage->usage();
        $share = MediaStorage::share($bytes['used'], $bytes['limit']);
        $limits[] = self::row('storage', 'ri-image-2', max(0, $bytes['used']), $bytes['limit'], $share['pct'], $share['warn'], $share['over'], $bytes['limit'] >= FeatureRegistry::LIMIT_MAX * 1024 * 1024, static fn (int $size): string => Bytes::ofPlan($size, max(0, $bytes['limit'])));
        $limits[] = self::count('locales', 'ri-translate-2', $site['locales'], $this->entitlement->localeLimit());

        $limits[] = self::count('domains', 'ri-links', $this->domains->used($siteId), $site['domains_max']);

        $switches = [];
        foreach (self::SWITCHES as $feature => [$key, $icon]) {
            $switches[] = ['key' => $key, 'icon' => $icon, 'on' => $site['switches'][$feature]];
        }

        $orders = match (true) {
            ! $site['ordering'] || $site['customer'] === null => null,
            $websites => 'trial',
            $site['current'] !== null && ! $site['trial'] => 'further',
            default => null,
        };

        return ['plan' => $site['plan'], 'current' => $site['current'], 'words' => $site['plan_words'], 'orders' => $orders, 'limits' => $limits, 'switches' => $switches];
    }

    /**
     * The website's customer, plan name, switched-on languages, domain limit and switches, and whether customers may order a
     * website themselves, in one statement.
     *
     * @return array{customer: int|null, plan: string|null, current: int|null, trial: bool, ordering: bool, plan_words: int|null, locales: int, domains_max: int, switches: array<string, bool>}
     */
    private function site(int $siteId): array
    {
        $features = ['custom_domains.max', ...array_keys(self::SWITCHES)];
        // the plan the website carries, else its customer's, as Entitlement reads a website's features
        $query = Site::query()->whereKey($siteId)
            ->join('tenants', 'tenants.id', '=', 'sites.tenant_id')
            ->leftJoin('plans', 'plans.id', '=', DB::raw('coalesce(sites.plan_id, tenants.plan_id)'))
            ->select(['sites.tenant_id as customer', 'plans.name as plan', 'plans.id as current', 'plans.is_free as trial'])
            ->selectSub(SiteLocale::query()->where('enabled', true)->selectRaw('count(*)'), 'locales')
            ->selectSub(CheckoutSwitch::on()->selectRaw('true'), 'ordering')
            // of this plan alone: Entitlement reads the words as the sum over the customer's websites
            ->selectRaw('(select pf.value from plan_features pf where pf.plan_id = plans.id and pf.feature_key = ?) as plan_words', [AiWordQuota::FEATURE])
            // a plan without the per-website switch gives its words once, to all of the customer's active websites
            ->selectRaw("(select count(*) from sites o where o.tenant_id = sites.tenant_id and o.status = 'active' and o.deleted_at is null) > 1
                and not exists (select 1 from plan_features pf where pf.plan_id = plans.id and pf.feature_key = ? and pf.value = 'true'::jsonb) as words_shared", [FeatureRegistry::pooled(AiWordQuota::FEATURE)]);
        foreach ($features as $i => $feature) {
            [$sql, $bindings] = $this->entitlement->featureValueExpression($feature);
            /** @var literal-string $select Entitlement's own SQL, every value in it bound */
            $select = "({$sql}) as feature_{$i}";
            $query->selectRaw($select, $bindings);
        }
        $row = (array) $query->toBase()->first();

        $values = [];
        foreach ($features as $i => $feature) {
            $values[$feature] = $this->entitlement->valueFrom($row['feature_'.$i] ?? null, $feature);
        }
        $domains = $values['custom_domains.max'];
        unset($values['custom_domains.max']);
        $plan = trim(Cast::string($row['plan'] ?? null));

        return [
            'customer' => isset($row['customer']) ? Cast::int($row['customer']) : null,
            'plan' => $plan === '' ? null : $plan,
            'current' => isset($row['current']) ? Cast::int($row['current']) : null,
            'trial' => Cast::bool($row['trial'] ?? null),
            'ordering' => Cast::bool($row['ordering'] ?? null),
            'plan_words' => Cast::bool($row['words_shared'] ?? null) ? null : (int) $this->entitlement->valueFrom($row['plan_words'] ?? null, AiWordQuota::FEATURE),
            'locales' => Cast::int($row['locales'] ?? null),
            'domains_max' => (int) $domains,
            'switches' => array_map(static fn (bool|int $value): bool => (bool) $value, $values),
        ];
    }

    /**
     * A limit counted in whole things. The percent is rounded down, so a row reads 100 only when it is full.
     *
     * @return array{key: string, icon: string, text: string, pct: int, state: 'none'|'low'|'full'|null}
     */
    private static function count(string $key, string $icon, int $used, int $limit): array
    {
        $pct = $limit > 0 ? min(100, (int) floor($used * 100 / $limit)) : 100;

        return self::row($key, $icon, $used, $limit, $pct, $pct >= MediaStorage::WARN_AT, $used >= $limit, $limit >= FeatureRegistry::LIMIT_MAX, PlanFeatureText::number(...));
    }

    /**
     * @param  bool  $any  the plan sets no limit: said in words
     * @param  callable(int): string  $format
     * @return array{key: string, icon: string, text: string, pct: int, state: 'none'|'low'|'full'|null}
     */
    private static function row(string $key, string $icon, int $used, int $limit, int $pct, bool $low, bool $full, bool $any, callable $format): array
    {
        $unused = $limit <= 0 && $used <= 0;

        return [
            'key' => $key,
            'icon' => $icon,
            // the real use, past the limit too; a dash only when the plan gives none and none is used
            'text' => $unused ? '—' : $format($used).' / '.($any ? Cast::string(__('admin.plans_value_unlimited')) : $format(max(0, $limit))),
            'pct' => $unused ? 0 : $pct,
            'state' => match (true) {
                $limit <= 0 => 'none',
                $full => 'full',
                $low => 'low',
                default => null,
            },
        ];
    }
}
