<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\CustomPlan;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The starting sales catalog (issue #1312, billing-pricing-spec §13.6): the plans, features, AI
 * packs and services with the prices, costs, components, grants, discount rules and texts of the
 * owner's design canvas, copied into `data/billing-catalog.json` from `project/ai-quota.js` (the canvas
 * version and file hash are in the file; BillingCatalogSeederTest pins them). Every price is BEFORE
 * tax, with 10% VAT on its row (owner 08/12/2026).
 *
 * Derived rather than copied:
 *  - a plan holding a feature that is not built yet («Đặt hàng», «Mã giảm giá») is «Sắp mở bán»,
 *    never «Đang bán» (§12.6), whatever the canvas flag says;
 *  - the trial plan's own limits (§12.9, §12.12, signed in §12.13) are grants on the plan item, which
 *    win over the sum of its components (those alone would give it 10 GB and 10 accounts);
 *  - a service with several price levels is a parent item (texts, no price: «Từ» is its cheapest
 *    level) with one child item per level; a level the canvas quotes on request is quote-only.
 *
 * It fills only what is missing, so it can run again and never overwrites what staff changed since:
 * an item, text or counter that exists is kept; a plan whose key exists is left alone with its item;
 * grants, prices (with their tiers), costs and components are added only to an item that has none; discount rules only to
 * a group that has none; the AI costing setting only when none is set; the custom plan (the item that stands
 * for every custom plan, with its plans row: CustomPlan) only when the catalog has none. The part a feature plays in a custom
 * plan (composition_role: base, task or other) is written with a new item; billing:fill-catalog-defaults
 * sets it on an install seeded before the column existed. The canvas plans it makes are not on sale until their plan_features are
 * derived from the catalog.
 *
 * It writes as the privileged role (`pgsql_admin`): the starting prices take effect from SINCE, and
 * the database lets only that role add a dated row that starts in the past. Install data, like
 * AiPlatformDefaultsSeeder: run by hand or by a release one-off, not by the catalog's Actions.
 */
final class BillingCatalogSeeder extends Seeder
{
    /** Prices and costs of the starting catalog apply from the start of time: no customer predates them. */
    public const string SINCE = '2000-01-01 00:00:00+00';

    public const string SOURCE_LOCALE = 'vi';

    public function run(): void
    {
        $data = self::data();

        $this->db()->transaction(function () use ($data): void {
            foreach ($data['discount_groups'] as $group) {
                $this->discountGroup($group);
            }
            AiCosting::fromArray($data['ai_costing'])->addIfMissing('pgsql_admin');

            $features = [];
            foreach ($data['features'] as $feature) {
                $id = $this->item($feature['code'], [
                    'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', 'sort_order' => $feature['sort'],
                    'is_sold' => ! $feature['soon'], 'is_coming_soon' => $feature['soon'], 'is_included_everywhere' => $feature['included'],
                    'composition_role' => $feature['composition_role'],
                ], $feature['text']);
                $this->grants($id, $feature['grants']);
                $this->price($id, $feature['price'], null, $data['tax'], $feature['price_tiers'] ?? []);
                $this->cost($id, $feature['cost']);
                $features[$feature['code']] = $id;
            }

            foreach ($data['plans'] as $plan) {
                $planId = $this->plan($plan);
                if ($planId === null) {
                    continue;
                }
                $id = $this->item($plan['code'], [
                    'kind' => 'plan', 'plan_id' => $planId, 'recurrence' => 'monthly', 'scope' => 'site', 'sort_order' => $plan['sort'],
                    // «Đang bán» of a plan has one source, plans.is_active (spec §2.2a): not yet, see plan()
                    'is_sold' => false, 'is_coming_soon' => $plan['coming_soon'], 'is_recommended' => $plan['recommended'],
                    'ai_words_monthly' => $plan['ai_words'], 'ai_images_monthly' => $plan['ai_images'],
                ], $plan['text']);
                $this->components($id, $plan['components'], $features);
                if ($plan['free']) {
                    $this->grants($id, $data['trial_overrides']);
                }
                $this->price($id, $plan['price'], $plan['yearly_months'], $data['tax']);
            }
            CustomPlan::fromArray($data['composition_plan'])->addIfMissing('pgsql_admin');

            foreach ($data['ai_packs'] as $pack) {
                $id = $this->item($pack['code'], [
                    'kind' => 'ai_pack', 'book' => $pack['book'], 'units' => $pack['units'], 'recurrence' => $pack['recurrence'],
                    'valid_months' => $pack['valid_months'], 'scope' => 'account', 'sort_order' => $pack['sort'],
                    'is_sold' => true, 'is_recommended' => $pack['recommended'],
                ], $pack['text']);
                $this->price($id, $pack['price'], null, $data['tax']);
            }

            foreach ($data['services'] as $service) {
                $shared = [
                    'kind' => 'service', 'recurrence' => $service['recurrence'], 'scope' => 'site',
                    'is_sold' => ! $service['soon'], 'is_coming_soon' => $service['soon'], 'discount_group' => $service['discount_group'],
                ];
                $id = $this->item($service['code'], [...$shared, 'sort_order' => $service['sort'], 'is_quote_only' => $service['quote_only']], $service['text']);
                if ($service['price'] !== null) {
                    $this->price($id, $service['price'], null, $data['tax']);
                }

                foreach ($service['tiers'] as $i => $tier) {
                    $tierId = $this->item($tier['code'], [
                        ...$shared, 'parent_item_id' => $id, 'sort_order' => $service['sort'] + $i + 1, 'is_quote_only' => $tier['price'] === null,
                    ], $tier['text']);
                    if ($tier['price'] !== null) {
                        $this->price($tierId, $tier['price'], null, $data['tax']);
                    }
                }
            }
        });
    }

    private function db(): Connection
    {
        return DB::connection('pgsql_admin');
    }

    /**
     * The catalog data file, checked against the shape the seeder reads.
     *
     * @return array{
     *     canvas: array{artifact: string, version: string, file: string, sha256: string},
     *     tax: array{tax_code: string, vat_rate_bp: int},
     *     ai_costing: array<string, int|string>,
     *     discount_groups: list<array{key: string, min_order_qty: int|null, rules: list<array{0: string, 1: int, 2: int}>}>,
     *     trial_overrides: array<string, bool|int>,
     *     features: list<array{code: string, sort: int, price: int, price_tiers?: list<array{0: int, 1: int|null}>, cost: int, soon: bool, included: bool, composition_role: 'base'|'task'|'other', grants: array<string, bool|int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>,
     *     plans: list<array{code: string, key: string, sort: int, price: int, yearly_months: int|null, free: bool, coming_soon: bool, sold: bool, recommended: bool, ai_words: int, ai_images: int, components: array<string, int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>,
     *     composition_plan: array<string, mixed>,
     *     ai_packs: list<array{code: string, book: string, units: int, recurrence: string, valid_months: int|null, price: int, recommended: bool, sort: int, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>,
     *     services: list<array{code: string, group: string, sort: int, price: int|null, recurrence: string, soon: bool, quote_only: bool, discount_group: string|null, tiers: list<array{code: string, price: int|null, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>
     * }
     */
    public static function data(): array
    {
        $raw = file_get_contents(__DIR__.'/data/billing-catalog.json');
        $data = $raw === false ? null : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! isset($data['canvas'], $data['tax'], $data['ai_costing'], $data['features'], $data['plans'], $data['composition_plan'], $data['ai_packs'], $data['services'])) {
            throw new RuntimeException('billing-catalog.json is missing or malformed');
        }

        /** @var array{canvas: array{artifact: string, version: string, file: string, sha256: string}, tax: array{tax_code: string, vat_rate_bp: int}, ai_costing: array<string, int|string>, discount_groups: list<array{key: string, min_order_qty: int|null, rules: list<array{0: string, 1: int, 2: int}>}>, trial_overrides: array<string, bool|int>, features: list<array{code: string, sort: int, price: int, price_tiers?: list<array{0: int, 1: int|null}>, cost: int, soon: bool, included: bool, composition_role: 'base'|'task'|'other', grants: array<string, bool|int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, plans: list<array{code: string, key: string, sort: int, price: int, yearly_months: int|null, free: bool, coming_soon: bool, sold: bool, recommended: bool, ai_words: int, ai_images: int, components: array<string, int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, composition_plan: array<string, mixed>, ai_packs: list<array{code: string, book: string, units: int, recurrence: string, valid_months: int|null, price: int, recommended: bool, sort: int, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, services: list<array{code: string, group: string, sort: int, price: int|null, recurrence: string, soon: bool, quote_only: bool, discount_group: string|null, tiers: list<array{code: string, price: int|null, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>} $data */
        return $data;
    }

    /** @param  array{key: string, min_order_qty: int|null, rules: list<array{0: string, 1: int, 2: int}>}  $group */
    private function discountGroup(array $group): void
    {
        $this->db()->table('billing_discount_groups')->insertOrIgnore(['key' => $group['key'], 'min_order_qty' => $group['min_order_qty']]);
        if ($this->db()->table('billing_discount_rules')->where('group_key', $group['key'])->exists()) {
            return;
        }

        foreach ($group['rules'] as [$basis, $min, $bp]) {
            $this->db()->table('billing_discount_rules')->insert([
                'group_key' => $group['key'], 'basis' => $basis, 'min_value' => $min, 'discount_bp' => $bp, 'effective_from' => self::SINCE,
            ]);
        }
    }

    /**
     * The new `plans` row for a canvas plan, or null when a plan with its key already exists: that one
     * is staff's (with its customers and features), so the seeder leaves it and its item alone and says
     * so. A new plan is not on sale yet: its plan_features are derived from the catalog by
     * SavePlanComposition (billing-pricing-spec §13.6), and a plan on sale without them would give
     * customers the registry defaults.
     *
     * @param  array{key: string, sort: int, free: bool, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}  $plan
     */
    private function plan(array $plan): ?int
    {
        $existing = $this->db()->table('plans')->where('key', $plan['key'])->value('id');
        if ($existing !== null) {
            // one this seeder made has its priced item already; only staff's own plan is worth a word
            $seeded = $this->db()->table('billing_items')->where('plan_id', $existing)
                ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('billing_item_prices')->whereColumn('billing_item_prices.item_id', 'billing_items.id'))
                ->exists();
            if (! $seeded) {
                $this->command?->warn("Plan {$plan['key']} already exists: left as it is, set its catalog item in the console.");
            }

            return null;
        }

        return (int) $this->db()->table('plans')->insertGetId([
            'key' => $plan['key'], 'name' => $plan['text'][self::SOURCE_LOCALE]['name'], 'is_active' => false,
            'is_free' => $plan['free'], 'sort_order' => $plan['sort'], 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The item with this code (made when missing, with its texts and counter); returns its id.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, array{name: string, fit?: string|null, benefits?: list<string>}>  $texts
     */
    private function item(string $code, array $columns, array $texts): int
    {
        $id = $this->db()->table('billing_items')->where('code', $code)->value('id');
        if (! is_int($id)) {
            $id = (int) $this->db()->table('billing_items')->insertGetId(['code' => $code, ...$columns]);
        }

        foreach ($texts as $locale => $text) {
            $source = $locale === self::SOURCE_LOCALE;
            $this->db()->table('billing_item_translations')->insertOrIgnore([
                'item_id' => $id, 'locale' => $locale, 'name' => $text['name'], 'fit' => $text['fit'] ?? null,
                'benefits' => self::pgArray($text['benefits'] ?? []),
                // the other locales are the owner's own wording on the canvas: approved, not an AI draft
                'status' => $source ? 'source' : 'approved', 'approved_at' => $source ? null : now(),
            ]);
        }

        $this->db()->table('billing_item_counters')->insertOrIgnore(['item_id' => $id]);

        return $id;
    }

    /** @param  array<string, bool|int>  $grants */
    private function grants(int $itemId, array $grants): void
    {
        if ($this->db()->table('billing_item_grants')->where('item_id', $itemId)->exists()) {
            return;
        }

        foreach ($grants as $key => $value) {
            $this->db()->table('billing_item_grants')->insertOrIgnore(['item_id' => $itemId, 'feature_key' => $key, 'value' => json_encode($value)]);
        }
    }

    /**
     * @param  array<string, int>  $components  feature item code → quantity
     * @param  array<string, int>  $features  feature item code → id
     */
    private function components(int $planItemId, array $components, array $features): void
    {
        if ($this->db()->table('billing_plan_items')->where('plan_item_id', $planItemId)->exists()) {
            return;
        }

        foreach ($components as $code => $qty) {
            $featureId = $features[$code] ?? throw new RuntimeException("billing catalog: unknown component {$code}");
            $this->db()->table('billing_plan_items')->insert(['plan_item_id' => $planItemId, 'feature_item_id' => $featureId, 'qty' => $qty]);
        }
    }

    /**
     * The item's first price row, with its tiers ([from unit, unit price]) in the same transaction, as the
     * database lets them in.
     *
     * @param  array{tax_code: string, vat_rate_bp: int}  $tax
     * @param  list<array{0: int, 1: int|null}>  $tiers
     */
    private function price(int $itemId, int $priceVnd, ?int $yearlyMonths, array $tax, array $tiers = []): void
    {
        if ($this->db()->table('billing_item_prices')->where('item_id', $itemId)->exists()) {
            return;
        }

        $priceId = $this->db()->table('billing_item_prices')->insertGetId([
            'item_id' => $itemId, 'effective_from' => self::SINCE, 'price_vnd' => $priceVnd, 'yearly_months' => $yearlyMonths,
            'tax_code' => $tax['tax_code'], 'vat_rate_bp' => $tax['vat_rate_bp'],
        ]);
        foreach ($tiers as [$from, $vnd]) {
            $this->db()->table('billing_item_price_tiers')->insert(['price_id' => $priceId, 'from_unit' => $from, 'unit_price_vnd' => $vnd]);
        }
    }

    private function cost(int $itemId, int $costVnd): void
    {
        if ($this->db()->table('billing_item_costs')->where('item_id', $itemId)->exists()) {
            return;
        }

        $this->db()->table('billing_item_costs')->insert(['item_id' => $itemId, 'effective_from' => self::SINCE, 'cost_vnd' => $costVnd]);
    }

    /**
     * A PostgreSQL text[] literal.
     *
     * @param  list<string>  $values
     */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }
}
