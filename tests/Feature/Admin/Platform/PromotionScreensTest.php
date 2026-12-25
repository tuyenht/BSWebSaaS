<?php

use App\Modules\Admin\Livewire\Platform\Promotions\Edit;
use App\Modules\Admin\Livewire\Platform\Promotions\Index;
use App\Modules\Admin\Livewire\Platform\Promotions\Show;
use App\Modules\Admin\Support\Promotions\PromotionText;
use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\StopPromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Actions\TakeBackPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Khuyến mại» on the platform console: the list, the form and the page of one promotion. Only whoever manages
 * billing sees or changes anything; what the engine refuses is said at its field in its own words, and what was
 * typed stays.
 */

beforeEach(function (): void {
    psnReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    Cache::flush();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    foreach (['service.board' => 'Thiết kế logo', 'service.moving' => 'Chuyển dữ liệu'] as $code => $name) {
        $item = (int) DB::table('billing_items')->insertGetId(['code' => $code, 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
        DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000]);
        DB::table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => $name, 'status' => 'source']);
    }
});

afterEach(function (): void {
    psnReset();
});

function psnReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, billing_checkouts, subscriptions, billing_items, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
    // the reset of the websites keeps their owners
    $admin->table('users')->whereIn('email', ['giamdoc@minhphat.test', 'lan@tiemhoa.test'])->delete();
}

function psnStaff(?string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A promotion saved, and submitted unless told not to, by $by. */
function psnPromotion(string $code, bool $submit = true, ?User $by = null, mixed ...$with): string
{
    $by ??= psnStaff();
    $ulid = app(SavePromotion::class)->handle($by, null, PromotionTerms::from(...[
        'name' => 'Chương trình '.$code, 'startsAt' => now()->subDay(), 'budgetVnd' => 1_000_000, 'code' => $code,
        'benefits' => [['item' => 'service.board', 'percent_bp' => 1_000]], ...$with,
    ]), null);
    if ($submit) {
        app(SubmitPromotion::class)->handle($by, $ulid, psnRow($ulid)->updated_at);
    }

    return $ulid;
}

function psnRow(string $ulid): Promotion
{
    return Promotion::query()->where('ulid', $ulid)->firstOrFail();
}

function psnCustomer(string $name, string $email): string
{
    $owner = User::factory()->create(['email' => $email]);
    DB::connection('pgsql_admin')->table('tenants')->insert([
        'ulid' => $ulid = (string) Str::ulid(), 'name' => $name, 'settings' => '{}', 'owner_user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $ulid;
}

/** A day of next year, as the form's date fields hold it. */
function psnDay(string $monthAndDay): string
{
    static $year = (int) date('Y') + 1;

    return $year.'-'.$monthAndDay;
}

/**
 * $n customers named «$name 1», «$name 2»…, the last one the newest, by that number.
 *
 * @return array<int, string> their ulids
 */
function psnCustomers(string $name, int $n, string $prefix): array
{
    DB::connection('pgsql_admin')->insert(
        "insert into tenants (ulid, name, settings, created_at, updated_at) select ?::text || lpad(g::text, 25, '0'), ?::text || ' ' || g::text, '{}', now(), now() from generate_series(1, ?::int) g",
        [$prefix, $name, $n],
    );
    $ulids = [];
    foreach (range(1, $n) as $i) {
        $ulids[$i] = $prefix.str_pad((string) $i, 25, '0', STR_PAD_LEFT);
    }

    return $ulids;
}

/** Writes columns of a promotion that time or its uses would have changed. */
function psnForce(string $ulid, mixed ...$columns): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $columns): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_promotions')->where('ulid', $ulid)->update($columns);
    });
}

/** How many queries on the billing tables $do makes. */
function psnQueries(Closure $do): int
{
    $n = 0;
    $on = true;
    DB::listen(function (QueryExecuted $q) use (&$n, &$on): void {
        $n += $on && str_contains($q->sql, 'billing_') ? 1 : 0;
    });
    $do();
    $on = false;

    return $n;
}

/** The form with every field a promotion of a tenth needs. */
function psnForm(User $staff, string $code = 'CHAOHE'): Testable
{
    return Livewire::actingAs($staff)->test(Edit::class)
        ->set('name', 'Chào hè')->set('code', $code)->set('startsOn', psnDay('06-01'))->set('endsOn', psnDay('06-30'))
        ->set('budget', '1.000.000')->set('benefits.0.item', 'service.board')->set('benefits.0.value', '10');
}

function psnUrl(string $path = ''): string
{
    return 'http://'.config('tenancy.platform_host').'/promotions'.$path;
}

/** The script a save leaves the form with: it tells the leave dialog there is nothing to ask, and the next page says $said. */
function psnGo(string $url, string $said): string
{
    return 'window.bsLeaveTo('.Js::encode($url).', '.Js::encode(['text' => $said]).')';
}

/** Where «Lưu nháp» goes, and what it says there. */
function psnGoDraft(string $name): string
{
    return psnGo(route('platform.promotions.index'), PromotionText::say('toast_draft', ['name' => $name]));
}

/** Where sending goes, and what it says there: what became of the promotion. */
function psnGoSent(User $staff, string $ulid): string
{
    $row = app(PromotionBoard::class)->one($staff, $ulid);
    assert($row !== null);

    return psnGo(route('platform.promotions.show', ['promotion' => $ulid]), PromotionText::sent($row['state'], $row['name'], $row['starts_at']));
}

/** An order of the service the promotion is for, with its code, for customer 1; paid when told so. Its ulid. */
function psnOrder(User $staff, string $code, bool $paid = false): string
{
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.board' => 1], null, 'https://a.test/admin/thanh-toan', promotionCode: $code);
    if ($paid) {
        expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FT'.Str::upper(Str::random(10)), now())->result)->toBe(ConfirmedPayment::APPLIED);
    }

    return $opened->ulid;
}

function psnWords(string $reason): string
{
    return (new PromotionRefused($reason))->text();
}

// ---- who may ----

it('opens each screen for whoever manages billing, and says why to a member who does not', function (string $role, bool $may): void {
    $ulid = psnPromotion('CHAY');
    $draft = psnPromotion('NHAP', submit: false);
    $user = psnStaff($role);
    foreach (['', '/new', '/'.$ulid, '/'.$draft.'/edit'] as $path) {
        $page = $this->actingAs($user)->get(psnUrl($path))->assertOk();
        $may ? $page->assertDontSee(__('admin.promo_noperm')) : $page->assertSee(__('admin.promo_noperm'))->assertDontSee('Chương trình CHAY')->assertDontSee('Chương trình NHAP');
    }
})->with([['billing', true], ['super_admin', true], ['support', false]]);

it('finds no promotion under an unknown address, nor under its number', function (): void {
    $id = psnRow(psnPromotion('CHAY'))->id;
    $staff = psnStaff();
    $this->actingAs($staff)->get(psnUrl('/'.Str::ulid()))->assertNotFound();
    $this->actingAs($staff)->get(psnUrl('/'.Str::ulid().'/edit'))->assertNotFound();
    $this->actingAs($staff)->get(psnUrl('/'.$id))->assertNotFound();
});

it('refuses every action of a member who does not manage billing', function (): void {
    $ulid = psnPromotion('CHODUYET', budgetVnd: null);
    $user = psnStaff('support');
    $calls = [
        [Index::class, [], [['setTab', 'running'], ['nextPage'], ['previousPage'], ['clearSearch']]],
        [Edit::class, ['promotion' => $ulid], [['addBenefit'], ['removeBenefit', 0], ['addCustomer', 'x'], ['removeCustomer', 'x'], ['saveDraft'], ['saveQuietly'], ['resetChanges'], ['submit'], ['nextCustomers'], ['previousCustomers']]],
        [Show::class, ['promotion' => $ulid], [['submit'], ['approve'], ['reject'], ['stop'], ['nextUses'], ['previousUses'], ['addCustomer', 'x'], ['removeCustomer', 'x'], ['nextCustomers'], ['previousCustomers']]],
    ];
    foreach ($calls as [$component, $params, $methods]) {
        foreach ($methods as $call) {
            Livewire::actingAs($user)->test($component, $params)->call(...$call)->assertForbidden();
        }
    }
    Livewire::actingAs($user)->test(Edit::class)->set('name', 'X')->assertForbidden();
    Livewire::actingAs($user)->test(Show::class, ['promotion' => $ulid])->set('reason', 'X')->assertForbidden();
    expect(psnRow($ulid)->status)->toBe(Promotion::PENDING);
});

it('changes nothing while staff are signed in as a customer', function (): void {
    $super = psnStaff('super_admin');
    $ulid = psnPromotion('CHODUYET', budgetVnd: null);
    $running = psnPromotion('CHAY');
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($super);
    app(SupportSession::class)->start(User::factory()->create(), $super, 1, 'Hỗ trợ kiểm tra khuyến mại', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    psnForm($super)->call('saveDraft')->assertForbidden();
    Livewire::actingAs($super)->test(Show::class, ['promotion' => $ulid])->call('approve')->assertForbidden();
    Livewire::actingAs($super)->test(Show::class, ['promotion' => $running])->call('stop')->assertForbidden();
    expect(Promotion::query()->count())->toBe(2)
        ->and(psnRow($ulid)->status)->toBe(Promotion::PENDING)
        ->and(psnRow($running)->status)->toBe(Promotion::APPROVED);
});

it('takes from the browser only what the form shows', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('NHAP', submit: false);
    foreach ([['benefits', []], ['benefits.7.value', '1'], ['benefits.00.value', '1'], ['benefits.0.kind', 'x'], ['audience', 'all'], ['name', ['x']]] as [$property, $value]) {
        Livewire::actingAs($staff)->test(Edit::class)->set($property, $value)->assertForbidden();
    }
    foreach (['ulid', 'readAt', 'picked', 'dropped', 'saved'] as $locked) {
        expect(fn () => Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $ulid])->set($locked, 'x'))->toThrow(CannotUpdateLockedPropertyException::class);
    }
    foreach (['ulid', 'submittedAt', 'readAt', 'usesTrail', 'usesNext', 'toastTone'] as $locked) {
        expect(fn () => Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])->set($locked, 'x'))->toThrow(CannotUpdateLockedPropertyException::class);
    }
});

// ---- the list ----

it('shows the first promotion\'s button while there is none', function (): void {
    Livewire::actingAs(psnStaff())->test(Index::class)
        ->assertSee(__('admin.promo_empty'))->assertSee(__('admin.promo_create_first'))->assertDontSee('id="km-tab-all"', false);
});

it('lists promotions by tab and by search, with the uses, the budget and the state of each', function (): void {
    $running = psnPromotion('CHAOHE', maxUses: 200, budgetVnd: 30_000_000);
    $draft = psnPromotion('NHAPTHU', submit: false);
    psnPromotion('CHODUYET', budgetVnd: null);
    psnForce($running, used_count: 37, used_vnd: 11_026_000);
    $list = Livewire::actingAs(psnStaff())->test(Index::class);

    $list->assertSee('CHAOHE')->assertSee('37 / 200 lượt')->assertSee('11.026.000 / 30.000.000 ₫')->assertSee('width: 18%', false)
        ->assertSee('Giảm 10% kỳ đầu · dịch vụ Thiết kế logo')->assertSee('0 ₫ · không đặt trần')->assertSee('từ '.PromotionText::day(CarbonImmutable::now()->subDay()).' đến khi dừng')
        ->assertSeeHtml('href="'.route('platform.promotions.show', ['promotion' => $running]).'"')
        ->assertSeeHtml('href="'.route('platform.promotions.show', ['promotion' => $draft]).'"');
    $list->call('setTab', 'running')->assertSee('CHAOHE')->assertDontSee('NHAPTHU')->assertDontSee('CHODUYET');
    $list->call('setTab', 'pending')->assertSee('CHODUYET')->assertDontSee('CHAOHE');
    $list->call('setTab', 'ended')->assertSee(__('admin.promo_nomatch'));
    $list->call('setTab', 'all')->set('search', 'chuong trinh nhap')->assertSee('NHAPTHU')->assertDontSee('CHAOHE');
    $list->set('search', 'khongco')->assertSee(__('admin.promo_nomatch'))->call('clearSearch')->assertSee('CHAOHE');
});

it('shows at most two offers of a promotion, a line each, then how many more', function (): void {
    psnPromotion('BACAI', benefits: [['item' => null, 'percent_bp' => 2_000], ['item' => 'service.board', 'percent_bp' => 1_000], ['item' => 'service.moving', 'amount_vnd' => 5_000]]);
    psnPromotion('HAICAI', benefits: [['item' => null, 'percent_bp' => 2_000], ['item' => 'service.board', 'percent_bp' => 1_000]]);
    $staff = psnStaff();

    Livewire::actingAs($staff)->test(Index::class)->set('search', 'BACAI')->assertSeeHtml('<span class="block">Giảm 20% kỳ đầu · mọi gói</span>')
        ->assertSee('Giảm 10% kỳ đầu · dịch vụ Thiết kế logo')->assertSee('và 1 ưu đãi khác')->assertDontSee('Chuyển dữ liệu')->assertDontSeeHtml('wire:click="nextPage"')
        ->set('search', 'HAICAI')->assertDontSee('ưu đãi khác');
});

it('goes forward and back by pages, and starts over with another tab', function (): void {
    $staff = psnStaff();
    foreach (range(1, PromotionBoard::PAGE + 1) as $i) {
        psnPromotion('TRANG'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), submit: false, by: $staff);
    }
    $list = Livewire::actingAs($staff)->test(Index::class)->assertSee('TRANG21')->assertDontSee('TRANG01');
    $list->call('nextPage')->assertSee('TRANG01')->assertDontSee('TRANG21')->call('nextPage')->assertSee('TRANG01');
    $list->call('previousPage')->assertSee('TRANG21')->call('nextPage')->set('search', 'TRANG')->assertSee('TRANG21');
});

it('reads a page of the list with the same number of queries however many promotions it shows', function (): void {
    $staff = psnStaff();
    $count = fn (): int => psnQueries(fn () => Livewire::actingAs($staff)->test(Index::class)->assertOk());
    psnPromotion('MOTCAI', by: $staff);
    $one = $count();
    foreach (range(1, 12) as $i) {
        psnPromotion('NHIEU'.$i, by: $staff, benefits: [['item' => 'service.board', 'percent_bp' => 100], ['item' => 'service.moving', 'percent_bp' => 200]]);
    }

    expect($one)->toBeLessThanOrEqual(5)->and($count())->toBe($one);
});

it('says the list could not be read, and shows it once it can, with the loading lines meanwhile', function (): void {
    $slow = new class extends BoundedRead
    {
        public bool $slow = true;

        #[Override]
        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            return parent::run(function () use ($read): mixed {
                if ($this->slow) {
                    DB::select('select pg_sleep(0.2)');
                }

                return $read();
            }, $this->slow ? 50 : $milliseconds);
        }
    };
    psnPromotion('CHAOHE');
    app()->instance(BoundedRead::class, $slow);

    $list = Livewire::actingAs(psnStaff())->test(Index::class)
        ->assertSee(__('admin.promo_failed'))->assertSee(__('admin.promo_retry'))->assertDontSee('CHAOHE')->assertDontSee(__('admin.promo_empty'));
    // the loading lines, and the list they stand in for
    preg_match_all('/wire:loading[^>]*wire:target="([^"]*clearSearch[^"]*)"/', $list->html(), $targets);
    expect($targets[1])->toHaveCount(2)->each->toContain(',$refresh');
    $slow->slow = false;
    $list->call('$refresh')->assertDontSee(__('admin.promo_failed'))->assertSee('CHAOHE');
});

// ---- the form ----

it('saves a draft with the typed money, percent and Vietnam days as they are', function (): void {
    $staff = psnStaff();
    psnForm($staff, 'chaohe')->assertSet('code', 'CHAOHE')->set('maxUses', '2.000')->set('perAccount', '3')
        ->set('benefits.0.value', '12,5')->call('addBenefit')->set('benefits.1.kind', 'amount')->set('benefits.1.value', '100.000')
        ->call('saveDraft')->assertHasNoErrors()->assertJs(psnGoDraft('Chào hè'));
    $row = app(PromotionBoard::class)->one($staff, Promotion::query()->sole()->ulid);

    expect($row['name'])->toBe('Chào hè')->and($row['state'])->toBe('draft')->and($row['code'])->toBe('CHAOHE')
        ->and([$row['max_uses'], $row['per_account_limit'], $row['budget_vnd']])->toBe([2_000, 3, 1_000_000])
        ->and($row['starts_at']?->eq(CarbonImmutable::parse(psnDay('05-31').' 17:00:00 UTC')))->toBeTrue()
        ->and($row['ends_at']?->eq(CarbonImmutable::parse(psnDay('06-30').' 17:00:00 UTC')))->toBeTrue()
        ->and($row['benefits'])->toEqualCanonicalizing([['item' => null, 'percent_bp' => null, 'amount_vnd' => 100_000], ['item' => 'service.board', 'percent_bp' => 1_250, 'amount_vnd' => null]]);

    // and opens it again as it was typed
    $form = Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $row['ulid']])
        ->assertSet('startsOn', psnDay('06-01'))->assertSet('endsOn', psnDay('06-30'))->assertSet('maxUses', '2.000')->assertSet('budget', '1.000.000');
    expect(array_column($form->get('benefits'), 'value'))->toEqualCanonicalizing(['12,5', '100.000']);
});

it('keeps one promotion however often a save is pressed before the next page opens', function (): void {
    $form = Livewire::actingAs(psnStaff())->test(Edit::class)->set('name', 'Ý tưởng')->call('saveDraft')->assertJs(psnGoDraft('Ý tưởng'));
    $row = Promotion::query()->sole();
    $form->call('saveDraft')->assertJs(psnGoDraft('Ý tưởng'))->assertSet('ulid', $row->ulid);
    expect(Promotion::query()->sole()->updated_at?->eq($row->updated_at))->toBeTrue();

    // what is changed after the save is saved on the same promotion
    $form->set('name', 'Ý tưởng khác')->set('code', 'YTUONG')->call('saveDraft')->assertSet('refused', []);
    $form->call('saveDraft')->assertSet('refused', []);
    expect(Promotion::query()->sole()->name)->toBe('Ý tưởng khác');
});

it('submits once however often it is pressed', function (string $budget, string $status): void {
    $staff = psnStaff();
    $form = psnForm($staff)->set('budget', $budget)->call('submit');
    $row = Promotion::query()->sole();
    foreach (['submit', 'saveDraft'] as $again) {
        $form->call($again)->assertSet('refused', [])->assertJs(psnGoSent($staff, $row->ulid));
    }
    $now = Promotion::query()->sole();

    expect($now->status)->toBe($status)->and($now->submitted_at?->eq($row->submitted_at))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'billing.promotion.submitted')->count())->toBe(1);
})->with([['1.000.000', Promotion::APPROVED], ['', Promotion::PENDING]]);

it('ties the reason an offer is refused to each of its fields, and moves the focus with the rows', function (): void {
    $form = psnForm(psnStaff())->call('addBenefit')->assertDispatched('promo-focus', id: 'km-b1-i')
        ->assertSeeHtml('wire:key="km-b-0"')->set('benefits.0.value', 'x')->call('submit');
    expect(substr_count($form->html(), 'aria-describedby="km-b0-e"'))->toBe(2)->and(substr_count($form->html(), 'id="km-b0-e"'))->toBe(1);

    $form->call('removeBenefit', 1)->assertDispatched('promo-focus', id: 'km-b0-i')->assertSeeHtml('wire:key="km-b-0"')
        ->call('removeBenefit', 0)->assertDispatched('promo-focus', id: 'km-add-offer')->assertSeeHtml('id="km-add-offer"');
});

it('saves a draft of a name alone', function (): void {
    Livewire::actingAs(psnStaff())->test(Edit::class)->set('name', 'Ý tưởng')->call('saveDraft')->assertJs(psnGoDraft('Ý tưởng'));

    expect(Promotion::query()->sole()->status)->toBe(Promotion::DRAFT);
});

it('runs a promotion under the limits at once', function (): void {
    $staff = psnStaff();
    $form = psnForm($staff)->assertSee(__('admin.promo_save_run'))->assertDontSee(__('admin.promo_send'))->call('submit');
    $row = Promotion::query()->sole();

    $form->assertJs(psnGoSent($staff, $row->ulid));
    expect($row->status)->toBe(Promotion::APPROVED);
});

it('says while typing that a decision is needed, from the configured limits, then sends it for one', function (): void {
    config(['billing.promotions.approval_over_bp' => 2_000, 'billing.promotions.approval_over_budget_vnd' => 3_000_000]);
    $form = psnForm(psnStaff())->assertDontSee(__('admin.promo_send'));
    $form->set('benefits.0.value', '20,01')->assertSee('Mức giảm 20,01% lớn hơn 20%')->assertSee(__('admin.promo_send'))->assertDontSee(__('admin.promo_save_run'));
    $form->set('benefits.0.value', '20')->assertDontSee('lớn hơn 20%')->set('budget', '3.000.001')->assertSee('Ngân sách trên 3.000.000 ₫');
    $form->set('budget', '')->assertSee(__('admin.promo_why_no_budget'))->call('submit');

    expect(Promotion::query()->sole()->status)->toBe(Promotion::PENDING);
});

it('marks a wrong field, keeps everything typed and saves nothing', function (string $property, string $value, string $field, string $reason): void {
    psnForm(psnStaff())->set($property, $value)->call('submit')
        ->assertSet('done', null)->assertSet('name', $property === 'name' ? $value : 'Chào hè')->assertSet($property, $value)
        ->assertSet('refused', [$field => psnWords($reason)])->assertSee(psnWords($reason));

    expect(Promotion::query()->count())->toBe(0);
})->with([
    'no name' => ['name', ' ', 'name', PromotionRefused::NAME_REQUIRED],
    'no start' => ['startsOn', '', 'starts', PromotionRefused::START_REQUIRED],
    'a start that is no day' => ['startsOn', psnDay('02-30'), 'starts', PromotionRefused::START_REQUIRED],
    'an end before the start' => ['endsOn', psnDay('05-01'), 'ends', PromotionRefused::DATES_INVALID],
    'no code' => ['code', '', 'code', PromotionRefused::CODE_REQUIRED],
    'uses in words' => ['maxUses', 'mười', 'max', PromotionRefused::LIMIT_INVALID],
    'no use at all' => ['maxUses', '0', 'max', PromotionRefused::LIMIT_INVALID],
    'uses past what is stored' => ['maxUses', '2147483648', 'max', PromotionRefused::LIMIT_INVALID],
    'no uses for a customer' => ['perAccount', '', 'per', PromotionRefused::LIMIT_INVALID],
    'a budget in words' => ['budget', '5 triệu', 'budget', PromotionRefused::BUDGET_INVALID],
    'more than all' => ['benefits.0.value', '100,01', 'benefit.0', PromotionRefused::BENEFIT_INVALID],
    'three decimals' => ['benefits.0.value', '1,001', 'benefit.0', PromotionRefused::BENEFIT_INVALID],
    'no discount' => ['benefits.0.value', '', 'benefit.0', PromotionRefused::BENEFIT_INVALID],
]);

it('refuses a code another promotion has as soon as it is typed', function (): void {
    psnPromotion('CHAOHE');
    psnForm(psnStaff())->assertSee(psnWords(PromotionRefused::CODE_TAKEN))->call('saveDraft')->assertSet('done', null)
        ->assertSet('refused', ['code' => psnWords(PromotionRefused::CODE_TAKEN)])
        ->set('code', 'a!')->assertSee(psnWords(PromotionRefused::CODE_INVALID))
        ->set('code', 'KHAC1')->assertSet('refused', [])->call('saveDraft')->assertSet('refused', [])->assertSet('done', fn (?array $done): bool => $done !== null);

    expect(Promotion::query()->count())->toBe(2);
});

it('marks the second of two offers for one item', function (): void {
    psnForm(psnStaff())->call('addBenefit')->set('benefits.1.item', 'service.board')->set('benefits.1.value', '5')->call('submit')
        ->assertSet('refused', ['benefit.1' => psnWords(PromotionRefused::BENEFIT_TWICE)])
        ->call('removeBenefit', 0)->assertSet('refused', [])->assertSet('benefits.0.value', '5')->call('submit')->assertSet('refused', [])->assertSet('done', fn (?array $done): bool => $done !== null);
});

it('refuses to save over what someone else changed, and keeps what was typed', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('NHAP', submit: false);
    $form = Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $ulid])->set('name', 'Của tôi');
    app(SavePromotion::class)->handle(psnStaff(), $ulid, PromotionTerms::from('Của người khác', code: 'NHAP'), psnRow($ulid)->updated_at);

    $form->call('saveDraft')->assertSet('done', null)->assertSee(psnWords(PromotionRefused::CHANGED_SINCE))->assertSet('name', 'Của tôi');
    expect(psnRow($ulid)->name)->toBe('Của người khác');
});

it('sends an approved promotion from its form to its page', function (): void {
    $ulid = psnPromotion('CHAY');
    Livewire::actingAs(psnStaff())->test(Edit::class, ['promotion' => $ulid])->assertRedirect(route('platform.promotions.show', ['promotion' => $ulid]));
});

it('keeps the list of customers in the page until the save, then writes it with the terms', function (): void {
    $staff = psnStaff();
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $lan = psnCustomer('Tiệm hoa Lan', 'lan@tiemhoa.test');
    $form = psnForm($staff)->set('audience', Promotion::ACCOUNTS)
        ->call('submit')->assertSet('refused', ['customers' => psnWords(PromotionRefused::LIST_EMPTY)]);
    expect(Promotion::query()->count())->toBe(0);

    $form->set('customerSearch', 'minhphat.test')->assertSee('Công ty Minh Phát')->assertDontSee('Tiệm hoa Lan')
        ->call('addCustomer', $lan)->assertSet('picked', [])
        ->call('addCustomer', $minh)->assertSet('customerSearch', '')->assertSee('Danh sách khách · 1 khách');
    expect(DB::table('billing_promotion_accounts')->count())->toBe(0);
    $form->call('submit')->assertSet('refused', [])->assertSet('done', fn (?array $done): bool => $done !== null);
    $ulid = Promotion::query()->sole()->ulid;
    expect(DB::table('billing_promotion_accounts')->count())->toBe(1)->and(psnRow($ulid)->status)->toBe(Promotion::APPROVED);
});

it('takes a customer off a saved draft at the next save, unless put back before', function (): void {
    $staff = psnStaff();
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $ulid = psnPromotion('NHAP', submit: false, by: $staff, audience: Promotion::ACCOUNTS);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, [$minh]);

    $form = Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $ulid])->assertSee('Công ty Minh Phát')
        ->call('removeCustomer', $minh)->assertDontSee('Công ty Minh Phát')
        ->set('customerSearch', 'minh phat')->assertSee('Công ty Minh Phát')->call('addCustomer', $minh)->assertSet('dropped', [])->assertSee('Công ty Minh Phát')
        ->call('removeCustomer', $minh);
    expect(DB::table('billing_promotion_accounts')->count())->toBe(1);
    $form->call('saveDraft')->assertSet('refused', [])->assertSet('done', fn (?array $done): bool => $done !== null);
    expect(DB::table('billing_promotion_accounts')->count())->toBe(0);
});

it('leaves a saved draft and its list as they were when the submission is refused', function (): void {
    $staff = psnStaff();
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $lan = psnCustomer('Tiệm hoa Lan', 'lan@tiemhoa.test');
    $ulid = psnPromotion('NHAP', submit: false, by: $staff, audience: Promotion::ACCOUNTS);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, [$minh]);
    $before = psnRow($ulid)->getAttributes();

    // the terms can be saved, but an end already past cannot be submitted
    $form = Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $ulid])->set('name', 'Tên mới')
        ->set('startsOn', now()->subDays(20)->format('Y-m-d'))->set('endsOn', now()->subDays(10)->format('Y-m-d'))
        ->call('removeCustomer', $minh)->set('customerSearch', 'tiemhoa')->call('addCustomer', $lan)
        ->call('submit')->assertSet('done', null)->assertSet('refused', ['ends' => psnWords(PromotionRefused::END_PASSED)])
        ->assertSet('name', 'Tên mới')->assertSet('dropped', [$minh])->assertSee('Tiệm hoa Lan');
    expect(psnRow($ulid)->getAttributes())->toBe($before)
        ->and(app(PromotionDesk::class)->listed($staff, $ulid, [$minh, $lan]))->toBe([$minh]);

    // and the same page then saves all of it
    $form->call('saveDraft')->assertSet('refused', [])->assertSet('done', fn (?array $done): bool => $done !== null);
    expect(psnRow($ulid)->name)->toBe('Tên mới')->and(app(PromotionDesk::class)->listed($staff, $ulid, [$minh, $lan]))->toBe([$lan]);
});

it('names the customer who is gone when the list cannot be saved', function (): void {
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $lan = psnCustomer('Tiệm hoa Lan', 'lan@tiemhoa.test');
    $form = psnForm(psnStaff())->set('audience', Promotion::ACCOUNTS)
        ->set('customerSearch', 'minhphat')->call('addCustomer', $minh)->set('customerSearch', 'tiemhoa')->call('addCustomer', $lan);
    DB::connection('pgsql_admin')->table('tenants')->where('ulid', $lan)->update(['deleted_at' => now()]);

    $form->call('saveDraft')->assertSet('done', null)->assertSet('refused', ['gone' => PromotionText::say('customers_gone', ['names' => 'Tiệm hoa Lan'])]);
    expect(Promotion::query()->count())->toBe(0);
    $form->call('removeCustomer', $lan)->assertDispatched('promo-focus', id: 'km-customers-h')->call('saveDraft')->assertSet('refused', [])->assertSet('done', fn (?array $done): bool => $done !== null);
    expect(DB::table('billing_promotion_accounts')->count())->toBe(1);
});

it('takes at most 200 customers to put on the list at once', function (): void {
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $picked = array_fill_keys(array_slice(psnCustomers('Khách', AddPromotionAccounts::MAX, 'K'), 1), ['name' => 'Khách', 'email' => '']);
    $form = Livewire::actingAs(psnStaff())->test(Edit::class, ['picked' => $picked])->set('audience', Promotion::ACCOUNTS)
        ->set('customerSearch', 'minhphat')->call('addCustomer', $minh)->assertSet('refused', []);
    expect($form->get('picked'))->toHaveCount(AddPromotionAccounts::MAX);

    $form->set('customerSearch', 'Khách 1')->call('addCustomer', 'K'.str_pad('1', 25, '0', STR_PAD_LEFT))
        ->assertSet('refused', ['customers' => psnWords(PromotionRefused::CUSTOMERS_INVALID)]);
    expect($form->get('picked'))->toHaveCount(AddPromotionAccounts::MAX);
});

it('shows eight customers who can be added, past those chosen already, and says when there are more', function (): void {
    $ulids = psnCustomers('Công ty Hoa', 10, 'H');
    $more = __('admin.promo_customer_more');
    $form = Livewire::actingAs(psnStaff())->test(Edit::class)->set('audience', Promotion::ACCOUNTS)->set('customerSearch', 'cong ty hoa');
    expect(array_keys($form->viewData('found')))->toBe(array_reverse(array_slice($ulids, 2)));
    $form->assertSee($more);

    foreach (array_slice($ulids, 2) as $ulid) {
        $form->set('customerSearch', 'cong ty hoa')->call('addCustomer', $ulid)->assertDispatched('promo-focus', id: 'km-customer-search');
    }
    $form->set('customerSearch', 'cong ty hoa')->assertDontSee($more)->assertDontSee(__('admin.promo_customer_none'));
    expect(array_keys($form->viewData('found')))->toBe([$ulids[2], $ulids[1]]);
    $form->call('addCustomer', $ulids[2])->set('customerSearch', 'cong ty hoa')->call('addCustomer', $ulids[1])
        ->set('customerSearch', 'cong ty hoa')->assertSee(__('admin.promo_customer_none'));
});

it('finds the customers behind a long list already saved, and never says there is none when it stopped looking', function (): void {
    $staff = psnStaff();
    $ulids = psnCustomers('Công ty Hoa', 260, 'H');
    $ulid = psnPromotion('RIENG', submit: false, by: $staff, audience: Promotion::ACCOUNTS);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, array_slice($ulids, 200)); // the 60 newest
    app(SubmitPromotion::class)->handle($staff, $ulid, psnRow($ulid)->updated_at);

    $page = Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])->set('customerSearch', 'cong ty hoa');
    expect(array_keys($page->viewData('found')))->toBe(array_reverse(array_slice($ulids, 192, 8)));

    app(AddPromotionAccounts::class)->handle($staff, $ulid, array_slice($ulids, 5, 195));
    $page->set('customerSearch', 'cong ty hoa ')->assertSee(__('admin.promo_customer_more'))->assertDontSee(__('admin.promo_customer_none'));
    $page->set('customerSearch', 'cong ty hoa 5');
    expect(array_keys($page->viewData('found')))->toBe([$ulids[5]]);
});

it('reads the form and the page of a promotion with the same number of queries however much they show', function (): void {
    $staff = psnStaff('super_admin');
    $make = function (string $code, array $customers, array $benefits) use ($staff): string {
        $ulid = psnPromotion($code, submit: false, by: $staff, audience: Promotion::ACCOUNTS, benefits: $benefits);
        app(AddPromotionAccounts::class)->handle($staff, $ulid, $customers);

        return $ulid;
    };
    $customers = psnCustomers('Công ty Hoa', 15, 'H');
    $few = $make('ITTHOI', [$customers[1]], [['item' => 'service.board', 'percent_bp' => 100]]);
    $many = $make('NHIEU', array_values($customers), [['item' => null, 'percent_bp' => 100], ['item' => 'service.board', 'percent_bp' => 100], ['item' => 'service.moving', 'percent_bp' => 200]]);

    foreach ([Edit::class => 5, Show::class => 6] as $screen => $most) {
        $count = fn (string $ulid): int => psnQueries(fn () => Livewire::actingAs($staff)->test($screen, ['promotion' => $ulid])->assertOk());
        expect($count($few))->toBeLessThanOrEqual($most)->and($count($many))->toBe($count($few));
    }
});

it('counts what is typed and not saved for the leave dialog, which saves without leaving or drops it', function (): void {
    $count = fn (int $n): string => 'data-unsaved-count="'.$n.'"';
    $form = Livewire::actingAs(psnStaff())->test(Edit::class)->assertSeeHtml($count(0))->assertSeeHtml('data-bs-lazy="bsUnsaved"');
    $form->set('name', 'Chào hè')->assertSeeHtml($count(1))->assertSee(__('admin.unsaved.body_leave', ['label' => 'Chào hè']));
    $form->set('name', '')->assertSeeHtml($count(0))->set('budget', '5.000')->call('saveQuietly')
        ->assertSet('refused', ['name' => psnWords(PromotionRefused::NAME_REQUIRED)])->assertSeeHtml($count(1));

    $form->set('name', 'Chào hè')->call('saveQuietly')->assertSet('refused', [])->assertSeeHtml($count(0))->assertNoRedirect();
    expect($form->effects)->not->toHaveKey('xjs')
        ->and(Promotion::query()->sole()->name)->toBe('Chào hè');

    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $form->set('audience', Promotion::ACCOUNTS)->set('customerSearch', 'minhphat')->call('addCustomer', $minh)->set('name', 'Khác')->assertSeeHtml($count(2))
        ->call('resetChanges')->assertSeeHtml($count(0))->assertSet('name', 'Chào hè')->assertSet('audience', Promotion::EVERYONE)->assertSet('picked', [])->assertSet('budget', '5.000');
    expect(Promotion::query()->sole()->name)->toBe('Chào hè');
});

// ---- one promotion ----

it('offers beside the name what each state allows', function (string $state, array $offered): void {
    $staff = psnStaff();
    $list = in_array($state, ['draft', 'scheduled', 'running', 'used_up', 'budget_spent', 'over', 'stopped'], true) ? ['audience' => Promotion::ACCOUNTS] : ['budgetVnd' => null];
    $ulid = psnPromotion('TRANGTHAI', false, $staff, ...['maxUses' => 5, 'startsAt' => $state === 'scheduled' ? now()->addDay() : now()->subDay(), ...$list]);
    if (isset($list['audience'])) {
        app(AddPromotionAccounts::class)->handle($staff, $ulid, ['TENANT0000000000000000001']);
    }
    if ($state !== 'draft') {
        app(SubmitPromotion::class)->handle($staff, $ulid, psnRow($ulid)->updated_at);
    }
    match ($state) {
        'rejected' => app(DecidePromotion::class)->reject(psnStaff('super_admin'), $ulid, psnRow($ulid)->submitted_at, 'Quá cao'),
        'stopped' => app(StopPromotion::class)->handle($staff, $ulid),
        'used_up' => psnForce($ulid, used_count: 5),
        'budget_spent' => psnForce($ulid, used_count: 1, used_vnd: 1_000_000),
        'over' => psnForce($ulid, ends_at: now()->subHour()),
        default => null,
    };
    $page = Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])->assertSee(PromotionText::state($state));

    foreach ([
        'edit' => 'href="'.route('platform.promotions.edit', ['promotion' => $ulid]).'"', 'send' => 'wire:click="submit"', 'list' => __('admin.promo_edit_customers'),
        'stop' => '$set(\'stopOpen\', true)', 'uses' => 'id="km-uses-h"',
    ] as $what => $html) {
        in_array($what, $offered, true) ? $page->assertSeeHtml($html) : $page->assertDontSeeHtml($html);
    }
})->with([
    ['draft', ['edit', 'send']], ['pending', ['edit']], ['rejected', ['edit']], ['scheduled', ['list', 'stop', 'uses']], ['running', ['list', 'stop', 'uses']],
    ['used_up', ['list', 'stop', 'uses']], ['budget_spent', ['list', 'stop', 'uses']], ['over', ['uses']], ['stopped', ['uses']],
]);

it('offers a waiting promotion for editing, and says what that does, to all but the one who decides on it', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('CHODUYET', by: $staff, budgetVnd: null);
    $edit = 'href="'.route('platform.promotions.edit', ['promotion' => $ulid]).'"';
    foreach ([$staff, psnStaff()] as $reader) {
        Livewire::actingAs($reader)->test(Show::class, ['promotion' => $ulid])->assertSeeHtml($edit)->assertSee('Sửa thì về Nháp, phải gửi duyệt lại.')->assertDontSee(__('admin.promo_approve'));
    }
    Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])->assertSee(__('admin.promo_approve'))->assertDontSeeHtml($edit);
});

it('changes the customers of a promotion whose uses are gone, says it can run on, and stops it for good', function (): void {
    $staff = psnStaff();
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $ulid = psnPromotion('HETLUOT', false, $staff, audience: Promotion::ACCOUNTS, maxUses: 5);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, ['TENANT0000000000000000001']);
    app(SubmitPromotion::class)->handle($staff, $ulid, psnRow($ulid)->updated_at);
    psnForce($ulid, used_count: 5);

    $page = Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])
        ->assertSee('Chương trình chạy tiếp nếu một đơn chưa trả tiền bị hủy và trả lại lượt.')
        ->set('customerSearch', 'minhphat')->call('addCustomer', $minh)->assertSet('refused', []);
    expect(DB::table('billing_promotion_accounts')->count())->toBe(2);
    $page->call('stop')->assertSet('refused', [])->assertSee(__('admin.promo_state_stopped'))->assertDontSee(__('admin.promo_edit_customers'));
    expect(psnRow($ulid)->status)->toBe(Promotion::STOPPED);
});

it('sends a draft from its page, or runs it at once under the limits, and refuses one changed since', function (): void {
    $staff = psnStaff();
    $over = psnPromotion('CANDUYET', submit: false, by: $staff, budgetVnd: null);
    Livewire::actingAs($staff)->test(Show::class, ['promotion' => $over])->assertSee(__('admin.promo_send'))->assertDontSee(__('admin.promo_save_run'))
        ->call('submit')->assertSet('toast', PromotionText::say('toast_sent', ['name' => 'Chương trình CANDUYET']))->assertSee(__('admin.promo_state_pending'))->assertDontSee(__('admin.promo_approve'));
    $under = psnPromotion('CHAYNGAY', submit: false, by: $staff);
    $stale = Livewire::actingAs($staff)->test(Show::class, ['promotion' => $under]);
    app(SavePromotion::class)->handle($staff, $under, PromotionTerms::from('Đã đổi', startsAt: now()->subDay(), budgetVnd: 1_000, code: 'CHAYNGAY', benefits: [['item' => null, 'percent_bp' => 100]]), psnRow($under)->updated_at);
    $stale->call('submit')->assertSet('refused', ['page' => psnWords(PromotionRefused::CHANGED_SINCE)]);
    expect(psnRow($under)->status)->toBe(Promotion::DRAFT);

    Livewire::actingAs($staff)->test(Show::class, ['promotion' => $under])->assertSee(__('admin.promo_save_run'))->call('submit')->assertSee(__('admin.promo_state_running'));
    expect(psnRow($under)->status)->toBe(Promotion::APPROVED)->and(psnRow($over)->status)->toBe(Promotion::PENDING);
});

it('lists the uses that stand, each with its customer, order, money and what became of the order', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('LUOTDUNG', by: $staff, maxUses: 100, perAccountLimit: 10);
    Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])->assertSee(__('admin.promo_uses_empty'))->assertSee(__('admin.promo_uses_empty_text'))->assertDontSeeHtml('<th scope="col">'.__('admin.promo_use_order').'</th>');
    $ended = psnPromotion('DADUNG', by: $staff);
    app(StopPromotion::class)->handle($staff, $ended);
    Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ended])->assertSee(__('admin.promo_uses_empty'))->assertDontSee(__('admin.promo_uses_empty_text'));
    $open = psnOrder($staff, 'LUOTDUNG');
    psnOrder($staff, 'LUOTDUNG', paid: true);
    $part = psnOrder($staff, 'LUOTDUNG', paid: true);
    app(TakeBackPromotion::class)->handle($staff, $part, [1 => ['refunded' => 1, 'parts' => 4]], 0, 'Khách dừng giữa chừng');
    $gone = psnOrder($staff, 'LUOTDUNG');
    app(CancelCheckout::class)->handle($staff, $gone);
    $code = fn (string $order): string => (string) DB::table('billing_checkouts')->where('ulid', $order)->value('code');

    $page = Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])
        ->assertSee('Lượt đã dùng · 3')->assertSee($code($open))->assertSee($code($part))->assertDontSee($code($gone))
        ->assertSee('10.000 ₫')->assertSee('2.500 ₫')->assertSee(DB::table('tenants')->where('id', 1)->value('name'))
        ->assertSee('Chờ thanh toán')->assertSee('Đã thanh toán')->assertSee('Hoàn một phần')->assertDontSee('Đã hủy')->assertDontSeeHtml('wire:click="nextUses"')
        ->assertSeeHtml('<th scope="col">'.__('admin.promo_use_order').'</th>');
    expect($page->html())->not->toContain('@anvinh.test');
});

it('names what became of an order', function (string $state, int $back, string $words, string $tone): void {
    $use = ['ulid' => 'U', 'customer' => 'C', 'customer_name' => 'A', 'order' => 'O', 'order_code' => 'DH', 'state' => $state, 'discount_vnd' => 100, 'taken_back_vnd' => $back, 'created_at' => null];

    expect(PromotionText::order($use))->toBe(['words' => $words, 'tone' => $tone]);
})->with([
    ['held', 0, 'Chờ thanh toán', 'info'], ['used', 0, 'Đã thanh toán', 'success'], ['used', 99, 'Hoàn một phần', 'warning'], ['used', 100, 'Đã thu hồi hết phần giảm', 'secondary'], ['released', 0, 'Đã hủy', 'secondary'],
]);

it('goes through the uses by pages, each with the same number of queries however many there are', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('LUOTDUNG', by: $staff, maxUses: 100, perAccountLimit: 100);
    $orders = [];
    $count = fn (): int => psnQueries(fn () => Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])->assertOk());
    foreach (range(1, PromotionBoard::PAGE + 1) as $i) {
        $orders[$i] = (string) DB::table('billing_checkouts')->where('ulid', psnOrder($staff, 'LUOTDUNG'))->value('code');
        if ($i === 2) {
            $two = $count();
        }
        if ($i === PromotionBoard::PAGE) {
            expect($count())->toBe($two);
            Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])->assertDontSee('nextUses', false);
        }
    }
    expect($count())->toBe($two)->toBeLessThanOrEqual(5);
    $first = $orders[1];
    $last = $orders[PromotionBoard::PAGE + 1];

    Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])->assertSee($last)->assertDontSee($first)
        ->call('nextUses')->assertSee($first)->assertDontSee($last)->assertSee('Lượt đã dùng · 21')->call('nextUses')->assertSee($first)
        ->call('previousUses')->assertSee($last)->assertDontSee($first);
});

it('lets another super admin decide, and shows the creator why they cannot', function (): void {
    $creator = psnStaff('super_admin');
    $ulid = psnPromotion('CHODUYET', by: $creator, budgetVnd: null);

    Livewire::actingAs($creator)->test(Show::class, ['promotion' => $ulid])
        ->assertSee(psnWords(PromotionRefused::OWN_PROMOTION))->assertSee(__('admin.promo_why_no_budget'))->assertSee(__('admin.promo_you_are'))
        ->assertDontSee(__('admin.promo_approve'))->call('approve');
    Livewire::actingAs(psnStaff('billing'))->test(Show::class, ['promotion' => $ulid])->assertDontSee(__('admin.promo_approve'))->assertDontSee(__('admin.promo_you_are'));
    expect(psnRow($ulid)->status)->toBe(Promotion::PENDING);

    Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])
        ->assertSee(__('admin.promo_approve'))->assertDontSee(__('admin.promo_basis'))->call('approve')
        ->assertSee(__('admin.promo_state_running'))->assertDontSee(__('admin.promo_approve'));
    expect(psnRow($ulid)->status)->toBe(Promotion::APPROVED);
});

it('asks for the legal basis above the ceiling', function (): void {
    $ulid = psnPromotion('GIAMCAO', benefits: [['item' => null, 'percent_bp' => 6_000]]);
    $page = Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])
        ->assertSee('Mức giảm 60% vượt mức trần 50%')->call('approve')
        ->assertSet('refused', ['basis' => psnWords(PromotionRefused::LEGAL_BASIS_REQUIRED)]);
    $page->set('basis', str_repeat('x', Show::BASIS_MAX + 1))->call('approve')->assertSet('refused', ['basis' => psnWords(PromotionRefused::TEXT_TOO_LONG)]);
    expect(psnRow($ulid)->status)->toBe(Promotion::PENDING);
    $page->set('basis', 'Công văn 12, phòng pháp chế xác nhận')->call('approve')->assertSet('refused', []);

    expect(psnRow($ulid)->status)->toBe(Promotion::APPROVED)->and(psnRow($ulid)->legal_basis)->toBe('Công văn 12, phòng pháp chế xác nhận');
});

it('shows who decides when a promotion without an end starts', function (): void {
    $ulid = psnPromotion('CHODUYET', budgetVnd: null);
    $start = PromotionText::day(CarbonImmutable::now()->subDay());

    Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])->assertSee('từ '.$start.' đến khi dừng');
});

it('warns before and says after an approval that the promotion is over already', function (): void {
    $ulid = psnPromotion('CHODUYET', budgetVnd: null, endsAt: now()->addDay());
    $admin = psnStaff('super_admin');
    Livewire::actingAs($admin)->test(Show::class, ['promotion' => $ulid])->assertSeeHtml('aria-describedby="km-reason-h"')->assertSee(__('admin.promo_decide_note'))->assertDontSee(__('admin.promo_decide_note_over'));
    psnForce($ulid, ends_at: now()->subHour());

    Livewire::actingAs($admin)->test(Show::class, ['promotion' => $ulid])->assertSee(__('admin.promo_decide_note_over'))->assertDontSee(__('admin.promo_decide_note'))
        ->call('approve')->assertSet('toastTone', 'warn')->assertSet('toast', PromotionText::say('toast_told', ['text' => PromotionText::say('toast_approved_over', ['name' => 'Chương trình CHODUYET'])]))->assertSee(__('admin.promo_state_over'));
});

it('does not set the discount against limits that changed after it was sent', function (): void {
    $ulid = psnPromotion('GIAMCAO', benefits: [['item' => null, 'percent_bp' => 6_000]]);
    config(['billing.promotions.ceiling_bp' => 7_000, 'billing.promotions.approval_over_bp' => 7_000]);

    Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])
        ->assertDontSee('mức trần 70%')->assertSee(__('admin.promo_over_ceiling_then', ['off' => '60%']))->assertSee(__('admin.promo_why_then'))
        ->call('approve')->assertSet('refused', ['basis' => psnWords(PromotionRefused::LEGAL_BASIS_REQUIRED)]);
});

it('rejects only with a reason, which the page then shows', function (): void {
    $ulid = psnPromotion('CHODUYET', budgetVnd: null);
    Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])
        ->call('reject')->assertSet('refused', ['reason' => psnWords(PromotionRefused::REASON_REQUIRED)])
        ->set('reason', 'Ngân sách chưa rõ')->call('reject')->assertSee('Lý do: «Ngân sách chưa rõ»')->assertSee(__('admin.plans_edit'));

    expect(psnRow($ulid)->status)->toBe(Promotion::REJECTED);
});

it('refuses a decision on a submission the page did not show', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('CHODUYET', by: $staff, budgetVnd: null);
    $page = Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid]);
    app(SavePromotion::class)->handle($staff, $ulid, PromotionTerms::from('Đã đổi', startsAt: now()->subDay(), code: 'CHODUYET', benefits: [['item' => null, 'percent_bp' => 100]]), psnRow($ulid)->updated_at);
    app(SubmitPromotion::class)->handle($staff, $ulid, psnRow($ulid)->updated_at);

    $page->call('approve')->assertSee(psnWords(PromotionRefused::SUBMITTED_AGAIN));
    expect(psnRow($ulid)->status)->toBe(Promotion::PENDING);
});

it('stops an approved promotion for good, with its dialog only while it can be stopped', function (): void {
    $ulid = psnPromotion('CHAY');
    $page = Livewire::actingAs(psnStaff())->test(Show::class, ['promotion' => $ulid])
        ->assertSee(__('admin.promo_stop_title', ['name' => 'Chương trình CHAY']))->set('stopOpen', true)->call('stop')
        ->assertSet('stopOpen', false)->assertSet('toastTone', 'info')->assertSee(__('admin.promo_state_stopped'))->assertDontSee(__('admin.promo_stop_title', ['name' => 'Chương trình CHAY']));
    expect(psnRow($ulid)->status)->toBe(Promotion::STOPPED);
    $page->call('stop')->assertSee(psnWords(PromotionRefused::NOT_APPROVED));
});

it('leaves a promotion that ended while its page was open as it is', function (): void {
    $ulid = psnPromotion('CHAY');
    $page = Livewire::actingAs(psnStaff())->test(Show::class, ['promotion' => $ulid])->set('stopOpen', true);
    psnForce($ulid, ends_at: now()->subHour());

    $page->call('stop')->assertSet('refused', [])->assertSee('Chương trình đã hết hạn nên không cần dừng nữa.')->assertSet('toastTone', 'info')->assertSet('stopOpen', false);
    expect(psnRow($ulid)->status)->toBe(Promotion::APPROVED);
});

it('says a text is too long where the page shows it', function (): void {
    $ulid = psnPromotion('CHODUYET', by: psnStaff(), budgetVnd: null);
    $page = Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])->set('basis', str_repeat('x', Show::BASIS_MAX + 1));
    $long = psnWords(PromotionRefused::TEXT_TOO_LONG);

    $page->call('approve')->assertSet('refused', ['page' => $long])->assertSee($long);
    $page->set('reason', str_repeat('x', Show::REASON_MAX + 1))->call('reject')->assertSet('refused', ['reason' => $long]);
    expect(psnRow($ulid)->status)->toBe(Promotion::PENDING);
});

it('adds and removes customers of a running promotion, but keeps one who used it', function (): void {
    $staff = psnStaff();
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $ulid = psnPromotion('RIENG', submit: false, by: $staff, audience: Promotion::ACCOUNTS);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, ['TENANT0000000000000000001']);
    app(SubmitPromotion::class)->handle($staff, $ulid, psnRow($ulid)->updated_at);
    app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.board' => 1], null, 'https://a.test/admin/thanh-toan', promotionCode: 'RIENG');

    $page = Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])
        ->assertSee('1 / 1')->assertSee(__('admin.promo_used_kept'))
        ->call('removeCustomer', 'TENANT0000000000000000001')->assertSet('refused', ['customers' => psnWords(PromotionRefused::CUSTOMER_HAS_USED)])
        ->set('customerSearch', 'Minh')->call('addCustomer', $minh)->assertSee('Danh sách khách · 2 khách');
    $page->assertDispatched('promo-focus', id: 'km-customer-search')->assertSeeHtml('<h2 id="km-customers-h" tabindex="-1"')
        ->call('removeCustomer', $minh)->assertSee('Danh sách khách · 1 khách')->assertDispatched('promo-focus', id: 'km-customers-h');
    expect(DB::table('billing_promotion_accounts')->count())->toBe(1);
});

it('adds nobody to a running list that is its only limit', function (): void {
    $staff = psnStaff();
    $minh = psnCustomer('Công ty Minh Phát', 'giamdoc@minhphat.test');
    $ulid = psnPromotion('RIENG', submit: false, by: $staff, audience: Promotion::ACCOUNTS, budgetVnd: null);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, ['TENANT0000000000000000001']);
    app(SubmitPromotion::class)->handle($staff, $ulid, psnRow($ulid)->updated_at);
    app(DecidePromotion::class)->approve(psnStaff('super_admin'), $ulid, psnRow($ulid)->submitted_at);

    Livewire::actingAs($staff)->test(Show::class, ['promotion' => $ulid])
        ->assertSee(psnWords(PromotionRefused::LIST_IS_THE_LIMIT))->assertDontSee(__('admin.promo_customer_search'))
        ->call('addCustomer', $minh)->assertSet('refused', ['customers' => psnWords(PromotionRefused::LIST_IS_THE_LIMIT)]);
    expect(DB::table('billing_promotion_accounts')->count())->toBe(1);
});

it('has its words in each language of the console', function (string $locale): void {
    $creator = psnStaff('super_admin');
    $pending = psnPromotion('CHODUYET', by: $creator, budgetVnd: null, benefits: [['item' => null, 'percent_bp' => 6_000], ['item' => 'service.board', 'amount_vnd' => 5_000]]);
    $stopped = psnPromotion('DUNG', by: $creator);
    app(StopPromotion::class)->handle($creator, $stopped);
    $running = psnPromotion('CHAY', by: $creator);
    psnOrder($creator, 'CHAY');
    $draft = psnPromotion('NHAP', submit: false, by: $creator);
    app()->setLocale($locale);

    $pages = [
        [$creator, Index::class, []], [$creator, Edit::class, []], [$creator, Edit::class, ['promotion' => $pending]], [$creator, Show::class, ['promotion' => $pending]],
        [psnStaff('super_admin'), Show::class, ['promotion' => $pending]], [$creator, Show::class, ['promotion' => $stopped]], [$creator, Show::class, ['promotion' => $running]],
        [$creator, Show::class, ['promotion' => $draft]],
        [psnStaff('support'), Index::class, []],
    ];
    foreach ($pages as [$user, $component, $params]) {
        $words = strip_tags(Livewire::actingAs($user)->test($component, $params)->html());
        expect(trim($words))->not->toBe('')
            ->and($words)->not->toMatch('/\b(admin|billing)\.[a-z_]+/')
            ->and($words)->not->toMatch('/:(names?|off|limit|budget|percent|why|date|by|at|n|max|code)\b/');
    }
})->with(['vi', 'en', 'ja', 'zh']);

it('fills the same blanks in each language of the console', function (string $locale): void {
    $blanks = static function (string $language): array {
        /** @var array<string, string> $all */
        $all = json_decode((string) file_get_contents(lang_path("{$language}.json")), true, flags: JSON_THROW_ON_ERROR);
        $found = [];
        foreach ($all as $key => $words) {
            if (str_starts_with($key, 'admin.promo_')) {
                preg_match_all('/:[a-z_]+/', $words, $names);
                $names = array_unique($names[0]);
                sort($names);
                $found[$key] = $names;
            }
        }
        ksort($found);

        return $found;
    };

    expect($blanks($locale))->toBe($blanks('vi'))->not->toBeEmpty();
})->with(['en', 'ja', 'zh']);
