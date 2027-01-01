<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Pricing\Index;
use App\Modules\Admin\Models\Ai\AiModel;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Admin\Support\Ai\Console\AiCallFilter;
use App\Modules\Admin\Support\Ai\Console\AiCallLog;
use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Admin\Support\Pricing\PlanTextsAiRun;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\SaveItem;
use App\Modules\Billing\Actions\SaveItemText;
use App\Modules\Billing\Actions\SavePlanComposition;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Events\AiDailyCeilingReached;
use App\Modules\Tenancy\Actions\SavePlan;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Tên theo ngôn ngữ» on «Giá & bán hàng»: the AI fills the empty cells only, as «AI dịch · chờ duyệt»; a
 * person approves them. The call is the platform's own: metered, charged to no customer.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    pnaNoCatalog();
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-key']);
});

afterEach(function (): void {
    deleteAllPlans();
    resetAiLedger();
    pnaNoCatalog();
});

/** No AI provider, key or model is entered on the console. */
function pnaNoCatalog(): void
{
    DB::connection('pgsql_admin')->statement('truncate ai_providers, ai_models restart identity cascade');
}

function pnaStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** A plan the page can save (made of one website base, with a price) with a whole source text; its item code. */
function pnaPlan(User $staff, string $name = 'Cơ bản'): string
{
    $admin = DB::connection('pgsql_admin');
    $inForce = fn (string $table, string $code, array $row): bool => $admin->table($table)
        ->insert($row + ['item_id' => DB::table('billing_items')->where('code', $code)->value('id'), 'effective_from' => now()->subHour()]);
    if (! DB::table('billing_items')->where('code', 'feature.pna')->exists()) {
        app(SaveItem::class)->create($staff, ['code' => 'feature.pna', 'kind' => 'feature', 'text' => ['name' => 'Trang tin tức']]);
        $admin->table('billing_items')->where('code', 'feature.pna')->update(['composition_role' => 'base']);
        $inForce('billing_item_costs', 'feature.pna', ['cost_vnd' => 20000]);
        $inForce('billing_item_prices', 'feature.pna', ['price_vnd' => 50000]);
        app(SaveItem::class)->update($staff, 'feature.pna', ['is_sold' => true]);
    }
    $code = 'plan.'.app(SavePlan::class)->handle(null, $name, false)->key;
    app(SavePlanComposition::class)->handle($staff, $code, ['feature.pna' => 1]);
    $inForce('billing_item_prices', $code, ['price_vnd' => 39000, 'yearly_months' => 10]);
    app(SaveItemText::class)->handle($staff, $code, 'vi', ['name' => $name, 'fit' => 'Cửa hàng nhỏ', 'benefits' => ['Một', 'Hai', 'Ba']]);

    return $code;
}

/** @param  Closure(string, string): ?string  $answer  text, language → its translation */
function pnaFake(Closure $answer): object
{
    $fake = new class($answer) implements TextTranslator
    {
        /** @var list<string> the languages asked for */
        public array $asked = [];

        public function __construct(private Closure $answer) {}

        public function translate(array $texts, string $from, string $to, ?TranslationContext $context = null, ?AiUsageMeter $meter = null): array
        {
            $this->asked[] = $to;
            $meter?->add(1000, 500);

            return array_map(fn (string $text): ?string => ($this->answer)($text, $to), $texts);
        }
    };
    app()->instance(TextTranslator::class, $fake);

    return $fake;
}

/** @return array<string, mixed>|null */
function pnaStored(string $code, string $locale): ?array
{
    $row = DB::table('billing_item_translations as t')->join('billing_items as i', 'i.id', '=', 't.item_id')
        ->where('i.code', $code)->where('t.locale', $locale)->first(['t.name', 't.fit', 't.status', 't.approved_by']);

    return $row === null ? null : (array) $row;
}

function pnaCalls(): int
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->count();
}

it('fills the open cell, stores it unapproved with «Lưu», and goes live only once a person approves', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    pnaFake(fn (string $text, string $to): string => "{$to} {$text}");
    $key = Index::k($code);

    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en')
        ->assertSee(__('admin.pricing_tr_ai_one'))
        ->call('translateCell')
        ->assertSet("tr.en.{$key}.name", 'en Cơ bản')->assertSet("tr.en.{$key}.ben", "en Một\nen Hai\nen Ba")
        ->assertSee(__('admin.pricing_tr_ai'))->assertDontSee(__('admin.pricing_tr_ai_one'));
    expect(pnaStored($code, 'en'))->toBeNull();

    $page->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(pnaStored($code, 'en'))->toBe(['name' => 'en Cơ bản', 'fit' => 'en Cửa hàng nhỏ', 'status' => 'ai_draft', 'approved_by' => null]);

    $page->call('approveCell')->call('save');
    expect(pnaStored($code, 'en'))->toMatchArray(['status' => 'approved', 'approved_by' => $staff->id])
        ->and(pnaCalls())->toBe(1);
});

it('says where the focus goes after each press that takes its control away', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    pnaFake(fn (string $text, string $to): string => "{$to} {$text}");
    $key = Index::k($code);
    $cell = "gb-tr-cell-{$key}-en";

    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en')
        ->assertSeeHtml('id="'.$cell.'"')
        ->call('translateCell')->assertDispatched('gb-focus', id: 'gb-tr-n', keep: false)
        ->call('approveCell')->assertDispatched('gb-focus', id: $cell, keep: false)
        ->call('save')->assertDispatched('gb-focus', id: $cell, keep: true)
        ->call('translateMissing')->assertNotDispatched('gb-focus')
        ->call('translateNext')->assertDispatched('gb-focus', id: 'gb-tr-h', keep: false);

    $page->call('resetChanges')->assertDispatched('gb-focus', id: $cell, keep: true)
        ->call('setTab', 'packs')->call('newPack')->call('dropDraft')->assertDispatched('gb-focus', id: 'gb-pk-h', keep: false)
        ->call('togglePackFlag', 'sold')->call('togglePackFlag', 'sold')->assertDispatched('gb-focus', id: 'gb-pk-h', keep: true)
        ->call('resetChanges')->assertDispatched('gb-focus', id: 'gb-panel', keep: true);
});

it('gives the focus back to the AI button when the AI fails', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    pnaFake(fn (string $text): string => throw new RuntimeException('down'));

    Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en')
        ->call('translateCell')->assertDispatched('gb-focus', id: 'gb-tr-n', keep: true)
        ->call('translateMissing')->assertDispatched('gb-focus', id: 'gb-tr-h', keep: true);
});

it('says the public price list follows a save only while that page is open', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);

    foreach ([true => 'admin.pricing_toast_saved_public', false => 'admin.pricing_toast_saved'] as $open => $words) {
        config(['billing.price_page.enabled' => (bool) $open]);
        Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en')
            ->set('tr.en.'.Index::k($code).'.name', 'Basic '.$open)
            ->set('tr.en.'.Index::k($code).'.ben', "One\nTwo\nThree")
            ->call('save')->assertSet('toast', __($words));
    }
});

it('fills every empty cell, a language per call, and leaves what a person wrote or typed', function (): void {
    $staff = pnaStaff();
    [$one, $two] = [pnaPlan($staff), pnaPlan($staff, 'Nâng cao')];
    app(SaveItemText::class)->handle($staff, $one, 'en', ['name' => 'Basic', 'benefits' => ['One', 'Two', 'Three']]);
    $fake = pnaFake(fn (string $text, string $to): string => "{$to} {$text}");

    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')
        ->assertSee(__('admin.pricing_tr_ai_all', ['n' => 5]))
        ->set('tr.ja.'.Index::k($one).'.name', 'ベーシック')
        ->call('translateMissing')->call('translateNext')->call('translateNext')
        ->assertSet('toast', __('admin.pricing_tr_ai_done', ['n' => 4]))
        ->assertSet('tr.en.'.Index::k($one).'.name', 'Basic')
        ->assertSet('tr.ja.'.Index::k($one).'.name', 'ベーシック')
        ->assertSet('tr.ja.'.Index::k($two).'.name', 'ja Nâng cao')
        ->assertSee(__('admin.pricing_tr_ai_none'));
    expect($fake->asked)->toBe(['en', 'ja', 'zh'])->and(pnaCalls())->toBe(3);

    // nothing is left to ask for: pressing again calls and costs nothing
    $page->call('translateMissing')->call('translateNext')->call('translateCell');
    expect(pnaCalls())->toBe(3)->and(pnaStored($one, 'en'))->toMatchArray(['name' => 'Basic', 'status' => 'approved']);
});

it('never lets an AI draft take the place of a stored text', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    pnaFake(fn (string $text): string => "AI {$text}");
    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en')->call('translateCell');

    app(SaveItemText::class)->handle($staff, $code, 'en', ['name' => 'By a person', 'benefits' => ['One', 'Two', 'Three']]);
    $page->call('save')->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Cơ bản']));

    expect(pnaStored($code, 'en'))->toMatchArray(['name' => 'By a person', 'status' => 'approved'])
        ->and(fn () => app(SaveItemText::class)->draft($staff, $code, 'en', ['name' => 'AI', 'fit' => '', 'benefits' => []]))
        ->toThrow(CatalogChangeRejected::class);
});

it('changes no name when the AI fails, answers in part or answers with markup, and still records the cost', function (Closure $answer): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    pnaFake($answer);

    Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en')->call('translateCell')
        ->assertSet('tr.en.'.Index::k($code).'.name', '')
        ->assertSet('toast', __('entries.ai.err_failed'))
        ->call('save');

    $event = DB::connection('pgsql_admin')->table('ai_usage_events')->sole(['site_id', 'status', 'cost_micro_usd', 'input_tokens', 'user_id']);
    expect(pnaStored($code, 'en'))->toBeNull()
        ->and((array) $event)->toBe(['site_id' => null, 'status' => 'failed', 'cost_micro_usd' => AiGateway::costMicroUsd(AiTask::Translate, 1000, 500), 'input_tokens' => 1000, 'user_id' => $staff->id])
        ->and($event->cost_micro_usd)->toBeGreaterThan(0);
})->with([
    'an error' => [fn () => fn (string $text): string => throw new RuntimeException('down')],
    'a line missing' => [fn () => fn (string $text): ?string => $text === 'Hai' ? null : $text],
    'markup' => [fn () => fn (string $text): string => "<b>{$text}</b>"],
]);

/** The page as one opened before the AI's mark was part of a cell sends it back: no `ai` in a cell or its base. */
function pnaOldPage(User $staff): Testable
{
    $page = Livewire::actingAs($staff)->test(Index::class);
    $strip = fn (array $tr): array => array_map(fn (array $plans): array => array_map(fn (array $cell): array => array_diff_key($cell, ['ai' => 1]), $plans), $tr);
    $page->instance()->tr = $strip($page->instance()->tr);
    $page->instance()->saved = ['tr' => $strip($page->instance()->saved['tr'])] + $page->instance()->saved;

    return $page;
}

it('saves and reads again on a page opened before a cell carried the AI\'s mark', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    $key = Index::k($code);

    // a method of the same page, called on the copy that lacks the key
    $page = pnaOldPage($staff);
    expect($page->instance()->tr['en'][$key])->not->toHaveKey('ai');
    $page->instance()->tr['en'][$key] = ['name' => 'Basic', 'fit' => '', 'ben' => "One\nTwo\nThree", 'approve' => false];
    $page->instance()->retry();
    expect($page->instance()->tr['en'][$key])->toMatchArray(['name' => 'Basic', 'ai' => false]);

    $page = pnaOldPage($staff);
    $page->instance()->tr['en'][$key] = ['name' => 'Basic', 'fit' => '', 'ben' => "One\nTwo\nThree", 'approve' => false];
    $page->instance()->save();
    expect(pnaStored($code, 'en'))->toMatchArray(['name' => 'Basic', 'status' => 'approved']);
});

it('stores as staff\'s own a text written after the AI\'s answer was emptied, and as the AI\'s one only corrected', function (): void {
    $staff = pnaStaff();
    [$own, $corrected] = [pnaPlan($staff), pnaPlan($staff, 'Nâng cao')];
    pnaFake(fn (string $text, string $to): string => "{$to} {$text}");
    [$a, $b] = ['tr.en.'.Index::k($own), 'tr.en.'.Index::k($corrected)];

    Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')
        ->call('pickCell', $own, 'en')->call('translateCell')
        ->set("{$a}.name", '')->set("{$a}.fit", '')->assertSet("{$a}.ai", true)
        ->set("{$a}.ben", '')->assertSet("{$a}.ai", false)
        ->set("{$a}.name", 'Basic')->set("{$a}.ben", "One\nTwo\nThree")
        ->call('pickCell', $corrected, 'en')->call('translateCell')
        ->set("{$b}.name", 'Advanced')
        ->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));

    expect(pnaStored($own, 'en'))->toMatchArray(['name' => 'Basic', 'status' => 'approved', 'approved_by' => $staff->id])
        ->and(pnaStored($corrected, 'en'))->toMatchArray(['name' => 'Advanced', 'status' => 'ai_draft', 'approved_by' => null]);
});

it('pauses after five failed calls, and an operator lifts the platform\'s pause with a reason', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    $fake = pnaFake(fn (): ?string => null);
    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en');
    foreach (range(1, 6) as $ignored) {
        $page->call('translateCell');
    }
    $page->assertSet('toast', __('admin.voice.err_paused'));
    expect($fake->asked)->toHaveCount(5);

    $this->artisan('ai:unpause', ['--platform' => true])->assertFailed();
    $this->artisan('ai:unpause', ['--reason' => 'Đã chạy lại'])->assertFailed();
    $this->artisan('ai:unpause', ['host' => 'a.test', '--platform' => true, '--reason' => 'Đã chạy lại'])->assertFailed();
    expect(app(AiGateway::class)->pausedFor(AiTask::Translate, AiGateway::PLATFORM))->toBeGreaterThan(0);

    $this->artisan('ai:unpause', ['--platform' => true, '--reason' => 'Đã chạy lại'])->assertSuccessful();
    $audit = AuditLog::query()->where('action', 'platform.ai.unpaused')->latest('id')->firstOrFail();
    expect(app(AiGateway::class)->pausedFor(AiTask::Translate, AiGateway::PLATFORM))->toBe(0)
        ->and($audit->site_id)->toBeNull()
        ->and($audit->meta)->toMatchArray(['task' => 'translate', 'reason' => 'Đã chạy lại'])
        ->and($audit->meta['was_paused_seconds'])->toBeGreaterThan(0);

    pnaFake(fn (string $text): string => $text);
    $page->call('translateCell')->assertSet('tr.en.'.Index::k($code).'.name', 'Cơ bản');
});

it('keeps the buttons off without the provider\'s key, and makes no call', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    $fake = pnaFake(fn (string $text): string => $text);
    config(['ai.providers.anthropic.key' => null]);

    $html = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('pickCell', $code, 'en')->html();
    preg_match_all('/<button[^>]*wire:click="translate(?:Missing|Cell)"[^>]*>/s', $html, $buttons);
    expect($buttons[0])->toHaveCount(2)->each->toMatch('/\sdisabled(?:[\s=>])/');

    Livewire::actingAs($staff)->test(Index::class)->call('pickCell', $code, 'en')->call('translateCell')->call('translateMissing');
    expect($fake->asked)->toBe([])->and(pnaCalls())->toBe(0);
});

it('asks the AI for billing staff only', function (): void {
    $code = pnaPlan(pnaStaff());
    $fake = pnaFake(fn (string $text): string => $text);
    $support = pnaStaff('support');

    expect(fn () => app(PlanTextsAiRun::class)->run($support, ['p' => ['name' => 'Cơ bản', 'fit' => '', 'benefits' => []]], 'en'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveItemText::class)->draft($support, $code, 'en', ['name' => 'AI', 'fit' => '', 'benefits' => []]))->toThrow(AuthorizationException::class);
    foreach (['translateCell', 'translateMissing', 'translateNext'] as $method) {
        Livewire::actingAs($support)->test(Index::class)->call($method)->assertForbidden();
    }
    expect($fake->asked)->toBe([])->and(pnaCalls())->toBe(0);
});

it('refuses to run inside a website before it asks the AI, so no call is made that cannot be recorded', function (): void {
    $staff = pnaStaff();
    $fake = pnaFake(fn (string $text): string => $text);
    $run = fn (): array => app(PlanTextsAiRun::class)->run($staff, ['p' => ['name' => 'Cơ bản', 'fit' => '', 'benefits' => []]], 'en');

    expect(fn () => app(Tenancy::class)->enter(1, $run))->toThrow(LogicException::class, 'never made inside a website')
        ->and($fake->asked)->toBe([])
        ->and(pnaCalls())->toBe(0)
        ->and(app(AiGateway::class)->pausedFor(AiTask::Translate, AiGateway::PLATFORM))->toBe(0);

    // nothing is left held: the same call outside a website runs at once
    expect($run()['why'])->toBe('done')->and(pnaCalls())->toBe(1);
});

it('stops a member who keeps asking the AI for the rest of the hour, and nobody else', function (): void {
    [$staff, $other] = [pnaStaff(), pnaStaff()];
    [$one, $two] = [pnaPlan($staff), pnaPlan($staff, 'Nâng cao')];
    $fake = pnaFake(fn (string $text, string $to): string => "{$to} {$text}");
    RateLimiter::increment(Index::aiCallsKey($staff), 3600, Index::AI_CALLS_AN_HOUR - 1);
    $said = __('admin.domains_https_err_ratelimit', ['minutes' => 60]);
    $this->freezeSecond();

    // the last call of the hour is made; the next language of the same press is not, and the page stops asking
    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'langs')->call('translateMissing')
        ->assertSet('tr.en.'.Index::k($one).'.name', 'en Cơ bản')
        ->call('translateNext')
        ->assertSet('toast', $said)->assertSet('toastTone', 'error')->assertSet('aiQueue', [])
        ->assertSet('tr.en.'.Index::k($one).'.name', 'en Cơ bản')
        ->assertSet('tr.ja.'.Index::k($one).'.name', '');
    expect($fake->asked)->toBe(['en']);

    // dropping the answers and asking again is refused too, for one cell as for all
    $page->call('resetChanges')->call('translateMissing')->assertSet('toast', $said)
        ->call('pickCell', $two, 'en')->call('translateCell')->assertSet('toast', $said);
    expect($fake->asked)->toBe(['en'])->and(pnaCalls())->toBe(1);

    Livewire::actingAs($other)->test(Index::class)->call('pickCell', $two, 'en')->call('translateCell')
        ->assertSet('tr.en.'.Index::k($two).'.name', 'en Nâng cao');

    $this->travel(61)->minutes();
    $page->call('translateCell')->assertSet('tr.en.'.Index::k($two).'.name', 'en Nâng cao');
    expect(pnaCalls())->toBe(3);
});

it('lists the call in the platform\'s AI log with its cost', function (): void {
    $staff = pnaStaff();
    $code = pnaPlan($staff);
    pnaFake(fn (string $text): string => $text);
    Livewire::actingAs($staff)->test(Index::class)->call('pickCell', $code, 'en')->call('translateCell');

    $calls = app(AiCallLog::class)->chunk($staff, AiCallFilter::from('', ''), CarbonImmutable::now()->subHour(), CarbonImmutable::now()->addMinute(), null, 10);
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->site)->toBe('—')
        ->and($calls[0]->units)->toBe(0)
        ->and($calls[0]->cost)->toBe(AiGateway::costMicroUsd(AiTask::Translate, 1000, 500));
});

it('records the channel and the stored key of the call, at that channel\'s price, also when the provider refuses it, and none when no call was sent', function (string $case): void {
    $staff = pnaStaff();
    config(['bs-ai.translate.provider' => 'anthropic', 'bs-ai.translate.model' => 'claude-haiku-4-5', 'bs-ai.translate.repair' => false]);
    $entered = ['vendor' => 'anthropic', 'driver' => 'anthropic', 'data_region' => 'us', 'status' => 'active'];
    $other = AiProvider::query()->create(['name' => 'Another organisation', 'org_ref' => 'org-1', ...$entered]);
    $provider = AiProvider::query()->create(['name' => 'Ours', 'org_ref' => 'org-2', ...$entered]);
    $model = AiModel::query()->create(['model_key' => 'claude-haiku-4-5', 'display_name' => 'A model', 'lab' => 'anthropic', 'capabilities' => '{text}']);
    // a channel nothing calls, so that the call's channel, its provider and its key do not share one number
    AiModelChannel::query()->create([
        'model_id' => AiModel::query()->create(['model_key' => 'claude-sonnet-4-6', 'display_name' => 'Another model', 'lab' => 'anthropic', 'capabilities' => '{text}'])->id,
        'provider_id' => $other->id, 'model_ref' => 'claude-sonnet-4-6', 'status' => 'active',
    ]);
    foreach ([[$other, 4_000_000, 20_000_000], [$provider, 2_000_000, 10_000_000]] as [$whose, $input, $output]) {
        $channel = AiModelChannel::query()->create(['model_id' => $model->id, 'provider_id' => $whose->id, 'model_ref' => 'claude-haiku-4-5', 'status' => 'active']);
        AiModelPrice::query()->create([
            'channel_id' => $channel->id, 'input_micro_usd_per_mtok' => $input, 'output_micro_usd_per_mtok' => $output,
            'cache_write_micro_usd_per_mtok' => 0, 'cache_read_micro_usd_per_mtok' => 0, 'effective_from' => '2026-01-01 00:00:00+00',
        ]);
    }
    app(AiKeyVault::class)->store($provider, 'For batches', 'test-key-for-batches-1', 'batch');
    $key = app(AiKeyVault::class)->store($provider, 'For anything', 'test-key-for-anything-2');
    app(StoredAiKeys::class)->changed();
    Http::fake(['*' => $case === 'refused' ? Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'down']], 400) : Http::response([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode(['translations' => ['Basic']])]],
        'usage' => ['input_tokens' => 1_000, 'output_tokens' => 100],
    ])]);
    $run = app(PlanTextsAiRun::class);
    if ($case === 'not sent') {
        // turned off between the page and the call
        expect(PlanTextsAiRun::available())->toBeTrue();
        DB::table('ai_provider_keys')->update(['status' => 'off']);
    }
    // a ceiling this one call reaches: the operator hears of it, for every later call is refused
    $provider->forceFill(['daily_budget_micro_usd' => 1_500])->save();
    Event::fake([AiDailyCeilingReached::class]);
    $done = $run->run($staff, ['p' => ['name' => 'Cơ bản', 'fit' => '', 'benefits' => []]], 'en');
    Event::assertDispatchedTimes(AiDailyCeilingReached::class, $case === 'answered' ? 1 : 0);

    $admin = DB::connection('pgsql_admin');
    expect($channel->id)->not->toBeIn([$provider->id, $key->id]);
    $whose = $case === 'not sent' ? ['channel_id' => 0, 'key_id' => null] : ['channel_id' => $channel->id, 'key_id' => $key->id];
    expect($done['why'])->toBe($case === 'answered' ? 'done' : 'failed')
        ->and((array) $admin->table('ai_usage_events')->sole(['channel_id', 'key_id', 'site_id', 'units_charged', 'cost_micro_usd']))
        ->toBe([...$whose, 'site_id' => null, 'units_charged' => 0, 'cost_micro_usd' => $case === 'answered' ? 1_000 * 2 + 100 * 10 : 0])
        ->and((array) $admin->table('ai_usage_daily')->sole(['channel_id', 'key_id']))->toBe($whose);
})->with(['answered', 'refused', 'not sent']);
