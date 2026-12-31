<?php

use App\Modules\Admin\Livewire\Platform\Ai\Index as AiConsoleIndex;
use App\Modules\Admin\Livewire\Platform\Promotions\Edit as PromotionForm;
use App\Modules\Admin\Livewire\Platform\Staff\Index as PlatformStaffIndex;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Staff\PlatformStaffInvitationMail;
use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Database\Seeders\AiCatalogSeeder;
use Dom\HTMLDocument;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $top = $preview->top;
    $platform = $preview->platform;

    // «Khuyến mại»: the list, one waiting for this super admin above the ceiling, one running (its «Dừng» dialog is in
    // the page, with a use), and the form for chosen customers with a search open and its fields refused, swapped into its page
    $seller = User::factory()->withAuthenticatorApp()->create(['name' => 'Phạm Quốc Bảo']);
    app(PlatformAccess::class)->onPlatform(fn () => $seller->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::connection('pgsql_admin')->table('billing_accounts')->insertOrIgnore([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => trim((string) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid')),
        'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@preview.test',
    ]);
    if (DB::table('billing_items')->where('code', 'service.preview')->doesntExist()) {
        $service = (int) DB::table('billing_items')->insertGetId(['code' => 'service.preview', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
        DB::table('billing_item_prices')->insert(['item_id' => $service, 'effective_from' => now(), 'price_vnd' => 2_580_000]);
        DB::table('billing_item_translations')->insert(['item_id' => $service, 'locale' => 'vi', 'name' => 'Chuyển và tối ưu website cũ', 'status' => 'source']);
    }
    $promotions = [];
    foreach (['pending' => ['TET60', 6_000, Promotion::EVERYONE], 'running' => ['CHAOHE', 1_000, Promotion::ACCOUNTS], 'form' => ['NHAPTHU', 1_000, Promotion::ACCOUNTS]] as $state => [$code, $percent, $audience]) {
        $promotions[$state] = app(SavePromotion::class)->handle($seller, null, PromotionTerms::from('Chương trình '.$code, $audience, now()->subDay(),
            maxUses: 200, budgetVnd: 30_000_000, code: $code, benefits: [['item' => null, 'percent_bp' => $percent], ...($state === 'running' ? [['item' => 'service.preview', 'percent_bp' => 2_000]] : [])]));
        if ($audience === Promotion::ACCOUNTS) {
            app(AddPromotionAccounts::class)->handle($seller, $promotions[$state], [trim((string) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid'))]);
        }
        if ($state !== 'form') {
            app(SubmitPromotion::class)->handle($seller, $promotions[$state], Promotion::query()->where('ulid', $promotions[$state])->firstOrFail()->updated_at);
        }
    }
    app(OpenCheckout::class)->services($seller, trim((string) DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->orderBy('id')->value('ulid')),
        ['service.preview' => 1], null, 'https://a.test/admin/thanh-toan', promotionCode: 'CHAOHE');
    foreach (['promotions' => '', 'promotions-nomatch' => '?q=khong-co-ai', 'promotions-pending' => '/'.$promotions['pending'], 'promotions-running' => '/'.$promotions['running'], 'promotions-form' => '/'.$promotions['form'].'/edit'] as $name => $path) {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.'/promotions'.$path)->assertOk()->getContent();
        expect($html)->toContain(...match ($name) {
            'promotions' => ['TET60', 'CHAOHE', 'NHAPTHU'], 'promotions-nomatch' => [e(__('admin.promo_clear_search'))], 'promotions-pending' => ['id="km-basis"', e(__('admin.promo_approve'))],
            'promotions-running' => ['aria-modal="true"', 'id="km-customers-h"', 'id="km-uses-h"', e(__('admin.promo_order_unpaid'))], default => ['id="km-b0-i"', 'id="km-customer-search"'],
        });
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    $form = Livewire::actingAs($top)->test(PromotionForm::class, ['promotion' => $promotions['form']])
        ->set('name', '')->set('benefits.0.value', '')->call('addBenefit')->set('customerSearch', 'khong-co-ai')->call('submit');
    $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/promotions-form.html'), LIBXML_NOERROR);
    $was = $page->getElementById('km-name')?->closest('[wire\\:snapshot]');
    $now = HTMLDocument::createFromString('<!doctype html><body>'.$form->html(), LIBXML_NOERROR)->body?->firstElementChild;
    expect($was)->not->toBeNull()->and($now)->not->toBeNull();
    $was?->replaceWith($page->importNode($now, true));
    $html = (string) $page->saveHtml();
    expect($html)->toContain('id="km-name-e"', 'aria-describedby="km-b1-e"', e(__('admin.promo_customer_none')));
    file_put_contents($dir.'/promotions-form-errors.html', $html);

    // «Điều phối AI»: no provider yet, then the starting catalog with a month of cost (the shared connection's,
    // a provider's and what the split cannot place): each tab, and figures that did not load
    $aiConsoleWipe = fn () => DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_eval_runs, ai_task_routes, ai_model_prices, ai_model_channels, ai_models, ai_provider_keys, ai_providers restart identity cascade');
    $aiConsoleShot = function (string $name, string $tab, string $expect) use ($dir, $platform, $top): void {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.'/ai'.($tab === AiConsoleAccess::OVERVIEW ? '' : '?tab='.$tab))->assertOk()->getContent();
        expect($html)->toContain(e(__($expect)));
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $aiConsoleWipe();
    $aiConsoleShot('ai-console-empty', AiConsoleAccess::OVERVIEW, 'admin.aic.empty_title');
    $this->seed(AiCatalogSeeder::class);
    $aiConsoleChannel = AiModelChannel::query()->where('model_ref', 'claude-haiku-4-5-20251001')->sole();
    foreach ([$aiConsoleChannel->model_id, AiModelChannel::query()->where('model_ref', 'gemini-3.6-flash')->sole()->model_id] as $i => $modelId) {
        AiTaskRoute::query()->create(['task' => 'translate', 'position' => $i + 1, 'model_id' => $modelId, 'params' => ['max_tokens' => 1000]]);
    }
    $aiConsoleMonth = CarbonImmutable::now(AiQuotaBook::TIMEZONE)->startOfMonth()->toDateString();
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->insert(['tenant_id' => 1, 'period' => $aiConsoleMonth, 'cost_micro_usd' => 2_000_000, 'calls' => 3, 'created_at' => now(), 'updated_at' => now()]);
    foreach ([[AiQuotaBook::ENV_CHANNEL, 'translate', 1_200_000], [$aiConsoleChannel->id, 'seo_pair', 300_000]] as [$channelId, $task, $micro]) {
        DB::connection('pgsql_admin')->table('ai_usage_daily')->insert(['day' => $aiConsoleMonth, 'channel_id' => $channelId, 'task' => $task, 'stripe' => 0, 'calls' => 1, 'cost_micro_usd' => $micro]);
    }
    $aiConsoleShot('ai-console', AiConsoleAccess::OVERVIEW, 'admin.aic.split_rest');
    // no daily ceiling, then 84% of one, then one reached
    $aiConsoleShot('ai-console-providers', AiConsoleAccess::PROVIDERS, 'admin.aic.keys_note');
    DB::connection('pgsql_admin')->table('ai_usage_daily')->insert(['day' => now('UTC')->toDateString(), 'channel_id' => $aiConsoleChannel->id, 'task' => 'translate', 'stripe' => 0, 'calls' => 1, 'cost_micro_usd' => 420_000]);
    foreach (['near' => 500_000, 'reached' => 420_000] as $state => $ceiling) {
        $aiConsoleChannel->provider->forceFill(['daily_budget_micro_usd' => $ceiling])->save();
        $aiConsoleShot('ai-console-ceiling-'.$state, AiConsoleAccess::OVERVIEW, 'admin.aic.go_providers_data');
        $aiConsoleShot('ai-console-providers-ceiling-'.$state, AiConsoleAccess::PROVIDERS, $state === 'near' ? 'admin.aic.running' : 'admin.aic.capped');
    }
    $aiConsoleChannel->provider->forceFill(['daily_budget_micro_usd' => null])->save();
    // the dialog open on a provider that runs without its commitments, then the question before a pause
    $aiConsoleProvider = $aiConsoleChannel->provider;
    $aiConsoleDraft = [
        'pvOpen' => true, 'pvUlid' => $aiConsoleProvider->ulid, 'pvName' => $aiConsoleProvider->name, 'pvOrg' => '',
        'pvSeen' => ['name' => $aiConsoleProvider->name, 'no_training' => false, 'dpa' => false, 'status' => 'active', 'base_url' => null, 'keys' => []],
        'pvKeys' => [
            ['ulid' => str_repeat('A', 26), 'label' => 'Website — khách đang chờ', 'last4' => 'a1f3', 'on' => true, 'added' => false, 'checked' => true],
            ['ulid' => str_repeat('B', 26), 'label' => 'Khoá cũ', 'last4' => '71dd', 'on' => false, 'added' => false, 'checked' => false],
        ],
    ];
    $aiConsoleStates = [
        'ai-console-provider-edit' => $aiConsoleDraft,
        'ai-console-provider-first-key' => ['pvKeys' => [], 'pvServerKey' => true] + $aiConsoleDraft,
        'ai-console-provider-ceiling-misses' => ['pvKeys' => [], 'pvServerKey' => true, 'pvCeilingMisses' => true, 'pvCeiling' => '10'] + $aiConsoleDraft,
        'ai-console-provider-ceiling-error' => ['pvCeiling' => '0'] + $aiConsoleDraft,
        'ai-console-provider-pause' => ['pauseOpen' => true, 'pauseUlid' => $aiConsoleProvider->ulid, 'pauseName' => $aiConsoleProvider->name, 'pauseJobs' => ['translate', 'post']],
        'ai-console-provider-undo' => ['toast' => __('admin.aic.pv_paused_toast', ['name' => $aiConsoleProvider->name]), 'toastSeq' => 1, 'undo' => []],
    ];
    foreach ($aiConsoleStates as $name => $state) {
        $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/ai-console-providers.html'), LIBXML_NOERROR);
        $screen = Livewire::withQueryParams(['tab' => AiConsoleAccess::PROVIDERS])->actingAs($top)->test(AiConsoleIndex::class, $state);
        if (($state['pvCeiling'] ?? '') === '0') {
            $screen->call('saveProvider')->assertHasErrors('pvCeiling');
        }
        $now = HTMLDocument::createFromString('<!doctype html><body>'.$screen->html(), LIBXML_NOERROR)->body?->firstElementChild;
        // an answer to a call carries its state beside the HTML; without it the page's script would not open the dialog
        if ($now?->hasAttribute('wire:snapshot') === false) {
            $now->setAttribute('wire:snapshot', json_encode($screen->snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $now->setAttribute('wire:effects', '[]');
        }
        $was = null;
        foreach ($page->getElementsByTagName('div') as $div) {
            if (str_contains((string) $div->getAttribute('wire:snapshot'), '"name":"admin.platform.ai.index"')) {
                $was = $div;
                break;
            }
        }
        expect($was)->not->toBeNull()->and($now?->querySelector('#ai-p-name'))->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    }
    $aiConsoleShot('ai-console-models', AiConsoleAccess::MODELS, 'admin.aic.price_note');
    // «Giá vốn» with both prompt cache prices left empty, with every amount to correct and no day, and with the amounts
    // changed by the day chosen: a price to come was in the fields
    foreach (['ai-console-price' => null, 'ai-console-price-error' => '0', 'ai-console-price-day' => 'day'] as $name => $typed) {
        if ($typed === 'day') {
            AiModelPrice::query()->create(['channel_id' => $aiConsoleChannel->id, 'input_micro_usd_per_mtok' => 2_000_000, 'output_micro_usd_per_mtok' => 9_000_000, 'effective_from' => now()->addDays(10)->startOfDay()]);
        }
        $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/ai-console-models.html'), LIBXML_NOERROR);
        $screen = Livewire::withQueryParams(['tab' => AiConsoleAccess::MODELS])->actingAs($top)->test(AiConsoleIndex::class)->call('openPrice', $aiConsoleChannel->ulid);
        if ($typed === 'day') {
            $screen->set('prFrom', app(SiteTime::class)->now()->toDateString())->assertSee(__('admin.aic.pr_refilled', ['date' => app(SiteTime::class)->now()->format('d/m/Y')]));
        } elseif ($typed !== null) {
            $screen->set('prTyped', ['in' => $typed, 'out' => $typed, 'write' => $typed, 'read' => ''])->call('savePrice')->assertHasErrors(['prTyped.in', 'prTyped.write', 'prFrom']);
        }
        $now = HTMLDocument::createFromString('<!doctype html><body>'.$screen->html(), LIBXML_NOERROR)->body?->firstElementChild;
        $was = $page->querySelector('[wire\\:snapshot*="admin.platform.ai.index"]');
        expect($was)->not->toBeNull()->and($now?->querySelector('#ai-g-in'))->not->toBeNull();
        // the answer to a call leaves the component's data out, and without it nothing on the page starts
        $now?->setAttribute('wire:snapshot', (string) json_encode($screen->snapshot));
        $now?->setAttribute('wire:effects', '[]');
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    }
    $aiConsoleShot('ai-console-routes', AiConsoleAccess::ROUTES, 'admin.aic.no_eval');
    $aiConsoleShot('ai-console-log-empty', AiConsoleAccess::LOG, 'admin.aic.log_none');
    DB::connection('pgsql_admin')->statement('select public.ai_usage_months_ensure()');
    foreach (['ok', 'fallback', 'failed', 'refused', 'skipped', ...array_fill(0, 18, 'ok')] as $i => $status) {
        DB::connection('pgsql_admin')->table('ai_usage_events')->insert([
            'ulid' => str_pad((string) $i, 26, '0', STR_PAD_LEFT), 'site_id' => 1, 'tenant_id' => 1, 'request_ulid' => str_pad((string) $i, 26, '0', STR_PAD_LEFT),
            'attempt' => 1, 'task' => $i % 2 === 0 ? 'translate' : 'image_generate', 'channel_id' => $i % 3 === 0 ? 0 : $aiConsoleChannel->id, 'status' => $status,
            'book' => $i % 2 === 0 ? 'words' : 'images', 'units_charged' => $status === 'ok' ? 2 : 0, 'cost_micro_usd' => 6_200, 'latency_ms' => 2_100, 'created_at' => now()->subSeconds($i),
        ]);
    }
    $aiConsoleShot('ai-console-log', AiConsoleAccess::LOG, 'admin.aic.log_cost');
    $aiConsoleFails = true;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$aiConsoleFails): void {
        if ($aiConsoleFails && str_contains($query, 'ai_usage_monthly')) {
            throw new QueryException('pgsql', $query, $bindings, new PDOException('server closed the connection'));
        }
    });
    $aiConsoleShot('ai-console-error', AiConsoleAccess::OVERVIEW, 'admin.aic.error_title');
    $aiConsoleFails = false;
    $aiConsoleWipe();

    // «Nhân sự vận hành»: only yourself, then with people and invitations, nobody matching, what another
    // operator reads, each dialog and the undo message; then the invitation page's roads
    $people = DB::connection('pgsql_admin')->table('model_has_roles')->where('site_id', PermissionRegistry::PLATFORM_TEAM_ID)->where('model_id', '<>', $top->id);
    $kept = (clone $people)->get()->map(fn ($row): array => (array) $row)->all();
    $people->delete();
    app(PlatformAccess::class)->forgetMemo();
    $staffShot = function (string $name, User $as, string $path = '/staff') use ($dir, $platform): void {
        $this->flushSession();
        $html = $this->actingAs($as)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $staffShot('staff-alone', $top);
    DB::connection('pgsql_admin')->table('model_has_roles')->insert($kept);
    foreach ([['Lê Hoàng Nam', 'nam.le', 'support'], ['Đỗ Thị Kim Oanh', 'oanh.do', 'billing'], ['Nguyễn Trần Bảo Khánh Phương Linh', 'nguyen.tran.bao.khanh.phuong.linh', 'support']] as [$name, $box, $role]) {
        $person = User::factory()->withAuthenticatorApp()->create(['name' => $name, 'email' => $box.'@preview.test']);
        app(PlatformStaffRoster::class)->setRole($person, $role);
    }
    app(PlatformAccess::class)->forgetMemo();
    $staffInvite = fn (string $email, string $role) => app(InvitePlatformStaff::class)->handle($top, $email, $role, null);
    $late = $staffInvite('minh.dinh@preview.test', 'billing')->invitation;
    DB::connection('pgsql_admin')->table('platform_invitations')->where('id', $late->id)->update(['expires_at' => now()->subDay()]);
    $toNew = $staffInvite('nhung.vo@preview.test', 'support');
    $staffShot('staff', $top);
    $staffShot('staff-nomatch', $top, '/staff?q=khong-co-ai');
    $staffShot('staff-noperm', $person);
    // drawn from their first state, which keeps the page's component data (a later call's answer leaves it out)
    $staffOpen = fn (array $state = []) => Livewire::actingAs($top)->test(PlatformStaffIndex::class, $state);
    $about = ['target' => $person->ulid, 'targetName' => $person->name, 'targetRole' => 'support'];
    $staffDialogs = [
        'staff-dialog-invite' => $staffOpen(['inviteOpen' => true]),
        'staff-dialog-invite-error' => $staffOpen()->call('openInvite')->set('inviteEmail', 'nhung'),
        'staff-dialog-group' => $staffOpen([...$about, 'groupOpen' => true, 'newRole' => 'billing']),
        'staff-dialog-remove' => $staffOpen([...$about, 'removeOpen' => true]),
        'staff-toast-undo' => $staffOpen(['toast' => __('staff.moved_toast', ['name' => $person->name, 'group' => __('rbac.role.billing')]), 'toastSeq' => 1, 'undoTarget' => $person->ulid]),
    ];
    foreach ($staffDialogs as $name => $component) {
        $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/staff.html'), LIBXML_NOERROR);
        $now = HTMLDocument::createFromString('<!doctype html><body>'.$component->html(), LIBXML_NOERROR)->body?->firstElementChild;
        $was = null;
        foreach ($page->getElementsByTagName('div') as $div) {
            if (str_contains((string) $div->getAttribute('wire:snapshot'), '"name":"admin.platform.staff.index"')) {
                $was = $div;
                break;
            }
        }
        expect($was)->not->toBeNull()->and($now)->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    }
    $acceptShot = function (string $name, string $token, ?User $as) use ($dir, $platform): void {
        $this->flushSession();
        $as === null ? auth()->logout() : $this->actingAs($as);
        $html = $this->get(PlatformStaffInvitationMail::url($token))->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $acceptShot('staff-accept-create', $toNew->token, null);
    $acceptShot('staff-accept-wrong-account', $toNew->token, $top);
    $acceptShot('staff-accept-closed', str_repeat('x', 64), null);
    $known = User::factory()->create(['name' => 'Phạm Văn Toàn', 'email' => 'toan.pham@preview.test']);
    $toKnown = $staffInvite($known->email, 'billing');
    $acceptShot('staff-accept-join-signed-out', $toKnown->token, null);
    $acceptShot('staff-accept-join', $toKnown->token, $known);
    expect(file_get_contents($dir.'/staff.html'))->toContain('nhung.vo@preview.test', e(__('staff.status_expired')), e(__('staff.lock_self_change')))
        ->and(file_get_contents($dir.'/staff-alone.html'))->toContain(e(__('staff.alone_title')))
        ->and(file_get_contents($dir.'/staff-toast-undo.html'))->toContain('undoGroup')
        ->and(file_get_contents($dir.'/staff-accept-join.html'))->toContain(e(__('staff.accept_join')));
};
