<?php

use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\CatalogSettings;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The AI costing of custom plans (platform setting billing/ai_costing): the canvas's values, set by the
 * seeder on a new install, changed by staff with billing:ai-costing (Audit), and the release one-off
 * billing:fill-catalog-defaults that fills it and the task flags on an install seeded before them.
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

/** @return list<string> the features that count as a task, by code */
function acTaskCodes(): array
{
    return DB::table('billing_items')->where('counts_as_task', true)->orderBy('id')->pluck('code')->all();
}

const AC_CANVAS = [
    'word_micro_vnd' => 1_060_000, 'image_vnd' => 2_115, 'fee_multiplier_bp' => 11_000,
    'base_words' => 5_000, 'words_per_task' => 1_000, 'base_images' => 5, 'images_per_task' => 1,
];

const AC_TASKS = ['feature.news', 'feature.svc', 'feature.proj', 'feature.prod', 'feature.jobs', 'feature.docs', 'feature.vb',
    'feature.rfq', 'feature.chat', 'feature.cart', 'feature.promo', 'feature.flow', 'feature.roles', 'feature.lang'];

it('copies the canvas\'s AI costing and task flags, citing the canvas lines', function (): void {
    $data = BillingCatalogSeeder::data();

    expect(array_intersect_key($data['ai_costing'], AC_CANVAS))->toBe(AC_CANVAS)
        ->and($data['ai_costing']['canvas_lines'])->toContain('ai-quota.js:325')->toContain(':358')->toContain(':390')
        ->and($data['counts_as_task_rule'])->toContain('ai-quota.js:373')
        ->and(AiCosting::current()?->toArray())->toBe(AC_CANVAS)
        ->and(acTaskCodes())->toBe(AC_TASKS);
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
        ->and(fn () => AiCosting::fromArray(array_diff_key(AC_CANVAS, ['base_words' => 0])))->toThrow(InvalidArgumentException::class, 'base_words');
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

it('fills the task flags and the setting on an install seeded before them, once, and only turns flags on', function (): void {
    // an install seeded before the column: every flag off, no setting; one flag staff turned on by hand
    DB::table('billing_items')->update(['counts_as_task' => false]);
    DB::table('billing_items')->where('code', 'feature.usr')->update(['counts_as_task' => true]);
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')->delete();
    $version = CatalogSettings::version();

    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 15 (features to count as a task: 14; AI costing to add: 1)')->assertSuccessful();
    expect(acTaskCodes())->toBe(['feature.usr'])->and(AiCosting::current())->toBeNull();

    $this->artisan('billing:fill-catalog-defaults')->expectsOutputToContain('Changed: 15')->assertSuccessful();
    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 0')->assertSuccessful();
    $this->artisan('billing:fill-catalog-defaults')->expectsOutputToContain('Changed: 0')->assertSuccessful();

    $audit = acAudit('billing.catalog_defaults.filled');
    $tasks = acTaskCodes();
    sort($tasks);
    $expected = [...AC_TASKS, 'feature.usr'];
    sort($expected);
    expect($tasks)->toBe($expected)                                                         // staff's flag is kept
        ->and(AiCosting::current()?->toArray())->toBe(AC_CANVAS)
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_label)->toBe('console')
        ->and(json_decode((string) $audit[0]->meta, true)['counts_as_task'])->toHaveCount(14)
        ->and(CatalogSettings::version())->toBe($version + 1);
});

it('keeps a setting staff set when it fills the flags', function (): void {
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')
        ->update(['value' => json_encode([...AC_CANVAS, 'image_vnd' => 3_000])]);
    DB::table('billing_items')->where('code', 'feature.news')->update(['counts_as_task' => false]);

    $this->artisan('billing:fill-catalog-defaults', ['--preview' => true])->expectsOutputToContain('Rows to change: 1 (features to count as a task: 1; AI costing to add: 0)')->assertSuccessful();
    $this->artisan('billing:fill-catalog-defaults')->assertSuccessful();

    expect(AiCosting::current()?->imageVnd)->toBe(3_000)
        ->and(DB::table('billing_items')->where('code', 'feature.news')->value('counts_as_task'))->toBeTrue();
});
