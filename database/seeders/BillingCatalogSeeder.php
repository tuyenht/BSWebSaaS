<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The starting sales catalog (issue #1312, billing-pricing-spec §13.6 PR 1): the plans, features, AI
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
 * an item, plan, text or counter that exists is kept, except a plan item that has no price yet
 * (the migration makes a bare one for each plan that existed), which the canvas completes; grants,
 * prices, costs and components are added only to an item that has none; discount rules only to a group that
 * has none. Install data, like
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

        DB::transaction(function () use ($data): void {
            foreach ($data['discount_groups'] as $group) {
                $this->discountGroup($group);
            }

            $features = [];
            foreach ($data['features'] as $feature) {
                $id = $this->item($feature['code'], [
                    'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', 'sort_order' => $feature['sort'],
                    'is_sold' => ! $feature['soon'], 'is_coming_soon' => $feature['soon'], 'is_included_everywhere' => $feature['included'],
                ], $feature['text']);
                $this->grants($id, $feature['grants']);
                $this->price($id, $feature['price'], null, $data['tax']);
                $this->cost($id, $feature['cost']);
                $features[$feature['code']] = $id;
            }

            foreach ($data['plans'] as $plan) {
                [$planId, $isActive] = $this->plan($plan);
                $id = $this->item($plan['code'], [
                    'kind' => 'plan', 'plan_id' => $planId, 'recurrence' => 'monthly', 'scope' => 'site', 'sort_order' => $plan['sort'],
                    // «Đang bán» of a plan has one source, plans.is_active (spec §2.2a)
                    'is_sold' => $isActive, 'is_coming_soon' => $plan['coming_soon'], 'is_recommended' => $plan['recommended'],
                    'ai_words_monthly' => $plan['ai_words'], 'ai_images_monthly' => $plan['ai_images'],
                ], $plan['text']);
                $this->components($id, $plan['components'], $features);
                if ($plan['free']) {
                    $this->grants($id, $data['trial_overrides']);
                }
                $this->price($id, $plan['price'], $plan['yearly_months'], $data['tax']);
            }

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

    /**
     * The catalog data file, checked against the shape the seeder reads.
     *
     * @return array{
     *     canvas: array{artifact: string, version: string, file: string, sha256: string},
     *     tax: array{tax_code: string, vat_rate_bp: int},
     *     discount_groups: list<array{key: string, min_order_qty: int|null, rules: list<array{0: string, 1: int, 2: int}>}>,
     *     trial_overrides: array<string, bool|int>,
     *     features: list<array{code: string, sort: int, price: int, cost: int, soon: bool, included: bool, grants: array<string, bool|int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>,
     *     plans: list<array{code: string, key: string, sort: int, price: int, yearly_months: int|null, free: bool, coming_soon: bool, sold: bool, recommended: bool, ai_words: int, ai_images: int, components: array<string, int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>,
     *     ai_packs: list<array{code: string, book: string, units: int, recurrence: string, valid_months: int|null, price: int, recommended: bool, sort: int, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>,
     *     services: list<array{code: string, group: string, sort: int, price: int|null, recurrence: string, soon: bool, quote_only: bool, discount_group: string|null, tiers: list<array{code: string, price: int|null, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>
     * }
     */
    public static function data(): array
    {
        $raw = file_get_contents(__DIR__.'/data/billing-catalog.json');
        $data = $raw === false ? null : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! isset($data['canvas'], $data['tax'], $data['features'], $data['plans'], $data['ai_packs'], $data['services'])) {
            throw new RuntimeException('billing-catalog.json is missing or malformed');
        }

        /** @var array{canvas: array{artifact: string, version: string, file: string, sha256: string}, tax: array{tax_code: string, vat_rate_bp: int}, discount_groups: list<array{key: string, min_order_qty: int|null, rules: list<array{0: string, 1: int, 2: int}>}>, trial_overrides: array<string, bool|int>, features: list<array{code: string, sort: int, price: int, cost: int, soon: bool, included: bool, grants: array<string, bool|int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, plans: list<array{code: string, key: string, sort: int, price: int, yearly_months: int|null, free: bool, coming_soon: bool, sold: bool, recommended: bool, ai_words: int, ai_images: int, components: array<string, int>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, ai_packs: list<array{code: string, book: string, units: int, recurrence: string, valid_months: int|null, price: int, recommended: bool, sort: int, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, services: list<array{code: string, group: string, sort: int, price: int|null, recurrence: string, soon: bool, quote_only: bool, discount_group: string|null, tiers: list<array{code: string, price: int|null, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}>} $data */
        return $data;
    }

    /** @param  array{key: string, min_order_qty: int|null, rules: list<array{0: string, 1: int, 2: int}>}  $group */
    private function discountGroup(array $group): void
    {
        DB::table('billing_discount_groups')->insertOrIgnore(['key' => $group['key'], 'min_order_qty' => $group['min_order_qty']]);
        if (DB::table('billing_discount_rules')->where('group_key', $group['key'])->exists()) {
            return;
        }

        foreach ($group['rules'] as [$basis, $min, $bp]) {
            DB::table('billing_discount_rules')->insert([
                'group_key' => $group['key'], 'basis' => $basis, 'min_value' => $min, 'discount_bp' => $bp, 'effective_from' => self::SINCE,
            ]);
        }
    }

    /**
     * The `plans` row the plan item belongs to and whether it is on sale; made when missing (its key is
     * the canvas key). A plan staff already made under that key keeps its own «Đang bán»; one the canvas
     * holds back while a feature is not built is reported, not switched off behind staff's back.
     *
     * @param  array{key: string, sort: int, free: bool, sold: bool, coming_soon: bool, text: array<string, array{name: string, fit?: string|null, benefits?: list<string>}>}  $plan
     * @return array{0: int, 1: bool}
     */
    private function plan(array $plan): array
    {
        $row = DB::table('plans')->where('key', $plan['key'])->first(['id', 'is_active']);
        if ($row !== null && is_int($row->id)) {
            $isActive = (bool) $row->is_active;
            if ($isActive && $plan['coming_soon']) {
                $this->command?->warn("Plan {$plan['key']} is on sale but holds a feature not built yet: stop its sale in the console.");
            }

            return [$row->id, $isActive];
        }

        $id = (int) DB::table('plans')->insertGetId([
            'key' => $plan['key'], 'name' => $plan['text'][self::SOURCE_LOCALE]['name'], 'is_active' => $plan['sold'],
            'is_free' => $plan['free'], 'sort_order' => $plan['sort'], 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$id, $plan['sold']];
    }

    /**
     * The item with this code (made when missing, with its texts and counter); returns its id.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, array{name: string, fit?: string|null, benefits?: list<string>}>  $texts
     */
    private function item(string $code, array $columns, array $texts): int
    {
        $id = DB::table('billing_items')->where('code', $code)->value('id');
        if (! is_int($id)) {
            $id = (int) DB::table('billing_items')->insertGetId(['code' => $code, ...$columns]);
        } elseif ($columns['kind'] === 'plan' && ! DB::table('billing_item_prices')->where('item_id', $id)->exists()) {
            // a plan item without a price was never set up (the migration made it bare for a plan that
            // existed): the canvas completes it
            DB::table('billing_items')->where('id', $id)->update([...$columns, 'updated_at' => now()]);
        }

        foreach ($texts as $locale => $text) {
            $source = $locale === self::SOURCE_LOCALE;
            DB::table('billing_item_translations')->insertOrIgnore([
                'item_id' => $id, 'locale' => $locale, 'name' => $text['name'], 'fit' => $text['fit'] ?? null,
                'benefits' => self::pgArray($text['benefits'] ?? []),
                // the other locales are the owner's own wording on the canvas: approved, not an AI draft
                'status' => $source ? 'source' : 'approved', 'approved_at' => $source ? null : now(),
            ]);
        }

        DB::table('billing_item_counters')->insertOrIgnore(['item_id' => $id]);

        return $id;
    }

    /** @param  array<string, bool|int>  $grants */
    private function grants(int $itemId, array $grants): void
    {
        if (DB::table('billing_item_grants')->where('item_id', $itemId)->exists()) {
            return;
        }

        foreach ($grants as $key => $value) {
            DB::table('billing_item_grants')->insertOrIgnore(['item_id' => $itemId, 'feature_key' => $key, 'value' => json_encode($value)]);
        }
    }

    /**
     * @param  array<string, int>  $components  feature item code → quantity
     * @param  array<string, int>  $features  feature item code → id
     */
    private function components(int $planItemId, array $components, array $features): void
    {
        if (DB::table('billing_plan_items')->where('plan_item_id', $planItemId)->exists()) {
            return;
        }

        foreach ($components as $code => $qty) {
            $featureId = $features[$code] ?? throw new RuntimeException("billing catalog: unknown component {$code}");
            DB::table('billing_plan_items')->insert(['plan_item_id' => $planItemId, 'feature_item_id' => $featureId, 'qty' => $qty]);
        }
    }

    /** @param  array{tax_code: string, vat_rate_bp: int}  $tax */
    private function price(int $itemId, int $priceVnd, ?int $yearlyMonths, array $tax): void
    {
        if (DB::table('billing_item_prices')->where('item_id', $itemId)->exists()) {
            return;
        }

        DB::table('billing_item_prices')->insert([
            'item_id' => $itemId, 'effective_from' => self::SINCE, 'price_vnd' => $priceVnd, 'yearly_months' => $yearlyMonths,
            'tax_code' => $tax['tax_code'], 'vat_rate_bp' => $tax['vat_rate_bp'],
        ]);
    }

    private function cost(int $itemId, int $costVnd): void
    {
        if (DB::table('billing_item_costs')->where('item_id', $itemId)->exists()) {
            return;
        }

        DB::table('billing_item_costs')->insert(['item_id' => $itemId, 'effective_from' => self::SINCE, 'cost_vnd' => $costVnd]);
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
