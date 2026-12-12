<?php

declare(strict_types=1);

namespace App\Modules\Theme\Theming;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The site settings a storefront page reads — the `theme` group (design tokens), the
 * `storefront` group (header, footer), the `seo` group (SiteSeo), the `catalog` group (the
 * catalog mode and the contact page the product page's quote button follows), the site's time zone
 * (`general`/`timezone`, for how long the edge may keep the page) and its tracking settings
 * (`tracking`/`config`, the consent mode its tags start with) — loaded in ONE query, which also
 * brings what the website's plan says about being found by search engines (`seo.indexable`, the free
 * trial's noindex: TrialRules::indexableExpression(), read back through plan()) — and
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

    /** The group the plan's answer rides under in the memo: no setting has it (a group is never `_`-led). */
    private const string PLAN = '_plan';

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
     * What the website's plan gives `$key` as it was read with the settings (only TrialRules::INDEXABLE
     * is): the stored jsonb value, or null when neither the website nor its plan holds one (the
     * registry's default). Pass it to TrialRules::indexableFrom().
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
        $rows = SiteSetting::query()
            ->select(['group_name', 'key', 'value'])
            ->where(static fn (Builder $q): Builder => $q->whereIn('group_name', self::GROUPS)
                ->orWhere(static fn (Builder $q): Builder => $q->where('group_name', 'general')->where('key', 'timezone'))
                ->orWhere(static fn (Builder $q): Builder => $q->where('group_name', 'tracking')->where('key', 'config')))
            ->unionAll(DB::query()->selectRaw("?::text as group_name, ?::text as key, {$planSql} as value", [self::PLAN, TrialRules::INDEXABLE, ...$planBindings]))
            ->get();
        foreach ($rows as $setting) {
            $values[(string) $setting->group_name][(string) $setting->key] = $setting->value;
        }

        return $values;
    }
}
