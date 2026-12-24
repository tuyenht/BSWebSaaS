<?php

use App\Modules\Admin\Livewire\Platform\Audit\Index as AuditIndex;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\Plans\PlanCatalog;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\RemovePromotionAccount;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\StopPromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Staff prepare, change and stop the platform's promotions, and keep the list of customers of one: each
 * Action, who may call it, and what it writes. The decision itself is in PromotionApprovalTest.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    praReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
});

afterEach(function (): void {
    praReset();
});

function praReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, tenant_history, audit_logs restart identity cascade');
    deleteAllPlans();
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function praStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** Complete terms that need no approval, with $with in place of some of them. */
function praTerms(mixed ...$with): PromotionTerms
{
    return PromotionTerms::from(...[
        'name' => 'Chào hè', 'startsAt' => now()->subDay(), 'budgetVnd' => 1_000_000, 'code' => 'CHAOHE',
        'benefits' => [['item' => null, 'percent_bp' => 1_000]], ...$with,
    ]);
}

function praSave(User $by, ?string $ulid = null, mixed ...$with): string
{
    return app(SavePromotion::class)->handle($by, $ulid, praTerms(...$with), $ulid === null ? null : praRow($ulid)->updated_at);
}

/** Submits promotion $ulid as it is now. */
function praSubmit(User $by, string $ulid): string
{
    return app(SubmitPromotion::class)->handle($by, $ulid, Promotion::query()->where('ulid', $ulid)->first()->updated_at ?? now());
}

function praRow(string $ulid): Promotion
{
    return Promotion::query()->where('ulid', $ulid)->firstOrFail();
}

/** The reason $run is refused with; null when it goes through. */
function praRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (PromotionRefused $e) {
        // every reason has its sentence
        expect($e->text())->not->toStartWith('billing.promotion.');

        return $e->reason;
    }

    return null;
}

/** @return list<string> the promotion lines of the audit trail, oldest first */
function praAudits(): array
{
    return DB::table('audit_logs')->where('action', 'like', 'billing.promotion.%')->orderBy('id')->pluck('action')->all();
}

/** A customer named $name; its ulid. */
function praCustomer(string $name, array $with = []): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('tenants')->insert(['ulid' => $ulid, 'name' => $name, 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(), ...$with]);

    return $ulid;
}

/** A use of promotion $ulid by customer $customer, as an order that took its code leaves it; the order's id. */
function praUse(string $ulid, string $customer): int
{
    $tenant = (int) DB::table('tenants')->where('ulid', $customer)->value('id');
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'pra.'.Str::lower(Str::random(8)), 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'account']);
    $price = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 110_000]);
    $promotion = praRow($ulid);

    return DB::transaction(function () use ($tenant, $item, $price, $promotion): int {
        $order = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => $tenant, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $order, 'item_id' => $item, 'price_id' => $price, 'label' => 'Dịch vụ', 'quantity' => 1,
            'unit_price_vnd' => 110_000, 'discount_vnd' => 10_000, 'promotion_discount_vnd' => 10_000, 'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
        DB::table('billing_promotion_redemptions')->insert([
            'ulid' => (string) Str::ulid(), 'promotion_id' => $promotion->id, 'tenant_id' => $tenant, 'checkout_id' => $order, 'discount_vnd' => 10_000, 'offer' => '{}',
            'code_id' => DB::table('billing_promotion_codes')->where('promotion_id', $promotion->id)->value('id'),
        ]);

        return $order;
    });
}

it('refuses every Action to a customer, to support staff and in a support session, writing nothing', function (): void {
    $staff = praStaff();
    $ulid = praSave($staff, audience: Promotion::ACCOUNTS);
    $customer = 'TENANT0000000000000000001';
    $before = praAudits();
    $actions = [
        fn (User $by) => praSave($by, null, code: 'KHAC2027'),
        fn (User $by) => praSave($by, $ulid, name: 'Tên khác'),
        fn (User $by) => praSubmit($by, $ulid),
        fn (User $by) => app(DecidePromotion::class)->approve($by, $ulid, now()),
        fn (User $by) => app(DecidePromotion::class)->reject($by, $ulid, now(), 'Không hợp lệ'),
        fn (User $by) => app(StopPromotion::class)->handle($by, $ulid),
        fn (User $by) => app(AddPromotionAccounts::class)->handle($by, $ulid, [$customer]),
        fn (User $by) => app(RemovePromotionAccount::class)->handle($by, $ulid, $customer),
    ];
    $refusedTo = function (User $by) use ($actions): void {
        foreach ($actions as $action) {
            expect(fn () => $action($by))->toThrow(AuthorizationException::class);
        }
    };

    $refusedTo(User::factory()->create());
    $refusedTo(praStaff('support'));

    // staff acting as a customer: even a super admin's account changes nothing from there
    $super = praStaff('super_admin');
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($super);
    app(SupportSession::class)->start(User::factory()->create(), $super, 1, 'Hỗ trợ kiểm tra khuyến mại', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    $refusedTo($super);

    expect(praAudits())->toBe($before)
        ->and(Promotion::query()->count())->toBe(1)
        ->and(praRow($ulid)->status)->toBe(Promotion::DRAFT)
        ->and(DB::table('billing_promotion_accounts')->count())->toBe(0);
});

it('creates a draft with its code in upper case and its benefits, and replaces them on the next save', function (): void {
    $staff = praStaff();
    $ends = now()->addMonth();
    $ulid = praSave($staff, null, name: "  Chào hè\t2027 ", code: ' chaohe ', endsAt: $ends, maxUses: 100, benefits: [
        ['item' => null, 'percent_bp' => 1_000], ['item' => 'plan.biz', 'amount_vnd' => 50_000],
    ]);
    $row = praRow($ulid);

    expect([$row->name, $row->status, $row->audience, $row->max_uses, $row->per_account_limit, $row->budget_vnd, $row->created_by, $row->used_count, $row->used_vnd])
        ->toBe(['Chào hè 2027', 'draft', 'everyone', 100, 1, 1_000_000, $staff->id, 0, 0])
        ->and($row->ends_at?->format('Uu'))->toBe($ends->format('Uu'))                                 // to the microsecond
        ->and(DB::table('billing_promotion_codes')->where('promotion_id', $row->id)->pluck('code')->all())->toBe(['CHAOHE'])
        ->and(DB::table('billing_promotion_benefits')->where('promotion_id', $row->id)->orderBy('id')->get(['kind', 'percent_bp', 'amount_vnd'])->map(fn ($b) => (array) $b)->all())
        ->toBe([['kind' => 'percent', 'percent_bp' => 1000, 'amount_vnd' => null], ['kind' => 'amount', 'percent_bp' => null, 'amount_vnd' => 50_000]]);

    expect(praSave($staff, $ulid, name: 'Tên mới', code: 'TENMOI'))->toBe($ulid);
    $row = praRow($ulid);
    expect([$row->name, $row->ends_at, $row->max_uses])->toBe(['Tên mới', null, null])
        ->and(DB::table('billing_promotion_codes')->pluck('code')->all())->toBe(['TENMOI'])
        ->and(DB::table('billing_promotion_benefits')->count())->toBe(1)
        ->and(praAudits())->toBe(['billing.promotion.created', 'billing.promotion.updated']);
});

it('saves a draft that is not complete yet, and asks for what is missing when it is submitted', function (): void {
    $staff = praStaff();
    $submit = fn (string $ulid): ?string => praRefusal(fn () => praSubmit($staff, $ulid));
    $draft = fn (string $code, mixed ...$with): string => praSave($staff, null, ...['code' => $code, ...$with]);

    expect($submit(app(SavePromotion::class)->handle($staff, null, PromotionTerms::from('Mới có tên'))))->toBe('start_required')
        ->and($submit(app(SavePromotion::class)->handle($staff, null, PromotionTerms::from('Chưa có mã', startsAt: now()))))->toBe('code_required')
        ->and($submit($draft('THIEUUD', benefits: [])))->toBe('benefit_required')
        ->and($submit($draft('HETHAN', startsAt: now()->subWeek(), endsAt: now()->subSecond())))->toBe('end_passed')
        ->and($submit($draft('DANHSACH', audience: Promotion::ACCOUNTS)))->toBe('list_empty')
        ->and($submit((string) Str::ulid()))->toBe('not_found');

    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_sold' => false]);
    $off = $draft('NGUNGBAN', benefits: [['item' => 'plan.biz', 'percent_bp' => 1_000]]);
    expect($submit($off))->toBe('plan_not_sold');
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_sold' => true]);
    expect($submit($off))->toBeNull()
        ->and($submit($off))->toBe('not_a_draft')
        ->and(Promotion::query()->where('status', '<>', 'draft')->count())->toBe(1);
});

it('refuses terms that cannot be, before anything is written', function (): void {
    $staff = praStaff();
    $refused = fn (mixed ...$with): ?string => praRefusal(fn () => praSave($staff, null, ...$with));
    $feature = (string) DB::table('billing_items')->where('kind', 'feature')->value('code');
    $pack = (string) DB::table('billing_items')->where('kind', 'ai_pack')->value('code');
    $off = fn (mixed ...$benefits): ?string => $refused(benefits: $benefits);

    expect($refused(name: " \u{200B} "))->toBe('name_required')
        ->and($refused(name: str_repeat('ê', 121)))->toBe('text_too_long')
        ->and($refused(name: str_repeat('ê', 120), code: 'DAITEN'))->toBeNull()
        ->and($refused(audience: 'staff'))->toBe('audience_invalid')
        ->and($refused(startsAt: now()->startOfDay(), endsAt: now()->startOfDay()))->toBe('dates_invalid')
        ->and($refused(maxUses: 0))->toBe('limit_invalid')
        ->and($refused(maxUses: 2_147_483_648))->toBe('limit_invalid')
        ->and($refused(perAccountLimit: 0))->toBe('limit_invalid')
        ->and($refused(budgetVnd: 0))->toBe('budget_invalid')
        ->and($refused(code: 'ABC'))->toBe('code_invalid')
        ->and($refused(code: str_repeat('A', 21)))->toBe('code_invalid')
        ->and($refused(code: 'CHÀO'))->toBe('code_invalid')
        ->and($refused(code: 'CHAO HE'))->toBe('code_invalid')
        ->and($off(['item' => null]))->toBe('benefit_invalid')
        ->and($off(['item' => null, 'percent_bp' => 100, 'amount_vnd' => 1]))->toBe('benefit_invalid')
        ->and($off(['item' => null, 'percent_bp' => 10_001]))->toBe('benefit_invalid')
        ->and($off(['item' => null, 'amount_vnd' => 0]))->toBe('benefit_invalid')
        ->and($off(['item' => 'plan.biz', 'percent_bp' => 1], ['item' => 'plan.biz', 'percent_bp' => 2]))->toBe('benefit_twice')
        ->and($off(...array_map(fn (int $i): array => ['item' => "service.{$i}", 'percent_bp' => 1], range(1, 51))))->toBe('too_many_benefits')
        ->and($off(['item' => 'plan.khong-co', 'percent_bp' => 1]))->toBe('item_not_found')
        ->and($off(['item' => $feature, 'percent_bp' => 1]))->toBe('item_not_allowed')
        ->and($off(['item' => $pack, 'percent_bp' => 1]))->toBe('item_not_allowed')
        ->and(Promotion::query()->count())->toBe(1)
        ->and(praAudits())->toBe(['billing.promotion.created']);
});

it('keeps a code for the promotion that had it first, one stopped long ago included', function (): void {
    $staff = praStaff();
    $old = praSave($staff, null, code: 'HE2027');
    praSubmit($staff, $old);
    app(StopPromotion::class)->handle($staff, $old);
    $new = praSave($staff, null, code: 'THU2027');

    expect(praRefusal(fn () => praSave($staff, null, code: 'he2027')))->toBe('code_taken')
        ->and(praRefusal(fn () => praSave($staff, $new, code: 'He2027')))->toBe('code_taken')
        ->and(praRefusal(fn () => praSave($staff, $new, code: null)))->toBe('code_required')           // once it has one, it keeps one
        ->and(DB::table('billing_promotion_codes')->orderBy('id')->pluck('code')->all())->toBe(['HE2027', 'THU2027']);
});

it('puts one that waits or was rejected back to a draft when its terms are saved, and never touches one approved or stopped', function (): void {
    [$staff, $super] = [praStaff(), praStaff('super_admin')];
    $ulid = praSave($staff, budgetVnd: null);
    praSubmit($staff, $ulid);
    $cleared = fn (): array => array_filter(praRow($ulid)->only(['submitted_by', 'submitted_at', 'decided_by', 'decided_at', 'decision_note', 'needs_approval']));

    praSave($staff, $ulid, budgetVnd: null, name: 'Sửa khi chờ');
    expect(praRow($ulid)->status)->toBe('draft')->and($cleared())->toBe([]);

    praSubmit($staff, $ulid);
    app(DecidePromotion::class)->reject($super, $ulid, praRow($ulid)->submitted_at, 'Mức giảm quá lớn');
    praSave($staff, $ulid, name: 'Sửa khi bị từ chối');
    expect(praRow($ulid)->status)->toBe('draft')->and($cleared())->toBe([]);

    praSubmit($staff, $ulid);
    expect(praRow($ulid)->status)->toBe('approved')
        ->and(praRefusal(fn () => praSave($staff, $ulid, name: 'Sửa khi đang chạy')))->toBe('terms_fixed');
    app(StopPromotion::class)->handle($staff, $ulid);
    $stopped = praRow($ulid);
    expect([$stopped->status, $stopped->stopped_by, $stopped->name])->toBe(['stopped', $staff->id, 'Sửa khi bị từ chối'])
        ->and($stopped->stopped_at)->not->toBeNull()
        ->and(praRefusal(fn () => praSave($staff, $ulid, name: 'Sửa khi đã dừng')))->toBe('terms_fixed')
        ->and(praRefusal(fn () => praSubmit($staff, $ulid)))->toBe('not_a_draft')
        ->and(praRefusal(fn () => app(StopPromotion::class)->handle($staff, $ulid)))->toBe('not_approved')
        ->and(praAudits())->toBe([
            'billing.promotion.created', 'billing.promotion.submitted', 'billing.promotion.updated', 'billing.promotion.submitted',
            'billing.promotion.rejected', 'billing.promotion.updated', 'billing.promotion.submitted', 'billing.promotion.stopped',
        ]);
});

it('lists customers while a draft or approved: all of a call or none, each once', function (): void {
    $staff = praStaff();
    [$a, $b, $gone] = ['TENANT0000000000000000001', praCustomer('Khách B'), praCustomer('Khách đã xóa', ['deleted_at' => now()])];
    $ulid = praSave($staff, audience: Promotion::ACCOUNTS);
    $add = app(AddPromotionAccounts::class);
    $remove = app(RemovePromotionAccount::class);

    expect(praRefusal(fn () => $add->handle($staff, $ulid, [$a, $gone])))->toBe('customer_not_found')
        ->and(praRefusal(fn () => $add->handle($staff, $ulid, [$a, (string) Str::ulid()])))->toBe('customer_not_found')
        ->and(DB::table('billing_promotion_accounts')->count())->toBe(0)
        ->and(praRefusal(fn () => $add->handle($staff, $ulid, [])))->toBe('customers_invalid')
        ->and(praRefusal(fn () => $add->handle($staff, $ulid, array_map(fn (int $i): string => "K{$i}", range(1, 201)))))->toBe('customers_invalid')
        ->and($add->handle($staff, $ulid, [$a, $a]))->toBe(1)
        ->and($add->handle($staff, $ulid, [$a]))->toBe(0)                                              // nothing new, no line
        ->and(DB::table('billing_promotion_accounts')->pluck('added_by')->all())->toBe([$staff->id]);

    praSubmit($staff, $ulid);
    expect($add->handle($staff, $ulid, [$a, $b]))->toBe(1)
        ->and($remove->handle($staff, $ulid, $a))->toBeTrue()
        ->and($remove->handle($staff, $ulid, $a))->toBeFalse()
        ->and($remove->handle($staff, $ulid, (string) Str::ulid()))->toBeFalse()
        ->and(praAudits())->toBe([
            'billing.promotion.created', 'billing.promotion.accounts_added', 'billing.promotion.submitted', 'billing.promotion.accounts_added', 'billing.promotion.account_removed',
        ]);

    app(StopPromotion::class)->handle($staff, $ulid);
    $waiting = praSave($staff, null, code: 'CHODUYET', audience: Promotion::ACCOUNTS, budgetVnd: null);
    $add->handle($staff, $waiting, [$a]);
    praSubmit($staff, $waiting);
    foreach ([$ulid, $waiting] as $fixed) {
        expect(praRefusal(fn () => $add->handle($staff, $fixed, [$b])))->toBe('list_fixed')
            ->and(praRefusal(fn () => $remove->handle($staff, $fixed, $a)))->toBe('list_fixed');
    }
    expect(praRefusal(fn () => $add->handle($staff, praSave($staff, null, code: 'MOINGUOI'), [$a])))->toBe('for_everyone');
});

it('adds nobody to an approved promotion whose list is its only limit, and says what to do', function (?int $maxUses, ?int $budget, bool $adds): void {
    [$staff, $super] = [praStaff(), praStaff('super_admin')];
    [$a, $b] = ['TENANT0000000000000000001', praCustomer('Khách B')];
    $ulid = praSave($staff, audience: Promotion::ACCOUNTS, maxUses: $maxUses, budgetVnd: $budget);
    $add = app(AddPromotionAccounts::class);
    expect($add->handle($staff, $ulid, [$a]))->toBe(1);                                                 // a draft takes customers either way
    if (praSubmit($staff, $ulid) === 'pending') {
        app(DecidePromotion::class)->approve($super, $ulid, praRow($ulid)->submitted_at);
    }
    $lines = count(praAudits());

    expect(praRow($ulid)->status)->toBe('approved')
        ->and(praRefusal(fn () => $add->handle($staff, $ulid, [$b])))->toBe($adds ? null : 'list_is_the_limit')
        ->and(DB::table('billing_promotion_accounts')->count())->toBe($adds ? 2 : 1)
        ->and(count(praAudits()) - $lines)->toBe($adds ? 1 : 0)
        ->and(app(RemovePromotionAccount::class)->handle($staff, $ulid, $a))->toBeTrue();               // taking one off stays possible
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        app()->setLocale($locale);
        expect((new PromotionRefused(PromotionRefused::LIST_IS_THE_LIMIT))->text())->not->toContain('billing.promotion');
    }
})->with([
    'neither uses nor a budget' => [null, null, false],
    'a number of uses' => [10, null, true],
    'a budget' => [null, 1_000_000, true],
]);

it('keeps on the list a customer whose use stands, until that use is released', function (): void {
    $staff = praStaff();
    [$user, $other] = ['TENANT0000000000000000001', praCustomer('Khách khác')];
    $ulid = praSave($staff, audience: Promotion::ACCOUNTS);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, [$user, $other]);
    praSubmit($staff, $ulid);
    $order = praUse($ulid, $user);
    $remove = app(RemovePromotionAccount::class);

    expect(praRefusal(fn () => $remove->handle($staff, $ulid, $user)))->toBe('customer_has_used')
        ->and($remove->handle($staff, $ulid, $other))->toBeTrue();

    DB::table('billing_checkouts')->where('id', $order)->update(['status' => 'cancelled']);
    DB::table('billing_promotion_reversals')->insert([
        'redemption_id' => DB::table('billing_promotion_redemptions')->where('checkout_id', $order)->value('id'),
        'kind' => 'released', 'discount_vnd' => 10_000, 'reason' => 'Đơn đã hủy',
    ]);
    expect($remove->handle($staff, $ulid, $user))->toBeTrue()
        ->and(DB::table('billing_promotion_accounts')->count())->toBe(0);
});

it('writes who, which promotion and what on its line of the trail, on no website', function (): void {
    $staff = praStaff();
    $ulid = praSave($staff);
    $line = DB::table('audit_logs')->where('action', 'billing.promotion.created')->first(['site_id', 'actor_id', 'meta']);
    $meta = json_decode((string) $line->meta, true);

    expect($line->site_id)->toBeNull()
        ->and($line->actor_id)->toBe($staff->id)
        ->and($meta)->toMatchArray(['promotion' => $ulid, 'name' => 'Chào hè', 'code' => 'CHAOHE', 'budget_vnd' => 1_000_000])
        ->and($meta['benefits'])->toEqual([['item' => null, 'percent_bp' => 1_000, 'amount_vnd' => null]]);
});

it('writes what a save changed, from what to what, and nothing it left alone', function (): void {
    [$staff, $second] = [praStaff(), praStaff()];
    $both = [['item' => null, 'percent_bp' => 1_000], ['item' => 'plan.biz', 'amount_vnd' => 50_000]];
    $start = now()->subDay();
    $ulid = praSave($staff, null, startsAt: $start, benefits: $both);
    praSave($second, $ulid, startsAt: $start, budgetVnd: 2_000_000, code: 'CHAODONG', benefits: array_reverse($both));
    praSave($second, $ulid, startsAt: $start, budgetVnd: 2_000_000, code: 'CHAODONG', benefits: [['item' => null, 'percent_bp' => 2_000]]);
    $lines = DB::table('audit_logs')->where('action', 'billing.promotion.updated')->orderBy('id')->pluck('meta')->map(fn (mixed $m): array => json_decode((string) $m, true))->all();

    expect($lines[0])->toEqual([
        'promotion' => $ulid, 'name' => 'Chào hè', 'was_status' => 'draft',
        'from' => ['code' => 'CHAOHE', 'budget_vnd' => 1_000_000], 'to' => ['code' => 'CHAODONG', 'budget_vnd' => 2_000_000],
    ])
        ->and($lines[1]['from'])->toEqual(['benefits' => [['item' => null, 'percent_bp' => 1_000, 'amount_vnd' => null], ['item' => 'plan.biz', 'percent_bp' => null, 'amount_vnd' => 50_000]]])
        ->and($lines[1]['to'])->toEqual(['benefits' => [['item' => null, 'percent_bp' => 2_000, 'amount_vnd' => null]]])
        ->and(praRow($ulid)->only(['created_by', 'terms_by']))->toBe(['created_by' => $staff->id, 'terms_by' => $second->id]);
});

it('refuses to save or submit a promotion someone saved after it was opened, and changes nothing', function (): void {
    [$staff, $second] = [praStaff(), praStaff()];
    $ulid = praSave($staff);
    $read = praRow($ulid)->updated_at;
    praSave($second, $ulid, budgetVnd: 40_000_000, benefits: [['item' => null, 'percent_bp' => 5_000]]);
    $save = app(SavePromotion::class);

    expect(praRefusal(fn () => app(SubmitPromotion::class)->handle($staff, $ulid, $read)))->toBe('changed_since')
        ->and(praRefusal(fn () => $save->handle($staff, $ulid, praTerms(), $read)))->toBe('changed_since')
        ->and(praRefusal(fn () => $save->handle($staff, $ulid, praTerms())))->toBe('changed_since')     // does not say what it read
        ->and(praRow($ulid)->only(['status', 'budget_vnd', 'terms_by']))->toBe(['status' => 'draft', 'budget_vnd' => 40_000_000, 'terms_by' => $second->id])
        ->and(praAudits())->toBe(['billing.promotion.created', 'billing.promotion.updated'])
        ->and(praSubmit($staff, $ulid))->toBe('approved');
});

it('refuses to submit a promotion whose list of customers changed after it was read, and takes it once read again', function (string $change): void {
    [$staff, $second] = [praStaff(), praStaff()];
    [$a, $b] = ['TENANT0000000000000000001', praCustomer('Khách B')];
    $ulid = praSave($staff, audience: Promotion::ACCOUNTS);
    $add = app(AddPromotionAccounts::class);
    $add->handle($staff, $ulid, [$a]);
    $read = praRow($ulid)->updated_at;
    if ($change === 'added') {
        $add->handle($second, $ulid, [$b]);
    } else {
        app(RemovePromotionAccount::class)->handle($second, $ulid, $a);
    }
    $submit = app(SubmitPromotion::class);

    expect(praRefusal(fn () => $submit->handle($staff, $ulid, $read)))->toBe('changed_since')
        ->and(praRow($ulid)->status)->toBe('draft');

    if ($change === 'removed') {
        $add->handle($staff, $ulid, [$b]);
    }
    $read = praRow($ulid)->updated_at;
    $add->handle($second, $ulid, [$b]);                                                                 // on the list already: nothing changed
    expect($submit->handle($staff, $ulid, $read))->toBe('approved');
})->with(['added', 'removed']);

it('counts a change of the list of an approved promotion as a change of it, and of nothing else on its row', function (): void {
    $staff = praStaff();
    [$a, $b] = ['TENANT0000000000000000001', praCustomer('Khách B')];
    $ulid = praSave($staff, audience: Promotion::ACCOUNTS);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, [$a]);
    praSubmit($staff, $ulid);
    $row = fn (): array => Arr::except((array) DB::table('billing_promotions')->where('ulid', $ulid)->first(), 'updated_at');
    [$before, $at] = [$row(), praRow($ulid)->updated_at];

    app(AddPromotionAccounts::class)->handle($staff, $ulid, [$b]);
    $added = praRow($ulid)->updated_at;
    app(RemovePromotionAccount::class)->handle($staff, $ulid, $a);

    expect($added->greaterThan($at))->toBeTrue()
        ->and(praRow($ulid)->updated_at->greaterThan($added))->toBeTrue()
        ->and($row())->toBe($before);
});

it('keeps the list a decision is read with: it cannot change while it waits, and a submission after a change is a new one', function (): void {
    [$staff, $super] = [praStaff(), praStaff('super_admin')];
    [$a, $b] = ['TENANT0000000000000000001', praCustomer('Khách B')];
    $ulid = praSave($staff, audience: Promotion::ACCOUNTS, budgetVnd: null);
    $add = app(AddPromotionAccounts::class);
    $add->handle($staff, $ulid, [$a]);
    praSubmit($staff, $ulid);
    $read = praRow($ulid)->submitted_at;
    $decide = app(DecidePromotion::class);
    expect(praRefusal(fn () => $add->handle($staff, $ulid, [$b])))->toBe('list_fixed');

    praSave($staff, $ulid, audience: Promotion::ACCOUNTS, budgetVnd: null);                             // back to a draft
    $add->handle($staff, $ulid, [$b]);
    praSubmit($staff, $ulid);
    expect(praRefusal(fn () => $decide->approve($super, $ulid, $read)))->toBe('submitted_again')
        ->and(praRefusal(fn () => $decide->approve($super, $ulid, praRow($ulid)->submitted_at)))->toBeNull()
        ->and(praRow($ulid)->status)->toBe('approved');
});

it('says in words on the audit screen what state a promotion was in before a save', function (string $locale, string $was, string $label, string $words): void {
    [$staff, $super] = [praStaff(), praStaff('super_admin')];
    $ulid = praSave($staff, budgetVnd: null);
    if ($was !== 'draft') {
        praSubmit($staff, $ulid);
    }
    if ($was === 'rejected') {
        app(DecidePromotion::class)->reject($super, $ulid, praRow($ulid)->submitted_at, 'Chưa phù hợp');
    }
    praSave($staff, $ulid, budgetVnd: null, code: 'MAMOI');
    app()->setLocale($locale);
    $line = AuditLog::query()->where('action', 'billing.promotion.updated')->sole();
    $page = Livewire::actingAs($super)->test(AuditIndex::class)->call('openDetail', $line->ulid)->assertSeeHtmlInOrder([$label, $words]);
    $text = preg_replace('/\s+/u', ' ', strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/su', '', $page->html())));

    expect($line->meta['was_status'])->toBe($was)
        ->and((new AuditEntryView([], 'BS'))->details($line))->toBe([['label' => $label, 'value' => $words]])
        ->and($text)->toContain($words)
        ->not->toContain('was_status')->not->toContain('admin.audit.')->not->toContain('billing.promotion')->not->toMatch('/\b(pending|rejected|budget_vnd)\b/');
})->with([
    ['vi', 'draft', 'Trước', 'Bản nháp'], ['vi', 'pending', 'Trước', 'Chờ duyệt'], ['vi', 'rejected', 'Trước', 'Bị từ chối'],
    ['en', 'pending', 'Before', 'Waiting for approval'], ['ja', 'pending', '変更前', '承認待ち'], ['zh', 'pending', '之前', '待审批'],
]);

it('keeps a plan copy that a promotion names when its copy is undone, and says so', function (): void {
    $staff = praStaff();
    $plan = app(PlatformPlans::class)->create($staff, 'Gói bản sao', false);
    $code = (string) DB::table('billing_items')->where('plan_id', $plan->id)->value('code');
    $ulid = praSave($staff, null, benefits: [['item' => $code, 'percent_bp' => 500]]);
    $undo = fn () => app(PlatformPlans::class)->discardCopy($staff, $plan->fresh(), ['name' => $plan->name, 'features' => PlanCatalog::grantsOf($plan)]);

    expect($undo)->toThrow(PlanChangeRejectedException::class, 'plan_in_use')
        ->and(Plan::query()->whereKey($plan->id)->exists())->toBeTrue();

    praSave($staff, $ulid);                                                                             // no longer names it
    $undo();
    expect(Plan::query()->whereKey($plan->id)->exists())->toBeFalse();
});
