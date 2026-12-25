<?php

namespace App\Modules\Tenancy\Entitlement;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Defense-in-depth layer #1 (design.md §15.2): what the current site is entitled to,
 * checked BEFORE RBAC + RLS. Fail-closed — CurrentSite is resolved fresh each call, and no
 * context means no entitlement. A SCOPED binding: the module keys are remembered per site for one
 * request/job (the admin nav and the page ask the same question) and flushed with it under Octane.
 *
 * Which plan: a feature one website holds is read from the plan the website carries
 * (`sites.plan_id`), else, while it carries none yet, from its customer's (`tenants.plan_id`). A
 * feature of the whole customer (`scope` tenant: the AI words, how many websites) is read from the
 * customer's plan alone. ChangeCustomerPlan and ProvisionSite keep every website on its customer's
 * plan, so the two agree, except a website that stands apart: one paying for a plan of its own, which
 * carries that plan (SetSitePlan), or one left on the free plan until it is paid for (SitePlanHolder); the fallback covers a website the release backfill has not reached.
 *
 * A pooled feature (FeatureRegistry `pooled`: the AI words) is the customer's sum over its active
 * websites, read in one statement (poolExpression()): a plan whose switch (FeatureRegistry::AI_PER_WEBSITE)
 * is on adds its value for each active website on it; every other plan adds its value once, however many
 * websites carry it (the plans from before the catalog, the trial). With no active website, the customer's
 * own plan counts once. A customer whose websites all carry its own plan from before the catalog keeps
 * exactly its number.
 */
final class Entitlement
{
    /** The customer of a website that is not in the trash, for poolExpression(). */
    private const string CUSTOMER_OF_SITE = '(select cur.tenant_id from sites cur where cur.id = ? and cur.deleted_at is null)';

    /** Content languages a site may have switched on, its default included (plan or own value). */
    public const string LOCALES_MAX = 'locales.max';

    /** Languages bought for one website, added on top of LOCALES_MAX (only what the customer pays for). */
    public const string LOCALES_EXTRA = 'locales.extra';

    /** Languages staff give one website for free, added on top of LOCALES_MAX and LOCALES_EXTRA. */
    public const string LOCALES_GIFT = 'locales.gift';

    /** @var array<int, list<string>> entitledModuleKeys() per site id, for this request only */
    private array $moduleKeys = [];

    public function moduleEnabled(string $moduleKey): bool
    {
        // SiteModule is BelongsToSite — the query is auto-scoped to the current site
        // (and fail-closed to zero rows when there is no site context).
        return SiteModule::query()
            ->where('module_key', $moduleKey)
            ->where('enabled', true)
            ->exists();
    }

    /**
     * The module keys the current site may surface in the admin nav: the keys its
     * site_type grants (design.md §15.2) ∪ any enabled per-site site_modules override.
     * Fail-closed: no resolved site → no entitlement.
     *
     * @return list<string>
     */
    public function entitledModuleKeys(): array
    {
        $current = app(CurrentSite::class);

        if (! $current->hasId()) {
            return [];
        }

        return $this->moduleKeys[$current->id()] ??= $this->resolveModuleKeys($current->id());
    }

    /** @return list<string> */
    private function resolveModuleKeys(int $siteId): array
    {
        // One JOIN for the site_type key — not with('siteType') (which is 2 queries) — so the
        // whole resolution is a flat 2 queries (this + the override pluck) on the admin-nav hot
        // path, staying within the query budget without needing a cache.
        $typeKey = Site::query()
            ->whereKey($siteId)
            ->join('site_types', 'sites.site_type_id', '=', 'site_types.id')
            ->value('site_types.key');

        $fromType = is_string($typeKey) ? ModuleCatalog::modulesFor($typeKey) : [];

        // BelongsToSite auto-scopes the override query to the current site — it never
        // leaks another tenant's enabled modules.
        /** @var list<string> $fromOverride */
        $fromOverride = SiteModule::query()->where('enabled', true)->pluck('module_key')->all();

        return array_values(array_unique([...$fromType, ...$fromOverride]));
    }

    /**
     * Is a boolean feature granted to the current site? Resolves a per-site override first, then
     * its plan's grant, then the registry default (fail-closed: unknown/ungranted → false).
     */
    public function featureEnabled(string $key): bool
    {
        return (bool) $this->featureValue($key);
    }

    /**
     * The resolved value of a feature for the current site — a boolean grant or a numeric limit,
     * coerced to the kind the FeatureRegistry declares. Resolution order:
     *   per-site override (site_features, RLS-scoped) → the plan's grant (plan_features: the
     *   website's plan, or the customer's for a customer-wide feature) → registry default.
     *   No site context → the registry default (fail-closed baseline).
     */
    public function featureValue(string $key): bool|int
    {
        $current = app(CurrentSite::class);

        if (! $current->hasId()) {
            return FeatureRegistry::default($key);
        }

        if (FeatureRegistry::pooled($key) !== null) {
            return $this->pooledValue($key, false, $current->id());
        }

        // A per-site override wins over the plan (BelongsToSite scopes it to the current site) —
        // for a feature one website can hold. A customer-wide one is the plan's alone, whatever a
        // stray override row says.
        if (! self::customerWide($key)) {
            $override = SiteFeature::query()->where('feature_key', $key)->first();
            if ($override !== null) {
                return $this->coerce($override->value, $key);
            }
        }

        // A feature no plan carries is the website's own value alone: a stray plan row never changes it.
        if (FeatureRegistry::siteOnly($key)) {
            return FeatureRegistry::default($key);
        }

        return $this->planValue($this->planIdOf($current->id(), $key), $key);
    }

    /**
     * How many content languages the current site may have switched on, its default included: what
     * `locales.max` gives it (its own value, else its plan's) plus the languages bought for it alone
     * (`locales.extra`) plus the ones staff gave it (`locales.gift`). Both add to the plan, never replace
     * it, so they stay when the customer changes plan, and the gift stays when the paid plan stops. Same
     * queries as featureValue('locales.max'): the three own values in one read. No site context → the
     * registry defaults.
     */
    public function localeLimit(): int
    {
        $current = app(CurrentSite::class);

        if (! $current->hasId()) {
            return self::localeLimitOf(
                (int) FeatureRegistry::default(self::LOCALES_MAX),
                (int) FeatureRegistry::default(self::LOCALES_EXTRA),
                (int) FeatureRegistry::default(self::LOCALES_GIFT),
            );
        }

        // BelongsToSite scopes the read to the current site.
        $own = SiteFeature::query()->whereIn('feature_key', [self::LOCALES_MAX, self::LOCALES_EXTRA, self::LOCALES_GIFT])
            ->get(['feature_key', 'value'])->keyBy('feature_key');

        $max = $own->has(self::LOCALES_MAX)
            ? $this->coerce($own->get(self::LOCALES_MAX)?->value, self::LOCALES_MAX)
            : $this->planValue($this->planIdOf($current->id(), self::LOCALES_MAX), self::LOCALES_MAX);
        $added = [];
        foreach ([self::LOCALES_EXTRA, self::LOCALES_GIFT] as $key) {
            $added[$key] = (int) ($own->has($key) ? $this->coerce($own->get($key)?->value, $key) : FeatureRegistry::default($key));
        }

        return self::localeLimitOf((int) $max, $added[self::LOCALES_EXTRA], $added[self::LOCALES_GIFT]);
    }

    /**
     * The language limit from its three parts: at least the default language, plus the bought ones, plus
     * the ones given (never fewer than none of either). The one sum every reader of the limit uses
     * (localeLimit(), the plan-change preview, the «Tính năng» tab), so none can leave a part out.
     */
    public static function localeLimitOf(int $max, int $extra, int $gift): int
    {
        return max(1, $max) + max(0, $extra) + max(0, $gift);
    }

    /**
     * The plan $key is read from for the site, or null: the one the website carries, else its
     * customer's (customerWide(): the customer's alone). One query, as before the website carried a
     * plan. sites/tenants are global (D6) so this join is context-free; a website in the trash
     * answers null (Site's soft-delete scope).
     */
    private function planIdOf(int $siteId, string $key): mixed
    {
        return Site::query()
            ->whereKey($siteId)
            ->join('tenants', 'sites.tenant_id', '=', 'tenants.id')
            ->selectRaw(self::customerWide($key) ? 'tenants.plan_id' : 'coalesce(sites.plan_id, tenants.plan_id) as plan_id')
            ->value('plan_id');
    }

    /** Whether $key belongs to the whole customer (`scope` tenant) rather than to one website. */
    private static function customerWide(string $key): bool
    {
        return (FeatureRegistry::all()[$key]['scope'] ?? 'site') !== 'site';
    }

    /**
     * The value a customer's plan gives a feature, with no website involved — for a customer-wide
     * limit checked before the customer's next website exists (`sites.max`). Resolution order:
     * the tenant's plan grant (plan_features) → registry default. tenants/plans are global (D6),
     * so this needs no site context; plan_id may be null (no plan) → the default.
     */
    public function tenantFeatureValue(int $tenantId, string $key): bool|int
    {
        if (FeatureRegistry::pooled($key) !== null) {
            return $this->pooledValue($key, true, $tenantId);
        }

        return $this->planValue(Tenant::query()->whereKey($tenantId)->value('plan_id'), $key);
    }

    /**
     * featureValue() as one SQL expression, for a caller that reads a limit in the same statement as
     * its own counts (users.max, read with the website's headcount under one lock). The resolution
     * order is featureValue()'s: the current site's override (a feature one website can hold), else
     * its plan's grant (the website's, else its customer's; the customer's for a customer-wide
     * feature) — a scalar jsonb subquery, NULL when neither holds a value (and for a
     * website in the trash, as Site's soft-delete scope makes featureValue() fall back to the
     * default). Pass what it yields to valueFrom(). The current site's id is bound explicitly; the
     * override's table is RLS-scoped to it as well.
     *
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     *
     * @throws LogicException no site context (featureValue() would answer the default)
     */
    public function featureValueExpression(string $key): array
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            throw new LogicException('A feature value is read in SQL only inside a site context.');
        }
        $siteId = $current->id();

        if (FeatureRegistry::pooled($key) !== null) {
            return self::poolExpression($key, self::CUSTOMER_OF_SITE, [$siteId]);
        }

        $customerWide = self::customerWide($key);
        $planOf = $customerWide ? 't.plan_id' : 'coalesce(s.plan_id, t.plan_id)';
        $plan = "select pf.value from sites s join tenants t on t.id = s.tenant_id
            join plan_features pf on pf.plan_id = {$planOf} and pf.feature_key = ?
            where s.id = ? and s.deleted_at is null";

        if ($customerWide) {
            return ["({$plan})", [$key, $siteId]];
        }

        if (FeatureRegistry::siteOnly($key)) {
            return ['(select sf.value from site_features sf where sf.site_id = ? and sf.feature_key = ?)', [$siteId, $key]];
        }

        return [
            "coalesce((select sf.value from site_features sf where sf.site_id = ? and sf.feature_key = ?), ({$plan}))",
            [$siteId, $key, $key, $siteId],
        ];
    }

    /**
     * A pooled feature of every customer a statement reads, as one SQL expression: tenantFeatureValue() for a
     * list on the console. $customer is the column that holds the customer's id, written in the code; the
     * answer is read with valueFrom().
     *
     * @param  literal-string  $customer
     * @return array{0: string, 1: list<int|string>}
     */
    public function pooledValueExpression(string $key, string $customer): array
    {
        if (FeatureRegistry::pooled($key) === null) {
            throw new LogicException("The feature {$key} is not one the customer's websites share.");
        }

        return self::poolExpression($key, $customer, []);
    }

    /**
     * The value featureValue() gives, from what featureValueExpression() yielded: the stored jsonb as
     * the database returns it (JSON text), or null for the registry default.
     */
    public function valueFrom(mixed $stored, string $key): bool|int
    {
        if ($stored === null) {
            return FeatureRegistry::default($key);
        }
        $value = is_string($stored) ? json_decode($stored, true) : $stored;

        // a pooled feature's expression is already the customer's sum of values each read as coerce()
        // reads them: it may pass LIMIT_MAX (several websites), so it is not held to it again
        if (FeatureRegistry::pooled($key) !== null && is_int($value)) {
            return $value;
        }

        return $this->coerce($value, $key);
    }

    /** A pooled feature's value for the customer of website $id (or of customer $id when $byCustomer): one statement. */
    private function pooledValue(string $key, bool $byCustomer, int $id): bool|int
    {
        [$sql, $bindings] = self::poolExpression($key, $byCustomer ? '?' : self::CUSTOMER_OF_SITE, [$id]);

        return $this->valueFrom(DB::scalar("select {$sql}", $bindings), $key);
    }

    /**
     * A pooled feature (FeatureRegistry `pooled`) as one scalar SQL expression: the customer's sum, a
     * bigint, or NULL (the registry default) when there is no such customer — or, read through a
     * website (CUSTOMER_OF_SITE), when that website is in the trash, as featureValue() reads a trashed website.
     *
     * A website's plan is the one it carries, else its customer's (as featureValue() reads it); a plan's
     * value is its grant, else the default. The customer's active websites (status `active`, not in the
     * trash) are grouped by that plan, so each distinct plan is looked up once, and:
     *  - a plan whose per-website switch (the key `pooled` names) is exactly true adds its value once
     *    for each active website on it;
     *  - any other plan adds its value ONCE, however many websites carry it (no plan: the default, once).
     * With no active website at all (every one being made, suspended or archived), the customer's own
     * plan counts once, as before the pool. Otherwise the customer's own plan adds nothing of its own: it
     * counts only through the websites that carry it.
     * Billing switches it on for every plan it builds from the sales catalog except the trial; a plan
     * from before the catalog leaves it off, so a customer whose websites all carry its own such plan
     * gets exactly what that plan gave before the pool.
     *
     * Reads only Tenancy's own platform-wide (D6) tables: sites, tenants, plan_features. The customer is
     * the only key, bound here; its websites are read through sites_tenant_id_live_index, each distinct
     * plan's two values in one plan_features_pkey probe. Each stored value is read as coerce() reads it
     * (limitSql()); the sum is taken in numeric and held within bigint.
     *
     * @param  literal-string  $customer  the customer's id in SQL; $ids are what it binds
     * @param  list<int>  $ids
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    private static function poolExpression(string $key, string $customer, array $ids): array
    {
        $default = (int) FeatureRegistry::default($key);
        $switch = (string) FeatureRegistry::pooled($key);
        $value = self::limitSql('pf.value');

        $sql = "(select case
                when sum(g.websites) is null then coalesce(
                    (select {$value} from plan_features pf where pf.plan_id = t.plan_id and pf.feature_key = ?), ?::bigint)
                else least(sum(case when g.per_website then g.amount::numeric * g.websites else g.amount end), 9223372036854775807)::bigint
            end
            from tenants t
            left join lateral (
                select p.websites, coalesce(f.amount, ?::bigint) as amount, coalesce(f.per_website, false) as per_website
                from (
                    select coalesce(s.plan_id, t.plan_id) as plan_id, count(*) as websites
                    from sites s
                    where s.tenant_id = t.id and s.status = 'active' and s.deleted_at is null
                    group by 1
                ) p
                cross join lateral (
                    select max({$value}) filter (where pf.feature_key = ?) as amount,
                        bool_or(pf.value = 'true'::jsonb) filter (where pf.feature_key = ?) as per_website
                    from plan_features pf
                    where pf.plan_id = p.plan_id and pf.feature_key in (?, ?)
                ) f
            ) g on true
            where t.id = {$customer}
            group by t.id)";

        return [$sql, [$key, $default, $default, $key, $switch, $key, $switch, ...$ids]];
    }

    /**
     * A stored limit (the jsonb $json) read in SQL exactly as coerce() reads it, a bigint: a JSON number,
     * or a string PHP takes as a number (is_numeric: optional spaces, sign, digits, a point, an exponent),
     * taken through a double as PHP takes it and held within 0…LIMIT_MAX; anything else 0. A value below
     * one half is 0 (no double can underflow), and a string past numeric's exponent range is LIMIT_MAX
     * when it is a positive number, else 0. Every pattern avoids `?`, which would read as a binding.
     */
    private static function limitSql(string $json): string
    {
        $max = FeatureRegistry::LIMIT_MAX;
        $space = '[ \t\n\r\v\f]*';
        $numeric = "^{$space}[+-]{0,1}([0-9]+(\\.[0-9]*){0,1}|\\.[0-9]+)([eE][+-]{0,1}[0-9]+){0,1}{$space}\$";
        $huge = "^{$space}[+]{0,1}[0-9.]*[1-9][0-9.]*[eE][+]{0,1}[0-9]";
        $held = static fn (string $n): string => "case when {$n} < 0.5 then 0 else trunc(least(least({$n}, {$max} + 1)::float8, {$max}))::bigint end";
        $text = "({$json} #>> '{}')";

        return "case jsonb_typeof({$json})
            when 'number' then {$held("({$json})::numeric")}
            when 'string' then case
                when {$text} !~ '{$numeric}' then 0
                when pg_input_is_valid({$text}, 'numeric') then {$held("{$text}::numeric")}
                when {$text} ~ '{$huge}' then {$max}
                else 0 end
            else 0 end";
    }

    /** What plan $planId grants for $key, or the registry default when no plan or no grant. */
    private function planValue(mixed $planId, string $key): bool|int
    {
        if ($planId !== null) {
            $grant = PlanFeature::query()->where('plan_id', $planId)->where('feature_key', $key)->first();
            if ($grant !== null) {
                return $this->coerce($grant->value, $key);
            }
        }

        return FeatureRegistry::default($key);
    }

    /**
     * Coerce a stored jsonb value to the feature's declared kind (FeatureRegistry::read(): a limit held
     * within 0…LIMIT_MAX, a switch its truth value). limitSql() is this rule in SQL.
     */
    private function coerce(mixed $value, string $key): bool|int
    {
        return FeatureRegistry::read($value, $key);
    }

    public function siteIsActive(): bool
    {
        return $this->siteStatus() === 'active';
    }

    /**
     * The current site's lifecycle status (provisioning · active · suspended · archived), so the
     * storefront can tell a visitor which of them keeps the site closed. Fail-closed: null with no
     * resolved site or no row, which no caller reads as open.
     */
    public function siteStatus(): ?string
    {
        $current = app(CurrentSite::class);

        if (! $current->hasId()) {
            return null;
        }

        $status = Site::query()->whereKey($current->id())->value('status');

        return is_string($status) ? $status : null;
    }
}
