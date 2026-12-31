<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Ai\Index;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Ai\Console\AiConsoleData;
use App\Modules\Admin\Support\Ai\Console\AiMoney;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Database\Seeders\AiCatalogSeeder;
use Dom\HTMLDocument;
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

it('opens for the administrators and the billing staff, and gives the support staff the log alone', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $path = $this->host.'/ai';
    $menu = 'href="'.route('platform.ai.index').'"';
    $this->get($path)->assertRedirect(route('platform.login'));
    $this->actingAs($this->admin)->get($path)->assertOk()->assertSee(__('admin.aic.split_title'))->assertSee($menu, false);

    $this->flushSession();
    $this->actingAs(aicPerson('billing'))->get($path)->assertOk()->assertSee(__('admin.aic.split_title'))->assertSee($menu, false);

    $this->flushSession();
    $this->actingAs(aicPerson('support'))->get($path)->assertOk()
        ->assertSee(__('admin.aic.log_title'))->assertSee($menu, false)
        ->assertDontSee(__('admin.aic.split_title'))->assertDontSee(__('admin.aic.kpi_calls'));

    // platform staff whose group holds no right on the screen
    DB::connection('pgsql_admin')->table('permissions')->whereIn('name', ['platform.ai.manage', 'platform.ai.view', 'platform.ai.requests'])->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->flushSession();
    $this->actingAs(aicPerson('support'))->get($path)->assertOk()
        ->assertSee(__('admin.aic.noperm_title'))
        ->assertSee(__('admin.aic.noperm_text', ['group' => PlatformStaffWords::group('support')]))
        ->assertDontSee(__('admin.aic.log_title'))->assertDontSee($menu, false);
    $this->artisan('rbac:sync')->assertSuccessful();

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
    expect($access->tabs($this->admin))->toBe(['overview', 'providers', 'models', 'routes', 'logs', 'requests'])
        ->and($access->tabs($billing))->toBe(['overview', 'logs', 'requests'])
        ->and($access->tabs($support))->toBe(['logs', 'requests'])
        ->and($access->maySeeCost($support))->toBeFalse();

    aicScreen($billing, 'providers')->assertSet('tab', 'overview')->assertDontSee(__('admin.aic.keys_note'));
    aicScreen($billing)->call('openTab', 'models')->assertForbidden();
    aicScreen($support)->call('openTab', 'overview')->assertForbidden();
    aicScreen($support)->call('splitBy', 'job')->assertForbidden();
});

it('gives the support staff no cost figure, whatever is asked', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    aicMonthly(1, '2026-12-01', 7_770_000);
    aicDaily(AiQuotaBook::ENV_CHANNEL, 'translate', '2026-12-05', 7_770_000);
    $support = aicPerson('support');

    // the same address shows the figure to the billing staff
    $this->actingAs(aicPerson('billing'))->get($this->host.'/ai')->assertOk()->assertSee('7,77 USD');
    $this->flushSession();
    $this->actingAs($support)->get($this->host.'/ai?tab=overview')->assertOk()->assertDontSee(' USD')->assertDontSee('7770000');
    aicScreen($support)->set('tab', 'models')->set('by', 'job')->assertDontSee(' USD')->assertDontSee('7770000');
});

it('counts a permission the database does not hold yet as not given', function (): void {
    DB::connection('pgsql_admin')->table('permissions')->whereIn('name', ['platform.ai.manage', 'platform.ai.view'])->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // the right to handle requests opens their tab and no other
    expect(app(AiConsoleAccess::class)->tabs(aicPerson('billing')))->toBe(['requests']);

    DB::connection('pgsql_admin')->table('permissions')->where('name', 'platform.ai.requests')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect(app(AiConsoleAccess::class)->tabs(aicPerson('billing')))->toBe([]);
});

it('gives staff who only handle customers\' requests that tab alone, whatever is asked', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    aicMonthly(1, '2026-12-01', 7_770_000);
    DB::connection('pgsql_admin')->table('permissions')->whereIn('name', ['platform.ai.manage', 'platform.ai.view'])->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $staff = aicPerson('billing');

    foreach (['overview', 'providers', 'models', 'routes', 'logs', 'requests'] as $tab) {
        $screen = aicScreen($staff, $tab)->assertSet('tab', 'requests')->assertSee(__('admin.aic.rq_title'))
            ->assertViewHas('tabs', ['requests'])->assertViewHas('catalog', fn (mixed $value): bool => $value === null)->assertViewHas('cost', 0)->assertViewHas('split', [])
            ->assertViewHas('today', fn (mixed $value): bool => $value === null)->assertViewHas('calls', fn (mixed $value): bool => $value === null)->assertDontSee(' USD')->assertDontSee('Claude');
        // set from the page, not by its button
        $screen->set('tab', $tab)->assertSet('tab', 'requests')->assertViewHas('catalog', fn (mixed $value): bool => $value === null)->assertViewHas('calls', fn (mixed $value): bool => $value === null);
        if ($tab !== 'requests') {
            aicScreen($staff)->call('openTab', $tab)->assertForbidden();
        }
    }
    aicScreen($staff)->call('splitBy', 'job')->assertForbidden();
    $this->actingAs($staff)->get($this->host.'/ai?tab=models')->assertOk()->assertSee(__('admin.aic.rq_title'))
        ->assertDontSee(__('admin.aic.readonly_note'))->assertDontSee(__('admin.aic.support_note'))->assertDontSee(' USD');
});

it('says there is no provider yet, on every tab, with nothing to press', function (string $tab): void {
    $screen = aicScreen($this->admin, $tab)->assertSee(__('admin.aic.empty_title'))->assertSee(__('admin.aic.empty_text'))
        ->assertDontSee(__('admin.aic.split_title'))->assertDontSee(__('admin.aic.attn_no_provider'))->assertDontSeeHtml('<ol');
    // only the tabs are pressed: the card has no button of its own
    preg_match_all('~wire:click="(\w+)~', $screen->html(), $pressed);
    expect(array_values(array_unique($pressed[1])))->toBe(['openTab']);
})->with(['overview', 'providers', 'models', 'routes']);

it('shows the administrators what the AI has cost, provider entered or not', function (): void {
    $this->travelTo('2026-12-10 05:00:00');
    aicMonthly(1, '2026-12-01', 7_770_000);
    aicDaily(AiQuotaBook::ENV_CHANNEL, 'translate', '2026-12-05', 7_770_000);

    aicScreen($this->admin)->assertSee('7,77 USD')->assertSee(__('admin.aic.split_title'))->assertDontSee(__('admin.aic.empty_title'))
        ->assertSee(__('admin.aic.split_note'))->assertSee(__('admin.aic.kpi_no_ceiling'))->assertDontSee(__('admin.aic.attention_none'))
        ->assertSeeInOrder([__('admin.aic.attention_count', ['n' => 1]), __('admin.aic.attn_no_provider'), __('admin.aic.attn_no_provider_text'), __('admin.aic.go_providers')]);
    // the count on the overview's tab is the same from another tab
    aicScreen($this->admin, 'providers')->assertSee(__('admin.aic.empty_title'))->assertViewHas('cost', 7_770_000);
    // the billing staff are told too, and have no tab to be sent to
    aicScreen(aicPerson('billing'))->assertSee(__('admin.aic.attn_no_provider'))->assertDontSee(__('admin.aic.go_providers'));
});

it('tells the administrators the screen is for viewing only, and the others not that', function (): void {
    aicScreen($this->admin)->assertSee(__('admin.aic.readonly_note'))->assertDontSee(__('admin.aic.support_note'));
    aicScreen(aicPerson('billing'))->assertDontSee(__('admin.aic.readonly_note'))->assertDontSee(__('admin.aic.support_note'));
    aicScreen(aicPerson('support'), 'logs')->assertSee(__('admin.aic.support_note'))->assertDontSee(__('admin.aic.readonly_note'));
});

it('names a running provider that lacks a data commitment, with the way to the providers', function (): void {
    $this->seed(AiCatalogSeeder::class);
    AiProvider::query()->update(['status' => 'paused', 'no_training' => true, 'dpa_signed_at' => '2026-12-01']);
    $name = AiProvider::query()->where('driver', 'anthropic')->value('name');
    aicScreen($this->admin)->assertDontSee(__('admin.aic.attn_data', ['name' => $name]));

    AiProvider::query()->where('driver', 'anthropic')->update(['status' => 'active', 'dpa_signed_at' => null]);
    aicScreen($this->admin)->assertSeeInOrder([__('admin.aic.attn_data', ['name' => $name]), __('admin.aic.attn_data_running_text'), __('admin.aic.go_providers_data')])
        ->assertDontSee(__('admin.aic.attn_data_text'))->assertDontSee(__('admin.aic.attn_no_provider'));
    aicScreen(aicPerson('billing'))->assertSee(__('admin.aic.attn_data_running_text'))->assertDontSee(__('admin.aic.go_providers_data'));
});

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
    aicMonthly(1, '2026-12-01', 730_000);

    $data = app(AiConsoleData::class);
    $named = fn (string $key, int $micro): array => ['kind' => 'named', 'key' => $key, 'micro' => $micro];
    expect($data->monthSplit('provider', 730_000))->toBe([$named('OpenAI', 530_000), $named('Anthropic', 200_000)])
        ->and($data->monthSplit('job', 730_000))->toBe([$named('image', 530_000), $named('label', 200_000)]);

    $html = aicScreen($this->admin)->assertSee('0,530 USD')->call('splitBy', 'job')->html();
    expect($html)->toMatch('~'.__('admin.aic.bar_image').'.*0,530 USD.*'.__('admin.aic.bar_label').'.*0,200 USD~s');
});

it('names the calls through the shared connection, and the lines always add up to the total', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    $claude = aicChannel('anthropic', 'claude-haiku-4-5-20251001');
    aicDaily(AiQuotaBook::ENV_CHANNEL, 'translate', '2026-12-05', 1_200_000);
    aicDaily(AiQuotaBook::ENV_CHANNEL, 'seo_pair', '2026-12-06', 300_000);
    aicDaily($claude->id, 'translate', '2026-12-06', 100_001);
    aicDaily(987_654, 'translate', '2026-12-06', 40_000); // a channel the catalog no longer holds
    aicMonthly(1, '2026-12-01', 2_000_000);

    $data = app(AiConsoleData::class);
    $total = $data->monthCost();
    expect($data->monthSplit('provider', $total))->toBe([
        ['kind' => 'shared', 'key' => '', 'micro' => 1_500_000],
        ['kind' => 'named', 'key' => 'Anthropic', 'micro' => 100_001],
        ['kind' => 'rest', 'key' => '', 'micro' => 399_999],
    ])->and($data->monthSplit('job', $total))->toBe([
        ['kind' => 'named', 'key' => 'translate', 'micro' => 1_340_001],
        ['kind' => 'named', 'key' => 'seo', 'micro' => 300_000],
        ['kind' => 'rest', 'key' => '', 'micro' => 359_999],
    ]);
    foreach (['provider', 'job'] as $by) {
        expect(array_sum(array_column($data->monthSplit($by, $total), 'micro')))->toBe(2_000_000);
    }

    aicScreen($this->admin)->assertSeeInOrder([__('admin.aic.split_shared'), '1,5 USD', 'Anthropic', '0,100 USD', __('admin.aic.split_rest'), '0,400 USD']);
});

it('draws a month whose cost has no split yet as one line, and no line below nothing', function (): void {
    $this->travelTo('2026-11-30 18:30:00'); // 01:30 on 1 December in Vietnam, still November in UTC
    $this->seed(AiCatalogSeeder::class);
    aicDaily(AiQuotaBook::ENV_CHANNEL, 'translate', '2026-11-30', 640_000);
    aicMonthly(1, '2026-12-01', 640_000);
    $data = app(AiConsoleData::class);

    foreach (['provider', 'job'] as $by) {
        expect($data->monthSplit($by, $data->monthCost()))->toBe([['kind' => 'rest', 'key' => '', 'micro' => 640_000]])
            ->and($data->monthSplit($by, 0))->toBe([]);
    }
    aicScreen($this->admin)->assertSee(__('admin.aic.split_rest'))->assertSee('0,640 USD');

    // a call settled between the two reads: the split is ahead of the total, which stays as it was read
    aicDaily(AiQuotaBook::ENV_CHANNEL, 'translate', '2026-12-01', 700_000);
    expect($data->monthSplit('provider', 640_000))->toBe([['kind' => 'shared', 'key' => '', 'micro' => 700_000]]);
});

it('names what needs attention from the catalog', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    AiTaskRoute::query()->delete();
    AiTaskRoute::query()->create(['task' => 'translate', 'position' => 1, 'model_id' => aicChannel('anthropic', 'claude-haiku-4-5-20251001')->model_id, 'params' => ['max_tokens' => 1000]]);
    AiTaskRoute::query()->create(['task' => 'seo_pair', 'position' => 1, 'model_id' => aicChannel('gemini', 'gemini-3.6-flash')->model_id, 'params' => ['max_tokens' => 1000]]);

    aicScreen($this->admin)
        ->assertSee(__('admin.aic.attn_data', ['name' => 'OpenAI']))
        ->assertSee(__('admin.aic.attn_one_provider', ['name' => __('admin.aic.job_translate')]))
        ->assertSee(__('admin.aic.attn_no_route', ['name' => __('admin.aic.job_seo')]))
        ->assertDontSee(__('admin.aic.attn_no_route', ['name' => __('admin.aic.job_image')])) // no route was entered for it
        ->assertSee(__('admin.aic.attn_price', ['name' => 'Gemini 3.6 Flash', 'date' => '01/01/2027']))
        ->assertSee('1,5 / 7,5 USD mỗi triệu token vào / ra')
        ->assertSee(__('admin.aic.go_models'));

    aicScreen(aicPerson('billing'))->assertDontSee(__('admin.aic.go_models'));
});

it('says nothing about routes while none is entered, and that every job has one only when it is so', function (): void {
    $this->travelTo('2027-02-01 05:00:00'); // no dated price to come
    $this->seed(AiCatalogSeeder::class);
    AiTaskRoute::query()->delete();
    AiProvider::query()->update(['no_training' => true, 'dpa_signed_at' => '2026-12-01']);
    $attention = fn (): array => app(AiConsoleData::class)->catalog()->attention();

    expect($attention())->toBe([]);
    aicScreen($this->admin)->assertSee(__('admin.aic.attention_none'))->assertDontSee(__('admin.aic.attention_none_routes'));
    // the overview says a month without cost is one, and the routes tab names the state of each of the six jobs
    aicScreen($this->admin)->assertSee(__('admin.aic.split_none'))->assertDontSee(__('admin.aic.split_note'));
    $routes = aicScreen($this->admin, 'routes')->html();
    expect(substr_count($routes, __('admin.aic.route_none')))->toBe(count(AiConsoleData::JOBS));

    // every task on two running providers
    AiProvider::query()->update(['status' => 'active']);
    AiModelChannel::query()->update(['status' => 'active']);
    $claude = aicChannel('anthropic', 'claude-haiku-4-5-20251001')->model_id;
    foreach (array_diff(AiTaskRoute::TASKS, ['rewrite']) as $task) {
        AiTaskRoute::query()->create(['task' => $task, 'position' => 1, 'model_id' => $claude, 'params' => ['max_tokens' => 1000]]);
    }
    expect($attention())->toBe([]);
    aicScreen($this->admin)->assertDontSee(__('admin.aic.attention_none_routes')); // «Viết lại» has no route

    AiTaskRoute::query()->create(['task' => 'rewrite', 'position' => 1, 'model_id' => $claude, 'params' => ['max_tokens' => 1000]]);
    aicScreen($this->admin)->assertSee(__('admin.aic.attention_none'))->assertSee(__('admin.aic.attention_none_routes'));
});

it('lists the providers with their keys counted, never shown', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $provider = AiProvider::query()->where('driver', 'anthropic')->sole();
    // «q#9»: with a sign no random id or class of the page can hold
    foreach (['active', 'off'] as $i => $status) {
        DB::connection('pgsql_admin')->table('ai_provider_keys')->insert([
            'ulid' => str_pad((string) $i, 26, '0', STR_PAD_LEFT), 'provider_id' => $provider->id, 'label' => 'Khoá '.$i, 'scope' => 'workspace', 'purpose' => 'any',
            'secret_encrypted' => 'cipher-text-'.$i, 'cipher_version' => 1, 'fingerprint' => str_repeat((string) $i, 64), 'last4' => 'q#9'.$i, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    aicScreen($this->admin, 'providers')
        ->assertSee(__('admin.aic.models_keys', ['models' => 3, 'keys' => 1]))
        ->assertSee(__('admin.aic.paused'))->assertSee(__('admin.aic.data_missing'))
        ->assertDontSee('q#9')->assertDontSee('cipher-text');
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

it('keeps the name of a routed model whose channels are all retired', function (): void {
    $this->seed(AiCatalogSeeder::class);
    AiTaskRoute::query()->delete();
    $flash = aicChannel('gemini', 'gemini-3.6-flash');
    AiTaskRoute::query()->create(['task' => 'translate', 'position' => 1, 'model_id' => $flash->model_id, 'params' => ['max_tokens' => 1000]]);
    AiModelChannel::query()->where('model_id', $flash->model_id)->update(['status' => 'retired']);

    aicScreen($this->admin, 'routes')->assertSee(__('admin.aic.cannot_run', ['model' => 'Gemini 3.6 Flash']));
});

it('dims what is on screen while it reads, and hands the focus to the open tab when the pressed button is gone', function (): void {
    $this->seed(AiCatalogSeeder::class);

    aicScreen($this->admin)->assertSeeHtml('wire:loading.delay.class="pointer-events-none opacity-55"')->assertSeeHtml('wire:loading.delay.attr="aria-busy"')
        ->assertDontSeeHtml('wire:loading.delay.class="hidden"')
        ->assertSeeInOrder(['role="status"', '<svg', __('admin.aic.loading')], false)
        ->assertSeeHtml('x-on:aic-focus.window')->assertSeeHtml('id="ai-panel-tab-models"')
        ->call('openTab', 'models')->assertDispatched('aic-focus', id: 'ai-panel-tab-models')
        ->call('retry')->assertDispatched('aic-focus', id: 'ai-panel-tab-models')
        ->call('splitBy', 'job')->assertNotDispatched('aic-focus');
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

it('reads each tab in a fixed number of queries, however much is stored', function (string $tab, ?int $ceiling, int $most): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    AiProvider::query()->update(['daily_budget_micro_usd' => $ceiling]);
    $count = function () use ($tab): int {
        app(PlatformAccess::class)->forgetMemo();
        DB::flushQueryLog();
        DB::enableQueryLog();
        aicScreen($this->admin, $tab)->assertOk();
        $reads = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'ai_'));
        DB::disableQueryLog();
        // the tab's number of customers' new requests is one read of its own
        $catalog = array_filter($reads, fn (array $q): bool => ! str_contains($q['query'], 'ai_topup_requests'));
        expect(count($reads) - count($catalog))->toBe(1);

        return count($catalog);
    };
    $claude = aicChannel('anthropic', 'claude-haiku-4-5-20251001');
    AiTaskRoute::query()->create(['task' => 'translate', 'position' => 1, 'model_id' => $claude->model_id, 'params' => ['max_tokens' => 1000]]);
    $before = $count();

    AiTaskRoute::query()->create(['task' => 'translate', 'position' => 2, 'model_id' => aicChannel('gemini', 'gemini-3.6-flash')->model_id, 'params' => ['max_tokens' => 1000]]);
    foreach (range(1, 12) as $i) {
        $provider = $claude->provider->replicate(['ulid']);
        $provider->forceFill(['name' => 'Nhà cung cấp '.$i, 'org_ref' => 'org-'.$i, 'second_org_ack_by' => $this->admin->id, 'second_org_ack_at' => now(), 'second_org_ack_text_version' => 1])->save();
        $channel = AiModelChannel::query()->create(['model_id' => $claude->model_id, 'provider_id' => $provider->id, 'model_ref' => 'ref-'.$i, 'status' => 'active']);
        aicDaily($channel->id, 'translate', '2026-12-05', 1_000);
        aicMonthly(100 + $i, '2026-12-01', 1_000);
    }

    expect($count())->toBe($before)->toBeLessThanOrEqual($most);
})->with(['overview', 'providers', 'models', 'routes'])->with(['no ceiling' => [null, 10], 'ceilings, which need the cost of the day' => [1_000, 11]]);

it('tells each provider\'s cost of today and how it stands to its ceiling, and what needs attention for it', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $claude = aicChannel('anthropic', 'claude-haiku-4-5-20251001');
    $image = aicChannel('openai', 'gpt-image-2');
    $today = now('UTC')->toDateString();
    aicDaily($claude->id, 'label', $today, 500_000);
    aicDaily($claude->id, 'rewrite', $today, 299_999, 3);
    aicDaily($claude->id, 'label', now('UTC')->subDay()->toDateString(), 9_000_000);
    aicDaily(0, 'label', $today, 9_000_000);
    $of = function (?int $ceiling, string $status = 'active') use ($claude): array {
        AiProvider::query()->whereKey($claude->provider_id)->update(['daily_budget_micro_usd' => $ceiling, 'status' => $status, 'name' => 'Claude']);
        $catalog = app(AiConsoleData::class)->catalog();
        $day = app(AiConsoleData::class)->today($catalog);

        return [$day[$claude->provider_id], $catalog->ceilingAttention($day), $day];
    };

    [$own, $items, $day] = $of(null);
    expect($own)->toBe(['spent' => 799_999, 'state' => null])->and($items)->toBe([])
        ->and($day[$image->provider_id])->toBe(['spent' => 0, 'state' => null]);
    expect(array_slice($of(1_000_000), 0, 2))->toBe([['spent' => 799_999, 'state' => null], []]);
    aicDaily($claude->id, 'translate', $today, 1);
    expect(array_slice($of(1_000_000), 0, 2))->toBe([['spent' => 800_000, 'state' => 'near'], [['kind' => 'ceiling_near', 'subject' => 'Claude', 'channel' => null, 'provider' => $claude->provider_id]]]);
    expect(array_slice($of(800_000), 0, 2))->toBe([['spent' => 800_000, 'state' => 'reached'], [['kind' => 'ceiling_reached', 'subject' => 'Claude', 'channel' => null, 'provider' => $claude->provider_id]]]);
    // a paused provider is not stopped by its ceiling
    expect($of(800_000, 'paused')[1])->toBe([]);
});

/** The seeded Anthropic provider, named «Claude», with $spent today and the daily ceiling $ceiling. */
function aicSpent(int $spent, ?int $ceiling): AiProvider
{
    $channel = aicChannel('anthropic', 'claude-haiku-4-5-20251001');
    DB::connection('pgsql_admin')->table('ai_usage_daily')->where('channel_id', $channel->id)->delete();
    aicDaily($channel->id, 'translate', now('UTC')->toDateString(), $spent);
    AiProvider::query()->whereKey($channel->provider_id)->update(['daily_budget_micro_usd' => $ceiling, 'name' => 'Claude', 'no_training' => true, 'dpa_signed_at' => '2026-12-01']);

    return $channel->provider->refresh();
}

/** Another provider of $provider's vendor, running, with one key in use. */
function aicTwin(AiProvider $provider, User $by): AiProvider
{
    $twin = $provider->replicate(['ulid']);
    $twin->forceFill(['name' => 'Claude 2', 'org_ref' => 'org-2', 'daily_budget_micro_usd' => null, 'second_org_ack_by' => $by->id, 'second_org_ack_at' => now(), 'second_org_ack_text_version' => 1])->save();
    DB::connection('pgsql_admin')->table('ai_provider_keys')->insert([
        'ulid' => str_repeat('2', 26), 'provider_id' => $twin->id, 'label' => 'Khoá', 'scope' => 'workspace', 'purpose' => 'any', 'secret_encrypted' => 'cipher',
        'cipher_version' => 1, 'fingerprint' => str_repeat('2', 64), 'last4' => '2222', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $twin;
}

it('shows what each provider cost today beside its ceiling, and warns from 80% on', function (int $spent, ?int $ceiling, string $words, string $width, bool $warns, bool $capped): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    $claude = aicSpent($spent, $ceiling);
    $page = HTMLDocument::createFromString(aicScreen($this->admin, 'providers')->html(), LIBXML_NOERROR);
    $row = $page->querySelector('[wire\\:key="provider-'.$claude->ulid.'"]');
    $cell = $row?->querySelector('[data-ai-spend]');
    $bar = $cell?->querySelector('i');

    expect(trim((string) preg_replace('/\s+/u', ' ', (string) $cell?->textContent)))->toBe(__('admin.aic.col_spend').': '.$words)
        ->and($bar?->getAttribute('style'))->toBe('width:'.$width)
        ->and(str_contains((string) $bar?->getAttribute('class'), 'bg-warning-base'))->toBe($warns)
        ->and(str_contains((string) $row?->textContent, __('admin.aic.capped')))->toBe($capped)
        ->and(str_contains((string) $row?->textContent, __('admin.aic.running')))->toBe(! $capped);
})->with([
    '79%' => [7_900_000, 10_000_000, '7,9 USD / 10 USD', '79%', false, false],
    'just under 80%' => [7_999_999, 10_000_000, '8 USD / 10 USD', '79%', false, false],
    '80%' => [8_000_000, 10_000_000, '8 USD / 10 USD', '80%', true, false],
    'just under the ceiling' => [9_999_999, 10_000_000, '10 USD / 10 USD', '99%', true, false],
    '100%' => [10_000_000, 10_000_000, '10 USD / 10 USD', '100%', true, true],
    'past it' => [12_500_000, 10_000_000, '12,5 USD / 10 USD', '100%', true, true],
    'a ceiling of nothing' => [1_000_000, 0, '1 USD / 0 USD', '100%', true, true],
    'none' => [8_000_000, null, '8 USD · không đặt trần', '0%', false, false],
]);

it('keeps the other tabs when the cost of today cannot be read, and says so on the overview', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $claude = aicSpent(800_000, 1_000_000);
    aicTwin($claude, $this->admin)->forceFill(['daily_budget_micro_usd' => 0])->save(); // at its own ceiling: it takes no calls
    DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_contains($query, 'as provider_id, sum(cost_micro_usd) as spent')) {
            throw new QueryException('pgsql', $query, $bindings, new PDOException('canceling statement due to statement timeout'));
        }
    });

    $screen = aicScreen($this->admin, 'providers')->assertSet('failed', false);
    $page = HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR);
    expect($page->querySelector('[wire\\:key="provider-'.$claude->ulid.'"]')?->textContent)
        ->toContain('— / 1 USD', __('admin.aic.cap_unread'), __('admin.aic.pv_edit'), __('admin.aic.paused'))->not->toContain(__('admin.aic.running'))
        ->and((string) $page->getElementById('ai-panel-tab-overview')?->textContent)->not->toMatch('/\d/');
    $screen->call('editProvider', $claude->ulid)->assertSee(__('admin.aic.cap_pauses'))->assertDontSee(__('admin.aic.cap_moves'));
    aicScreen($this->admin, 'models')->assertSet('failed', false);
    aicScreen($this->admin)->assertSet('failed', true)->assertDontSee(__('admin.aic.attention_none'));
});

it('finds a provider near its ceiling by itself, not by a name that reads as the same number', function (): void {
    $this->travelTo('2027-02-01 05:00:00'); // no dated price to come
    $this->seed(AiCatalogSeeder::class);
    $first = aicSpent(900_000, null);
    aicTwin($first, $this->admin)->forceFill(['name' => '10.0', 'daily_budget_micro_usd' => 0])->save();
    $first->forceFill(['name' => '10'])->save();
    aicScreen($this->admin)->assertSee(__('admin.aic.attn_ceiling', ['name' => '10.0', 'n' => 100]));
});

it('says a paused provider is paused, also at its ceiling', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $claude = aicSpent(2_000_000, 1_000_000);
    $claude->forceFill(['status' => 'paused'])->save();
    $row = HTMLDocument::createFromString(aicScreen($this->admin, 'providers')->html(), LIBXML_NOERROR)->querySelector('[wire\\:key="provider-'.$claude->ulid.'"]');
    expect($row?->textContent)->toContain(__('admin.aic.paused'), '2 USD / 1 USD')->not->toContain(__('admin.aic.capped'));
    aicScreen($this->admin)->assertDontSee(__('admin.aic.attn_ceiling', ['name' => 'Claude', 'n' => 200]));
});

it('names a provider near its ceiling or at it, and what stops then', function (int $spent, ?int $percent): void {
    $this->travelTo('2027-02-01 05:00:00'); // no dated price to come
    $this->seed(AiCatalogSeeder::class);
    AiProvider::query()->update(['no_training' => true, 'dpa_signed_at' => '2026-12-01']);
    aicSpent($spent, 1_000_000);
    $jobs = implode(', ', array_map(fn (string $job): string => __('admin.aic.job_'.$job), ['translate', 'seo', 'label', 'post']));
    $stops = trans_choice('admin.aic.cap_stops', 4, ['name' => 'Claude', 'n' => 4, 'jobs' => $jobs]);
    if ($percent === null) {
        aicScreen($this->admin)->assertSee(__('admin.aic.attention_none'))->assertDontSee($stops);

        return;
    }

    aicScreen($this->admin)->assertSeeInOrder([__('admin.aic.attention_count', ['n' => 1]), __('admin.aic.attn_ceiling', ['name' => 'Claude', 'n' => $percent]), $stops, __('admin.aic.go_providers_data')])
        ->assertDontSee(__('admin.aic.cap_moves'));
    // the count stands on the overview's tab whichever tab is open
    $tab = HTMLDocument::createFromString(aicScreen($this->admin, 'models')->html(), LIBXML_NOERROR)->getElementById('ai-panel-tab-overview');
    expect((string) $tab?->textContent)->toMatch('/\b1\b/');
    // the billing staff are told too, and have no tab to be sent to
    aicScreen(aicPerson('billing'))->assertSee(__('admin.aic.attn_ceiling', ['name' => 'Claude', 'n' => $percent]))->assertDontSee(__('admin.aic.go_providers_data'));
})->with(['79%' => [799_999, null], '80%' => [800_000, 80], 'just under the ceiling' => [999_999, 99], '100%' => [1_000_000, 100], 'past it' => [1_260_000, 126]]);

it('sends no cost of today to whoever may not see costs', function (): void {
    $this->seed(AiCatalogSeeder::class);
    aicSpent(8_430_000, 10_000_000);
    DB::enableQueryLog();
    $screen = aicScreen(aicPerson('support'), 'providers')->assertDontSee('8,43')->assertDontSee(__('admin.aic.attn_ceiling', ['name' => 'Claude', 'n' => 84]))
        ->assertViewHas('spend', [])->assertViewHas('catalog', null);
    expect(json_encode($screen->snapshot))->not->toContain('8430000')
        ->and(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'ai_usage_daily')))->toBe([]);
    DB::disableQueryLog();
    $screen->call('openTab', 'providers')->assertForbidden();
});

it('says the jobs go on with another provider only while one can take their calls', function (Closure $change, bool $moves): void {
    $this->seed(AiCatalogSeeder::class);
    $twin = aicTwin(aicSpent(900_000, 1_000_000), $this->admin);
    $change($twin);
    $screen = aicScreen($this->admin)->assertSee(__('admin.aic.attn_ceiling', ['name' => 'Claude', 'n' => 90]));
    $moves ? $screen->assertSee(__('admin.aic.cap_moves'))->assertDontSee(__('admin.aic.job_post').') ')
        : $screen->assertDontSee(__('admin.aic.cap_moves'))->assertSee(trans_choice('admin.aic.cap_stops', 4, ['name' => 'Claude', 'n' => 4,
            'jobs' => implode(', ', array_map(fn (string $job): string => __('admin.aic.job_'.$job), ['translate', 'seo', 'label', 'post']))]));
})->with([
    'one that runs with a key' => [fn () => null, true],
    'below its own ceiling' => [fn (AiProvider $twin) => $twin->forceFill(['daily_budget_micro_usd' => 5_000_000])->save(), true],
    'at its own ceiling' => [fn (AiProvider $twin) => $twin->forceFill(['daily_budget_micro_usd' => 0])->save(), false],
    'paused' => [fn (AiProvider $twin) => $twin->forceFill(['status' => 'paused'])->save(), false],
    'of another vendor' => [fn (AiProvider $twin) => $twin->forceFill(['driver' => 'openai'])->save(), false],
    'its key off' => [fn () => DB::connection('pgsql_admin')->table('ai_provider_keys')->update(['status' => 'off']), false],
    'its key expired' => [fn () => DB::connection('pgsql_admin')->table('ai_provider_keys')->update(['expires_at' => now()->subDay()]), false],
]);

it('names no job for a provider near its ceiling that none runs on', function (): void {
    $this->seed(AiCatalogSeeder::class);
    foreach (['translate', 'seo_pair', 'rewrite', 'write_post', 'check', 'learn_voice'] as $task) {
        config(["bs-ai.{$task}.provider" => 'openai']);
    }
    aicSpent(1_000_000, 1_000_000);
    aicScreen($this->admin)->assertSeeInOrder([__('admin.aic.attn_ceiling', ['name' => 'Claude', 'n' => 100]), __('admin.aic.cap_pauses')])->assertDontSee(__('admin.aic.cap_moves'));
});

it('gives the month a ceiling only when every running provider has one, and names one that has none', function (): void {
    $this->travelTo('2026-12-20 05:00:00');
    $this->seed(AiCatalogSeeder::class);
    aicMonthly(1, '2026-12-01', 6_000_000);
    $claude = aicSpent(0, null);
    $none = __('admin.aic.kpi_no_month_ceiling', ['name' => 'Claude']);
    aicScreen($this->admin)->assertSee($none)->assertDontSee('× 30')->assertDontSee(__('admin.aic.kpi_no_ceiling'));

    // the paused ones have none either, and spend nothing
    $claude->forceFill(['daily_budget_micro_usd' => 500_000])->save();
    aicScreen($this->admin)->assertSee(__('admin.aic.kpi_ceiling', ['amount' => '15 USD']))->assertSee(__('admin.aic.kpi_meter', ['n' => 40]))->assertDontSee($none);

    AiProvider::query()->where('driver', 'openai')->update(['status' => 'active']);
    aicScreen($this->admin)->assertSee(__('admin.aic.kpi_no_month_ceiling', ['name' => 'OpenAI']))->assertDontSee('× 30')->assertDontSee(__('admin.aic.kpi_no_ceiling'));
});

it('reads an amount a person types as whole micro-dollars, and refuses one that could be another amount', function (string $typed, int|false|null $micro): void {
    expect(AiMoney::micro($typed))->toBe($micro);
})->with([
    ['', null], ['   ', null], ['0', 0], ['10', 10_000_000], ['10.5', 10_500_000], ['10,5', 10_500_000], [" 10,50\u{A0}", 10_500_000],
    ['0.000001', 1], ['1.123456', 1_123_456], ['0,125', 125_000], ['1234.567', 1_234_567_000], ['1.0000', 1_000_000], ['1.1250', 1_125_000],
    ['100000', 100_000_000_000], ['100000.00', 100_000_000_000],
    // three digits after one mark: a thousand, or one with three decimals
    ['1.000', false], ['1,000', false], ['12.500', false], ['100,000', false], ['10.125', false],
    ['1.000,50', false], ['1,000.50', false], ['1.000.000', false], ['1 000', false], ['10..5', false],
    ['-1', false], ['+1', false], ['1e3', false], ['10 USD', false], ['$10', false], ['0x1A', false], ['١٠', false],
    ['.5', false], ['10.', false], ['1.1234567', false], ["10\n5", false],
    ['100000.000001', false], ['100001', false], ['99999999999999999999999999', false],
]);

it('writes a stored amount for the field so that it is read back as the same amount', function (int $micro, string $vi, string $en): void {
    foreach (['vi' => $vi, 'en' => $en] as $locale => $written) {
        app()->setLocale($locale);
        expect(AiMoney::typed($micro))->toBe($written)->and(AiMoney::micro($written))->toBe($micro);
    }
})->with([
    [0, '0', '0'], [1, '0,000001', '0.000001'], [10_000_000, '10', '10'], [10_500_000, '10,5', '10.5'],
    [1_125_000, '1,1250', '1.1250'], [125_000, '0,1250', '0.1250'], [1_000_000_000, '1000', '1000'], [100_000_000_000, '100000', '100000'],
]);
