<?php

use App\Modules\Admin\Livewire\Platform\Promotions\Edit;
use App\Modules\Admin\Livewire\Platform\Promotions\Index;
use App\Modules\Admin\Livewire\Platform\Promotions\Show;
use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\StopPromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        DB::table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => $name]);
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

/** The form with every field a promotion of a tenth needs. */
function psnForm(User $staff, string $code = 'CHAOHE'): Testable
{
    return Livewire::actingAs($staff)->test(Edit::class)
        ->set('name', 'Chào hè')->set('code', $code)->set('startsOn', '2027-06-01')->set('endsOn', '2027-06-30')
        ->set('budget', '1.000.000')->set('benefits.0.item', 'service.board')->set('benefits.0.value', '10');
}

function psnUrl(string $path = ''): string
{
    return 'http://'.config('tenancy.platform_host').'/promotions'.$path;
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
    $ulid = psnPromotion('CHO', budgetVnd: null);
    $user = psnStaff('support');
    $calls = [
        [Index::class, [], [['setTab', 'running'], ['nextPage'], ['previousPage'], ['clearSearch']]],
        [Edit::class, ['promotion' => $ulid], [['addBenefit'], ['removeBenefit', 0], ['addCustomer', 'x'], ['removeCustomer', 'x'], ['saveDraft'], ['submit'], ['nextCustomers'], ['previousCustomers']]],
        [Show::class, ['promotion' => $ulid], [['approve'], ['reject'], ['stop'], ['addCustomer', 'x'], ['removeCustomer', 'x'], ['nextCustomers'], ['previousCustomers']]],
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
    $ulid = psnPromotion('CHO', budgetVnd: null);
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
    foreach ([['benefits', []], ['benefits.7.value', '1'], ['benefits.0.kind', 'x'], ['audience', 'all'], ['name', ['x']]] as [$property, $value]) {
        Livewire::actingAs($staff)->test(Edit::class)->set($property, $value)->assertForbidden();
    }
    foreach (['ulid', 'readAt', 'picked', 'dropped'] as $locked) {
        expect(fn () => Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $ulid])->set($locked, 'x'))->toThrow(CannotUpdateLockedPropertyException::class);
    }
    foreach (['ulid', 'submittedAt'] as $locked) {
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
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($running): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_promotions')->where('ulid', $running)->update(['used_count' => 37, 'used_vnd' => 11_026_000]);
    });
    $list = Livewire::actingAs(psnStaff())->test(Index::class);

    $list->assertSee('CHAOHE')->assertSee('37 / 200 lượt')->assertSee('11.026.000 / 30.000.000 ₫')->assertSee('width: 18%', false)
        ->assertSee('Giảm 10% kỳ đầu · dịch vụ Thiết kế logo')->assertSee('0 ₫ · không đặt trần')->assertSee('đến khi dừng')
        ->assertSeeHtml('href="'.route('platform.promotions.show', ['promotion' => $running]).'"')
        ->assertSeeHtml('href="'.route('platform.promotions.edit', ['promotion' => $draft]).'"');
    $list->call('setTab', 'running')->assertSee('CHAOHE')->assertDontSee('NHAPTHU')->assertDontSee('CHODUYET');
    $list->call('setTab', 'pending')->assertSee('CHODUYET')->assertDontSee('CHAOHE');
    $list->call('setTab', 'ended')->assertSee(__('admin.promo_nomatch'));
    $list->call('setTab', 'all')->set('search', 'chuong trinh nhap')->assertSee('NHAPTHU')->assertDontSee('CHAOHE');
    $list->set('search', 'khongco')->assertSee(__('admin.promo_nomatch'))->call('clearSearch')->assertSee('CHAOHE');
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
    $count = function () use ($staff): int {
        $n = 0;
        $on = true;
        DB::listen(function (QueryExecuted $q) use (&$n, &$on): void {
            $n += $on && str_contains($q->sql, 'billing_') ? 1 : 0;
        });
        Livewire::actingAs($staff)->test(Index::class)->assertOk();
        $on = false;

        return $n;
    };
    psnPromotion('MOT', by: $staff);
    $one = $count();
    foreach (range(1, 12) as $i) {
        psnPromotion('NHIEU'.$i, by: $staff, benefits: [['item' => 'service.board', 'percent_bp' => 100], ['item' => 'service.moving', 'percent_bp' => 200]]);
    }

    expect($one)->toBeLessThanOrEqual(5)->and($count())->toBe($one);
});

// ---- the form ----

it('saves a draft with the typed money, percent and Vietnam days as they are', function (): void {
    $staff = psnStaff();
    psnForm($staff, 'chaohe')->assertSet('code', 'CHAOHE')->set('maxUses', '2.000')->set('perAccount', '3')
        ->set('benefits.0.value', '12,5')->call('addBenefit')->set('benefits.1.kind', 'amount')->set('benefits.1.value', '100.000')
        ->call('saveDraft')->assertHasNoErrors()->assertRedirect(route('platform.promotions.index'));
    $row = app(PromotionBoard::class)->one($staff, Promotion::query()->sole()->ulid);

    expect($row['name'])->toBe('Chào hè')->and($row['state'])->toBe('draft')->and($row['code'])->toBe('CHAOHE')
        ->and([$row['max_uses'], $row['per_account_limit'], $row['budget_vnd']])->toBe([2_000, 3, 1_000_000])
        ->and($row['starts_at']?->eq(CarbonImmutable::parse('2027-05-31 17:00:00 UTC')))->toBeTrue()
        ->and($row['ends_at']?->eq(CarbonImmutable::parse('2027-06-30 17:00:00 UTC')))->toBeTrue()
        ->and($row['benefits'])->toEqualCanonicalizing([['item' => null, 'percent_bp' => null, 'amount_vnd' => 100_000], ['item' => 'service.board', 'percent_bp' => 1_250, 'amount_vnd' => null]]);

    // and opens it again as it was typed
    $form = Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $row['ulid']])
        ->assertSet('startsOn', '2027-06-01')->assertSet('endsOn', '2027-06-30')->assertSet('maxUses', '2.000')->assertSet('budget', '1.000.000');
    expect(array_column($form->get('benefits'), 'value'))->toEqualCanonicalizing(['12,5', '100.000']);
});

it('saves a draft of a name alone', function (): void {
    Livewire::actingAs(psnStaff())->test(Edit::class)->set('name', 'Ý tưởng')->call('saveDraft')->assertRedirect(route('platform.promotions.index'));

    expect(Promotion::query()->sole()->status)->toBe(Promotion::DRAFT);
});

it('runs a promotion under the limits at once', function (): void {
    $form = psnForm(psnStaff())->assertSee(__('admin.promo_save_run'))->assertDontSee(__('admin.promo_send'))->call('submit');
    $row = Promotion::query()->sole();

    $form->assertRedirect(route('platform.promotions.show', ['promotion' => $row->ulid]));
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
        ->assertNoRedirect()->assertSet('name', $property === 'name' ? $value : 'Chào hè')->assertSet($property, $value)
        ->assertSet('refused', [$field => psnWords($reason)])->assertSee(psnWords($reason));

    expect(Promotion::query()->count())->toBe(0);
})->with([
    'no name' => ['name', ' ', 'name', PromotionRefused::NAME_REQUIRED],
    'no start' => ['startsOn', '', 'starts', PromotionRefused::START_REQUIRED],
    'a start that is no day' => ['startsOn', '2027-02-30', 'starts', PromotionRefused::START_REQUIRED],
    'an end before the start' => ['endsOn', '2027-05-01', 'ends', PromotionRefused::DATES_INVALID],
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
    psnForm(psnStaff())->assertSee(psnWords(PromotionRefused::CODE_TAKEN))->call('saveDraft')->assertNoRedirect()
        ->assertSet('refused', ['code' => psnWords(PromotionRefused::CODE_TAKEN)])
        ->set('code', 'a!')->assertSee(psnWords(PromotionRefused::CODE_INVALID))
        ->set('code', 'KHAC1')->assertSet('refused', [])->call('saveDraft')->assertRedirect();

    expect(Promotion::query()->count())->toBe(2);
});

it('marks the second of two offers for one item', function (): void {
    psnForm(psnStaff())->call('addBenefit')->set('benefits.1.item', 'service.board')->set('benefits.1.value', '5')->call('submit')
        ->assertSet('refused', ['benefit.1' => psnWords(PromotionRefused::BENEFIT_TWICE)])
        ->call('removeBenefit', 0)->assertSet('refused', [])->assertSet('benefits.0.value', '5')->call('submit')->assertRedirect();
});

it('refuses to save over what someone else changed, and keeps what was typed', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('NHAP', submit: false);
    $form = Livewire::actingAs($staff)->test(Edit::class, ['promotion' => $ulid])->set('name', 'Của tôi');
    app(SavePromotion::class)->handle(psnStaff(), $ulid, PromotionTerms::from('Của người khác', code: 'NHAP'), psnRow($ulid)->updated_at);

    $form->call('saveDraft')->assertNoRedirect()->assertSee(psnWords(PromotionRefused::CHANGED_SINCE))->assertSet('name', 'Của tôi');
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
    $form->call('submit')->assertRedirect();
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
    $form->call('saveDraft')->assertRedirect();
    expect(DB::table('billing_promotion_accounts')->count())->toBe(0);
});

// ---- one promotion ----

it('lets another super admin decide, and shows the creator why they cannot', function (): void {
    $creator = psnStaff('super_admin');
    $ulid = psnPromotion('CHO', by: $creator, budgetVnd: null);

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
    $ulid = psnPromotion('CAO', benefits: [['item' => null, 'percent_bp' => 6_000]]);
    $page = Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])
        ->assertSee('Mức giảm 60% vượt mức trần 50%')->call('approve')
        ->assertSet('refused', ['basis' => psnWords(PromotionRefused::LEGAL_BASIS_REQUIRED)]);
    $page->set('basis', str_repeat('x', Show::BASIS_MAX + 1))->call('approve')->assertSet('refused', ['basis' => psnWords(PromotionRefused::TEXT_TOO_LONG)]);
    expect(psnRow($ulid)->status)->toBe(Promotion::PENDING);
    $page->set('basis', 'Công văn 12, phòng pháp chế xác nhận')->call('approve')->assertSet('refused', []);

    expect(psnRow($ulid)->status)->toBe(Promotion::APPROVED)->and(psnRow($ulid)->legal_basis)->toBe('Công văn 12, phòng pháp chế xác nhận');
});

it('rejects only with a reason, which the page then shows', function (): void {
    $ulid = psnPromotion('CHO', budgetVnd: null);
    Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])
        ->call('reject')->assertSet('refused', ['reason' => psnWords(PromotionRefused::REASON_REQUIRED)])
        ->set('reason', 'Ngân sách chưa rõ')->call('reject')->assertSee('Lý do: «Ngân sách chưa rõ»')->assertSee(__('admin.plans_edit'));

    expect(psnRow($ulid)->status)->toBe(Promotion::REJECTED);
});

it('refuses a decision on a submission the page did not show', function (): void {
    $staff = psnStaff();
    $ulid = psnPromotion('CHO', by: $staff, budgetVnd: null);
    $page = Livewire::actingAs(psnStaff('super_admin'))->test(Show::class, ['promotion' => $ulid]);
    app(SavePromotion::class)->handle($staff, $ulid, PromotionTerms::from('Đã đổi', startsAt: now()->subDay(), code: 'CHO', benefits: [['item' => null, 'percent_bp' => 100]]), psnRow($ulid)->updated_at);
    app(SubmitPromotion::class)->handle($staff, $ulid, psnRow($ulid)->updated_at);

    $page->call('approve')->assertSee(psnWords(PromotionRefused::SUBMITTED_AGAIN));
    expect(psnRow($ulid)->status)->toBe(Promotion::PENDING);
});

it('stops an approved promotion for good, with its dialog only while it can be stopped', function (): void {
    $ulid = psnPromotion('CHAY');
    $page = Livewire::actingAs(psnStaff())->test(Show::class, ['promotion' => $ulid])
        ->assertSee(__('admin.promo_stop_title', ['name' => 'Chương trình CHAY']))->set('stopOpen', true)->call('stop')
        ->assertSet('stopOpen', false)->assertSee(__('admin.promo_state_stopped'))->assertDontSee(__('admin.promo_stop_title', ['name' => 'Chương trình CHAY']));
    expect(psnRow($ulid)->status)->toBe(Promotion::STOPPED);
    $page->call('stop')->assertSee(psnWords(PromotionRefused::NOT_APPROVED));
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
    $page->call('removeCustomer', $minh)->assertSee('Danh sách khách · 1 khách');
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
    $pending = psnPromotion('CHO', by: $creator, budgetVnd: null, benefits: [['item' => null, 'percent_bp' => 6_000], ['item' => 'service.board', 'amount_vnd' => 5_000]]);
    $stopped = psnPromotion('DUNG', by: $creator);
    app(StopPromotion::class)->handle($creator, $stopped);
    $running = psnPromotion('CHAY', by: $creator);
    app()->setLocale($locale);

    $pages = [
        [$creator, Index::class, []], [$creator, Edit::class, []], [$creator, Edit::class, ['promotion' => $pending]], [$creator, Show::class, ['promotion' => $pending]],
        [psnStaff('super_admin'), Show::class, ['promotion' => $pending]], [$creator, Show::class, ['promotion' => $stopped]], [$creator, Show::class, ['promotion' => $running]],
        [psnStaff('support'), Index::class, []],
    ];
    foreach ($pages as [$user, $component, $params]) {
        $words = strip_tags(Livewire::actingAs($user)->test($component, $params)->html());
        expect(trim($words))->not->toBe('')
            ->and($words)->not->toMatch('/\b(admin|billing)\.[a-z_]+/')
            ->and($words)->not->toMatch('/:(name|off|limit|budget|percent|why|date|by|at|n|max|code)\b/');
    }
})->with(['vi', 'en', 'ja', 'zh']);
