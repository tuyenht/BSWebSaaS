<?php

declare(strict_types=1);

namespace App\Modules\Theme\Theming;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The site settings a storefront page reads — the `theme` group (design tokens), the
 * `storefront` group (header, footer, notice bar, the terms page the footer links), the `seo` group (SiteSeo), the `catalog` group (the
 * catalog mode and the contact page the product page's quote button follows), the site's time zone
 * (`general`/`timezone`, for how long the edge may keep the page) and its tracking settings
 * (`tracking`/`config`, the consent mode its tags start with; `tracking`/`consent_policy_page`, the
 * privacy page the website chose, PrivacyPolicyLink) — loaded in ONE query, which also
 * brings what the website's plan says about being found by search engines (`seo.indexable`, the free
 * trial's noindex: TrialRules::indexableExpression(), read back through plan()), the trial's footer line and
 * ad block (their two plan keys and the website's creation date, TrialNotices) and whether it may print
 * tracking code (`tracking.integrations`, which the extra embed code needs: SiteEmbedCode) — and
 * memoized per site for the request, so the tokens, the header, the footer and the page's search
 * settings share a single read. Registered scoped
 * (ThemeServiceProvider), so the memo is flushed between Octane requests; it is keyed by site
 * as well, and dropped whenever a setting is saved, so a write in the same request is seen.
 * No site context → no query, no values.
 */
final class StorefrontSettings
{
    /** @var list<string> */
    private const array GROUPS = ['theme', 'storefront', 'seo', 'catalog'];

    /** The `tracking` rows a page reads: the consent mode its tags start with, the privacy page its links point at. */
    private const array TRACKING_KEYS = ['config', 'consent_policy_page'];

    /** The group the plan's answer rides under in the memo: no setting has it (a group is never `_`-led). */
    private const string PLAN = '_plan';

    /** The plan feature the website's tracking tools and extra embed code need (Storefront's SiteIntegrations::FEATURE_INTEGRATIONS). */
    public const string INTEGRATIONS = 'tracking.integrations';

    /** The website's creation date as read with the plan's keys: the ad day counts from it. */
    public const string CREATED = 'site.created_at';

    /** @var array<int, array<string, array<string, mixed>>> site id → group → key → value */
    private array $memo = [];

    public function __construct(private readonly CurrentSite $current) {}

    /** One setting's stored value, or null when the site has none (or there is no site). */
    public function get(string $group, string $key): mixed
    {
        if (! $this->current->hasId()) {
            return null;
        }

        $siteId = $this->current->id();
        $this->memo[$siteId] ??= $this->load();

        return $this->memo[$siteId][$group][$key] ?? null;
    }

    /**
     * What the website's plan gives `$key` as it was read with the settings (only TrialRules::INDEXABLE,
     * ADS and FOOTER_NOTICE, INTEGRATIONS, and the website's own CREATED are): the stored jsonb value, or
     * null when neither the website nor its plan holds one (the registry's default). Pass it to
     * TrialRules::indexableFrom(), adsFromOf() or Entitlement::valueFrom().
     */
    public function plan(string $key): mixed
    {
        return $this->get(self::PLAN, $key);
    }

    /** Drop every memo — for a writer that changed a setting within this request. */
    public function forget(): void
    {
        $this->memo = [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function load(): array
    {
        $values = [];
        // the plan's answer as one more row of the same read: the same columns, the value a jsonb or null
        [$planSql, $planBindings] = app(TrialRules::class)->indexableExpression();
        /** @var array{0: literal-string, 1: list<int|string>} $tools built from constants only; the key and the website go in the bindings */
        $tools = app(Entitlement::class)->featureValueExpression(self::INTEGRATIONS);
        [$toolsSql, $toolsBindings] = $tools;
        $trial = [];
        foreach ([TrialRules::ADS, TrialRules::FOOTER_NOTICE] as $key) {
            /** @var array{0: literal-string, 1: list<int|string>} $expression built from constants only, as above */
            $expression = app(Entitlement::class)->featureValueExpression($key);
            $trial[$key] = $expression;
        }
        $trial[self::CREATED] = app(TrialRules::class)->createdExpression();
        $query = SiteSetting::query()
            ->select(['group_name', 'key', 'value'])
            ->where(static fn (Builder $q): Builder => $q->whereIn('group_name', self::GROUPS)
                ->orWhere(static fn (Builder $q): Builder => $q->where('group_name', 'general')->where('key', 'timezone'))
                ->orWhere(static fn (Builder $q): Builder => $q->where('group_name', 'tracking')->whereIn('key', self::TRACKING_KEYS)))
            ->unionAll(DB::query()->selectRaw("?::text as group_name, ?::text as key, {$planSql} as value", [self::PLAN, TrialRules::INDEXABLE, ...$planBindings]))
            ->unionAll(DB::query()->selectRaw("?::text as group_name, ?::text as key, {$toolsSql} as value", [self::PLAN, self::INTEGRATIONS, ...$toolsBindings]));
        foreach ($trial as $key => [$sql, $bindings]) {
            $query->unionAll(DB::query()->selectRaw("?::text as group_name, ?::text as key, {$sql} as value", [self::PLAN, $key, ...$bindings]));
        }
        foreach ($query->get() as $setting) {
            $values[(string) $setting->group_name][(string) $setting->key] = $setting->value;
        }

        return $values;
    }
}
