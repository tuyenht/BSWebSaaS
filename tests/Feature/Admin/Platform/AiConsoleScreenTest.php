<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Ai\Index;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Ai\Console\AiConsoleData;
use App\Modules\Admin\Support\Ai\Console\AiMoney;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    seedTenancy();
    aicWipe();
    DB::connection('pgsql_admin')->statement('truncate users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->host = 'http://'.config('tenancy.platform_host');
    $this->admin = aicPerson('super_admin');
});

afterEach(function (): void {
    aicWipe();
});

function aicWipe(): void
{
    DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_eval_runs, ai_task_routes, ai_model_prices, ai_model_channels, ai_models, ai_provider_keys, ai_providers restart identity cascade');
}

function aicPerson(?string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    if ($role !== null) {
        app(PlatformStaffRoster::class)->setRole($user, $role);
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function aicScreen(User $as, string $tab = AiConsoleAccess::OVERVIEW): Testable
{
    return Livewire::actingAs($as)->withQueryParams(['tab' => $tab])->test(Index::class);
}

/** The channel of a seeded model at a seeded provider. */
function aicChannel(string $driver, string $ref): AiModelChannel
{
    return AiModelChannel::query()->where('model_ref', $ref)
        ->where('provider_id', AiProvider::query()->where('driver', $driver)->value('id'))->sole();
}

function aicDaily(int $channel, string $task, string $day, int $micro, int $stripe = 0): void
{
    DB::connection('pgsql_admin')->table('ai_usage_daily')->insert([
        'day' => $day, 'channel_id' => $channel, 'task' => $task, 'stripe' => $stripe, 'calls' => 1, 'cost_micro_usd' => $micro,
    ]);
}

function aicMonthly(int $tenant, string $period, int $micro): void
{
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->insert([
        'tenant_id' => $tenant, 'period' => $period, 'cost_micro_usd' => $micro, 'calls' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('opens for the administrators and the billing staff, and tells the support staff why not', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $path = $this->host.'/ai';
    $menu = 'href="'.route('platform.ai.index').'"';
    $this->get($path)->assertRedirect(route('platform.login'));
    $this->actingAs($this->admin)->get($path)->assertOk()->assertSee(__('admin.aic.split_title'))->assertSee($menu, false);

    $this->flushSession();
    $this->actingAs(aicPerson('billing'))->get($path)->assertOk()->assertSee(__('admin.aic.split_title'))->assertSee($menu, false);

    $this->flushSession();
    $this->actingAs(aicPerson('support'))->get($path)->assertOk()
        ->assertSee(__('admin.aic.noperm_title'))
        ->assertSee(__('admin.aic.noperm_text', ['group' => PlatformStaffWords::group('support')]))
        ->assertDontSee(__('admin.aic.split_title'))->assertDontSee($menu, false);

    $this->flushSession();
    $this->actingAs(aicPerson(null))->get($path)->assertForbidden();
});

it('is not on a website\'s address', function (): void {
    $this->actingAs($this->admin)->get('http://a.test/ai')->assertNotFound();
});

it('gives each staff group its own tabs and refuses the others, whatever is asked', function (): void {
    $access = app(AiConsoleAccess::class);
    $billing = aicPerson('billing');
    $support = aicPerson('support');
    expect($access->tabs($this->admin))->toBe(['overview', 'providers', 'models', 'routes'])
        ->and($access->tabs($billing))->toBe(['overview'])
        ->and($access->tabs($support))->toBe([])
        ->and($access->maySeeCost($support))->toBeFalse();

    aicScreen($billing, 'providers')->assertSet('tab', 'overview')->assertDontSee(__('admin.aic.keys_note'));
    aicScreen($billing)->call('openTab', 'models')->assertForbidden();
    aicScreen($support)->call('openTab', 'overview')->assertForbidden();
    aicScreen($support)->call('splitBy', 'job')->assertForbidden();
    aicScreen($support)->call('retry')->assertForbidden();
});

it('counts a permission the database does not hold yet as not given', function (): void {
    DB::connection('pgsql_admin')->table('permissions')->whereIn('name', ['platform.ai.manage', 'platform.ai.view'])->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(app(AiConsoleAccess::class)->tabs(aicPerson('billing')))->toBe([]);
});

it('shows the first three steps while there is no provider, on every tab', function (string $tab): void {
    aicScreen($this->admin, $tab)->assertSee(__('admin.aic.empty_title'))->assertSee(__('admin.aic.step3'))->assertDontSee(__('admin.aic.split_title'));
})->with(['overview', 'providers', 'models', 'routes']);

it('adds up the month every customer is metered by, in Vietnam time', function (): void {
    $this->travelTo('2026-12-31 18:30:00'); // 01:30 on 1 January in Vietnam
    $this->seed(AiCatalogSeeder::class);
    aicMonthly(1, '2026-12-01', 9_000_000);
    aicMonthly(1, '2027-01-01', 1_250_000);
    aicMonthly(2, '2027-01-01', 500_000);

    aicScreen($this->admin)->assertSee(__('admin.aic.kpi_cost', ['n' => 1]))->assertSee('1,75 USD')->assertDontSee('10,75 USD')
        ->assertDontSee('× 30');

    AiProvider::query()->where('status', 'active')->update(['daily_budget_micro_usd' => 1_000_000]);
    aicScreen($this->admin)->assertSee(__('admin.aic.kpi_ceiling', ['amount' => '30 USD']))->assertSee(__('admin.aic.kpi_meter', ['n' => 6]));
});

it('splits the month by provider and by job, stripes and short texts together, dearest first', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    $claude = aicChannel('anthropic', 'claude-haiku-4-5-20251001')->id;
    $image = aicChannel('openai', 'gpt-image-2')->id;
    aicDaily($claude, 'label', '2026-12-02', 100_000);
    aicDaily($claude, 'rewrite', '2026-12-02', 100_000, 3);
    aicDaily($claude, 'translate', '2026-11-30', 7_000_000);
    aicDaily($image, 'image_generate', '2026-12-03', 530_000);

    $data = app(AiConsoleData::class);
    expect($data->monthSplit('provider'))->toBe([['key' => 'OpenAI', 'micro' => 530_000], ['key' => 'Anthropic', 'micro' => 200_000]])
        ->and($data->monthSplit('job'))->toBe([['key' => 'image', 'micro' => 530_000], ['key' => 'label', 'micro' => 200_000]]);

    $html = aicScreen($this->admin)->assertSee('0,530 USD')->call('splitBy', 'job')->html();
    expect($html)->toMatch('~'.__('admin.aic.bar_image').'.*0,530 USD.*'.__('admin.aic.bar_label').'.*0,200 USD~s');
});

it('names what needs attention from the catalog', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    AiTaskRoute::query()->delete();
    AiTaskRoute::query()->create(['task' => 'translate', 'position' => 1, 'model_id' => aicChannel('anthropic', 'claude-haiku-4-5-20251001')->model_id, 'params' => ['max_tokens' => 1000]]);

    aicScreen($this->admin)
        ->assertSee(__('admin.aic.attn_data', ['name' => 'OpenAI']))
        ->assertSee(__('admin.aic.attn_one_provider', ['name' => __('admin.aic.job_translate')]))
        ->assertSee(__('admin.aic.attn_no_route', ['name' => __('admin.aic.job_image')]))
        ->assertSee(__('admin.aic.attn_price', ['name' => 'Gemini 3.6 Flash', 'date' => '01/01/2027']))
        ->assertSee('1,5 / 7,5 USD mỗi triệu token vào / ra')
        ->assertSee(__('admin.aic.go_models'));

    aicScreen(aicPerson('billing'))->assertDontSee(__('admin.aic.go_models'));
});

it('lists the providers with their keys counted, never shown', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $provider = AiProvider::query()->where('driver', 'anthropic')->sole();
    foreach (['active', 'off'] as $i => $status) {
        DB::connection('pgsql_admin')->table('ai_provider_keys')->insert([
            'ulid' => str_pad((string) $i, 26, '0', STR_PAD_LEFT), 'provider_id' => $provider->id, 'label' => 'Khoá '.$i, 'scope' => 'workspace', 'purpose' => 'any',
            'secret_encrypted' => 'cipher-text-'.$i, 'cipher_version' => 1, 'fingerprint' => str_repeat((string) $i, 64), 'last4' => 'zq9'.$i, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    aicScreen($this->admin, 'providers')
        ->assertSee(__('admin.aic.models_keys', ['models' => 3, 'keys' => 1]))
        ->assertSee(__('admin.aic.takes_no_calls'))->assertSee(__('admin.aic.data_missing'))
        ->assertDontSee('zq9')->assertDontSee('cipher-text');
});

it('lists the models with the price in force and the next dated one', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);

    aicScreen($this->admin, 'models')->assertSee('claude-haiku-4-5-20251001')->assertSee('1 / 5 USD mỗi triệu token vào / ra')
        ->assertSee('0,75 / 3,75 USD mỗi triệu token vào / ra')->assertDontSee('1,5 / 7,5 USD')
        ->assertSee('0,053 USD mỗi ảnh')->assertSee(__('admin.aic.price_next', ['date' => '01/01/2027']));
});

it('lists each job with its route, the newest eval score and what cannot run', function (): void {
    $this->seed(AiCatalogSeeder::class);
    AiTaskRoute::query()->delete();
    $claude = aicChannel('anthropic', 'claude-haiku-4-5-20251001');
    foreach ([$claude, aicChannel('gemini', 'gemini-3.6-flash')] as $i => $channel) {
        AiTaskRoute::query()->create(['task' => 'translate', 'position' => $i + 1, 'model_id' => $channel->model_id, 'params' => ['max_tokens' => 1000]]);
    }
    foreach ([[8000, '2026-12-01'], [9100, '2026-12-10']] as $i => [$score, $at]) {
        DB::connection('pgsql_admin')->table('ai_eval_runs')->insert([
            'ulid' => str_pad((string) $i, 26, '0', STR_PAD_LEFT), 'task' => 'translate', 'channel_id' => $claude->id, 'dataset_ref' => 'set', 'samples' => 10,
            'score_bp' => $score, 'cost_micro_usd' => 6_200, 'latency_p50_ms' => 3_100, 'latency_p95_ms' => 5_000, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    aicScreen($this->admin, 'routes')->assertSee('91/100')->assertDontSee('80/100')->assertSee('0,0062 USD')->assertSee('3,1 giây')
        ->assertSee(__('admin.aic.cannot_run', ['model' => 'Gemini 3.6 Flash']))->assertSee(__('admin.aic.no_eval'))
        ->assertSee(__('admin.aic.fallback', ['n' => 1]))
        ->assertSee(__('admin.aic.book_words'))->assertSee(__('admin.aic.book_images'));
});

it('says the figures did not load, and reads them again on request', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $fail = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
        if ($fail && str_contains($sql, 'ai_usage_monthly')) {
            throw new QueryException('pgsql', $sql, [], new PDOException('stopped'));
        }
    });

    $screen = aicScreen($this->admin)->assertSee(__('admin.aic.error_title'));
    $fail = false;
    $screen->call('retry')->assertDontSee(__('admin.aic.error_title'))->assertSee(__('admin.aic.split_title'));
});

it('writes money from whole micro-dollars', function (int $micro, string $vi, string $en): void {
    expect(AiMoney::usd($micro))->toBe($vi);
    app()->setLocale('en');
    expect(AiMoney::usd($micro))->toBe($en);
})->with([
    [0, '0 USD', '0 USD'],
    [40, 'dưới 0,0001 USD', 'under 0.0001 USD'],
    [6_200, '0,0062 USD', '0.0062 USD'],
    [53_000, '0,053 USD', '0.053 USD'],
    [200_000, '0,200 USD', '0.200 USD'],
    [1_500_000, '1,5 USD', '1.5 USD'],
    [999_999, '1 USD', '1 USD'],
    [1_234_567_890, '1.234,57 USD', '1,234.57 USD'],
]);

it('reads each tab in a fixed number of queries, however much is stored', function (string $tab): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    $count = function () use ($tab): int {
        app(PlatformAccess::class)->forgetMemo();
        DB::flushQueryLog();
        DB::enableQueryLog();
        aicScreen($this->admin, $tab)->assertOk();
        $catalog = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'ai_'));
        DB::disableQueryLog();

        return count($catalog);
    };
    $before = $count();

    $claude = aicChannel('anthropic', 'claude-haiku-4-5-20251001');
    foreach (range(1, 12) as $i) {
        $provider = $claude->provider->replicate(['ulid']);
        $provider->forceFill(['name' => 'Nhà cung cấp '.$i, 'org_ref' => 'org-'.$i, 'second_org_ack_by' => $this->admin->id, 'second_org_ack_at' => now(), 'second_org_ack_text_version' => 1])->save();
        $channel = AiModelChannel::query()->create(['model_id' => $claude->model_id, 'provider_id' => $provider->id, 'model_ref' => 'ref-'.$i, 'status' => 'active']);
        aicDaily($channel->id, 'translate', '2026-12-05', 1_000);
        aicMonthly(100 + $i, '2026-12-01', 1_000);
    }

    expect($count())->toBe($before)->toBeLessThanOrEqual(9);
})->with(['overview', 'providers', 'models', 'routes']);
