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
 * @phpstan-type Figures array{price: int, retail: int, saved: int, tasks: int, step_bp: int, next: array{tasks: int, bp: int}|null, exact: Named|null, best: bool, via: Named|null}
 * @phpstan-type Tip array{features: array<string, int>, plan: Named, adds: list<string>, price: int, saved: int}
 */
final readonly class CustomPlanOffer
{
    /**
     * @param  bool  $sellable  whether a custom plan can be sold at all now
     * @param  string|null  $name  the custom plan's name in the catalog
     * @param  list<OfferRow>  $features  what can be taken, in the catalog's order: `second` the price of the second unit when it is another, `unit` what one unit adds (a limit's key and how much of it), `max` the most units
     * @param  list<string>  $onePageBases  the codes of the bases of one page on sale
     * @param  string|null  $severalPagesBase  the code of the base with the most pages on sale
     * @param  array<string, string>  $names  lower-case code → name of every feature and plan, in the catalog's order
     */
    private function __construct(
        public bool $sellable,
        public ?string $name,
        public array $features,
        public array $onePageBases,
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
     * for sale, or they cannot be bought as they are (one is no longer sold on its own): such a plan is only
     * sold whole.
     *
     * @return array<string, int>|null
     */
    public function startFrom(string $planCode): ?array
    {
        $plan = $this->catalog->plans[mb_strtolower($planCode)] ?? null;

        if ($plan === null || ! $this->ready($planCode)) {
            return null;
        }
        try {
            $this->priced($plan['components']);
        } catch (QuoteRefused) {
            return null;
        }

        return $plan['components'];
    }

    /** @param  array<array-key, mixed>  $features  feature item code → quantity */
    public function isOnePage(array $features): bool
    {
        return array_intersect_key(array_change_key_case($features), array_flip($this->onePageBases)) !== [];
    }

    /**
     * What $features cost, or why they cannot be bought, in words for the customer. `retail` is each feature at
     * its own price, `saved` what the price is under that, `step_bp` the discount step reached and `next` the
     * next one with the number of tasks it takes; `exact` the ready plan it is, `best` whether neither the
     * same features without that plan nor any ready plan that can be ordered online joined with them costs less (one
     * sold by quote only is as one off sale to whoever orders; what staff do for a customer is not told here), `via` the one it is priced through (its step is then that of the features beside
     * the plan). `tip`: a ready plan joined with the choice that costs no more and holds more (what to choose, the features gained, what is saved).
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
        $next = $stepped && $priced['via'] === null ? $this->next($features, $priced) : null;

        return ['refusal' => null, 'figures' => [
            'price' => $priced['price'], 'retail' => $priced['retail'], 'saved' => max(0, $priced['retail'] - $priced['price']),
            'tasks' => $priced['tasks'], 'step_bp' => $stepped ? $priced['tier_bp'] : 0, 'next' => $next,
            'exact' => $this->named($priced['exact']), 'best' => $priced['exact'] !== null && $this->isBest($features, $priced['exact'], $priced),
            'via' => $this->named($priced['via']),
        ], 'tip' => $priced['exact'] === null ? $this->tip($features, $priced) : null];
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
     * @return array{price: int, retail: int, tasks: int, tier_bp: int, exact: string|null, via: string|null, floor_raised: bool, words: int, images: int, ...}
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

        $this->assertFits($features);
        if ($priced['exact'] === null && $this->name === null) {
            throw new QuoteRefused(QuoteRefused::CUSTOM_NOT_SOLD);
        }

        return $priced;
    }

    /**
     * That $features work together on one website, none paid for nothing: no more of one than adds anything, and
     * none that needs several pages with a base of one. Only what $held does not hold already is judged (staff may
     * have set by hand what does not fit: its website still takes more, or less). Prices nothing; a feature no
     * longer sold is not judged.
     *
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     * @param  array<string, int>  $held  what the custom plan running holds, lower-case code → quantity
     *
     * @throws QuoteRefused invalid · needs_pages
     */
    public function assertFits(array $features, array $held = []): void
    {
        $asked = array_change_key_case($features);
        $newBase = ! $this->isOnePage($held);
        $needing = [];
        foreach ($this->features as $row) {
            $quantity = Cast::int($asked[$row['code']] ?? 0);
            $has = $held[$row['code']] ?? 0;
            if ($quantity > max($row['max'], $has)) {
                throw new QuoteRefused(QuoteRefused::INVALID, ['items' => [QuoteCatalog::short($row['name'])]]);
            }
            if ($quantity > 0 && $row['needs_pages'] && ($newBase || $has === 0)) {
                $needing[] = QuoteCatalog::short($row['name']);
            }
        }
        if ($needing !== [] && $this->isOnePage($asked)) {
            throw new QuoteRefused(QuoteRefused::NEEDS_PAGES, ['items' => $needing]);
        }
    }

    /**
     * Whether $features, exactly the ready plan $plan and priced $now, cost less neither without that plan nor
     * joined with another ready plan, before tax and with it.
     *
     * @param  array<array-key, mixed>  $features
     * @param  array{price: int, exact: string|null, ...}  $now
     */
    private function isBest(array $features, string $plan, array $now): bool
    {
        $c = $this->catalog;
        $want = self::lowered($features);
        $total = $this->quotes->totalVnd($c, $want, $now);
        $without = new SiteCatalog($c->features, array_diff_key($c->plans, [mb_strtolower($plan) => true]), $c->includedCostVnd, $c->steps, $c->ai, $c->at);
        $ways = [[$without, $want, null]];
        foreach ($c->plans as $code => $other) {
            $joined = $want;
            foreach ($other['components'] as $feature => $quantity) {
                $joined[$feature] = max($quantity, $joined[$feature] ?? 0);
            }
            if ($this->ready($code) && $joined != $want) {
                // one that holds them all is sold whole too, whatever is sold on its own
                $ways[] = [$c, $joined, $joined == $other['components'] ? ['price' => $other['price']['vnd'] ?? 0, 'exact' => $other['code']] : null];
            }
        }
        foreach ($ways as [$catalog, $wanted, $priced]) {
            try {
                $priced ??= $this->quotes->price($catalog, $wanted);
            } catch (QuoteRefused) {
                continue;   // not sold that way
            }
            if ($priced['price'] < $now['price'] || $this->quotes->totalVnd($catalog, $wanted, $priced) < $total) {
                return false;
            }
        }

        return true;
    }

    /**
     * The next discount step and the tasks it takes; null when there is none, or when some way of reaching it would
     * cost more than its percent leaves (the price raised, or that of a dearer ready plan), or is refused.
     *
     * @param  array<array-key, mixed>  $features  a composition priced()
     * @param  array{tasks: int, tier_bp: int, ...}  $now
     * @return array{tasks: int, bp: int}|null
     */
    private function next(array $features, array $now): ?array
    {
        foreach ($this->catalog->steps->steps(SiteCatalog::GROUP, 'task_count') as [$tasks, $bp]) {
            if ($tasks > $now['tasks'] && $bp > $now['tier_bp']) {
                return $this->gives(self::lowered($features), $tasks - $now['tasks'], $bp) ? ['tasks' => $tasks, 'bp' => $bp] : null;
            }
        }

        return null;
    }

    /**
     * Whether $more tasks beside $chosen are priced by the step of $bp, or lower, whichever they are: each one that
     * can be added, and what is missing of each ready plan they would complete (that plan has a price of its own),
     * is tried with those beside it that leave the least above their cost, then with those that leave the
     * least of the gross margin a price must keep.
     *
     * @param  array<string, int>  $chosen
     */
    private function gives(array $chosen, int $more, int $bp): bool
    {
        $above = [];
        $margin = [];
        $most = [];
        foreach ($this->features as $row) {
            $feature = $this->catalog->features[$row['code']];
            if ($feature['role'] === 'task' && $row['max'] > ($chosen[$row['code']] ?? 0)) {
                $price = $row['price'] * (10_000 - $bp);
                $above[$row['code']] = $price - $feature['cost'] * 10_000;
                $margin[$row['code']] = intdiv($price * QuoteSiteComposition::MAX_COST_BP, 10_000) - $feature['cost'] * 10_000;
                $most[$row['code']] = $row['max'];
            }
        }
        $firsts = array_map(static fn (string $code): array => [$code => 1], array_keys($most));
        foreach ($this->catalog->plans as $code => $plan) {
            $missing = [];
            foreach ($plan['components'] as $feature => $quantity) {
                if ($quantity > ($chosen[$feature] ?? 0)) {
                    $missing[$feature] = $quantity - ($chosen[$feature] ?? 0);
                }
            }
            if ($missing !== [] && $this->ready($code) && array_sum($missing) <= $more && array_diff_key($missing, $most) === []) {
                $firsts[] = $missing;
            }
        }
        foreach ([$above, $margin] as $left) {
            asort($left);
            foreach ($firsts as $first) {
                $joined = $chosen;
                $open = $more;
                foreach ($first as $code => $quantity) {
                    $joined[$code] = ($joined[$code] ?? 0) + $quantity;
                    $open -= $quantity;
                }
                foreach (array_keys($left) as $code) {
                    $add = min($open, $most[$code] - ($joined[$code] ?? 0));
                    if ($add > 0) {
                        $joined[$code] = ($joined[$code] ?? 0) + $add;
                        $open -= $add;
                    }
                }
                if ($open > 0) {
                    return false;
                }
                try {
                    $priced = $this->quotes->price($this->catalog, $joined);
                } catch (QuoteRefused) {
                    return false;
                }
                if ($priced['price'] > QuoteSiteComposition::end9($priced['retail'] * (10_000 - $bp), 10_000)) {
                    return false;
                }
            }
        }

        return $most !== [];
    }

    /**
     * The ready plan that, joined with $features, gives more for no more, before tax and with it: the cheapest with
     * tax, then the one with the most tasks, then the first of the catalog. One that would leave fewer AI words or
     * images is none.
     *
     * @param  array<array-key, mixed>  $features  a composition priced()
     * @param  array{price: int, exact: string|null, words: int, images: int, ...}  $now
     * @return Tip|null
     */
    private function tip(array $features, array $now): ?array
    {
        $chosen = self::lowered($features);
        $lowest = $this->quotes->totalVnd($this->catalog, $chosen, $now);
        $best = null;
        $tasks = 0;
        foreach ($this->names as $code => $name) {
            $plan = $this->catalog->plans[$code] ?? null;
            if ($plan === null || ! $this->ready($code)) {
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
            if ($priced['price'] > $now['price'] || $priced['words'] < $now['words'] || $priced['images'] < $now['images']) {
                continue;
            }
            $total = $this->quotes->totalVnd($this->catalog, $joined, $priced);
            if ($total > $lowest || ($best !== null && $total === $lowest && $priced['tasks'] <= $tasks)) {
                continue;
            }
            ksort($joined, SORT_STRING);
            [$lowest, $tasks] = [$total, $priced['tasks']];
            $best = ['features' => $joined, 'plan' => ['code' => $code, 'name' => $name], 'adds' => $adds,
                'price' => $priced['price'], 'saved' => $now['price'] - $priced['price']];
        }

        return $best;
    }

    /**
     * @param  array<array-key, mixed>  $features  a composition priced()
     * @return array<string, int>
     */
    private static function lowered(array $features): array
    {
        $lowered = [];
        foreach ($features as $code => $quantity) {
            $lowered[mb_strtolower((string) $code)] = Cast::int($quantity);
        }
        ksort($lowered, SORT_STRING);

        return $lowered;
    }

    /** @return Named|null */
    private function named(?string $code): ?array
    {
        return $code === null ? null : ['code' => mb_strtolower($code), 'name' => $this->names[mb_strtolower($code)] ?? $code];
    }

    /** Whether the ready plan $code can be ordered online. */
    private function ready(string $code): bool
    {
        $plan = $this->catalog->plans[mb_strtolower($code)] ?? null;

        return $plan !== null && QuoteSiteComposition::sellable($plan);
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

        $several = array_filter($pages, static fn (int $most): bool => $most > 1);
        arsort($several);

        return new self($custom !== null && $catalog->ai !== null && $pages !== [], $custom, $features,
            array_keys($pages, 1, true), array_key_first($several), $names, $catalog, new QuoteSiteComposition);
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
     * A second unit of a feature that switches something on, or adds to nothing one website holds, would be paid for
     * nothing.
     *
     * @param  array<string, mixed>  $grants
     */
    private static function most(array $grants): int
    {
        return array_filter($grants, is_int(...)) === $grants && array_any(array_keys($grants), SiteComposition::ofOneWebsite(...)) ? QuoteSiteComposition::MAX_QTY : 1;
    }

    /**
     * The limit of the website one unit adds to; the AI words that come with one are not what it is sold by.
     *
     * @param  array<string, mixed>  $grants
     * @return array{key: string, size: int}|null
     */
    private static function unit(array $grants): ?array
    {
        foreach ($grants as $key => $size) {
            if (is_int($size) && ! str_starts_with($key, 'ai.') && SiteComposition::ofOneWebsite($key)) {
                return ['key' => $key, 'size' => $size];
            }
        }

        return null;
    }
}
