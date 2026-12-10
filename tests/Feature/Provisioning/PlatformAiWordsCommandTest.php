<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenancy\Actions\SavePlan;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * `platform:ai-words` sets the monthly AI words of the four sold plans to the owner's values (08/12):
 * Free 5,000 · Basic 60,000 · Pro 200,000 · Enterprise 450,000, keyed on the plan key. A dry run lists
 * every plan's value and every per-website value and changes nothing; the run writes the four plans'
 * values only, keeps their other grants, and does nothing the second time.
 */

beforeEach(function (): void {
    seedTenancy(); // tenant 1 owns sites 1 (a.test) and 2 (b.test)
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    deleteAllPlans();
    Cache::flush();
});

/** A plan made the way the operator makes one (its key comes from the name), with $grants. */
function pawPlan(string $name, array $grants = []): Plan
{
    $plan = app(SavePlan::class)->handle(null, $name, true);
    foreach ($grants as $key => $value) {
        DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $plan->id, 'feature_key' => $key, 'value' => json_encode($value)]);
    }

    return $plan;
}

/** @return array<string, mixed> */
function pawGrants(string $key): array
{
    return PlanFeature::query()->where('plan_id', Plan::query()->where('key', $key)->value('id'))->orderBy('feature_key')->pluck('value', 'feature_key')->all();
}

function pawWords(): array
{
    return Plan::query()->orderBy('id')->get()->mapWithKeys(fn (Plan $plan): array => [$plan->key => pawGrants($plan->key)['ai.words_monthly'] ?? null])->all();
}

it('keys on the plans made from the names of the pricing proposal', function (): void {
    foreach (['Miễn phí' => 'mien-phi', 'Cơ bản' => 'co-ban', 'Chuyên nghiệp' => 'chuyen-nghiep', 'Doanh nghiệp' => 'doanh-nghiep'] as $name => $key) {
        expect(pawPlan($name)->key)->toBe($key);
    }
});

it('lists every plan and every per-website value on a dry run, and changes nothing', function (): void {
    pawPlan('Miễn phí', ['ai.words_monthly' => 5000, 'locales.max' => 1]);
    pawPlan('Khởi đầu', ['ai.words_monthly' => 20000]);
    pawPlan('Cơ bản', ['ai.words_monthly' => 20000, 'users.max' => 10]);
    pawPlan('Chuyên nghiệp');
    pawPlan('Doanh nghiệp', ['ai.words_monthly' => 1]);
    // a per-website value left from before the feature became the customer's
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => 2, 'feature_key' => 'ai.words_monthly', 'value' => '777', 'created_at' => now(), 'updated_at' => now()]);
    $before = pawWords();

    $this->artisan('platform:ai-words', ['--dry-run' => true])
        ->expectsTable(['Plan', 'Name', 'ai.words_monthly now', 'After'], [
            ['mien-phi', 'Miễn phí', '5,000', '5,000'],
            ['khoi-dau', 'Khởi đầu', '20,000', 'unchanged'],
            ['co-ban', 'Cơ bản', '20,000', '60,000'],
            ['chuyen-nghiep', 'Chuyên nghiệp', '— (default)', '200,000'],
            ['doanh-nghiep', 'Doanh nghiệp', '1', '450,000'],
        ])
        ->expectsTable(['Site', 'Host', 'Value'], [['2', 'b.test', '777']])
        ->expectsOutputToContain('Would change: 3')
        ->assertSuccessful();

    expect(pawWords())->toBe($before)
        ->and(DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.words_monthly')->count())->toBe(1)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('writes the four plans\' values only, keeps their other grants and per-website values, and is a no-op the second time', function (): void {
    pawPlan('Miễn phí', ['ai.words_monthly' => 5000, 'locales.max' => 1]);
    pawPlan('Khởi đầu', ['ai.words_monthly' => 20000]);
    pawPlan('Cơ bản', ['ai.words_monthly' => 20000, 'users.max' => 10]);
    pawPlan('Chuyên nghiệp', ['locales.max' => 5]);
    pawPlan('Doanh nghiệp');
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => 1, 'feature_key' => 'ai.words_monthly', 'value' => '777', 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('platform:ai-words')->expectsOutputToContain('Changed: 3')->assertSuccessful();

    expect(pawWords())->toBe(['mien-phi' => 5000, 'khoi-dau' => 20000, 'co-ban' => 60000, 'chuyen-nghiep' => 200000, 'doanh-nghiep' => 450000])
        ->and(pawGrants('mien-phi'))->toBe(['ai.words_monthly' => 5000, 'locales.max' => 1])
        ->and(pawGrants('co-ban'))->toBe(['ai.words_monthly' => 60000, 'users.max' => 10])
        ->and(pawGrants('chuyen-nghiep'))->toBe(['ai.words_monthly' => 200000, 'locales.max' => 5])
        ->and(DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.words_monthly')->value('value'))->toBe('777')
        ->and(AuditLog::query()->where('action', 'provisioning.plan.features_changed')->orderBy('id')->get()->map(fn (AuditLog $log): mixed => $log->meta['plan'])->all())
        ->toBe(['co-ban', 'chuyen-nghiep', 'doanh-nghiep']);

    $this->artisan('platform:ai-words')->expectsOutputToContain('Changed: 0')->assertSuccessful();
    expect(AuditLog::query()->count())->toBe(3);
});

it('refuses before writing anything when one of the four plans is missing', function (): void {
    pawPlan('Miễn phí');
    pawPlan('Cơ bản');
    pawPlan('Doanh nghiệp');

    $this->artisan('platform:ai-words', ['--dry-run' => true])->expectsOutputToContain("Missing plan 'chuyen-nghiep'")->assertSuccessful();
    $this->artisan('platform:ai-words')->expectsOutputToContain('chuyen-nghiep')->assertFailed();

    expect(pawWords())->toBe(['mien-phi' => null, 'co-ban' => null, 'doanh-nghiep' => null])
        ->and(AuditLog::query()->count())->toBe(0);
});

it('never stops half-way: a plan its rules refuse is named with the others, and nothing is changed', function (): void {
    pawPlan('Miễn phí', ['ai.words_monthly' => 1]);
    $basic = pawPlan('Cơ bản', ['ai.words_monthly' => 20000, 'users.max' => 10]);
    pawPlan('Chuyên nghiệp');
    pawPlan('Doanh nghiệp');
    // Cơ bản is composed in the sales catalog (a grant of its own item): its AI comes from its catalog item
    $item = DB::table('billing_items')->where('plan_id', $basic->id)->value('id');
    DB::connection('pgsql_admin')->table('billing_item_grants')->insert(['item_id' => $item, 'feature_key' => 'users.max', 'value' => '10']);
    $before = pawWords();

    $this->artisan('platform:ai-words')
        ->expectsOutputToContain('co-ban: refused (plan_composed)')
        ->expectsOutputToContain('Nothing changed.')
        ->assertFailed();

    expect(pawWords())->toBe($before)
        ->and(pawGrants('co-ban'))->toBe(['ai.words_monthly' => 20000, 'users.max' => 10])
        ->and(AuditLog::query()->count())->toBe(0);
});
