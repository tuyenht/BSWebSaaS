<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\StopPromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Actions\TakeBackPromotion;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What staff read of the platform's promotions: the state of each worked out from its dates and counters, the
 * tabs, the search, pages by keyset, the uses held by orders not paid yet, and the uses of one promotion.
 */

beforeEach(function (): void {
    pbdReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'service.board', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
    DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000]);
});

afterEach(function (): void {
    pbdReset();
});

function pbdReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, billing_checkouts, subscriptions, billing_items, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function pbdStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A promotion with code $code, submitted unless told not to: a tenth off the service sold here. */
function pbdPromotion(string $code, bool $submit = true, mixed ...$with): string
{
    $staff = pbdStaff();
    $ulid = app(SavePromotion::class)->handle($staff, null, PromotionTerms::from(...[
        'name' => 'Chương trình '.$code, 'startsAt' => now()->subDay(), 'budgetVnd' => 1_000_000, 'perAccountLimit' => 9, 'code' => $code,
        'benefits' => [['item' => 'service.board', 'percent_bp' => 1_000]], ...$with,
    ]), null);
    if ($submit) {
        app(SubmitPromotion::class)->handle($staff, $ulid, Promotion::query()->where('ulid', $ulid)->firstOrFail()->updated_at);
    }

    return $ulid;
}

/** Writes columns of a promotion or an order as time passing would leave them. */
function pbdSet(string $table, string $ulid, array $values): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($table, $ulid, $values): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table($table)->where('ulid', $ulid)->update($values);
    });
}

function pbdOrder(string $code, bool $paid = false): string
{
    $staff = pbdStaff();
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.board' => 1], null, 'https://a.test/admin/thanh-toan', promotionCode: $code);
    if ($paid) {
        expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FT'.Str::upper(Str::random(10)), now())->result)->toBe(ConfirmedPayment::APPLIED);
    }

    return $opened->ulid;
}

/** @return array<string, string> code => state, of the first page of tab $tab, newest first */
function pbdStates(string $tab, ?string $search = null): array
{
    return array_column(app(PromotionBoard::class)->page(pbdStaff(), $tab, $search, limit: 50)['rows'], 'state', 'code');
}

/** @return list<string> the queries that read a billing table while $run runs */
function pbdQueries(Closure $run): array
{
    $seen = [];
    $on = true;
    DB::listen(function (QueryExecuted $q) use (&$seen, &$on): void {
        if ($on && str_contains($q->sql, 'billing_')) {
            $seen[] = $q->sql;
        }
    });
    $run();
    $on = false;

    return $seen;
}

it('works out each promotion\'s state from its status, dates and counters, and puts it under its tab', function (): void {
    pbdPromotion('NHAP', submit: false);
    pbdPromotion('CHODUYET', budgetVnd: null);
    $rejected = pbdPromotion('TUCHOI', budgetVnd: null);
    app(DecidePromotion::class)->reject(pbdStaff('super_admin'), $rejected, Promotion::query()->where('ulid', $rejected)->firstOrFail()->submitted_at, 'Chưa phù hợp');
    pbdPromotion('DANGCHAY', endsAt: now()->addDay(), maxUses: 2);
    pbdOrder('DANGCHAY');
    pbdPromotion('HENGIO', startsAt: now()->addDay());
    pbdPromotion('HETLUOT', maxUses: 1);
    pbdOrder('HETLUOT');
    pbdPromotion('HETTIEN', budgetVnd: 10_000);
    pbdOrder('HETTIEN');
    pbdSet('billing_promotions', pbdPromotion('HETHAN', endsAt: now()->addDay()), ['ends_at' => now()->subMinute()]);
    $stopped = pbdPromotion('DADUNG');
    app(StopPromotion::class)->handle(pbdStaff(), $stopped);

    $running = ['HENGIO' => 'scheduled', 'DANGCHAY' => 'running'];
    $pending = ['CHODUYET' => 'pending'];
    $ended = ['DADUNG' => 'stopped', 'HETHAN' => 'over', 'HETTIEN' => 'budget_spent', 'HETLUOT' => 'used_up', 'TUCHOI' => 'rejected'];
    expect(pbdStates('running'))->toBe($running)
        ->and(pbdStates('pending'))->toBe($pending)
        ->and(pbdStates('ended'))->toBe($ended)
        ->and(pbdStates('all'))->toBe(['DADUNG' => 'stopped', 'HETHAN' => 'over', 'HETTIEN' => 'budget_spent', 'HETLUOT' => 'used_up', 'HENGIO' => 'scheduled',
            'DANGCHAY' => 'running', 'TUCHOI' => 'rejected', 'CHODUYET' => 'pending', 'NHAP' => 'draft'])
        ->and(pbdStates('khong-co'))->toHaveCount(9);
});

it('gives a draft that holds two codes once, with the first of them', function (): void {
    $draft = pbdPromotion('MATRUOC', submit: false);
    $older = Promotion::query()->where('ulid', $draft)->firstOrFail();
    pbdPromotion('KHAC', submit: false);
    // no Action writes a second one, the table takes it: only a submission asks for exactly one
    DB::table('billing_promotion_codes')->insert(['promotion_id' => $older->id, 'code' => 'MASAU']);
    $board = app(PromotionBoard::class);
    $staff = pbdStaff();
    $first = $board->page($staff, limit: 1);
    $second = $board->page($staff, after: $first['next'], limit: 1);

    expect(array_column($board->page($staff)['rows'], 'code'))->toBe(['KHAC', 'MATRUOC'])
        ->and(array_column([...$first['rows'], ...$second['rows']], 'code'))->toBe(['KHAC', 'MATRUOC'])
        ->and($second['next'])->toBeNull()
        ->and($board->one($staff, $draft)['code'] ?? null)->toBe('MATRUOC');
});

it('shows what a promotion offers, what it used, and what of it orders not paid yet hold', function (): void {
    $ulid = pbdPromotion('GIUCHO', maxUses: 9);
    pbdPromotion('CHUADUNG');
    pbdOrder('GIUCHO');                                                                          // open
    pbdSet('billing_checkouts', pbdOrder('GIUCHO'), ['status' => 'expired']);                    // a late transfer may still pay it
    $paid = pbdOrder('GIUCHO', paid: true);
    app(TakeBackPromotion::class)->handle(pbdStaff(), $paid, [1 => ['refunded' => 1, 'parts' => 4]], 0, 'Khách dừng giữa chừng');
    app(CancelCheckout::class)->handle(pbdStaff(), pbdOrder('GIUCHO'));
    $rows = array_column(app(PromotionBoard::class)->page(pbdStaff())['rows'], null, 'code');

    expect($rows['GIUCHO'])->toMatchArray([
        'ulid' => $ulid, 'name' => 'Chương trình GIUCHO', 'state' => 'running', 'audience' => 'everyone', 'max_uses' => 9, 'per_account_limit' => 9, 'budget_vnd' => 1_000_000,
        'used_count' => 3, 'used_vnd' => 27_500, 'held_count' => 2, 'held_vnd' => 20_000,
        'benefits' => [['item' => 'service.board', 'percent_bp' => 1_000, 'amount_vnd' => null]],
    ])
        ->and($rows['GIUCHO'])->not->toHaveKey('id')
        ->and([$rows['CHUADUNG']['used_count'], $rows['CHUADUNG']['held_count'], $rows['CHUADUNG']['held_vnd']])->toBe([0, 0, 0]);
});

it('finds a promotion by its name without accents, or by its code, any case, and reads % and _ as themselves', function (): void {
    pbdPromotion('CHAOHE27', name: 'Chào hè rực rỡ');
    pbdPromotion('TET2027', name: 'Đón Tết 50%');

    expect(array_keys(pbdStates('all', 'chao HE')))->toBe(['CHAOHE27'])
        ->and(array_keys(pbdStates('all', ' đon tet ')))->toBe(['TET2027'])
        ->and(array_keys(pbdStates('all', 'he27')))->toBe(['CHAOHE27'])
        ->and(array_keys(pbdStates('all', '0%')))->toBe(['TET2027'])
        ->and(pbdStates('all', '_'))->toBe([])
        ->and(pbdStates('pending', 'tet'))->toBe([])
        ->and(pbdStates('all', '  '))->toHaveCount(2);
});

it('pages newest first with nothing lost or shown twice, promotions made at the same instant included', function (): void {
    $made = array_map(fn (int $n): string => pbdPromotion('TRANG'.$n), range(1, 5));
    foreach (array_slice($made, 1, 3) as $ulid) {
        pbdSet('billing_promotions', $ulid, ['created_at' => '2026-12-01 00:00:00+00']);
    }
    $board = app(PromotionBoard::class);
    $staff = pbdStaff();
    [$seen, $after, $pages] = [[], null, 0];
    do {
        $page = $board->page($staff, after: $after, limit: 2);
        array_push($seen, ...array_column($page['rows'], 'code'));
        $after = $page['next'];
        $pages++;
    } while ($after !== null && $pages < 9);

    expect($seen)->toBe(['TRANG5', 'TRANG1', 'TRANG4', 'TRANG3', 'TRANG2'])->and($pages)->toBe(3)
        ->and($board->page($staff, after: (string) Str::ulid()))->toBe(['rows' => [], 'next' => null])
        ->and($board->page($staff, limit: 0)['rows'])->toHaveCount(1);
});

it('reads a page in one query, with one promotion or fifty', function (): void {
    pbdPromotion('MOT1');
    pbdOrder('MOT1');
    $staff = pbdStaff();
    $board = app(PromotionBoard::class);
    $one = pbdQueries(fn () => expect($board->page($staff, limit: 50)['rows'])->toHaveCount(1));
    foreach (range(2, 50) as $n) {
        pbdPromotion('MOT'.str_pad((string) $n, 3, '0', STR_PAD_LEFT));
    }
    pbdOrder('MOT050');
    $fifty = pbdQueries(fn () => expect($board->page($staff, limit: 50)['rows'])->toHaveCount(50));

    expect($one)->toHaveCount(1)->and($fifty)->toBe($one);
});

it('shows one promotion with who made, sent, decided and stopped it, and nothing for one that is not there', function (): void {
    $ulid = pbdPromotion('CHITIET', budgetVnd: null);
    $super = pbdStaff('super_admin');
    app(DecidePromotion::class)->approve($super, $ulid, Promotion::query()->where('ulid', $ulid)->firstOrFail()->submitted_at, null, 'Đồng ý');
    pbdOrder('CHITIET');
    $board = app(PromotionBoard::class);
    $staff = pbdStaff();
    $one = $board->one($staff, $ulid);
    $maker = User::query()->findOrFail(Promotion::query()->where('ulid', $ulid)->firstOrFail()->created_by)->name;

    expect($one)->toMatchArray(['ulid' => $ulid, 'code' => 'CHITIET', 'state' => 'running', 'held_count' => 1, 'held_vnd' => 10_000, 'needs_approval' => true,
        'over_ceiling' => false, 'created_by' => $maker, 'submitted_by' => $maker, 'decided_by' => $super->name, 'stopped_by' => null, 'stopped_at' => null])
        ->and($one['decided_at'])->not->toBeNull()
        ->and($board->one($staff, (string) Str::ulid()))->toBeNull();
});

it('lists the uses of one promotion, newest first, each with its customer, order and what became of it', function (): void {
    $ulid = pbdPromotion('LUOTDUNG');
    pbdPromotion('KHAC');
    $open = pbdOrder('LUOTDUNG');
    $elsewhere = pbdOrder('KHAC');
    $paid = pbdOrder('LUOTDUNG', paid: true);
    app(TakeBackPromotion::class)->handle(pbdStaff(), $paid, [1 => ['refunded' => 1, 'parts' => 4]], 0, 'Khách dừng giữa chừng');
    $gone = pbdOrder('LUOTDUNG');
    app(CancelCheckout::class)->handle(pbdStaff(), $gone);
    $board = app(PromotionBoard::class);
    $staff = pbdStaff();
    $first = $board->uses($staff, $ulid, limit: 2);
    $rest = $board->uses($staff, $ulid, $first['next'], 2);
    $rows = [...$first['rows'], ...$rest['rows']];

    expect(array_map(fn (array $row): array => [$row['order'], $row['state'], $row['discount_vnd'], $row['taken_back_vnd']], $rows))
        ->toBe([[$gone, 'released', 10_000, 0], [$paid, 'used', 10_000, 2_500], [$open, 'held', 10_000, 0]])
        ->and($rest['next'])->toBeNull()
        ->and($rows[0])->toMatchArray(['customer' => DB::table('tenants')->where('id', 1)->value('ulid'), 'customer_name' => DB::table('tenants')->where('id', 1)->value('name')])
        ->and($rows[0])->not->toHaveKey('id')
        ->and(pbdQueries(fn () => $board->uses($staff, $ulid)))->toHaveCount(1)
        // a use of another promotion is no cursor of this one
        ->and($board->uses($staff, $ulid, DB::table('billing_promotion_redemptions as r')->join('billing_checkouts as c', 'c.id', '=', 'r.checkout_id')->where('c.ulid', $elsewhere)->value('r.ulid'))['rows'])->toBe([]);
});

it('is refused to a customer and to support staff', function (): void {
    $ulid = pbdPromotion('RIENG');
    $board = app(PromotionBoard::class);
    foreach ([User::factory()->create(), pbdStaff('support')] as $who) {
        expect(fn () => $board->page($who))->toThrow(AuthorizationException::class)
            ->and(fn () => $board->one($who, $ulid))->toThrow(AuthorizationException::class)
            ->and(fn () => $board->uses($who, $ulid))->toThrow(AuthorizationException::class);
    }
});
