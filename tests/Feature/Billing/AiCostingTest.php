<?php

use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\CatalogSettings;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The AI costing of custom plans (platform setting billing/ai_costing): the canvas's values, set by the
 * seeder on a new install, changed by staff with billing:ai-costing (Audit), and the release one-off
 * billing:fill-catalog-defaults that fills it and the features' composition roles on an install seeded
 * before them.
 */

beforeEach(function (): void {
    acReset();
    (new BillingCatalogSeeder)->run();
});

afterEach(function (): void {
    acReset();
});

function acReset(): void
{
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->statement('truncate audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['ai_costing', 'catalog_version'])->delete();
}

/** @return list<object> the Audit lines of $action, oldest first */
function acAudit(string $action): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', $action)->orderBy('id')->get(['actor_label', 'meta'])->all();
}

/** @return array<string, string> code → composition role, for the items whose role is not `other` */
function acRoles(): array
{
    return DB::table('billing_items')->where('composition_role', '!=', 'other')->orderBy('code')->pluck('composition_role', 'code')->all();
}

const AC_CANVAS = [
    'word_micro_vnd' => 1_060_000, 'image_vnd' => 2_115, 'fee_multiplier_bp' => 11_000,
    'base_words' => 5_000, 'words_per_task' => 1_000, 'base_images' => 5, 'images_per_task' => 1,
];

const AC_ROLES = [
    'feature.cart' => 'task', 'feature.chat' => 'task', 'feature.docs' => 'task', 'feature.flow' => 'task', 'feature.intro' => 'base',
    'feature.jobs' => 'task', 'feature.lang' => 'task', 'feature.lp' => 'base', 'feature.news' => 'task', 'feature.prod' => 'task',
    'feature.proj' => 'task', 'feature.promo' => 'task', 'feature.rfq' => 'task', 'feature.roles' => 'task', 'feature.svc' => 'task',
    'feature.vb' => 'task',
];

it('copies the canvas\'s AI costing and feature roles, citing the canvas lines', function (): void {
    $data = BillingCatalogSeeder::data();

    expect(array_intersect_key($data['ai_costing'], AC_CANVAS))->toBe(AC_CANVAS)
        ->and($data['ai_costing']['canvas_lines'])->toContain('ai-quota.js:325')->toContain(':358')->toContain(':391')
        ->and($data['composition_role_rule'])->toContain('ai-quota.js:184')->toContain(':374')
        ->and(AiCosting::current()?->toArray())->toBe(AC_CANVAS)
        ->and(acRoles())->toBe(AC_ROLES);
});

it('costs AI as the canvas does: round((words × 1.06 + images × 2 115) × 1.1)', function (): void {
    $costing = AiCosting::fromArray(AC_CANVAS);

    expect($costing->costVnd(5_000, 5))->toBe(17_463)                                       // 17 462.5, half up
        ->and($costing->costVnd(6_000, 6))->toBe(20_955)
        ->and($costing->costVnd(1, 0))->toBe(1)                                             // 1.166
        ->and($costing->costVnd(0, 0))->toBe(0)
        ->and($costing->allowance(3))->toBe(['words' => 8_000, 'images' => 8])
        ->and(fn () => AiCosting::fromArray([...AC_CANVAS, 'fee_multiplier_bp' => 9_999]))->toThrow(InvalidArgumentException::class, 'fee_multiplier_bp')
        ->and(fn () => AiCosting::fromArray([...AC_CANVAS, 'image_vnd' => '2115']))->toThrow(InvalidArgumentException::class, 'image_vnd')
        ->and(fn () => AiCosting::fromArray(array_diff_key(AC_CANVAS, ['base_words' => 0])))->toThrow(InvalidArgumentException::class, 'base_words')
        // a word or an image that costs nothing would take the AI out of the floor and the margin
        ->and(fn () => AiCosting::fromArray([...AC_CANVAS, 'word_micro_vnd' => 0]))->toThrow(InvalidArgumentException::class, 'word_micro_vnd is a whole number from 1')
        ->and(fn () => AiCosting::fromArray([...AC_CANVAS, 'image_vnd' => 0]))->toThrow(InvalidArgumentException::class, 'image_vnd is a whole number from 1')
        ->and(fn () => AiCosting::fromArray([...AC_CANVAS, 'image_vnd' => -5]))->toThrow(InvalidArgumentException::class, 'image_vnd')
        ->and(AiCosting::fromArray([...AC_CANVAS, 'word_micro_vnd' => 1, 'image_vnd' => 1, 'fee_multiplier_bp' => 10_000])->costVnd(5_000, 5))->toBe(5);
});

it('adds the setting only when none is set, and never replaces staff\'s', function (): void {
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')
        ->update(['value' => json_encode([...AC_CANVAS, 'image_vnd' => 3_000])]);
    (new BillingCatalogSeeder)->run();

    expect(AiCosting::current()?->imageVnd)->toBe(3_000);
});

it('shows, refuses and saves the setting from the staff command, with its line of the Audit log', function (): void {
    $options = ['--word-micro-vnd' => '1200000', '--image-vnd' => '2500', '--fee-bp' => '11000', '--base-words' => '5000',
        '--words-per-task' => '1000', '--base-images' => '5', '--images-per-task' => '1'];
    $version = CatalogSettings::version();

    $this->artisan('billing:ai-costing')->expectsOutputToContain('Word: 1.060000 VND')->assertSuccessful();
    $this->artisan('billing:ai-costing', ['--image-vnd' => '2500'])->expectsOutputToContain('Give all seven options together')->assertFailed();
    $this->artisan('billing:ai-costing', [...$options, '--image-vnd' => '2.5'])->expectsOutputToContain('image_vnd is a whole number')->assertFailed();
    $this->artisan('billing:ai-costing', [...$options, '--fee-bp' => '40000'])->expectsOutputToContain('fee_multiplier_bp is a whole number from 10000 to 30000')->assertFailed();
    $this->artisan('billing:ai-costing', [...$options, '--fee-bp' => '9999'])->expectsOutputToContain('fee_multiplier_bp is a whole number from 10000 to 30000')->assertFailed();
    $this->artisan('billing:ai-costing', [...$options, '--word-micro-vnd' => '0'])->expectsOutputToContain('word_micro_vnd is a whole number from 1 to 10000000')->assertFailed();
    $this->artisan('billing:ai-costing', [...$options, '--image-vnd' => '0'])->expectsOutputToContain('image_vnd is a whole number from 1 to 1000000')->assertFailed();
    $this->artisan('billing:ai-costing', [...$options, '--image-vnd' => '-1'])->expectsOutputToContain('image_vnd is a whole number')->assertFailed();
    $this->artisan('billing:ai-costing', $options)->expectsConfirmation('Is every value above right? Save this AI costing', 'no')
        ->expectsOutputToContain('Nothing was changed')->assertFailed();
    expect(acAudit('billing.ai_costing.set'))->toBe([])->and(AiCosting::current()?->toArray())->toBe(AC_CANVAS);

    $this->artisan('billing:ai-costing', [...$options, '--yes' => true])->expectsOutputToContain('AI costing saved')->assertSuccessful();
    $this->artisan('billing:ai-costing', [...$options, '--yes' => true])->expectsOutputToContain('AI costing unchanged')->assertSuccessful();

    $audit = acAudit('billing.ai_costing.set');
    expect(AiCosting::current()?->toArray())->toBe([...AC_CANVAS, 'word_micro_vnd' => 1_200_000, 'image_vnd' => 2_500])
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_label)->toBe('console')
        ->and(json_decode((string) $audit[0]->meta, true))->toMatchArray([
            'before' => AC_CANVAS,
            'after' => [...AC_CANVAS, 'word_micro_vnd' => 1_200_000, 'image_vnd' => 2_500],
        ])
        ->and(CatalogSettings::version())->toBe($version + 1);
});

it('warns when no setting is set', function (): void {
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')->delete();

    $this->artisan('billing:ai-costing')->expectsOutputToContain('No AI costing is set')->assertSuccessful();
});

it('fills the feature roles and the setting on an install seeded before them, once, and only from the default', function (): void {
    // an install seeded before the column: every role the default, no setting; two roles staff set by hand
    DB::table('billing_items')->update(['composition_role' => 'other']);
    DB::table('billing_items')->where('code', 'feature.usr')->update(['composition_role' => 'task']);
    DB::table('billing_items')->where('code', 'feature.news')->update(['composition_role' => 'base']);
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')->delete();
    $version = CatalogSettings::version();

    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 16 (feature roles to set: 15; AI costing to add: 1; custom plan to add: 0; trial grants to add: 0)')->assertSuccessful();
    expect(acRoles())->toBe(['feature.news' => 'base', 'feature.usr' => 'task'])->and(AiCosting::current())->toBeNull();

    $this->artisan('billing:fill-catalog-defaults')->expectsOutputToContain('Changed: 16')->assertSuccessful();
    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 0')->assertSuccessful();
    $this->artisan('billing:fill-catalog-defaults')->expectsOutputToContain('Changed: 0')->assertSuccessful();

    $audit = acAudit('billing.catalog_defaults.filled');
    $expected = [...AC_ROLES, 'feature.news' => 'base', 'feature.usr' => 'task'];                  // staff's roles are kept
    ksort($expected);
    expect(acRoles())->toBe($expected)
        ->and(AiCosting::current()?->toArray())->toBe(AC_CANVAS)
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_label)->toBe('console')
        ->and(json_decode((string) $audit[0]->meta, true)['composition_role'])->toHaveCount(15)->toMatchArray(['feature.lp' => 'base', 'feature.lang' => 'task'])
        ->and(CatalogSettings::version())->toBe($version + 1);
});

it('keeps a setting staff set when it fills the roles', function (): void {
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')
        ->update(['value' => json_encode([...AC_CANVAS, 'image_vnd' => 3_000])]);
    DB::table('billing_items')->where('code', 'feature.news')->update(['composition_role' => 'other']);

    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 1 (feature roles to set: 1; AI costing to add: 0; custom plan to add: 0; trial grants to add: 0)')->assertSuccessful();
    $this->artisan('billing:fill-catalog-defaults')->assertSuccessful();

    expect(AiCosting::current()?->imageVnd)->toBe(3_000)
        ->and(DB::table('billing_items')->where('code', 'feature.news')->value('composition_role'))->toBe('task');
});

it('adds the custom plan on an install seeded before it, once, keeping it off sale', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('billing_items')->where('code', 'plan.custom')->delete();
    $admin->table('plans')->where('key', 'custom')->delete();

    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 1 (feature roles to set: 0; AI costing to add: 0; custom plan to add: 1; trial grants to add: 0)')->assertSuccessful();
    expect($admin->table('billing_items')->where('is_composition', true)->count())->toBe(0);

    $this->artisan('billing:fill-catalog-defaults')->expectsOutputToContain('custom plan added: 1')->assertSuccessful();
    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 0')->assertSuccessful();

    $item = $admin->table('billing_items as i')->join('plans as p', 'p.id', '=', 'i.plan_id')->where('i.is_composition', true)
        ->get(['i.code', 'i.kind', 'i.is_sold', 'p.key', 'p.is_active', 'p.is_free'])->map(fn (object $row): array => (array) $row)->all();
    expect($item)->toBe([['code' => 'plan.custom', 'kind' => 'plan', 'is_sold' => false, 'key' => 'custom', 'is_active' => false, 'is_free' => false]])
        ->and(json_decode((string) acAudit('billing.catalog_defaults.filled')[0]->meta, true)['custom_plan_added'])->toBe('plan.custom');
});
