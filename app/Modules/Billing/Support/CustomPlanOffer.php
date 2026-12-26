<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * What a customer may put together as a plan of its own, and what it costs, from one read of the catalog: a
 * fixed number of queries, then any number of quotes without another. Every figure is QuoteSiteComposition's,
 * monthly, before tax and with no commitment. Nothing here tells a cost, an AI cost or a price floor, nor that
 * one of them decided a price or a refusal.
 *
 * Read from what a feature grants, never from its code: a feature that is no base and grants a content section,
 * the product catalog or more pages needs a website of several pages, so it is refused with the base of one
 * page; a feature with a switch among its grants is held once, one that only adds to limits as many times as an
 * order takes.
 *
 * Codes are given in lower case, the keys a composition is made of.
 *
 * @phpstan-type OfferRow array{code: string, name: string, note: string|null, price: int, second: int|null, unit: array{key: string, size: int}|null, max: int, base: bool, needs_pages: bool}
 * @phpstan-type Named array{code: string, name: string}
 * @phpstan-type Figures array{price: int, retail: int, saved: int, tasks: int, step_bp: int, next: array{tasks: int, bp: int}|null, exact: Named|null, via: Named|null}
 * @phpstan-type Tip array{features: array<string, int>, plan: Named, adds: list<string>, price: int, saved: int}
 */
final readonly class CustomPlanOffer
{
    /**
     * @param  bool  $sellable  whether a custom plan can be sold at all now
     * @param  string|null  $name  the custom plan's name in the catalog
     * @param  list<OfferRow>  $features  what can be taken, in the catalog's order: `second` the price of the second unit when it is another, `unit` what one unit adds (a limit's key and how much of it), `max` the most units
     * @param  string|null  $onePageBase  the code of the base of one page on sale
     * @param  string|null  $severalPagesBase  the code of the base with the most pages on sale
     * @param  array<string, string>  $names  lower-case code → name of every feature and plan, in the catalog's order
     */
    private function __construct(
        public bool $sellable,
        public ?string $name,
        public array $features,
        public ?string $onePageBase,
        public ?string $severalPagesBase,
        private array $names,
        private SiteCatalog $catalog,
        private QuoteSiteComposition $quotes,
    ) {}

    /** @throws QuoteRefused catalog_changing */
    public static function read(string $locale): self
    {
        return QuoteCatalog::consistent(static fn (): self => self::of(SiteCatalog::at(Catalog::now()), $locale))[0];
    }

    /**
     * The features a composition starts from: those of the ready plan $planCode, or null when it is not one
     * for sale.
     *
     * @return array<string, int>|null
     */
    public function startFrom(string $planCode): ?array
    {
        $plan = $this->catalog->plans[mb_strtolower($planCode)] ?? null;

        return $plan === null || ! self::ready($plan) || $plan['components'] === [] ? null : $plan['components'];
    }

    /**
     * What $features cost, or why they cannot be bought, in words for the customer. `retail` is each feature at
     * its own price, `saved` what the price is under that, `step_bp` the discount step reached and `next` the
     * next one with the number of tasks it takes; `exact` the ready plan it is, `via` the one it is priced
     * through (its step is then that of the features beside the plan). `tip`: a ready plan joined with the
     * choice that costs no more and holds more (what to choose, the features gained, what is saved).
     *
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     * @return array{refusal: string|null, figures: Figures|null, tip: Tip|null}
     */
    public function quote(array $features): array
    {
        try {
            $priced = $this->priced($features);
        } catch (QuoteRefused $e) {
            return ['refusal' => $e->text(), 'figures' => null, 'tip' => null];
        }
        // a price that no step gave is told with no step, and none is promised for more tasks
        $stepped = $priced['exact'] === null && ! $priced['floor_raised'];
        $next = null;
        if ($stepped && $priced['via'] === null) {
            foreach ($this->catalog->steps->steps(SiteCatalog::GROUP, 'task_count') as [$tasks, $bp]) {
                if ($tasks > $priced['tasks'] && $bp > $priced['tier_bp']) {
                    $next = ['tasks' => $tasks, 'bp' => $bp];
                    break;
                }
            }
        }

        return ['refusal' => null, 'figures' => [
            'price' => $priced['price'], 'retail' => $priced['retail'], 'saved' => max(0, $priced['retail'] - $priced['price']),
            'tasks' => $priced['tasks'], 'step_bp' => $stepped ? $priced['tier_bp'] : 0, 'next' => $next,
            'exact' => $this->named($priced['exact']), 'via' => $this->named($priced['via']),
        ], 'tip' => $priced['exact'] === null ? $this->tip($features, $priced['price']) : null];
    }

    /**
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     *
     * @throws QuoteRefused when they cannot be bought together
     */
    public function assertSold(array $features): void
    {
        $this->priced($features);
    }

    /**
     * @param  array<array-key, mixed>  $features
     * @return array{price: int, retail: int, tasks: int, tier_bp: int, exact: string|null, via: string|null, floor_raised: bool, ...}
     *
     * @throws QuoteRefused
     */
    private function priced(array $features): array
    {
        try {
            $priced = $this->quotes->price($this->catalog, $features);
        } catch (QuoteRefused $e) {
            // a setting of the platform's is no word for a customer
            throw $e->reason === QuoteRefused::AI_COSTING_MISSING ? new QuoteRefused(QuoteRefused::CUSTOM_NOT_SOLD) : $e;
        }

        $asked = array_change_key_case($features);
        $needing = [];
        foreach ($this->features as $row) {
            $quantity = Cast::int($asked[$row['code']] ?? 0);
            if ($quantity > $row['max']) {
                throw new QuoteRefused(QuoteRefused::INVALID, ['items' => [$row['name']]]);
            }
            if ($quantity > 0 && $row['needs_pages']) {
                $needing[] = $row['name'];
            }
        }
        if ($needing !== [] && $this->onePageBase !== null && isset($asked[$this->onePageBase])) {
            throw new QuoteRefused(QuoteRefused::NEEDS_PAGES, ['items' => $needing]);
        }
        if ($priced['exact'] === null && $this->name === null) {
            throw new QuoteRefused(QuoteRefused::CUSTOM_NOT_SOLD);
        }

        return $priced;
    }

    /**
     * The ready plan that, joined with $features, gives more for $price or less: the cheapest, then the one
     * with the most tasks, then the first of the catalog.
     *
     * @param  array<array-key, mixed>  $features  a composition priced()
     * @return Tip|null
     */
    private function tip(array $features, int $price): ?array
    {
        $chosen = [];
        foreach ($features as $code => $quantity) {
            $chosen[mb_strtolower((string) $code)] = Cast::int($quantity);
        }
        ksort($chosen, SORT_STRING);

        $best = null;
        $tasks = 0;
        foreach ($this->names as $code => $name) {
            $plan = $this->catalog->plans[$code] ?? null;
            if ($plan === null || ! self::ready($plan)) {
                continue;
            }
            $joined = $chosen;
            $adds = [];
            foreach ($plan['components'] as $feature => $quantity) {
                if ($quantity > ($chosen[$feature] ?? 0)) {
                    $joined[$feature] = $quantity;
                    $adds[] = $this->names[$feature] ?? $feature;
                }
            }
            if ($adds === []) {
                continue;
            }
            try {
                $priced = $this->priced($joined);
            } catch (QuoteRefused) {
                continue;   // another base, or something not sold on its own
            }
            if ($priced['price'] > $price || ($best !== null && ($priced['price'] > $best['price']
                || ($priced['price'] === $best['price'] && $priced['tasks'] <= $tasks)))) {
                continue;
            }
            ksort($joined, SORT_STRING);
            $tasks = $priced['tasks'];
            $best = ['features' => $joined, 'plan' => ['code' => $code, 'name' => $name], 'adds' => $adds,
                'price' => $priced['price'], 'saved' => $price - $priced['price']];
        }

        return $best;
    }

    /** @return Named|null */
    private function named(?string $code): ?array
    {
        return $code === null ? null : ['code' => mb_strtolower($code), 'name' => $this->names[mb_strtolower($code)] ?? $code];
    }

    /** @param  array{on_sale: bool, free: bool, price: array<string, mixed>|null, ...}  $plan */
    private static function ready(array $plan): bool
    {
        return $plan['on_sale'] && ! $plan['free'] && $plan['price'] !== null;
    }

    private static function of(SiteCatalog $catalog, string $locale): self
    {
        $granted = [];
        foreach (DB::table('billing_item_grants')->orderBy('feature_key')->get(['item_id', 'feature_key', DB::raw('value::text as value')]) as $row) {
            $granted[Cast::int($row->item_id)][Cast::string($row->feature_key)] = json_decode(Cast::string($row->value), true, 4);
        }

        // each item's text as QuoteCatalog::labels() chooses it, with the note of that same text
        $items = DB::select(
            "select i.id, i.code::text as code, i.is_composition, t.name, t.fit from billing_items i
            left join lateral (
                select n.name, n.fit from billing_item_translations n
                where n.item_id = i.id and btrim(n.name) <> '' and (n.status = 'source' or (n.status = 'approved' and n.locale = ?))
                order by (n.locale = ?) desc limit 1
            ) t on true
            where i.kind in ('feature', 'plan') order by i.sort_order, i.id",
            [$locale, $locale],
        );

        $names = [];
        $custom = null;
        $features = [];
        $pages = [];
        foreach ($items as $item) {
            $r = (array) $item;
            $code = mb_strtolower(Cast::string($r['code']));
            $name = QuoteCatalog::tidy(Cast::string($r['name']));
            $name = $name === '' ? Cast::string($r['code']) : $name;
            if (Cast::bool($r['is_composition'])) {
                $custom = $name;

                continue;
            }
            $names[$code] = $name;
            $feature = $catalog->features[$code] ?? null;
            if ($feature === null || $feature['included'] || ! $feature['on_sale'] || $feature['price'] === null) {
                continue;
            }

            $grants = $granted[$feature['id']] ?? [];
            $base = $feature['role'] === 'base';
            if ($base) {
                $pages[$code] = Cast::int($grants['site.pages_max'] ?? 0);
            }
            $max = $base ? 1 : self::most($grants);
            $second = PriceTiers::unitAt($feature['price']['vnd'], $feature['price']['tiers'], 2);
            $note = QuoteCatalog::tidy(Cast::string($r['fit']));
            $features[] = [
                'code' => $code, 'name' => $name, 'note' => $note === '' ? null : $note,
                'price' => $feature['price']['vnd'], 'second' => $max > 1 && $second !== $feature['price']['vnd'] ? $second : null,
                'unit' => $max > 1 ? self::unit($grants) : null, 'max' => $max,
                'base' => $base, 'needs_pages' => ! $base && self::needsPages($grants),
            ];
        }

        $onePage = array_search(1, $pages, true);
        $several = array_filter($pages, static fn (int $most): bool => $most > 1);
        arsort($several);

        return new self($custom !== null && $catalog->ai !== null && $pages !== [], $custom, $features,
            $onePage === false ? null : $onePage, array_key_first($several), $names, $catalog, new QuoteSiteComposition);
    }

    /** @param  array<string, mixed>  $grants */
    private static function needsPages(array $grants): bool
    {
        foreach ($grants as $key => $value) {
            if ($key === 'site.pages_max' || ($value === true && ($key === 'module.catalog' || str_starts_with($key, 'sections.')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A second unit of a feature that switches something on, or grants nothing counted, would be paid for nothing.
     *
     * @param  array<string, mixed>  $grants
     */
    private static function most(array $grants): int
    {
        return $grants !== [] && array_filter($grants, is_int(...)) === $grants ? QuoteSiteComposition::MAX_QTY : 1;
    }

    /**
     * The limit one unit adds to; the AI words that come with one are not what it is sold by.
     *
     * @param  array<string, mixed>  $grants
     * @return array{key: string, size: int}|null
     */
    private static function unit(array $grants): ?array
    {
        foreach ($grants as $key => $size) {
            if (is_int($size) && ! str_starts_with($key, 'ai.')) {
                return ['key' => $key, 'size' => $size];
            }
        }

        return null;
    }
}
