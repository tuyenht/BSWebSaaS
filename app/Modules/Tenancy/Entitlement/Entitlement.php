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
 * plan, so the two agree; the fallback covers a website the release backfill has not reached.
 *
 * A pooled feature (FeatureRegistry `pooled`: the AI words) is the customer's sum over its websites,
 * read in one statement (poolExpression()): a plan whose switch (FeatureRegistry::AI_PER_WEBSITE) is on
 * adds its value for each active website on it; every other plan adds its value once, however many
 * websites carry it (the plans from before the catalog, the trial). A customer whose websites all carry
 * its own plan from before the catalog keeps exactly its number.
 */
final class Entitlement
{
    /** Content languages a site may have switched on, its default included (plan or own value). */
    public const string LOCALES_MAX = 'locales.max';

    /** Languages bought for one website, added on top of LOCALES_MAX. */
    public const string LOCALES_EXTRA = 'locales.extra';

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
     * (`locales.extra`). The bought ones add to the plan, never replace it, so they stay when the
     * customer changes plan. Same queries as featureValue('locales.max'): both own values in one read.
     * No site context → the registry defaults.
     */
    public function localeLimit(): int
    {
        $current = app(CurrentSite::class);

        if (! $current->hasId()) {
            return self::localeLimitOf((int) FeatureRegistry::default(self::LOCALES_MAX), (int) FeatureRegistry::default(self::LOCALES_EXTRA));
        }

        // BelongsToSite scopes the read to the current site.
        $own = SiteFeature::query()->whereIn('feature_key', [self::LOCALES_MAX, self::LOCALES_EXTRA])->get(['feature_key', 'value'])->keyBy('feature_key');

        $max = $own->has(self::LOCALES_MAX)
            ? $this->coerce($own->get(self::LOCALES_MAX)?->value, self::LOCALES_MAX)
            : $this->planValue($this->planIdOf($current->id(), self::LOCALES_MAX), self::LOCALES_MAX);
        $extra = $own->has(self::LOCALES_EXTRA)
            ? $this->coerce($own->get(self::LOCALES_EXTRA)?->value, self::LOCALES_EXTRA)
            : FeatureRegistry::default(self::LOCALES_EXTRA);

        return self::localeLimitOf((int) $max, (int) $extra);
    }

    /**
     * The language limit from its two parts: at least the default language, plus the bought ones
     * (never fewer than none). For a reader that already holds both values (a plan-change preview).
     */
    public static function localeLimitOf(int $max, int $extra): int
    {
        return max(1, $max) + max(0, $extra);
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
            return self::poolExpression($key, false, $siteId);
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
     * The value featureValue() gives, from what featureValueExpression() yielded: the stored jsonb as
     * the database returns it (JSON text), or null for the registry default.
     */
    public function valueFrom(mixed $stored, string $key): bool|int
    {
        if ($stored === null) {
            return FeatureRegistry::default($key);
        }

        return $this->coerce(is_string($stored) ? json_decode($stored, true) : $stored, $key);
    }

    /** A pooled feature's value for the customer of website $id (or of customer $id when $byCustomer): one statement. */
    private function pooledValue(string $key, bool $byCustomer, int $id): bool|int
    {
        [$sql, $bindings] = self::poolExpression($key, $byCustomer, $id);

        return $this->valueFrom(DB::scalar("select {$sql}", $bindings), $key);
    }

    /**
     * A pooled feature (FeatureRegistry `pooled`) as one scalar SQL expression: the customer's sum, a
     * bigint, or NULL (the registry default) when there is no such customer — or, read through website
     * $id, when that website is in the trash, as featureValue() reads a trashed website.
     *
     * A website's plan is the one it carries, else its customer's (as featureValue() reads it). Of the
     * customer's active websites (status `active`, not in the trash):
     *  - each on a plan whose per-website switch (the key `pooled` names, true in plan_features) is on
     *    adds that plan's value (its grant, else the default);
     *  - every other plan among them, and the customer's own plan even with no active website on it,
     *    adds its value ONCE, however many websites carry it (no plan at all: the default, once).
     * Billing switches it on for every plan it builds from the sales catalog except the trial; a plan
     * from before the catalog leaves it off, so a customer whose websites all carry its own such plan
     * gets exactly what that plan gave before the pool.
     *
     * Reads only Tenancy's own platform-wide (D6) tables: sites, tenants, plan_features. The customer is
     * the only key, bound here; its websites are read through sites_tenant_id_live_index. A stored
     * value that is not a number counts 0, as coerce() reads it; a switch counts as on only when it is
     * exactly true (fail-safe: anything else counts once).
     *
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    private static function poolExpression(string $key, bool $byCustomer, int $id): array
    {
        $value = static fn (string $plan): string => "coalesce((select case when jsonb_typeof(pf.value) = 'number' then trunc(pf.value::numeric)::bigint else 0 end
            from plan_features pf where pf.plan_id = {$plan} and pf.feature_key = ?), ?::bigint)";
        $perWebsite = static fn (string $plan): string => "coalesce((select pf.value = 'true'::jsonb
            from plan_features pf where pf.plan_id = {$plan} and pf.feature_key = ?), false)";
        $customer = $byCustomer ? '?' : '(select cur.tenant_id from sites cur where cur.id = ? and cur.deleted_at is null)';
        $default = (int) FeatureRegistry::default($key);
        $switch = (string) FeatureRegistry::pooled($key);

        $sql = "(select coalesce(sum(m.amount), 0)::bigint
            from tenants t
            left join lateral (
                select {$value('coalesce(s.plan_id, t.plan_id)')} as amount
                from sites s
                where s.tenant_id = t.id and s.status = 'active' and s.deleted_at is null
                    and {$perWebsite('coalesce(s.plan_id, t.plan_id)')}
                union all
                select {$value('o.plan_id')}
                from (
                    select coalesce(s.plan_id, t.plan_id) as plan_id
                    from sites s
                    where s.tenant_id = t.id and s.status = 'active' and s.deleted_at is null
                    union
                    select t.plan_id
                ) o
                where not {$perWebsite('o.plan_id')}
            ) m on true
            where t.id = {$customer}
            group by t.id)";

        return [$sql, [$key, $default, $switch, $key, $default, $switch, $id]];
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

    /** Coerce a stored jsonb value to the feature's declared kind (boolean grant vs numeric limit). */
    private function coerce(mixed $value, string $key): bool|int
    {
        $kind = FeatureRegistry::all()[$key]['kind'] ?? 'boolean';

        if ($kind === 'limit') {
            return is_numeric($value) ? (int) $value : 0;
        }

        return (bool) $value;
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
