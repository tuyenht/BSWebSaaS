<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Ai\Index;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Admin\Support\Ai\Console\AiProviderEditor;
use App\Modules\Admin\Support\Ai\Console\AiProviderResult;
use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Ai\AiKeyUnavailable;
use Database\Seeders\AiCatalogSeeder;
use Dom\HTMLDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\LastPlaceTaken;

/*
 * The «Nhà cung cấp» tab of the AI console: trying, changing, pausing and resuming a provider and its keys.
 * No provider is ever called: every request is faked.
 */

const APE_FIRST = 'test-key-first-1111';
const APE_SECOND = 'test-key-second-2222';

beforeEach(function (): void {
    seedTenancy();
    apeWipe();
    DB::connection('pgsql_admin')->statement('truncate users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['ai.providers.anthropic.key' => 'test-server-key-0000', 'ai.providers.openai.key' => '', 'ai.providers.gemini.key' => '']);
    Http::preventStrayRequests();
    $this->seed(AiCatalogSeeder::class);
    $this->admin = apePerson('super_admin');
    $this->claude = AiProvider::query()->where('driver', 'anthropic')->sole();
});

afterEach(function (): void {
    apeWipe();
});

function apeWipe(): void
{
    DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_eval_runs, ai_task_routes, ai_model_prices, ai_model_channels, ai_models, ai_provider_keys, ai_providers restart identity cascade');
}

function apePerson(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformStaffRoster::class)->setRole($user, $role);
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function apeScreen(User $as): Testable
{
    return Livewire::actingAs($as)->withQueryParams(['tab' => 'providers'])->test(Index::class);
}

function apeKey(AiProvider $provider, string $secret, string $status = 'active'): AiProviderKey
{
    $key = app(AiKeyVault::class)->store($provider, 'Khoá '.substr($secret, -4), $secret);
    AiProviderKey::query()->whereKey($key->id)->update(['status' => $status]);

    return $key->refresh();
}

function apeCommit(AiProvider $provider, string $status = 'active'): void
{
    AiProvider::query()->whereKey($provider->id)->update(['no_training' => true, 'dpa_signed_at' => '2026-12-01', 'status' => $status]);
}

/** @return array<int, array<string, mixed>> what was audited about the AI providers, oldest first */
function apeAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'platform.ai_provider.%')->orderBy('id')->get()
        ->map(fn (object $row): array => ['action' => $row->action, 'actor' => $row->actor_id] + (array) json_decode((string) $row->meta, true))->all();
}

it('lets only the administrators change a provider, whatever is asked', function (string $method, array $args, string $role): void {
    $args = array_map(fn (string|bool $arg): string|bool => $arg === 'ULID' ? $this->claude->ulid : $arg, $args);
    apeScreen(apePerson($role))->call($method, ...$args)->assertForbidden();
    expect($this->claude->refresh()->status)->toBe('active')->and(AiProviderKey::query()->count())->toBe(0);
})->with([
    ['testProvider', ['ULID']], ['testDraft', []], ['editProvider', ['ULID']], ['resumeProvider', ['ULID']], ['pauseProvider', ['ULID']],
    ['confirmPause', []], ['cancelPause', []], ['undoPause', []], ['addKey', ['x', APE_FIRST]], ['switchKey', ['x', true]], ['dropKey', ['x']],
    ['saveProvider', []], ['dropDraft', []],
])->with(['billing', 'support']);

it('changes nothing while signed in for support', function (): void {
    $screen = apeScreen($this->admin);
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($this->admin);
    app(SupportSession::class)->start($this->admin, $this->admin, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware, so nothing starts the session on them
    app()->rebinding('request', function ($app, $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    $screen->call('pauseProvider', $this->claude->ulid)->assertForbidden();
    expect($this->claude->refresh()->status)->toBe('active');
});

it('offers the buttons to the administrators, on the providers it can change', function (): void {
    $page = html_entity_decode(apeScreen($this->admin)->html(), ENT_QUOTES);
    foreach (['testProvider', 'editProvider', 'pauseProvider'] as $press) {
        expect($page)->toContain("wire:click=\"{$press}('{$this->claude->ulid}')\"");
    }
    expect($page)->not->toContain("Provider('".AiProvider::query()->where('driver', 'bedrock')->value('ulid')."')")
        ->not->toContain("Provider('')");
    apeScreen($this->admin)->call('editProvider', AiProvider::query()->where('driver', 'bedrock')->value('ulid'))->assertNotFound();
});

it('stores a new key at once but uses it only after saving, and shows its last four characters alone', function (): void {
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertSet('pvOpen', true)->assertSee(__('admin.aic.pv_server_key', ['name' => 'Anthropic']))
        ->call('addKey', '', APE_FIRST)->assertHasNoErrors()->assertSee(__('admin.aic.pv_key_default', ['n' => 1]))->assertSee('…1111');
    expect(json_encode($screen->snapshot).$screen->html())->not->toContain(APE_FIRST)
        ->and(app(StoredAiKeys::class)->keyFor('anthropic'))->toBeNull();

    $screen->call('saveProvider')->assertHasNoErrors()->assertSet('pvOpen', false)->assertSet('toast', __('admin.aic.pv_saved_running', ['name' => 'Anthropic']));
    expect(app(StoredAiKeys::class)->keyFor('anthropic')?->secret->reveal())->toBe(APE_FIRST)
        // it ran without its commitments and still does
        ->and($this->claude->refresh()->status)->toBe('active');
    $id = AiProviderKey::query()->sole()->id;
    expect(apeAudit())->toBe([
        ['action' => 'platform.ai_provider.key', 'actor' => $this->admin->id, 'key' => 'Khoá 1', 'name' => 'Anthropic', 'last4' => '1111', 'change' => 'stored', 'key_id' => $id, 'provider' => 'Anthropic'],
        ['action' => 'platform.ai_provider.key', 'actor' => $this->admin->id, 'key' => 'Khoá 1', 'name' => 'Anthropic', 'last4' => '1111', 'change' => 'on', 'key_id' => $id, 'provider' => 'Anthropic'],
    ]);
});

it('forgets the keys added in a dialog that is cancelled, and nothing else', function (): void {
    $kept = apeKey($this->claude, APE_FIRST);
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Mới', APE_SECOND)
        ->call('switchKey', $kept->ulid, false)->set('pvName', 'Khác')->call('dropDraft');
    expect(AiProviderKey::query()->pluck('status', 'ulid')->all())->toBe([$kept->ulid => 'active'])
        ->and($this->claude->refresh()->name)->toBe('Anthropic');
});

it('turns keys on and off and deletes them when the dialog is saved', function (): void {
    $first = apeKey($this->claude, APE_FIRST);
    $second = apeKey($this->claude, APE_SECOND, 'off');
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('switchKey', $second->ulid, true)->call('switchKey', $first->ulid, false);
    expect($first->refresh()->status)->toBe('active');
    $screen->call('saveProvider')->assertHasNoErrors();
    expect([$first->refresh()->status, $second->refresh()->status])->toBe(['off', 'active']);

    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('dropKey', $first->ulid)->call('saveProvider')->assertHasNoErrors();
    expect(AiProviderKey::query()->pluck('ulid')->all())->toBe([$second->ulid])
        ->and(array_column(apeAudit(), 'change'))->toBe(['off', 'on', 'deleted'])
        // the ledger names a call's key by its number, which is still told once the key is gone
        ->and(array_column(apeAudit(), 'key_id'))->toBe([$first->id, $second->id, $first->id]);
});

it('keeps the last key in use', function (): void {
    $only = apeKey($this->claude, APE_FIRST);
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('switchKey', $only->ulid, false)->call('dropKey', $only->ulid)
        ->assertSet('pvKeys.0.on', true)->call('saveProvider')->assertHasNoErrors();
    expect($only->refresh()->status)->toBe('active');
});

it('refuses to save a provider with no key a call could use', function (): void {
    $openai = AiProvider::query()->where('driver', 'openai')->sole();
    apeScreen($this->admin)->call('editProvider', $openai->ulid)->set('pvName', 'Khác')->call('saveProvider')->assertHasErrors('pvKeys');
    // an expired key is no key, also beside the server configuration's
    $old = apeKey($this->claude, APE_FIRST);
    AiProviderKey::query()->whereKey($old->id)->update(['expires_at' => now()->subDay()]);
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->set('pvName', 'Khác')->call('saveProvider')->assertHasErrors('pvKeys');
    expect(AiProvider::query()->where('name', 'Khác')->exists())->toBeFalse();
});

it('refuses a key that is stored already, or is no key', function (): void {
    apeKey($this->claude, APE_FIRST);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid);
    $screen->call('addKey', '', APE_FIRST)->assertHasErrors('pvNewKey')->assertSee(__('admin.aic.pv_key_twice'));
    foreach (['short', "two words here\nand a line", 'khoá-có-dấu-1234'] as $wrong) {
        $screen->call('addKey', '', $wrong)->assertHasErrors('pvNewKey')->assertDontSee($wrong);
    }
    // the same key twice in one dialog waits once
    $screen->call('addKey', 'A', APE_SECOND)->call('addKey', 'B', APE_SECOND)->assertHasNoErrors()->assertCount('pvKeys', 2);
    expect(AiProviderKey::query()->count())->toBe(2);
});

it('refuses to save over what somebody else changed meanwhile', function (Closure $change): void {
    apeKey($this->claude, APE_FIRST);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Mới', APE_SECOND)->set('pvName', 'Khác');
    $change($this->claude);
    $screen->call('saveProvider')->assertHasErrors('pvSave')->assertSee(__('admin.aic.pv_stale'))->assertSet('pvOpen', true)->assertDontSeeHtml("withKey('saveProvider')");
    expect(AiProvider::query()->where('name', 'Khác')->exists())->toBeFalse();
})->with([
    'a field' => [fn (AiProvider $provider) => AiProvider::query()->whereKey($provider->id)->update(['no_training' => true])],
    'a key' => [fn (AiProvider $provider) => apeKey($provider, 'test-key-third-3333')],
    'the added key' => [fn () => AiKeyVault::pending(AiProviderKey::query())->delete()],
    'the ceiling' => [fn (AiProvider $provider) => AiProvider::query()->whereKey($provider->id)->update(['daily_budget_micro_usd' => 5_000_000])],
]);

it('writes nothing when a key goes while the dialog is being saved', function (): void {
    $first = apeKey($this->claude, APE_FIRST);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Mới', APE_SECOND)
        ->call('switchKey', $first->ulid, false)->set('pvName', 'Khác');
    $gone = false;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$gone): void {
        // the old key is off by now, the new one is about to be put in use
        if (! $gone && str_starts_with($query, 'update "ai_provider_keys"') && in_array('active', $bindings, true)) {
            $gone = true;
            DB::table('ai_provider_keys')->where('last4', '2222')->delete();
        }
    });
    $screen->call('saveProvider')->assertHasErrors('pvSave')->assertSet('pvOpen', true);
    expect($gone)->toBeTrue()->and($first->refresh()->status)->toBe('active')->and($this->claude->refresh()->name)->toBe('Anthropic')
        ->and(array_column(apeAudit(), 'change'))->toBe(['stored']);
});

it('always leaves a key in use once one was stored, so calls never go back to the server configuration', function (string $status): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['status' => $status]);
    $on = apeKey($this->claude, APE_FIRST);
    $off = apeKey($this->claude, APE_SECOND, 'off');
    $editor = app(AiProviderEditor::class);
    foreach ([[], [$off->ulid => false], [$on->ulid => false, $off->ulid => false]] as $keys) {
        $result = $editor->save($this->admin, $this->claude->ulid, $editor->seen($this->claude->refresh()), 'Khác', false, false, $keys, [], false, null);
        expect($result)->toBe(AiProviderResult::NoKey);
    }
    expect(AiProviderKey::query()->orderBy('id')->pluck('status')->all())->toBe(['active', 'off'])
        ->and($this->claude->refresh()->name)->toBe('Anthropic');
})->with(['active', 'paused']);

it('opens a provider changed by somebody else again with what is stored now, without the key added before', function (): void {
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Mới', APE_SECOND)->set('pvName', 'Khác');
    AiProvider::query()->whereKey($this->claude->id)->update(['name' => 'Claude']);
    $screen->call('saveProvider')->assertHasErrors('pvSave')->assertSee(__('admin.aic.pv_reopen'));
    $screen->call('editProvider', $this->claude->ulid)->assertHasNoErrors()->assertSet('pvName', 'Claude')->assertSet('pvKeys', [])
        ->call('saveProvider')->assertHasNoErrors();
    expect(AiProviderKey::query()->count())->toBe(0);
});

it('still lets the provider run on saving when the dialog «Bật» opened is opened again', function (): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['status' => 'paused']);
    $screen = apeScreen($this->admin)->call('resumeProvider', $this->claude->ulid)->set('pvNoTrain', true)->set('pvDpa', true);
    AiProvider::query()->whereKey($this->claude->id)->update(['name' => 'Claude']);
    $screen->call('saveProvider')->assertHasErrors('pvSave')->call('editProvider', $this->claude->ulid)->set('pvNoTrain', true)->set('pvDpa', true)
        ->call('saveProvider')->assertSet('toast', __('admin.aic.pv_on_toast', ['name' => 'Claude']));
    expect($this->claude->refresh()->status)->toBe('active');

    // «Sửa» of a paused provider leaves it paused, also after the dialog «Bật» opened was closed without an answer
    AiProvider::query()->whereKey($this->claude->id)->update(['status' => 'paused', 'no_training' => false]);
    $screen->call('resumeProvider', $this->claude->ulid)->assertSet('pvTurnOn', true)->set('pvOpen', false);
    $screen->call('editProvider', $this->claude->ulid)->set('pvNoTrain', true)->call('saveProvider')->assertSet('toast', __('admin.aic.pv_saved_paused', ['name' => 'Claude']));
    expect($this->claude->refresh()->status)->toBe('paused');
});

it('deletes the keys of a dialog that was never saved, and writes down that they went', function (): void {
    $kept = apeKey($this->claude, APE_FIRST);
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Mới', APE_SECOND);
    $open = fn (): Testable => apeScreen($this->admin)->call('editProvider', $this->claude->ulid);
    $open(); // the other dialog may still be open
    expect(AiProviderKey::query()->count())->toBe(2);
    $this->travel(25)->hours();
    $open();
    expect(AiProviderKey::query()->pluck('ulid')->all())->toBe([$kept->ulid])->and(array_column(apeAudit(), 'change'))->toBe(['stored', 'deleted']);
});

it('says why the last key in use stays, and which key calls use while several are on', function (): void {
    $kept = apeKey($this->claude, APE_FIRST);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertDontSee(__('admin.aic.pv_key_order'))
        ->assertSeeHtmlInOrder(['<p id="ai-p-keep"', 'Thêm khoá mới rồi mới tắt hoặc xoá được khoá này.']);
    foreach (['switchKey', 'dropKey'] as $method) {
        preg_match('~<button[^>]*'.$method.'\([^>]*>~', $screen->html(), $button);
        expect($button[0] ?? '')->toContain('aria-describedby="ai-p-keep"')->toMatch('~\sdisabled(?=[\s=>])~');
    }
    $screen->call('dropKey', $kept->ulid)->assertCount('pvKeys', 1)
        ->call('addKey', 'Mới', APE_SECOND)->assertReturned(true)->assertSee(__('admin.aic.pv_key_order'))->assertDontSeeHtml('id="ai-p-keep"')
        ->call('addKey', 'Mới', APE_FIRST)->assertReturned(false);
});

it('lets the first key go again while the key of the server configuration still serves', function (): void {
    $serves = __('admin.aic.pv_server_key', ['name' => 'Anthropic']);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Gõ sai', APE_FIRST)->assertReturned(true)
        ->assertSee($serves)->assertDontSee(__('admin.aic.pv_last_key_hint'));
    $wrong = AiProviderKey::query()->sole();
    $screen->call('switchKey', $wrong->ulid, false)->assertSet('pvKeys.0.on', true)
        ->call('dropKey', $wrong->ulid)->assertSet('pvKeys', [])->assertSee($serves)
        ->call('saveProvider')->assertHasNoErrors();
    expect(AiProviderKey::query()->count())->toBe(0);
});

it('names a single job when only one runs on the provider', function (): void {
    config(['bs-ai.seo_pair.provider' => 'gemini']);
    $gemini = AiProvider::query()->where('driver', 'gemini')->sole();
    apeCommit($gemini);
    apeScreen($this->admin)->call('pauseProvider', $gemini->ulid)->assertSet('pauseJobs', ['seo'])->assertSee('AI của việc này dừng trên mọi website');
});

it('says when another provider has the name', function (): void {
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->set('pvName', ' openai ')->call('saveProvider')->assertHasErrors('pvName')
        ->set('pvName', ' ')->call('saveProvider')->assertHasErrors('pvName')
        ->set('pvName', 'Claude')->call('saveProvider')->assertHasNoErrors();
    expect($this->claude->refresh()->name)->toBe('Claude');
});

it('asks before a pause stops the AI, then pauses and can take it back', function (): void {
    // it runs without its commitments: taking the pause back lets it run as before
    $screen = apeScreen($this->admin)->call('pauseProvider', $this->claude->ulid)->assertSet('pauseOpen', true)->assertSet('pauseJobs', ['translate', 'seo', 'label', 'post'])->assertSee('4 việc đang chạy Anthropic làm model chính (Dịch trang, Gợi ý tiêu đề & mô tả Google, Dịch nhãn · Viết lại đoạn · Mẫu email, Viết bài)');
    expect($this->claude->refresh()->status)->toBe('active');
    $screen->call('cancelPause')->assertSet('pauseOpen', false)->call('confirmPause')->assertNotFound();

    $screen = apeScreen($this->admin)->call('pauseProvider', $this->claude->ulid)->call('confirmPause')->assertSet('toast', __('admin.aic.pv_paused_toast', ['name' => 'Anthropic']));
    expect($this->claude->refresh()->status)->toBe('paused')
        ->and(fn () => app(StoredAiKeys::class)->keyFor('anthropic'))->toThrow(AiKeyUnavailable::class);
    $screen->call('undoPause');
    expect($this->claude->refresh()->status)->toBe('active')->and(array_column(apeAudit(), 'to'))->toBe(['paused', 'active']);
    $screen->call('undoPause')->assertNotFound();
});

it('does not take a pause back once the provider was changed', function (): void {
    $screen = apeScreen($this->admin)->call('pauseProvider', $this->claude->ulid)->call('confirmPause');
    AiProvider::query()->whereKey($this->claude->id)->update(['name' => 'Khác']);
    $screen->call('undoPause')->assertSet('toast', __('admin.aic.pv_stale'));
    expect($this->claude->refresh()->status)->toBe('paused');
});

it('offers nothing to take back when somebody else had paused the provider already', function (): void {
    $screen = apeScreen($this->admin);
    $asked = apeScreen($this->admin)->call('pauseProvider', $this->claude->ulid)->assertSet('pauseOpen', true);
    AiProvider::query()->whereKey($this->claude->id)->update(['status' => 'paused']);
    $screen->call('pauseProvider', $this->claude->ulid)->assertSet('undo', null)->assertSet('toast', __('admin.aic.pv_paused_toast', ['name' => 'Anthropic']))
        ->call('undoPause')->assertNotFound();
    $asked->call('confirmPause')->assertSet('undo', null);
    expect($this->claude->refresh()->status)->toBe('paused')->and(apeAudit())->toBe([]);
});

it('pauses a provider no call uses without asking', function (): void {
    $openai = AiProvider::query()->where('driver', 'openai')->sole();
    apeKey($openai, APE_FIRST);
    apeCommit($openai);
    apeScreen($this->admin)->call('pauseProvider', $openai->ulid)->assertSet('pauseOpen', false);
    expect($openai->refresh()->status)->toBe('paused');
});

it('keeps a provider running when a commitment is taken back, and says what is missing', function (): void {
    apeCommit($this->claude);
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertSee(__('admin.aic.pv_data_running', ['name' => 'Anthropic']))->assertDontSee(__('admin.aic.pv_data_paused'))
        ->set('pvDpa', false)->call('saveProvider')->assertSet('pauseOpen', false)->assertSet('pvOpen', false)->assertSet('toast', __('admin.aic.pv_saved_running', ['name' => 'Anthropic']));
    expect($this->claude->refresh()->status)->toBe('active')->and($this->claude->dpa_signed_at)->toBeNull();
});

it('lets a paused provider run only with both commitments, through the dialog when one is missing', function (): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['status' => 'paused', 'no_training' => true]);
    $screen = apeScreen($this->admin)->call('resumeProvider', $this->claude->ulid)->assertSet('pvOpen', true)->assertSet('toast', __('admin.aic.pv_commit_toast', ['name' => 'Anthropic']));
    $screen->call('saveProvider')->assertSet('toast', __('admin.aic.pv_saved_missing', ['name' => 'Anthropic']));
    expect($this->claude->refresh()->status)->toBe('paused');

    // no key was ever stored: once it runs, it runs on the server configuration's; while paused nothing says it does
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertDontSee(__('admin.aic.pv_server_key', ['name' => 'Anthropic']));
    apeScreen($this->admin)->call('resumeProvider', $this->claude->ulid)->set('pvDpa', true)->call('saveProvider')->assertSet('toast', __('admin.aic.pv_on_toast', ['name' => 'Anthropic']));
    expect($this->claude->refresh()->status)->toBe('active');
});

it('turns a provider on at once when nothing is missing, and never without a key', function (): void {
    apeCommit($this->claude, 'paused');
    apeScreen($this->admin)->call('resumeProvider', $this->claude->ulid)->assertSet('pvOpen', false);
    expect($this->claude->refresh()->status)->toBe('active');

    $openai = AiProvider::query()->where('driver', 'openai')->sole();
    apeCommit($openai, 'paused');
    apeScreen($this->admin)->call('resumeProvider', $openai->ulid)->assertSet('pvOpen', true)->assertHasErrors('pvKeys');
    expect($openai->refresh()->status)->toBe('paused');
});

it('tries a key at the vendor\'s own address, with the key in a header', function (string $driver, string $url, string $header, string $prefix): void {
    Http::fake([$url => Http::response(['data' => []])]);
    $provider = AiProvider::query()->where('driver', $driver)->sole();
    $key = apeKey($provider, APE_FIRST);
    $screen = apeScreen($this->admin)->call('testProvider', $provider->ulid)->assertSet('toastTone', 'success');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url && $request->header($header) === [$prefix.APE_FIRST]);
    expect($key->refresh()->last_verified_at)->not->toBeNull()->and(json_encode($screen->snapshot))->not->toContain(APE_FIRST);
})->with([
    ['anthropic', 'https://api.anthropic.com/v1/models', 'x-api-key', ''],
    ['openai', 'https://api.openai.com/v1/models', 'Authorization', 'Bearer '],
    ['gemini', 'https://generativelanguage.googleapis.com/v1beta/models', 'x-goog-api-key', ''],
]);

it('tries the draft, a key not saved yet too, which still waits afterwards', function (): void {
    Http::fake(['*' => Http::response(['data' => []])]);
    $old = apeKey($this->claude, APE_FIRST);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Mới', APE_SECOND)->call('switchKey', $old->ulid, false)->call('testDraft');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->header('x-api-key') === [APE_SECOND]);
    $screen->assertSet('pvKeys.1.checked', true)->assertSet('pvKeys.0.checked', false);
    expect(AiKeyVault::pending(AiProviderKey::query())->count())->toBe(1);
});

it('says a key does not work without the vendor\'s words', function (Closure $answer): void {
    Http::fake(['*' => $answer]);
    $key = apeKey($this->claude, APE_FIRST);
    apeScreen($this->admin)->call('testProvider', $this->claude->ulid)->assertSet('toast', __('admin.aic.pv_test_failed', ['name' => 'Anthropic']))->assertDontSee('vendor-words');
    Http::assertSentCount(1);
    expect($key->refresh()->last_verified_at)->toBeNull();
})->with([
    'refused' => [fn () => Http::response(['error' => 'vendor-words'], 401)],
    'a redirect, not followed' => [fn () => Http::response('', 302, ['Location' => 'https://example.com/'])],
]);

it('follows no redirect and waits no longer than ten seconds', function (): void {
    $sent = [];
    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent = $options;

        return Http::response(['data' => []]);
    });
    apeKey($this->claude, APE_FIRST);
    apeScreen($this->admin)->call('testProvider', $this->claude->ulid)->assertSet('toastTone', 'success');
    expect($sent['allow_redirects'])->toBeFalse()->and($sent['timeout'])->toBeLessThanOrEqual(10);
});

it('asks about every key, and marks those that work', function (): void {
    Http::fake(fn (Request $request) => $request->header('x-api-key') === [APE_FIRST] ? throw new ConnectionException('vendor-words') : Http::response(['data' => []]));
    [$slow, $good] = [apeKey($this->claude, APE_FIRST), apeKey($this->claude, APE_SECOND)];
    apeScreen($this->admin)->call('testProvider', $this->claude->ulid)->assertSet('toastTone', 'error')->assertDontSee('vendor-words');
    expect($slow->refresh()->last_verified_at)->toBeNull()->and($good->refresh()->last_verified_at)->not->toBeNull();
});

it('no longer counts a key as checked once the vendor turns it away, and only that one', function (int $status, bool $kept): void {
    Http::fake(fn (Request $request) => Http::response(['data' => []], $request->header('x-api-key') === [APE_FIRST] ? $status : 200));
    [$old, $good] = [apeKey($this->claude, APE_FIRST), apeKey($this->claude, APE_SECOND)];
    AiProviderKey::query()->update(['last_verified_at' => now()->subMonth()]);
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertSet('pvKeys.0.checked', true)->call('testDraft')
        ->assertSet('pvKeys.0.checked', $kept)->assertSet('pvKeys.1.checked', true);
    expect($old->refresh()->last_verified_at !== null)->toBe($kept)->and($good->refresh()->last_verified_at?->isToday())->toBeTrue();
})->with(['refused' => [401, false], 'forbidden' => [403, false], 'the vendor has a fault' => [500, true]]);

it('takes a bad request for a refused key only when the vendor names the key as the reason', function (string $reason, bool $kept): void {
    Http::fake(fn () => Http::response(['error' => ['code' => 400, 'details' => [['reason' => $reason], ['locale' => 'en-US']]]], 400));
    $gemini = AiProvider::query()->where('driver', 'gemini')->sole();
    $key = apeKey($gemini, APE_FIRST);
    $key->forceFill(['last_verified_at' => now()->subMonth()])->save();
    apeScreen($this->admin)->call('testProvider', $gemini->ulid)->assertSet('toastTone', 'error');
    expect($key->refresh()->last_verified_at !== null)->toBe($kept);
})->with(['the key' => ['API_KEY_INVALID', false], 'something else' => ['FIELD_INVALID', true]]);

it('keeps at most ten keys of a provider', function (): void {
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid);
    foreach (range(1, 10) as $n) {
        $screen->call('addKey', 'Khoá '.$n, 'sk-ant-test-number-'.$n)->assertReturned(true);
    }
    $screen->call('addKey', 'Khoá 11', 'sk-ant-test-number-11')->assertReturned(false)->assertSee(__('admin.aic.pv_keys_full', ['max' => 10]));
    expect(AiProviderKey::query()->count())->toBe(10);
});

it('takes from the browser nothing it decides by', function (string $property, mixed $value): void {
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->set($property, $value);
})->with([['pvUlid', 'x'], ['pvSeen', []], ['pvKeys', []], ['pvServerKey', false], ['pvCeilingMisses', true], ['pvTurnOn', true], ['undo', []]])
    ->throws(CannotUpdateLockedPropertyException::class);

it('writes down what the commitments became, and since when one was given that is taken back', function (): void {
    apeCommit($this->claude);
    $since = $this->claude->refresh()->dpa_signed_at?->toIso8601String();
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->set('pvDpa', false)->call('saveProvider')->assertHasNoErrors();
    expect($since)->not->toBeNull()
        ->and(apeAudit()[0])->toMatchArray(['fields' => ['dpa_signed_at'], 'no_training' => true, 'dpa' => false, 'dpa_before' => $since]);
});

it('lets the first key go again on a paused provider that has the key of the server configuration', function (): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['status' => 'paused']);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Gõ sai', APE_FIRST)
        ->assertDontSee(__('admin.aic.pv_last_key_hint'))->assertDontSee(__('admin.aic.pv_server_key', ['name' => 'Anthropic']));
    $screen->call('dropKey', AiProviderKey::query()->sole()->ulid)->assertSet('pvKeys', [])->call('saveProvider')->assertHasNoErrors();
});

it('reads the warning about the commitments out once', function (): void {
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertSeeHtml('x-show="! ($wire.pvNoTrain && $wire.pvDpa)" x-cloak aria-hidden="true"');
});

it('says a vendor that cannot be reached does not answer', function (): void {
    Http::fake(['*' => fn () => throw new ConnectionException('vendor-words')]);
    apeKey($this->claude, APE_FIRST);
    apeScreen($this->admin)->call('testProvider', $this->claude->ulid)->assertSet('toast', __('admin.aic.pv_test_failed', ['name' => 'Anthropic']));
});

it('sends no key for a provider with another address', function (string $address): void {
    Http::fake(['*' => Http::response(['data' => []])]);
    AiProvider::query()->whereKey($this->claude->id)->update(['base_url' => $address]);
    apeKey($this->claude->refresh(), APE_FIRST);
    apeScreen($this->admin)->call('testProvider', $this->claude->ulid)->assertSet('toastTone', 'error');
    Http::assertNothingSent();
})->with(['https://example.com/v1', 'https://api.anthropic.com.example.com/v1', 'https://api.anthropic.com:8443/v1']);

it('tries no more than a few times a minute, and nothing without a key', function (): void {
    Http::fake(['*' => Http::response(['data' => []])]);
    apeScreen($this->admin)->call('testProvider', $this->claude->ulid)->assertSet('toast', __('admin.aic.pv_test_no_key'));
    apeKey($this->claude, APE_FIRST);
    $screen = apeScreen($this->admin);
    foreach (range(1, 7) as $ignored) {
        $screen->call('testProvider', $this->claude->ulid);
    }
    Http::assertSentCount(6);
    $screen->assertSet('toast', __('admin.aic.pv_test_often'))->assertSet('toastTone', 'error');
});

it('tries nothing when another press at the same moment took the last of the minute', function (): void {
    Http::fake(['*' => Http::response(['data' => []])]);
    apeKey($this->claude, APE_FIRST);
    $screen = apeScreen($this->admin);
    LastPlaceTaken::on('ai-provider-test:'.$this->admin->id, 6, 60);

    $screen->call('testProvider', $this->claude->ulid)->assertSet('toast', __('admin.aic.pv_test_often'));

    Http::assertNothingSent();
});

/** Saves $provider as it is stored, with the ceiling $ceiling. */
function apeCeiling(User $as, AiProvider $provider, ?int $ceiling, ?array $seen = null): AiProviderResult
{
    $editor = app(AiProviderEditor::class);

    return $editor->save($as, $provider->ulid, $seen ?? $editor->seen($provider->refresh()), $provider->name, $provider->no_training, $provider->dpa_signed_at !== null, [], [], false, $ceiling);
}

it('stores the daily ceiling, says in the log what it was and is, and lets calls through again at once', function (): void {
    expect(apeCeiling($this->admin, $this->claude, 0))->toBe(AiProviderResult::Saved)
        ->and($this->claude->refresh()->daily_budget_micro_usd)->toBe(0);
    warmAiProviderStates();
    expect(app(StoredAiKeys::class)->mayCall('anthropic'))->toBeFalse();

    apeCeiling($this->admin, $this->claude, 5_500_000);
    app()->forgetInstance(StoredAiKeys::class);
    expect(app(StoredAiKeys::class)->mayCall('anthropic'))->toBeTrue()->and(app(StoredAiKeys::class)->keyFor('anthropic'))->toBeNull();

    apeCeiling($this->admin, $this->claude, null);
    apeCeiling($this->admin, $this->claude, null);
    $of = fn (?int $before, ?int $after): array => ['action' => 'platform.ai_provider.updated', 'actor' => $this->admin->id, 'name' => 'Anthropic', 'provider' => 'Anthropic',
        'fields' => ['daily_budget_micro_usd'], 'ceiling_micro_usd' => $after, 'ceiling_micro_usd_before' => $before];
    expect(apeAudit())->toEqual([$of(null, 0), $of(0, 5_500_000), $of(5_500_000, null)]);
});

it('refuses a save by a person who saw another ceiling', function (): void {
    $seen = app(AiProviderEditor::class)->seen($this->claude);
    AiProvider::query()->whereKey($this->claude->id)->update(['daily_budget_micro_usd' => 3_000_000]);

    expect(apeCeiling($this->admin, $this->claude, 9_000_000, $seen))->toBe(AiProviderResult::Stale)
        ->and($this->claude->refresh()->daily_budget_micro_usd)->toBe(3_000_000)->and(apeAudit())->toBe([]);
});

it('refuses it too when the ceiling went between none and no call at all', function (?int $saw, ?int $now): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['daily_budget_micro_usd' => $saw]);
    $seen = app(AiProviderEditor::class)->seen($this->claude->refresh());
    AiProvider::query()->whereKey($this->claude->id)->update(['daily_budget_micro_usd' => $now]);

    expect(apeCeiling($this->admin, $this->claude, $saw, $seen))->toBe(AiProviderResult::Stale)
        ->and($this->claude->refresh()->daily_budget_micro_usd)->toBe($now);

    AiProvider::query()->whereKey($this->claude->id)->update(['status' => 'paused']);
    expect(app(AiProviderEditor::class)->undoPause($this->admin, $this->claude->ulid, [...$seen, 'status' => 'paused']))->toBe(AiProviderResult::Stale);
})->with(['none, now nothing' => [null, 0], 'nothing, now none' => [0, null]]);

it('leaves the ceiling as it is, to its last digit, when the dialog is saved without touching it', function (?int $ceiling, string $shown): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['daily_budget_micro_usd' => $ceiling]);
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertSet('pvCeiling', $shown)->set('pvName', 'Claude')->call('saveProvider')->assertHasNoErrors();

    expect($this->claude->refresh())->name->toBe('Claude')->daily_budget_micro_usd->toBe($ceiling)
        ->and(apeAudit()[0]['fields'])->toBe(['name']);
})->with([[3_000_000, '3'], [1_125_001, '1,125001'], [1_125_000, '1,1250'], [null, '']]);

it('stores the ceiling typed in the dialog, with a comma or a dot, and shows it again', function (string $typed, ?int $ceiling, string $shown): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['daily_budget_micro_usd' => 3_000_000]);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertSet('pvCeiling', '3')->set('pvCeiling', $typed)
        ->call('saveProvider')->assertHasNoErrors()->assertSet('pvOpen', false)->assertSet('pvCeiling', '');
    expect($this->claude->refresh()->daily_budget_micro_usd)->toBe($ceiling)
        ->and(apeAudit())->toHaveCount(1)->and(apeAudit()[0])->toMatchArray(['ceiling_micro_usd' => $ceiling, 'ceiling_micro_usd_before' => 3_000_000]);
    $screen->call('editProvider', $this->claude->ulid)->assertSet('pvCeiling', $shown);
})->with([
    ['20', 20_000_000, '20'], ['10,5', 10_500_000, '10,5'], ['10.5', 10_500_000, '10,5'], [' 0,125 ', 125_000, '0,1250'],
    ['100000', 100_000_000_000, '100000'], ['', null, ''], ['   ', null, ''],
]);

it('refuses a ceiling that is no amount above zero, says so at the field and keeps what was typed', function (string $typed): void {
    AiProvider::query()->whereKey($this->claude->id)->update(['daily_budget_micro_usd' => 3_000_000]);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->call('addKey', 'Mới', APE_FIRST)->set('pvName', 'Khác')->set('pvCeiling', $typed)
        ->call('saveProvider')->assertHasErrors('pvCeiling')->assertSee(__('admin.aic.pv_cap_wrong'))
        ->assertSet('pvOpen', true)->assertSet('pvCeiling', $typed)->assertSet('pvName', 'Khác')->assertCount('pvKeys', 1);
    $field = HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR)->getElementById('ai-p-cap');
    expect($field?->getAttribute('aria-invalid'))->toBe('true')->and($field?->getAttribute('aria-describedby'))->toBe('ai-p-cap-hint ai-p-cap-error')
        ->and($field?->getAttribute('inputmode'))->toBe('decimal')
        ->and($this->claude->refresh())->name->toBe('Anthropic')->daily_budget_micro_usd->toBe(3_000_000)
        ->and(array_column(apeAudit(), 'change'))->toBe(['stored']);

    $screen->set('pvCeiling', '4')->call('saveProvider')->assertHasNoErrors();
    expect($this->claude->refresh()->daily_budget_micro_usd)->toBe(4_000_000);
})->with(['0', '0,00', '-5', 'mười', '1.000', '1e3', '20 USD', '100000,01', '100001']);

it('names every field to correct at once', function (): void {
    apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->set('pvName', ' ')->set('pvCeiling', '0')
        ->call('saveProvider')->assertHasErrors(['pvName', 'pvCeiling']);
});

it('says at the ceiling what stops when it is reached', function (): void {
    $words = fn (AiProvider $provider): string => (string) preg_replace('/\s+/u', ' ', HTMLDocument::createFromString(
        apeScreen($this->admin)->call('editProvider', $provider->ulid)->html(), LIBXML_NOERROR)->getElementById('ai-p-cap-hint')?->textContent);
    $jobs = fn (string ...$jobs): string => implode(', ', array_map(fn (string $job): string => __('admin.aic.job_'.$job), $jobs));

    expect($words($this->claude))->toBe(__('admin.aic.pv_cap_hint', ['then' => trans_choice('admin.aic.cap_stops', 4, ['name' => 'Anthropic', 'n' => 4, 'jobs' => $jobs('translate', 'seo', 'label', 'post')])]))
        ->not->toContain(__('admin.aic.cap_moves'));
    // no job runs on it, and none on one that is paused
    $openai = AiProvider::query()->where('driver', 'openai')->sole();
    expect($words($openai))->toBe(__('admin.aic.pv_cap_hint', ['then' => __('admin.aic.cap_pauses')]));

    foreach (['seo_pair', 'rewrite', 'write_post', 'check', 'learn_voice'] as $task) {
        config(["bs-ai.{$task}.provider" => 'openai']);
    }
    expect($words($this->claude))->toContain(trans_choice('admin.aic.cap_stops', 1, ['name' => 'Anthropic', 'n' => 1, 'jobs' => $jobs('translate')]));
});

it('warns at the ceiling while it would miss calls made with the server configuration\'s key', function (Closure $entered, bool $warns): void {
    config(['bs-ai.write_post.enabled' => false, 'bs-ai.rewrite.enabled' => false, 'bs-ai.learn_voice.enabled' => false]);
    $entered($this->claude);
    $screen = apeScreen($this->admin)->call('editProvider', $this->claude->ulid)->assertSet('pvCeilingMisses', $warns);
    expect(str_contains($screen->html(), 'id="ai-p-cap-misses"'))->toBe($warns);
    if ($warns) {
        // it is there for a ceiling alone, goes as a key is added and is back once that key is taken out again
        $screen->assertSeeHtml('x-effect="typed = $wire.pvCeiling.trim() !== \'\'"')->assertSee(__('admin.aic.pv_cap_misses_why'));
        expect($screen->call('addKey', 'Khoá mới', APE_FIRST)->html())->not->toContain('id="ai-p-cap-misses"')
            ->and($screen->call('dropKey', $screen->get('pvKeys')[0]['ulid'])->html())->toContain('id="ai-p-cap-misses"');
    }
})->with([
    'one account, each model entered once' => [fn () => null, false],
    'a second account at the vendor' => [fn (AiProvider $provider) => $provider->replicate(['ulid'])->fill(['name' => 'Second', 'org_ref' => 'second'])->save(), true],
    'an address of its own' => [fn (AiProvider $provider) => $provider->update(['base_url' => 'https://gateway.example']), true],
    'a model that is not entered' => [fn () => config(['bs-ai.translate.model' => 'claude-unknown']), true],
    'a model of a job that is off' => [fn () => config(['bs-ai.write_post.model' => 'claude-unknown']), false],
    'paused' => [function (AiProvider $provider): void {
        $provider->update(['status' => 'paused', 'base_url' => 'https://gateway.example']);
    }, false],
    'at its ceiling, which is to be raised' => [fn (AiProvider $provider) => $provider->update(['base_url' => 'https://gateway.example', 'daily_budget_micro_usd' => 0]), true],
    'another account is paused, so nothing is called' => [fn (AiProvider $provider) => $provider->replicate(['ulid'])->fill(['name' => 'Second', 'org_ref' => 'second', 'status' => 'paused'])->save(), false],
    'another account is retired, so nothing is called' => [fn (AiProvider $provider) => $provider->replicate(['ulid'])->fill(['name' => 'Second', 'org_ref' => 'second', 'status' => 'retired'])->save(), false],
    'the other account had a key that is off now, so nothing is called' => [function (AiProvider $provider): void {
        $other = $provider->replicate(['ulid'])->fill(['name' => 'Second', 'org_ref' => 'second']);
        $other->save();
        apeKey($other, APE_SECOND)->update(['status' => 'off']);
    }, false],
    'the server has no key' => [function (AiProvider $provider): void {
        $provider->update(['base_url' => 'https://gateway.example']);
        config(['ai.providers.anthropic.key' => '']);
    }, false],
    'the other account has a key, which the calls use' => [function (AiProvider $provider): void {
        $other = $provider->replicate(['ulid'])->fill(['name' => 'Second', 'org_ref' => 'second']);
        $other->save();
        apeKey($other, APE_SECOND);
    }, false],
]);

it('warns at the ceiling of a paused provider that saving the dialog turns on', function (): void {
    $this->claude->update(['status' => 'paused', 'base_url' => 'https://gateway.example']);
    apeScreen($this->admin)->call('resumeProvider', $this->claude->ulid)->assertSet('pvOpen', true)->assertSet('pvTurnOn', true)->assertSet('pvCeilingMisses', true);
});

it('says so as a provider turned on without the dialog makes calls a ceiling misses', function (Closure $entered, bool $warns): void {
    apeCommit($this->claude, 'paused');
    $entered($this->claude);
    $told = [__($warns ? 'admin.aic.pv_on_cap_misses' : 'admin.aic.pv_on_toast', ['name' => 'Anthropic']), $warns ? 'warn' : 'success'];
    $screen = apeScreen($this->admin)->call('resumeProvider', $this->claude->ulid)->assertSet('pvOpen', false)->assertSet('toast', $told[0])->assertSet('toastTone', $told[1]);
    // a warning has no timer: it stays until it is closed
    expect(str_contains($screen->html(), 'this.arm(6000)'))->toBe(! $warns);
    // taking a pause back tells the same
    $screen->call('pauseProvider', $this->claude->ulid);
    if ($screen->get('pauseOpen')) {
        $screen->call('confirmPause');
    }
    $screen->call('undoPause')->assertSet('toast', $told[0])->assertSet('toastTone', $told[1]);
    expect($this->claude->refresh()->status)->toBe('active');
})->with([
    'its own ceiling' => [fn (AiProvider $provider) => $provider->update(['base_url' => 'https://gateway.example', 'daily_budget_micro_usd' => 10_000_000]), true],
    'the ceiling of another account at the vendor' => [fn (AiProvider $provider) => $provider->replicate(['ulid'])->fill(['name' => 'Second', 'org_ref' => 'second', 'status' => 'active', 'daily_budget_micro_usd' => 10_000_000])->save(), true],
    'a ceiling of nothing, which stops every call' => [fn (AiProvider $provider) => $provider->update(['base_url' => 'https://gateway.example', 'daily_budget_micro_usd' => 0]), false],
    'no ceiling' => [fn (AiProvider $provider) => $provider->update(['base_url' => 'https://gateway.example']), false],
    'a ceiling that counts every call' => [fn (AiProvider $provider) => $provider->update(['daily_budget_micro_usd' => 10_000_000]), false],
]);

it('says so too as the dialog that turns a provider on is saved with a ceiling', function (): void {
    $this->claude->update(['status' => 'paused', 'base_url' => 'https://gateway.example']);
    apeScreen($this->admin)->call('resumeProvider', $this->claude->ulid)->set('pvNoTrain', true)->set('pvDpa', true)->set('pvCeiling', '10')->call('saveProvider')
        ->assertSet('pvOpen', false)->assertSet('toast', __('admin.aic.pv_on_cap_misses', ['name' => 'Anthropic']))->assertSet('toastTone', 'warn');
    expect($this->claude->refresh()->status)->toBe('active');
});
