<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Pricing;

use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * What «Giá & bán hàng» reads of the sales catalog (billing-pricing-spec §2): every sales item with its
 * texts, the price in force and the one waiting, the cost in force, its customers and, for a plan, its
 * components. The catalog is platform-wide (no site_id, no RLS) and small (a few dozen items, capped at
 * MAX_ITEMS), so the page reads all of it in a fixed number of queries whatever its size, and works out
 * each floor from what it read, by the rule CatalogPriceFloor applies when a price is saved (the save
 * itself is always checked against that class, never against these numbers).
 *
 * Who sees it: staff with platform.billing.manage edit it; staff with platform.tenants.view read it to
 * answer customers (the board's read-only view); a super admin edits it.
 *
 * @phpstan-type Item array{id: int, code: string, kind: string, plan_key: ?string, plan_sold: bool, free: bool, parent: ?int,
 *     units: ?int, book: ?string, recurrence: string, valid_months: ?int, ai_words: ?int, ai_images: ?int, sold: bool, soon: bool,
 *     quote: bool, recommended: bool, everywhere: bool, customers: int, texts: array<string, array{name: string, fit: ?string, benefits: list<string>, status: string}>,
 *     price: ?int, tiers: list<array{from: int, vnd: int|null}>, yearly: ?int, vat_bp: int, pending: ?array{price: int, yearly: ?int, from: string, apply_to: string}, cost: ?int,
 *     components: array<string, int>, floor: ?int}
 */
final readonly class PricingBoard
{
    /** The languages the board's «Tên theo ngôn ngữ» matrix shows, the default first (board GB_LOCS). */
    public const array LOCALES = ['vi', 'en', 'ja', 'zh'];

    /** The most items read: the catalog holds a few dozen; a cap keeps a runaway table from loading whole. */
    public const int MAX_ITEMS = 500;

    /** The most price changes one plan's «Lịch sử» lists. */
    public const int HISTORY_MAX = 20;

    /**
     * Whether each feature included in every plan already runs, as the board states it (ai-quota.js, `live`).
     * The catalog cannot tell: it includes the data export in every plan and does not mark it as coming.
     * The change that ships a feature sets its line here. «AI kèm gói» has no state on the board.
     */
    private const array RUNS = [
        'feature.float' => true,
        'feature.form' => true,
        'feature.track' => true,
        'feature.seo' => true,
        'feature.search' => true,
        'feature.mail' => true,
        'feature.secure' => true,
        'feature.export' => false,
    ];

    /**
     * What one unit of a feature sold by the unit is, as the board states it (ai-quota.js, `unit`): the last
     * part of its text key (admin.pricing_unit_*). The catalog holds no unit for a feature. The change that adds
     * a feature sold by the unit sets its line here; one that has tiers and no line is counted in «đơn vị».
     */
    private const array UNITS = [
        'feature.lang' => 'lang',
        'feature.pg10' => 'pages',
        'feature.dom' => 'domain',
        'feature.gb' => 'gb',
        'feature.usr' => 'accounts',
    ];

    /** «giá vốn AI × 1,5» (§12.2), as CatalogPriceFloor counts it. */
    private const int AI_MARKUP_NUM = 3;

    private const int AI_MARKUP_DEN = 2;

    public function __construct(private PlatformAccess $platform) {}

    /** Whether a feature included in every plan runs; null when nothing says so, and the page then shows no state. */
    public static function runs(string $code): ?bool
    {
        return self::RUNS[$code] ?? null;
    }

    /**
     * The word for one unit of a feature sold by the unit; null for an item with no price tiers to set here
     * (a feature sold once, one in every plan, anything that is not a feature).
     *
     * @param  array{code: string, kind: string, everywhere: bool, tiers: list<array{from: int, vnd: int|null}>, ...}  $item
     */
    public static function unit(array $item): ?string
    {
        $counted = $item['kind'] === 'feature' && ! $item['everywhere'] && (isset(self::UNITS[$item['code']]) || $item['tiers'] !== []);

        return $counted ? self::unitWord($item['code']) : null;
    }

    /** The word for one unit of feature $code, which is sold by the unit. */
    public static function unitWord(string $code): string
    {
        return Cast::string(__('admin.pricing_unit_'.(self::UNITS[mb_strtolower($code)] ?? 'other')));
    }

    public function canView(mixed $user): bool
    {
        return $user instanceof User && ($this->platform->isSuperAdmin($user)
            || $this->platform->can($user, 'platform.billing.manage') || $this->platform->can($user, 'platform.tenants.view'));
    }

    public function canEdit(mixed $user): bool
    {
        return $user instanceof User && ($this->platform->isSuperAdmin($user) || $this->platform->can($user, 'platform.billing.manage'));
    }

    /**
     * Every item, keyed by code, in the order the catalog sorts them.
     *
     * @return array<string, Item>
     */
    public function read(): array
    {
        $rows = DB::table('billing_items as i')
            ->leftJoin('plans as p', 'p.id', '=', 'i.plan_id')
            ->leftJoin('billing_item_counters as c', 'c.item_id', '=', 'i.id')
            // the custom plan has no price, grants or AI of its own to show or edit here
            ->where('i.is_composition', false)
            ->orderByRaw("case i.kind when 'plan' then 0 when 'feature' then 1 when 'ai_pack' then 2 else 3 end")
            ->orderBy('i.sort_order')->orderBy('i.id')
            ->limit(self::MAX_ITEMS)
            ->get(['i.id', 'i.code', 'i.kind', 'i.parent_item_id', 'i.units', 'i.book', 'i.recurrence', 'i.valid_months',
                'i.ai_words_monthly', 'i.ai_images_monthly', 'i.is_sold', 'i.is_coming_soon', 'i.is_quote_only', 'i.is_recommended',
                'i.is_included_everywhere', 'p.key as plan_key', 'p.is_active as plan_sold', 'p.is_free as plan_free', 'c.active_count']);

        $ids = $rows->pluck('id')->map(fn ($id): int => Cast::int($id))->all();
        if ($ids === []) {
            return [];
        }
        $list = '{'.implode(',', $ids).'}';

        $texts = [];
        foreach (DB::table('billing_item_translations')->whereIn('item_id', $ids)->whereIn('locale', self::LOCALES)
            ->get(['item_id', 'locale', 'name', 'fit', DB::raw('to_jsonb(benefits)::text as benefits_json'), 'status']) as $t) {
            $texts[Cast::int($t->item_id)][Cast::string($t->locale)] = [
                'name' => Cast::string($t->name),
                'fit' => $t->fit === null ? null : Cast::string($t->fit),
                'benefits' => Cast::strings(json_decode(Cast::string($t->benefits_json, '[]'), true, 4, JSON_THROW_ON_ERROR)),
                'status' => Cast::string($t->status),
            ];
        }

        // with its tiers ([[from unit, unit price], …] ascending, as PriceTiers reads them) in the same query
        $inForce = self::byItem(DB::select(
            'select p.*, (select coalesce(json_agg(json_build_array(t.from_unit, t.unit_price_vnd) order by t.from_unit), \'[]\')
                from billing_item_price_tiers t where t.price_id = p.id)::text as tiers_json
             from (select distinct on (item_id) id, item_id, price_vnd, yearly_months, vat_rate_bp from billing_item_prices
                where item_id = any(?::bigint[]) and cancelled_at is null and effective_from <= clock_timestamp()
                order by item_id, effective_from desc, id desc) p', [$list]));
        $pending = self::byItem(DB::select(
            'select distinct on (item_id) item_id, price_vnd, yearly_months, effective_from, apply_to from billing_item_prices
             where item_id = any(?::bigint[]) and cancelled_at is null and effective_from > clock_timestamp()
             order by item_id, effective_from, id', [$list]));
        $costs = self::byItem(DB::select(
            'select distinct on (item_id) item_id, cost_vnd from billing_item_costs
             where item_id = any(?::bigint[]) and effective_from <= clock_timestamp()
             order by item_id, effective_from desc, id desc', [$list]));

        $codeOf = [];
        foreach ($rows as $row) {
            $codeOf[Cast::int($row->id)] = Cast::string($row->code);
        }
        $components = [];
        foreach (DB::table('billing_plan_items')->whereIn('plan_item_id', $ids)->orderBy('id')->get(['plan_item_id', 'feature_item_id', 'qty']) as $pi) {
            $feature = $codeOf[Cast::int($pi->feature_item_id)] ?? null;
            if ($feature !== null) {
                $components[Cast::int($pi->plan_item_id)][$feature] = Cast::int($pi->qty);
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $id = Cast::int($row->id);
            $price = $inForce[$id] ?? null;
            $next = $pending[$id] ?? null;
            $items[Cast::string($row->code)] = [
                'id' => $id,
                'code' => Cast::string($row->code),
                'kind' => Cast::string($row->kind),
                'plan_key' => $row->plan_key === null ? null : Cast::string($row->plan_key),
                'plan_sold' => (bool) $row->plan_sold,
                'free' => (bool) $row->plan_free,
                'parent' => $row->parent_item_id === null ? null : Cast::int($row->parent_item_id),
                'units' => $row->units === null ? null : Cast::int($row->units),
                'book' => $row->book === null ? null : Cast::string($row->book),
                'recurrence' => Cast::string($row->recurrence),
                'valid_months' => $row->valid_months === null ? null : Cast::int($row->valid_months),
                'ai_words' => $row->ai_words_monthly === null ? null : Cast::int($row->ai_words_monthly),
                'ai_images' => $row->ai_images_monthly === null ? null : Cast::int($row->ai_images_monthly),
                'sold' => (bool) $row->is_sold,
                'soon' => (bool) $row->is_coming_soon,
                'quote' => (bool) $row->is_quote_only,
                'recommended' => (bool) $row->is_recommended,
                'everywhere' => (bool) $row->is_included_everywhere,
                'customers' => Cast::int($row->active_count),
                'texts' => $texts[$id] ?? [],
                'price' => $price === null ? null : Cast::int($price['price_vnd']),
                'tiers' => $price === null ? [] : self::tiers(Cast::string($price['tiers_json'])),
                'yearly' => $price === null || $price['yearly_months'] === null ? null : Cast::int($price['yearly_months']),
                'vat_bp' => $price === null ? 1000 : Cast::int($price['vat_rate_bp']),
                'pending' => $next === null ? null : [
                    'price' => Cast::int($next['price_vnd']),
                    'yearly' => $next['yearly_months'] === null ? null : Cast::int($next['yearly_months']),
                    'from' => Cast::string($next['effective_from']),
                    'apply_to' => Cast::string($next['apply_to']),
                ],
                'cost' => isset($costs[$id]) ? Cast::int($costs[$id]['cost_vnd']) : null,
                'components' => $components[$id] ?? [],
                'floor' => null,
            ];
        }

        foreach ($items as $code => $item) {
            $items[$code]['floor'] = self::floor($item, $items);
        }

        return $items;
    }

    /**
     * The price changes of some plans, newest first (board «Lịch sử»), with who made each: at most
     * HISTORY_MAX per plan, in one query whatever the number of plans.
     *
     * @param  list<int>  $itemIds
     * @return array<int, list<array{id: int, from: string, price: int, yearly: ?int, apply_to: string, by: ?string, cancelled: bool, pending: bool}>>
     */
    public function histories(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $ranked = DB::table('billing_item_prices')->whereIn('item_id', $itemIds)
            ->select(['id', 'item_id', 'effective_from', 'price_vnd', 'yearly_months', 'apply_to', 'created_by', 'cancelled_at',
                DB::raw('row_number() over (partition by item_id order by effective_from desc, id desc) as rn')]);
        $rows = DB::query()->fromSub($ranked, 'pr')->leftJoin('users as u', 'u.id', '=', 'pr.created_by')
            ->where('pr.rn', '<=', self::HISTORY_MAX)
            ->orderBy('pr.item_id')->orderBy('pr.rn')
            ->get(['pr.id', 'pr.item_id', 'pr.effective_from', 'pr.price_vnd', 'pr.yearly_months', 'pr.apply_to', 'u.name as by', 'pr.cancelled_at',
                DB::raw('(pr.effective_from > clock_timestamp()) as is_pending')]);

        $out = [];
        foreach ($rows as $r) {
            $out[Cast::int($r->item_id)][] = [
                'id' => Cast::int($r->id),
                'from' => Cast::string($r->effective_from),
                'price' => Cast::int($r->price_vnd),
                'yearly' => $r->yearly_months === null ? null : Cast::int($r->yearly_months),
                'apply_to' => Cast::string($r->apply_to),
                'by' => $r->by === null ? null : Cast::string($r->by),
                'cancelled' => $r->cancelled_at !== null,
                'pending' => (bool) $r->is_pending,
            ];
        }

        return $out;
    }

    /**
     * One plan's price in force, for the plan editor's «Giá bán»: `price` a month and `yearly`, how many
     * months a customer pays for when paying 12 ahead (null: sold by the month only), both before VAT, as
     * read() gives them. Null for a plan with no price yet. One query.
     *
     * @return array{price: int, yearly: ?int}|null
     */
    public static function planPrice(int $planId): ?array
    {
        $row = Catalog::planPriceInForce($planId);

        return $row === null ? null : [
            'price' => Cast::int($row->price_vnd),
            'yearly' => $row->yearly_months === null ? null : Cast::int($row->yearly_months),
        ];
    }

    /**
     * The Vietnamese (source) name of an item, else its code.
     *
     * @param  array<string, mixed>  $item
     */
    public static function name(array $item, string $locale = 'vi'): string
    {
        $texts = Cast::arr($item['texts'] ?? []);

        return Cast::string(Cast::arr($texts[$locale] ?? [])['name'] ?? Cast::arr($texts['vi'] ?? [])['name'] ?? $item['code'] ?? '');
    }

    /**
     * Σ the retail prices of a plan's components for their qty (board «Cộng giá lẻ»), each its price
     * row's tiered amount (PriceTiers), as SchedulePrice checks a plan's price; features in every plan are
     * free and do not count.
     *
     * @param  array<string, int>  $components
     * @param  array<string, Item>  $items
     * @return array{0: int, 1: int} the sum and how many components count
     */
    public static function retail(array $components, array $items): array
    {
        $sum = 0;
        $n = 0;
        foreach ($components as $code => $qty) {
            $f = $items[$code] ?? null;
            if ($f === null || $qty < 1 || $f['everywhere']) {
                continue;
            }
            $n++;
            // a feature's tiers never quote by hand (the database refuses it), so the amount is a number
            $sum += PriceTiers::amount($f['price'] ?? 0, $f['tiers'], $qty) ?? 0;
        }

        return [$sum, $n];
    }

    /**
     * A plan's cost a month (board «Chi phí biên + giá vốn AI kèm gói»): its components' marginal cost × qty,
     * every feature in all plans, and its included AI at cost.
     *
     * @param  array<string, int>  $components
     * @param  array<string, array<string, mixed>>  $items
     */
    public static function planCost(array $components, ?int $aiCost, array $items): int
    {
        $sum = $aiCost ?? 0;
        foreach ($items as $code => $f) {
            if ($f['kind'] !== 'feature') {
                continue;
            }
            $qty = $f['everywhere'] ? max(1, $components[$code] ?? 1) : ($components[$code] ?? 0);
            $sum += Cast::int($f['cost']) * $qty;
        }

        return $sum;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $items
     */
    private static function floor(array $item, array $items): ?int
    {
        $cost = $item['cost'] === null ? null : Cast::int($item['cost']);

        return match ($item['kind']) {
            'feature' => $cost,
            'ai_pack' => self::aiMarkup($cost),
            'plan' => $item['free'] ? null : self::planFloor($item, $items),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, array<string, mixed>>  $items
     */
    private static function planFloor(array $plan, array $items): ?int
    {
        /** @var array<string, int> $components */
        $components = $plan['components'];
        $known = false;
        $sum = 0;
        foreach ($items as $code => $f) {
            if ($f['kind'] !== 'feature' || ! (isset($components[$code]) || $f['everywhere'])) {
                continue;
            }
            if ($f['cost'] !== null) {
                $known = true;
                $sum += Cast::int($f['cost']) * ($components[$code] ?? 1);
            }
        }
        $ai = self::aiMarkup($plan['cost'] === null ? null : Cast::int($plan['cost']));
        if ($ai !== null) {
            $known = true;
            $sum += $ai;
        }

        return $known ? $sum : null;
    }

    private static function aiMarkup(?int $cost): ?int
    {
        return $cost === null ? null : intdiv($cost * self::AI_MARKUP_NUM + self::AI_MARKUP_DEN - 1, self::AI_MARKUP_DEN);
    }

    /**
     * The tiers of a price row as the query above reads them.
     *
     * @return list<array{from: int, vnd: int|null}>
     */
    private static function tiers(string $json): array
    {
        $tiers = [];
        $decoded = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        foreach (is_array($decoded) ? $decoded : [] as $tier) {
            $t = is_array($tier) ? array_values($tier) : [];
            $tiers[] = ['from' => Cast::int($t[0] ?? null), 'vnd' => ($t[1] ?? null) === null ? null : Cast::int($t[1])];
        }

        return $tiers;
    }

    /**
     * @param  array<mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function byItem(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $fields */
            $fields = (array) $row;
            $out[Cast::int($fields['item_id'] ?? 0)] = $fields;
        }

        return $out;
    }
}
