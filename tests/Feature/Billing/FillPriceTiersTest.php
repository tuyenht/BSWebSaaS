<?php

use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Identity\Models\User;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The release one-off billing:fill-price-tiers, for an install seeded before prices could fall from a later
 * unit: the extra language gets a new price row from now at the same 199 000 ₫, with 149 000 ₫ from the
 * second language (a cut, so no notice), and the 14 000 ₫ cost of the catalog file; only where the
 * seeded rows are still in force, never over what staff set.
 */

beforeEach(function (): void {
    fpReset();
    (new BillingCatalogSeeder)->run();
    // as the install was seeded before: no tiers, a cost of 9 000
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_item_price_tiers');
    $lang = fpLang();
    $admin->table('billing_item_costs')->where('item_id', $lang)->delete();
    $admin->table('billing_item_costs')->insert(['item_id' => $lang, 'effective_from' => BillingCatalogSeeder::SINCE, 'cost_vnd' => 9_000]);
});

afterEach(function (): void {
    fpReset();
});

function fpReset(): void
{
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->statement('truncate audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['ai_costing', 'catalog_version'])->delete();
}

function fpLang(): int
{
    return (int) DB::table('billing_items')->where('code', 'feature.lang')->value('id');
}

/** @return array{0: int, 1: string, 2: list<array{from: int, vnd: int|null}>, 3: int|null} price, apply_to, tiers and floor of the language's price in force */
function fpPriceInForce(): array
{
    $row = Catalog::priceInForce(fpLang());
    $id = (int) $row?->id;

    return [(int) $row?->price_vnd, (string) $row?->apply_to, PriceTiers::of([$id])[$id] ?? [], $row?->floor_vnd === null ? null : (int) $row->floor_vnd];
}

function fpCostInForce(): int
{
    return (int) DB::table('billing_item_costs')->where('item_id', fpLang())->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->orderByDesc('id')->value('cost_vnd');
}

it('gives the extra language its tiers and cost from now, once, with one line of the trail', function (): void {
    $version = CatalogSettings::version();
    $rows = DB::table('billing_item_prices')->count();

    $this->artisan('billing:fill-price-tiers', ['--preview' => true])
        ->expectsOutputToContain('Rows to change: 3 (price rows to add: 1; tier rows to add: 1; cost rows to add: 1)')->assertSuccessful();
    expect(fpPriceInForce())->toBe([199_000, 'renewal', [], null])->and(fpCostInForce())->toBe(9_000);

    $this->artisan('billing:fill-price-tiers')->expectsOutputToContain('Changed: 3')->assertSuccessful();
    $this->artisan('billing:fill-price-tiers', ['--preview' => true])->expectsOutputToContain('Rows to change: 0')->assertSuccessful();
    $this->artisan('billing:fill-price-tiers')->expectsOutputToContain('Changed: 0')->assertSuccessful();

    $new = DB::table('billing_item_prices')->where('item_id', fpLang())->latest('id')->first();
    $audit = DB::table('audit_logs')->where('action', 'billing.price_tiers.filled')->get();
    expect(fpPriceInForce())->toBe([199_000, 'renewal', [['from' => 2, 'vnd' => 149_000]], 14_000])
        ->and(fpCostInForce())->toBe(14_000)
        ->and([$new->notice_days, $new->created_by, $new->reason, $new->tax_code, $new->vat_rate_bp])->toBe([null, null, 'manual', 'vat', 1000])
        ->and(DB::table('billing_item_prices')->count())->toBe($rows + 1)
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_label)->toBe('console')
        ->and(json_decode((string) $audit[0]->meta, true))->toMatchArray([
            'prices' => [['item' => 'feature.lang', 'price_vnd' => 199_000, 'tiers' => [[2, 149_000]]]],
            'costs' => [['item' => 'feature.lang', 'cost_vnd' => 14_000]],
        ])
        ->and(CatalogSettings::version())->toBe($version + 1);
});

it('leaves a price staff changed or scheduled, and a cost staff recorded', function (): void {
    // staff scheduled a price: the price is theirs, the seeded cost is still filled
    DB::table('billing_item_prices')->insert(['item_id' => fpLang(), 'effective_from' => now()->addDays(20), 'price_vnd' => 219_000]);
    $this->artisan('billing:fill-price-tiers', ['--preview' => true])
        ->expectsOutputToContain('Rows to change: 1 (price rows to add: 0; tier rows to add: 0; cost rows to add: 1)')->assertSuccessful();

    // staff's price in force, at another price than the file's
    DB::table('billing_item_prices')->where('item_id', fpLang())->whereNull('cancelled_at')->where('price_vnd', 219_000)->update(['cancelled_at' => now()]);
    DB::table('billing_item_prices')->insert(['item_id' => fpLang(), 'effective_from' => DB::raw('now()'), 'price_vnd' => 189_000]);
    $this->artisan('billing:fill-price-tiers', ['--preview' => true])->expectsOutputToContain('price rows to add: 0')->assertSuccessful();

    // a cost staff recorded (it has an author) stays, even below the file's
    $user = User::factory()->create()->getKey();
    DB::table('billing_item_costs')->insert(['item_id' => fpLang(), 'effective_from' => DB::raw('now()'), 'cost_vnd' => 9_500, 'created_by' => $user]);
    $this->artisan('billing:fill-price-tiers', ['--preview' => true])->expectsOutputToContain('Rows to change: 0')->assertSuccessful();
});
