<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What anyone may read of the sales catalog, at one instant and in one language: the price list the public
 * price page draws. Prices come from the readers a quote uses (SiteCatalog, QuoteCatalog::prices), so a
 * plan costs here what QuoteSiteComposition charges for it and a service what QuoteOrder does; what an order
 * does not take (OrderableItem) has no price here, and an AI pack is not listed at all until an order takes
 * it. What the list never holds: an item neither on sale nor marked «sắp có», a plan whose price has not
 * started, the price of an item nobody can buy yet or that is quoted by hand, any cost figure, an unapproved
 * text (the source language's text stands in for it) and any database id.
 *
 * A fixed number of queries, whatever the catalog holds.
 *
 * @phpstan-import-type PriceRow from SiteCatalog
 *
 * @phpstan-type Text array{name: string, fit: string|null, benefits: list<string>}
 * @phpstan-type Limits array{pages: int|null, posts: int|null, entries: int|null, products: int|null, storage_mb: int|null, users: int|null, domains: int|null, locales: int|null, words: int}
 * @phpstan-type PlanRow array{code: string, name: string, fit: string|null, state: 'sale'|'soon'|'quote', recommended: bool, monthly: int|null, yearly: int|null, yearly_months: int|null, separately: int|null, until: CarbonImmutable|null, limits: Limits|null, words: int, images: int, holds: array<string, int>, builds_on: string|null, adds: list<string>, waits_for: list<string>}
 * @phpstan-type FeatureRow array{code: string, name: string, fit: string|null, state: 'sale'|'soon'|'held', everywhere: bool, base: bool, counted: bool, price: int|null, tiers: list<array{from: int, vnd: int}>, adds_mb: int|null}
 * @phpstan-type PackRow array{book: string, units: int, months: int|null, price: int}
 * @phpstan-type ServiceRow array{code: string, name: string, fit: string|null, benefits: list<string>, state: 'sale'|'soon'|'quote', recurrence: string, price: int|null, from: bool, tiers: list<array{name: string, price: int|null, soon: bool}>, minimum: int|null, quantity_steps: list<array{0: int, 1: int}>, commitment_steps: list<array{0: int, 1: int}>}
 */
final readonly class PublicPriceList
{
    /** The content sections whose posts a plan may write; a plan with none of them holds pages only. */
    private const string SECTION_PREFIX = 'sections.';

    /**
     * @param  bool  $checkoutOpen  whether customers can pay by themselves now (CheckoutSwitch)
     * @param  array{code: string, name: string, fit: string|null, limits: Limits|null, ads_after_days: int|null, footer_notice: bool, adds: list<string>}|null  $trial  the free plan, when it is open; when its websites start to carry the platform's ad (null: never)
     * @param  list<PlanRow>  $plans
     * @param  list<FeatureRow>  $features
     * @param  list<PackRow>  $packs
     * @param  list<ServiceRow>  $services
     * @param  list<array{0: int, 1: int}>  $compositionSteps  features chosen → discount in basis points
     * @param  int|null  $vatBp  the VAT rate every price here is under (0 = none is added), null when they differ or nothing is priced
     * @param  CarbonImmutable|null  $changesAt  when the next price or discount already scheduled starts
     */
    public function __construct(
        public CarbonImmutable $at,
        public ?CarbonImmutable $changesAt,
        public bool $checkoutOpen,
        public ?array $trial,
        public array $plans,
        public array $features,
        public array $packs,
        public array $services,
        public array $compositionSteps,
        public ?int $vatBp,
    ) {}

    /**
     * What the catalog says now, as one short value that every committed write changes: the row versions
     * (xmin) of the billing settings, the catalog version among them (raised by every writer of a price, a
     * discount step or an item's state) and the checkout switch, and of the tables some of whose writers do
     * not raise it (an item's texts, a new item, a plan and what it grants). Read BEFORE the list it names,
     * so a list kept under it is never older than it says. One query.
     */
    public static function fingerprint(): string
    {
        return Cast::string(DB::scalar(
            "select concat_ws('.',
                (select md5(string_agg(key || ':' || xmin::text, ',' order by key)) from platform_settings where group_name = ?),
                (select md5(string_agg(id || ':' || xmin::text, ',' order by id)) from billing_items),
                (select md5(string_agg(item_id || ':' || locale || ':' || xmin::text, ',' order by item_id, locale)) from billing_item_translations),
                (select md5(string_agg(id || ':' || xmin::text, ',' order by id)) from plans),
                (select md5(string_agg(plan_id || ':' || feature_key || ':' || xmin::text, ',' order by plan_id, feature_key)) from plan_features))",
            [CatalogSettings::GROUP],
        ));
    }

    /**
     * Whether the free plan is open now, as the list tells it: not one only announced or taken off sale. Read again
     * when a catalog write lands meanwhile, as a quote is.
     *
     * @throws QuoteRefused catalog_changing: it cannot be told now, which is no «not open»
     */
    public static function offersTrial(): bool
    {
        return QuoteCatalog::consistent(static fn (): bool => self::at(Catalog::now(), app()->getLocale())->trial !== null)[0];
    }

    /** The list at $at (Catalog::now(): the database's clock, as every price is dated) in $locale. */
    public static function at(CarbonImmutable $at, string $locale): self
    {
        $catalog = SiteCatalog::at($at);

        $items = [];
        foreach (DB::table('billing_items')->where('is_composition', false)->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'code', 'kind', 'plan_id', 'parent_item_id', 'units', 'book', 'recurrence', 'valid_months',
                'discount_group', 'is_sold', 'is_coming_soon', 'is_quote_only', 'is_recommended']) as $item) {
            $r = (array) $item;
            $items[Cast::int($r['id'])] = $r;
        }

        $texts = self::texts(array_map(static fn (array $r): string => Cast::string($r['code']), $items), $locale);
        [$changes, $changesAt] = self::changes($at);
        $granted = self::planFeatures();
        $rates = [];

        $features = self::features($items, $catalog, $texts, $rates);
        $byCode = array_column($features, null, 'code');

        $trial = null;
        $plans = [];
        $before = null;
        foreach ($items as $id => $r) {
            $plan = $catalog->plans[mb_strtolower(Cast::string($r['code']))] ?? null;
            if ($r['kind'] !== 'plan' || $plan === null) {
                continue;
            }
            // a plan whose table is not written yet says nothing of its limits, rather than the registry's defaults
            $grants = $granted[Cast::int($r['plan_id'])] ?? [];
            $limits = $grants === [] ? null : self::limits($grants, $plan['words']);
            $text = $texts[$id];
            if ($plan['free']) {
                if ($plan['on_sale']) {
                    $days = Cast::int($grants[TrialRules::ADS] ?? FeatureRegistry::default(TrialRules::ADS));
                    $holds = $plan['components'];
                    $trial ??= ['code' => $plan['code'], 'name' => $text['name'], 'fit' => $text['fit'], 'limits' => $limits,
                        'ads_after_days' => $days >= FeatureRegistry::LIMIT_MAX ? null : $days,
                        'footer_notice' => Cast::bool($grants[TrialRules::FOOTER_NOTICE] ?? FeatureRegistry::default(TrialRules::FOOTER_NOTICE)),
                        'adds' => array_column(array_filter($features, static fn (array $f): bool => isset($holds[mb_strtolower($f['code'])])), 'name')];
                }

                continue;
            }

            $price = $plan['price'];
            $state = match (true) {
                Cast::bool($r['is_coming_soon']) => 'soon',
                ! $plan['on_sale'] => null,
                Cast::bool($r['is_quote_only']) => 'quote',
                $price !== null => 'sale',
                default => null, // its first price has not started
            };
            if ($state === null) {
                continue;
            }

            $row = [
                'code' => $plan['code'], 'name' => $text['name'], 'fit' => $text['fit'], 'state' => $state,
                'recommended' => Cast::bool($r['is_recommended']),
                'monthly' => null, 'yearly' => null, 'yearly_months' => null, 'separately' => null, 'until' => null,
                'limits' => $limits, 'words' => $plan['words'], 'images' => $plan['images'], 'holds' => $plan['components'],
                'builds_on' => null, 'adds' => [], 'waits_for' => [],
            ];
            if ($state === 'sale') {
                $row['monthly'] = $price['vnd'];
                $row['yearly'] = $price['yearly_months'] === null ? null : $price['vnd'] * $price['yearly_months'];
                $row['yearly_months'] = $price['yearly_months'];
                $row['separately'] = self::separately($catalog, $plan['components']);
                $row['until'] = $changes[$id] ?? null;
                $rates[$price['vat_rate_bp']] = true;
            }

            // a plan that holds all the plan before it does names only what it adds to it
            $new = $plan['components'];
            if ($before !== null && $before['holds'] !== [] && self::holds($plan['components'], $before['holds'])) {
                $row['builds_on'] = $before['name'];
                $new = array_filter($new, static fn (int $qty, string $code): bool => $qty > ($before['holds'][$code] ?? 0), ARRAY_FILTER_USE_BOTH);
            }
            foreach ($features as $feature) {
                $code = mb_strtolower($feature['code']);
                if (isset($new[$code])) {
                    $row['adds'][] = $feature['name'];
                }
                if ($state === 'soon' && isset($plan['components'][$code]) && $feature['state'] === 'soon') {
                    $row['waits_for'][] = $feature['name'];
                }
            }

            $before = $row;
            $plans[] = $row;
        }

        // a feature sold on its own no more, yet still part of a plan shown, is named without a price
        $held = array_merge(...array_map(static fn (array $plan): array => array_keys($plan['holds']), $plans));
        $features = array_values(array_filter($features, static fn (array $f): bool => $f['state'] !== 'held'
            || $f['everywhere'] || in_array(mb_strtolower($f['code']), $held, true)));

        [$packs, $services] = self::packsAndServices($items, $texts, $at, $rates);
        $rate = count($rates) === 1 ? array_key_first($rates) : null;

        return new self($at, $changesAt, CheckoutSwitch::enabled(), $trial, $plans, $features, $packs, $services,
            $catalog->steps->steps(SiteCatalog::GROUP, 'task_count'), $rate);
    }

    /**
     * Every feature of the catalog, in its order, with its price only while it can be bought on its own.
     *
     * @param  array<int, array<array-key, mixed>>  $items
     * @param  array<int, Text>  $texts
     * @param  array<int, true>  $rates
     * @return list<FeatureRow>
     */
    private static function features(array $items, SiteCatalog $catalog, array $texts, array &$rates): array
    {
        // «1 GB»: the size of an add-on that gives storage and nothing else
        $storage = [];
        foreach (DB::table('billing_item_grants')->groupBy('item_id')
            ->havingRaw("count(*) = 1 and max(feature_key) = 'media.storage_mb'")
            ->get(['item_id', DB::raw('max(value::text) as value')]) as $grant) {
            $storage[Cast::int($grant->item_id)] = Cast::int($grant->value);
        }

        $features = [];
        foreach ($items as $id => $r) {
            $feature = $catalog->features[mb_strtolower(Cast::string($r['code']))] ?? null;
            if ($r['kind'] !== 'feature' || $feature === null) {
                continue;
            }
            $price = $feature['on_sale'] && ! $feature['included'] ? $feature['price'] : null;
            $tiers = [];
            if ($price !== null) {
                $rates[$price['vat_rate_bp']] = true;
                foreach ($price['tiers'] as $tier) {
                    if ($tier['vnd'] !== null && $tier['vnd'] !== $price['vnd']) {
                        $tiers[] = ['from' => $tier['from'], 'vnd' => $tier['vnd']];
                    }
                }
            }
            $features[] = [
                'code' => $feature['code'], 'name' => $texts[$id]['name'], 'fit' => $texts[$id]['fit'],
                'state' => match (true) {
                    Cast::bool($r['is_coming_soon']) => 'soon',
                    // in every plan, yet not running: announced like one the catalog marks as coming
                    $feature['included'] && IncludedFeatureStates::runs($feature['code']) === false => 'soon',
                    $price !== null => 'sale',
                    default => 'held',
                },
                'everywhere' => $feature['included'],
                'base' => $feature['role'] === 'base', 'counted' => $feature['role'] === 'other',
                'price' => $price['vnd'] ?? null, 'tiers' => $tiers,
                'adds_mb' => $price === null ? null : ($storage[$id] ?? null),
            ];
        }

        return $features;
    }

    /**
     * The AI packs an order takes, and the services on sale, coming or quoted by hand, each with its price
     * levels. A price is given only while an order takes the item (OrderableItem).
     *
     * @param  array<int, array<array-key, mixed>>  $items
     * @param  array<int, Text>  $texts
     * @param  array<int, true>  $rates
     * @return array{0: list<PackRow>, 1: list<ServiceRow>}
     */
    private static function packsAndServices(array $items, array $texts, CarbonImmutable $at, array &$rates): array
    {
        $prices = QuoteCatalog::prices(array_keys(array_filter($items, static fn (array $r): bool => in_array($r['kind'], ['ai_pack', 'service'], true))), $at);
        $prices = array_filter($prices, static fn (array $price, int $id): bool => OrderableItem::refusal($items[$id], $price) === null, ARRAY_FILTER_USE_BOTH);

        $groups = [];
        foreach ($items as $r) {
            if ($r['kind'] === 'service' && $r['discount_group'] !== null) {
                $groups[] = mb_strtolower(Cast::string($r['discount_group']));
            }
        }
        $groups = array_values(array_unique($groups));
        $steps = DiscountSteps::at($groups, $at);
        $minimums = [];
        if ($groups !== []) {
            foreach (DB::table('billing_discount_groups')->whereIn('key', $groups)->whereNotNull('min_order_qty')->get(['key', 'min_order_qty']) as $group) {
                $minimums[mb_strtolower(Cast::string($group->key))] = Cast::int($group->min_order_qty);
            }
        }

        $packs = [];
        $services = [];
        $levels = [];
        foreach ($items as $id => $r) {
            $vnd = $prices[$id]['vnd'] ?? null;
            $soon = Cast::bool($r['is_coming_soon']);
            if (($r['kind'] === 'ai_pack' && $vnd === null) || (! Cast::bool($r['is_sold']) && ! $soon)) {
                continue;
            }
            if ($r['kind'] === 'ai_pack') {
                $rates[$prices[$id]['vat_rate_bp']] = true;
                $packs[] = [
                    'book' => Cast::string($r['book']), 'units' => Cast::int($r['units']), 'price' => $vnd,
                    'months' => $r['recurrence'] === 'once' ? ($r['valid_months'] === null ? 0 : Cast::int($r['valid_months'])) : null,
                ];
            }
            if ($r['kind'] !== 'service') {
                continue;
            }
            if ($vnd !== null) {
                $rates[$prices[$id]['vat_rate_bp']] = true;
            }
            if ($r['parent_item_id'] !== null) {
                $levels[Cast::int($r['parent_item_id'])][] = ['name' => $texts[$id]['name'], 'price' => $vnd, 'soon' => $soon];

                continue;
            }
            $group = $r['discount_group'] === null ? null : mb_strtolower(Cast::string($r['discount_group']));
            $services[$id] = [
                'code' => Cast::string($r['code']), 'name' => $texts[$id]['name'], 'fit' => $texts[$id]['fit'], 'benefits' => $texts[$id]['benefits'],
                'state' => $soon ? 'soon' : (Cast::bool($r['is_quote_only']) ? 'quote' : 'sale'),
                'recurrence' => Cast::string($r['recurrence']), 'price' => $vnd, 'from' => false, 'tiers' => [],
                'minimum' => $group === null || $soon ? null : ($minimums[$group] ?? null),
                'quantity_steps' => $group === null || $soon ? [] : $steps->steps($group, 'quantity'),
                'commitment_steps' => $group === null || $soon ? [] : $steps->steps($group, 'commitment_months'),
            ];
        }
        foreach ($services as $id => $service) {
            $own = $levels[$id] ?? [];
            $known = array_filter(array_column($own, 'price'), is_int(...));
            if ($service['state'] === 'sale' && $own !== []) {
                $services[$id]['tiers'] = $own;
                $services[$id]['price'] = $known === [] ? null : min($known);
                $services[$id]['from'] = $known !== [];
            }
            if ($service['state'] === 'sale' && $services[$id]['price'] === null) {
                $services[$id]['state'] = 'quote';
            }
        }

        return [$packs, array_values($services)];
    }

    /**
     * The text of each item: in $locale when it is the source or approved, else the source, else its code.
     *
     * @param  array<int, string>  $codes  item id → code
     * @return array<int, Text>
     */
    private static function texts(array $codes, string $locale): array
    {
        $texts = [];
        foreach ($codes as $id => $code) {
            $texts[$id] = ['name' => $code, 'fit' => null, 'benefits' => []];
        }
        $rows = DB::table('billing_item_translations')
            ->where(static fn (Builder $q): Builder => $q->where('status', 'source')
                ->orWhere(static fn (Builder $q): Builder => $q->where('locale', $locale)->where('status', 'approved')))
            ->orderByRaw('(locale = ?)', [$locale]) // the page's own language last, over the source
            ->get(['item_id', 'name', 'fit', DB::raw('to_jsonb(benefits)::text as benefits')]);
        foreach ($rows as $row) {
            $id = Cast::int($row->item_id);
            $name = QuoteCatalog::tidy(Cast::string($row->name));
            if (! isset($texts[$id]) || $name === '') {
                continue;
            }
            $fit = QuoteCatalog::tidy(Cast::string($row->fit));
            $texts[$id] = [
                'name' => $name, 'fit' => $fit === '' ? null : $fit,
                'benefits' => array_values(array_filter(array_map(QuoteCatalog::tidy(...),
                    Cast::strings(json_decode(Cast::string($row->benefits, '[]'), true, 4))), static fn (string $line): bool => $line !== '')),
            ];
        }

        return $texts;
    }

    /**
     * When each item's next scheduled price starts, and when the first scheduled change of the whole
     * catalog (a price or a discount step) does.
     *
     * @return array{0: array<int, CarbonImmutable>, 1: CarbonImmutable|null}
     */
    private static function changes(CarbonImmutable $at): array
    {
        $rows = DB::select(
            'select item_id, min(effective_from)::text as starts from billing_item_prices
            where cancelled_at is null and effective_from > ?::timestamptz group by item_id
            union all
            select null, min(effective_from)::text from billing_discount_rules where cancelled_at is null and effective_from > ?::timestamptz',
            [Catalog::at($at), Catalog::at($at)],
        );

        $items = [];
        $first = null;
        foreach ($rows as $row) {
            $r = (array) $row;
            if ($r['starts'] === null) {
                continue;
            }
            $starts = CarbonImmutable::parse(Cast::string($r['starts']))->utc();
            $first = $first === null || $starts->lessThan($first) ? $starts : $first;
            if ($r['item_id'] !== null) {
                $items[Cast::int($r['item_id'])] = $starts;
            }
        }

        return [$items, $first];
    }

    /** @return array<int, array<string, mixed>> plan id → feature key → value */
    private static function planFeatures(): array
    {
        $granted = [];
        foreach (DB::table('plan_features')->get(['plan_id', 'feature_key', DB::raw('value::text as value')]) as $row) {
            $granted[Cast::int($row->plan_id)][Cast::string($row->feature_key)] = json_decode(Cast::string($row->value), true, 4);
        }

        return $granted;
    }

    /**
     * What a website on a plan may hold (null = without limit), read from what the plan grants, a key it
     * does not carry at the registry's default, as Entitlement reads it.
     *
     * @param  array<string, mixed>  $granted
     * @return Limits
     */
    private static function limits(array $granted, int $words): array
    {
        $value = static fn (string $key): mixed => $granted[$key] ?? FeatureRegistry::default($key);
        $limit = static function (string $key) use ($value): ?int {
            $n = Cast::int($value($key));

            return $n >= FeatureRegistry::LIMIT_MAX ? null : $n;
        };
        $sections = array_filter($granted, static fn (mixed $on, string $key): bool => $on === true && str_starts_with($key, self::SECTION_PREFIX), ARRAY_FILTER_USE_BOTH);

        return [
            'pages' => $limit('site.pages_max'),
            'posts' => $sections === [] ? 0 : $limit('trial.entries_max'),
            'entries' => $limit('trial.entries_max'), // pages and posts together
            'products' => $value('module.catalog') === true ? $limit('trial.products_max') : 0,
            'storage_mb' => $limit('media.storage_mb'),
            'users' => $limit('users.max'),
            'domains' => $limit('custom_domains.max'),
            'locales' => $limit('locales.max'),
            'words' => $words,
        ];
    }

    /**
     * What a plan's features cost bought one by one, at their own prices; null when one of them cannot be.
     *
     * @param  array<string, int>  $components
     */
    private static function separately(SiteCatalog $catalog, array $components): ?int
    {
        $total = 0;
        foreach ($components as $code => $qty) {
            $feature = $catalog->features[$code] ?? null;
            $price = $feature !== null && $feature['on_sale'] ? $feature['price'] : null;
            $amount = $price === null ? null : PriceTiers::amount($price['vnd'], $price['tiers'], $qty);
            if ($amount === null) {
                return null;
            }
            $total += $amount;
        }

        return $components === [] ? null : $total;
    }

    /**
     * @param  array<string, int>  $all
     * @param  array<string, int>  $part
     */
    private static function holds(array $all, array $part): bool
    {
        foreach ($part as $code => $qty) {
            if (($all[$code] ?? 0) < $qty) {
                return false;
            }
        }

        return $all !== $part;
    }
}
