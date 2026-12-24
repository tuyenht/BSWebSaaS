<?php

use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\StopPromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Actions\TakeBackPromotion;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\PromotionRefund;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * A paid order that used a promotion is refunded: the discount's share goes back to the budget, the use does
 * not. And the nightly re-count of what every promotion gave, against the uses on record. Two people at the
 * same moment, and orders placed during the re-count, are in tests/Concurrency/PromotionTakeBackRaceTest.
 */

beforeEach(function (): void {
    ptbReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    foreach (['service.back', 'service.plain'] as $code) {
        $item = (int) DB::table('billing_items')->insertGetId(['code' => $code, 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
        DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000]);
    }
});

afterEach(function (): void {
    ptbReset();
});

function ptbReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, billing_checkouts, subscriptions, billing_items, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function ptbStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A running promotion: 10 000 off the service sold here at 100 000, five times a customer, unless $with says otherwise. */
function ptbPromotion(mixed ...$with): Promotion
{
    $staff = ptbStaff();
    $ulid = app(SavePromotion::class)->handle($staff, null, PromotionTerms::from(...[
        'name' => 'Chào hè', 'startsAt' => now()->subDay(), 'budgetVnd' => 1_000_000, 'perAccountLimit' => 5, 'code' => 'THULAI',
        'benefits' => [['item' => 'service.back', 'amount_vnd' => 10_000]], ...$with,
    ]), null);
    app(SubmitPromotion::class)->handle($staff, $ulid, ptbRow($ulid)->updated_at);

    return ptbRow($ulid);
}

function ptbRow(string $ulid): Promotion
{
    return Promotion::query()->where('ulid', $ulid)->firstOrFail();
}

/**
 * An order of the service with code $code, paid unless told not to; its ulid.
 *
 * @param  array<string, int>  $items
 */
function ptbOrder(?string $code = 'THULAI', bool $paid = true, array $items = ['service.back' => 1]): string
{
    $staff = ptbStaff();
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', $items, null, 'https://a.test/admin/thanh-toan', promotionCode: $code);
    if ($paid) {
        expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FT'.Str::upper(Str::random(10)), now())->result)->toBe(ConfirmedPayment::APPLIED);
    }

    return $opened->ulid;
}

/** Records that $refunded of $parts of the first line of $order was refunded so far, by someone who sees what is on record. */
function ptbTake(string $order, int $refunded, int $parts, ?User $by = null, string $reason = 'Khách dừng giữa chừng'): PromotionRefund
{
    return ptbTakeLines($order, [1 => [$refunded, $parts]], null, $by, $reason);
}

/**
 * @param  array<int, array{0: int, 1: int}>  $shares  line number => what was refunded of it so far, of how many parts
 * @param  int|null  $shown  what they were shown as taken back; what is on record when null
 */
function ptbTakeLines(string $order, array $shares, ?int $shown = null, ?User $by = null, string $reason = 'Khách dừng giữa chừng'): PromotionRefund
{
    $shown ??= (int) DB::table('billing_promotion_reversals as v')->join('billing_promotion_redemptions as r', 'r.id', '=', 'v.redemption_id')
        ->join('billing_checkouts as c', 'c.id', '=', 'r.checkout_id')->where('c.ulid', $order)->sum('v.discount_vnd');

    return app(TakeBackPromotion::class)->handle($by ?? ptbStaff(), $order,
        array_map(fn (array $share): array => ['refunded' => $share[0], 'parts' => $share[1]], $shares), $shown, $reason);
}

/** The reason $run is refused with, in a sentence of its own; null when it goes through. */
function ptbRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (PromotionRefused|CheckoutRefused $e) {
        expect($e->text())->not->toStartWith('billing.');

        return $e->reason;
    }

    return null;
}

/** @return array{0: int, 1: int, 2: int} uses and money counted on the promotion, parts taken back on record */
function ptbCounts(Promotion $promotion): array
{
    $row = ptbRow($promotion->ulid);

    return [$row->used_count, $row->used_vnd, DB::table('billing_promotion_reversals')->where('kind', 'taken_back')->count()];
}

/** Writes the counters of $promotion as a fault would leave them. */
function ptbPlant(Promotion $promotion, int $uses, int $vnd): void
{
    DB::connection('pgsql_admin')->table('billing_promotions')->where('id', $promotion->id)->update(['used_count' => $uses, 'used_vnd' => $vnd]);
}

/** @return list<array<string, mixed>> what the trail says of each correction of a promotion's counters, oldest first */
function ptbRecounts(): array
{
    return AuditLog::query()->where('action', 'billing.promotion.recounted')->orderBy('id')->get()
        ->map(function (AuditLog $line): array {
            expect($line->getAttribute('actor_id'))->toBeNull()->and($line->getAttribute('actor_label'))->toBe('system');

            return (array) $line->meta;
        })->all();
}

/** @return list<string> the queries $run makes */
function ptbQueries(Closure $run): array
{
    $seen = [];
    $on = true;
    DB::listen(function (QueryExecuted $q) use (&$seen, &$on): void {
        if ($on) {
            $seen[] = $q->sql;
        }
    });
    $run();
    $on = false;

    return $seen;
}

it('takes back the refunded share of the discount: the money returns to the budget, the use does not', function (): void {
    $promotion = ptbPromotion(perAccountLimit: 1);
    $order = ptbOrder();
    $staff = ptbStaff();
    $refund = ptbTake($order, 5, 12, $staff, "  Khách dừng\nsau 7 tháng ");
    $part = DB::table('billing_promotion_reversals')->first();

    expect([$refund->partVnd, $refund->takenBackVnd, $refund->refundedVnd])->toBe([4_167, 4_167, 37_500])        // of the 90 000 paid before tax
        ->and([$part->kind, $part->discount_vnd, $part->reason, $part->created_by])->toBe(['taken_back', 4_167, 'Khách dừng sau 7 tháng', $staff->id])
        ->and(ptbCounts($promotion))->toBe([1, 5_833, 1])
        ->and(DB::table('billing_checkouts')->where('ulid', $order)->value('status'))->toBe('paid')
        ->and(ptbRow($promotion->ulid)->updated_at)->toEqual($promotion->updated_at)
        ->and(ptbRefusal(fn () => ptbOrder()))->toBe('promotion_already_used');
});

it('takes back exactly the discount over several refunds, whatever they are, and not one đồng more', function (array $refunds): void {
    $promotion = ptbPromotion(benefits: [['item' => 'service.back', 'amount_vnd' => 100]]);
    $order = ptbOrder();
    foreach ($refunds as [$unused, $parts]) {
        ptbTake($order, $unused, $parts);
    }

    expect((int) DB::table('billing_promotion_reversals')->sum('discount_vnd'))->toBe(100)
        ->and(ptbCounts($promotion))->toBe([1, 0, count($refunds)])
        ->and(ptbRefusal(fn () => ptbTake($order, 1, 1)))->toBe('nothing_to_take_back')
        ->and(ptbCounts($promotion))->toBe([1, 0, count($refunds)]);
})->with([
    'whole at once' => [[[1, 1]]],
    'three thirds' => [[[1, 3], [2, 3], [3, 3]]],
    'halves of a half' => [[[1, 8], [2, 8], [4, 8], [8, 8]]],
    'months, then days' => [[[5, 12], [200, 365], [12, 12]]],
]);

it('takes back, of an order of several services, the discount of the lines refunded only', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder(items: ['service.plain' => 1, 'service.back' => 1]);                                      // 100 000 less 10 000, and 100 000

    // the service the promotion did not reach has no discount to give back
    expect(ptbRefusal(fn () => ptbTakeLines($order, [1 => [0, 1], 2 => [1, 1]])))->toBe('nothing_to_take_back')
        ->and(ptbCounts($promotion))->toBe([1, 10_000, 0]);

    $half = ptbTakeLines($order, [1 => [1, 2], 2 => [1, 1]]);
    expect([$half->partVnd, $half->refundedVnd])->toBe([5_000, 145_000])->and(ptbCounts($promotion))->toBe([1, 5_000, 1]);

    $rest = ptbTakeLines($order, [1 => [1, 1], 2 => [1, 1]]);
    expect([$rest->partVnd, $rest->takenBackVnd, $rest->refundedVnd])->toBe([5_000, 10_000, 190_000])->and(ptbCounts($promotion))->toBe([1, 0, 2]);
});

it('takes back the whole discount with the one service it was given on, the others kept', function (): void {
    $promotion = ptbPromotion();
    $refund = ptbTakeLines(ptbOrder(items: ['service.back' => 1, 'service.plain' => 1]), [1 => [1, 1], 2 => [0, 1]]);

    expect([$refund->partVnd, $refund->refundedVnd])->toBe([10_000, 90_000])->and(ptbCounts($promotion))->toBe([1, 0, 1]);
});

it('refuses a refund that leaves out a line of the order, whichever it is, and says so', function (array $shares): void {
    $promotion = ptbPromotion(benefits: [['item' => 'service.back', 'amount_vnd' => 10_000], ['item' => 'service.plain', 'amount_vnd' => 20_000]]);
    $order = ptbOrder(items: ['service.back' => 1, 'service.plain' => 1]);
    ptbTakeLines($order, [1 => [12, 12], 2 => [0, 12]]);
    expect(ptbCounts($promotion))->toBe([1, 20_000, 1])
        ->and(ptbRefusal(fn () => ptbTakeLines($order, $shares)))->toBe('line_missing')
        ->and(ptbCounts($promotion))->toBe([1, 20_000, 1])
        ->and(DB::table('audit_logs')->where('action', 'billing.promotion.taken_back')->count())->toBe(1);

    // with every line named, the second one's whole discount comes back on top of the first's
    $both = ptbTakeLines($order, [2 => [12, 12], 1 => [12, 12]]);
    expect([$both->partVnd, $both->takenBackVnd, $both->refundedVnd])->toBe([20_000, 30_000, 170_000])->and(ptbCounts($promotion))->toBe([1, 0, 2]);
})->with([
    'the one refunded before, the other whole' => [[2 => [12, 12]]],
    'the one refunded before, the other in part' => [[2 => [9, 12]]],
    'the other' => [[1 => [12, 12]]],
    'every one' => [[]],
]);

it('takes nothing back when nothing of any line was refunded, before a refund or after one', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder(items: ['service.back' => 1, 'service.plain' => 1]);
    expect(ptbRefusal(fn () => ptbTakeLines($order, [1 => [0, 12], 2 => [0, 1]])))->toBe('nothing_to_take_back')
        ->and(ptbCounts($promotion))->toBe([1, 10_000, 0]);

    ptbTakeLines($order, [1 => [6, 12], 2 => [0, 1]]);
    expect(ptbRefusal(fn () => ptbTakeLines($order, [1 => [0, 12], 2 => [0, 1]])))->toBe('nothing_to_take_back')
        ->and(ptbCounts($promotion))->toBe([1, 5_000, 1]);
});

it('refuses a share that is not two whole numbers, as any other wrong share', function (mixed $share): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    $staff = ptbStaff();

    expect(ptbRefusal(fn () => app(TakeBackPromotion::class)->handle($staff, $order, [1 => $share], 0, 'Khách dừng giữa chừng')))->toBe('share_invalid')
        ->and(ptbCounts($promotion))->toBe([1, 10_000, 0]);
})->with([
    'no refunded parts' => [['parts' => 12]],
    'no parts' => [['refunded' => 1]],
    'nothing' => [[]],
    'text' => [['refunded' => '1', 'parts' => 12]],
    'a fraction' => [['refunded' => 1, 'parts' => 12.5]],
    'null' => [['refunded' => null, 'parts' => 12]],
    'not a list' => ['1/12'],
]);

it('writes nothing for someone shown another amount than what is taken back by now', function (int $shown): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    ptbTake($order, 1, 12);

    expect(ptbRefusal(fn () => ptbTakeLines($order, [1 => [3, 12]], $shown)))->toBe('taken_back_since')
        ->and(ptbCounts($promotion))->toBe([1, 9_167, 1]);
    ptbTakeLines($order, [1 => [3, 12]], 833);
    expect(ptbCounts($promotion))->toBe([1, 7_500, 2]);
})->with(['nothing yet' => [0], 'less' => [832], 'more' => [834]]);

it('refuses the same share a second time, and a smaller one', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    ptbTake($order, 5, 12);

    expect(ptbRefusal(fn () => ptbTake($order, 5, 12)))->toBe('nothing_to_take_back')
        ->and(ptbRefusal(fn () => ptbTake($order, 2, 12)))->toBe('nothing_to_take_back')
        ->and(ptbCounts($promotion))->toBe([1, 5_833, 1]);
});

it('gives the money taken back to the next order, though the promotion had spent its budget', function (): void {
    $promotion = ptbPromotion(budgetVnd: 10_000);
    $order = ptbOrder();
    expect(ptbRefusal(fn () => ptbOrder(paid: false)))->toBe('promotion_used_up');
    ptbTake($order, 1, 1);
    ptbOrder(paid: false);

    expect(ptbCounts($promotion))->toBe([2, 10_000, 1]);
});

it('takes back from a promotion stopped since', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    app(StopPromotion::class)->handle(ptbStaff(), $promotion->ulid);
    ptbTake($order, 1, 2);

    expect(ptbCounts($promotion))->toBe([1, 5_000, 1]);
});

it('takes nothing back from an order that is not paid', function (string $status): void {
    $promotion = ptbPromotion();
    $order = ptbOrder(paid: false);
    if ($status === 'cancelled') {
        app(CancelCheckout::class)->handle(ptbStaff(), $order);
    } elseif ($status === 'expired') {
        DB::connection('pgsql_admin')->transaction(function ($admin) use ($order): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->table('billing_checkouts')->where('ulid', $order)->update(['status' => 'expired']);
        });
    }
    $before = ptbCounts($promotion);

    expect(DB::table('billing_checkouts')->where('ulid', $order)->value('status'))->toBe($status)
        ->and(ptbRefusal(fn () => ptbTake($order, 1, 1)))->toBe('order_not_paid')
        ->and(ptbCounts($promotion))->toBe($before);
})->with(['open', 'expired', 'cancelled']);

it('refuses an order that is not there or used no promotion, a share that is none, a line it has not, and no reason or one too long', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    $plain = ptbOrder(null);

    expect(ptbRefusal(fn () => ptbTake((string) Str::ulid(), 1, 1)))->toBe('order_not_found')
        ->and(ptbRefusal(fn () => ptbTake($plain, 1, 1)))->toBe('order_without_promotion')
        ->and(ptbRefusal(fn () => ptbTake($order, -1, 12)))->toBe('share_invalid')
        ->and(ptbRefusal(fn () => ptbTake($order, 0, 0)))->toBe('share_invalid')
        ->and(ptbRefusal(fn () => ptbTake($order, 13, 12)))->toBe('share_invalid')
        ->and(ptbRefusal(fn () => ptbTakeLines($order, [1 => [1, 1], 2 => [0, 1]])))->toBe('line_not_found')
        ->and(ptbRefusal(fn () => ptbTakeLines($order, [1 => [1, 1], 2 => [1, 1]])))->toBe('line_not_found')
        ->and(ptbRefusal(fn () => ptbTakeLines($order, [0 => [1, 1]])))->toBe('line_not_found')
        ->and(ptbRefusal(fn () => ptbTake($order, 1, 1, null, " \n\u{200B}")))->toBe('take_back_reason_required')
        ->and(ptbRefusal(fn () => ptbTake($order, 1, 1, null, str_repeat('a', 501))))->toBe('text_too_long')
        ->and(ptbCounts($promotion))->toBe([1, 10_000, 0])
        ->and(DB::table('audit_logs')->where('action', 'billing.promotion.taken_back')->count())->toBe(0);
});

it('writes nothing when the promotion\'s counted money stands too low, says that it is corrected first, and goes through once it is', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    ptbPlant($promotion, 1, 3_000);

    expect(ptbRefusal(fn () => ptbTake($order, 1, 1)))->toBe('counter_too_low')
        ->and((new PromotionRefused(PromotionRefused::COUNTER_TOO_LOW))->text())->not->toContain('thử lại')
        ->and(ptbCounts($promotion))->toBe([1, 3_000, 0])
        ->and(DB::table('audit_logs')->where('action', 'billing.promotion.taken_back')->count())->toBe(0);

    $this->artisan('billing:reconcile-promotions', ['promotion' => $promotion->ulid, '--fix' => true])->assertSuccessful();
    ptbTake($order, 1, 1);
    expect(ptbCounts($promotion))->toBe([1, 0, 1]);
});

it('writes nothing, and says so, when the database fails on the way', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    $staff = ptbStaff();
    DB::listen(function (QueryExecuted $q): void {
        if (str_starts_with($q->sql, 'update billing_promotions')) {
            throw new QueryException('pgsql', $q->sql, [], new RuntimeException('connection lost'));
        }
    });

    expect(ptbRefusal(fn () => ptbTake($order, 1, 1, $staff)))->toBe('not_recorded')
        ->and(ptbCounts($promotion))->toBe([1, 10_000, 0])
        ->and(DB::table('audit_logs')->where('action', 'billing.promotion.taken_back')->count())->toBe(0);
});

it('is refused to a customer, to support staff and in a support session', function (): void {
    $promotion = ptbPromotion();
    $order = ptbOrder();
    expect(fn () => ptbTake($order, 1, 1, User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => ptbTake($order, 1, 1, ptbStaff('support')))->toThrow(AuthorizationException::class);

    $super = ptbStaff('super_admin');
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($super);
    app(SupportSession::class)->start(User::factory()->create(), $super, 1, 'Hỗ trợ kiểm tra khuyến mại', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    expect(fn () => ptbTake($order, 1, 1, $super))->toThrow(AuthorizationException::class)
        ->and(ptbCounts($promotion))->toBe([1, 10_000, 0]);
});

it('writes one line of the trail, whose screen reads the promotion and the reason and no code of ours', function (): void {
    $promotion = ptbPromotion();
    $staff = ptbStaff();
    ptbTake(ptbOrder(), 5, 12, $staff);
    $line = AuditLog::query()->where('action', 'billing.promotion.taken_back')->sole();
    $view = new AuditEntryView([], 'BS');

    expect($line->getAttribute('actor_id'))->toBe($staff->id)
        ->and($line->meta)->toMatchArray(['promotion' => $promotion->ulid, 'name' => 'Chào hè', 'reason' => 'Khách dừng giữa chừng',
            'lines' => [['line' => 1, 'item' => 'service.back', 'refunded' => 5, 'parts' => 12]],
            'taken_back_vnd' => 4_167, 'taken_back_in_all_vnd' => 4_167, 'refunded_in_all_vnd' => 37_500, 'discount_vnd' => 10_000])
        ->and($view->target($line))->toBe('Chào hè')
        ->and(array_column($view->details($line), 'value'))->toBe(['Khách dừng giữa chừng']);
});

it('holds the order first and the promotion last, with one UPDATE of it', function (): void {
    ptbPromotion();
    $order = ptbOrder();
    $staff = ptbStaff();
    $queries = array_map(fn (string $sql): string => Str::squish($sql), ptbQueries(fn () => ptbTake($order, 1, 2, $staff)));
    $checkout = array_keys(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from billing_checkouts') && str_ends_with($sql, 'for update')));
    $read = array_keys(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'as taken_back_vnd')));
    $count = array_keys(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'update billing_promotions')));

    expect($checkout)->toHaveCount(1)->and($read)->toHaveCount(1)->and($count)->toHaveCount(1)
        ->and($checkout[0])->toBeLessThan($read[0])->and($read[0])->toBeLessThan($count[0]);
});

it('finds nothing to correct after orders open, paid, cancelled and refunded, in one statement however many promotions', function (): void {
    ptbPromotion();
    $paid = ptbOrder();
    ptbTake($paid, 1, 3);
    ptbTake($paid, 2, 3);
    ptbOrder(paid: false);
    app(CancelCheckout::class)->handle(ptbStaff(), ptbOrder(paid: false));
    Log::spy();

    $run = fn () => $this->artisan('billing:reconcile-promotions', ['--fix' => true])->expectsOutputToContain('Corrected 0 promotion(s).')->assertSuccessful()->execute();
    $one = ptbQueries($run);
    foreach (range(1, 49) as $n) {
        ptbPromotion(code: 'THEM'.$n);
    }

    expect($one)->toHaveCount(1)->and(ptbQueries($run))->toBe($one);
    Log::shouldNotHaveReceived('warning');
});

it('reports a promotion whose counters drifted and corrects it only when asked, once', function (): void {
    $promotion = ptbPromotion();
    $other = ptbPromotion(code: 'KHAC');
    ptbTake(ptbOrder(), 5, 12);
    app(CancelCheckout::class)->handle(ptbStaff(), ptbOrder(paid: false));
    ptbPlant($promotion, 3, 20_000);
    ptbPlant($other, 0, 1);
    Log::spy();

    $this->artisan('billing:reconcile-promotions')
        ->expectsOutputToContain("{$promotion->ulid}: 3 → 1 use(s), 20000 → 5833 VND")
        ->expectsOutputToContain("{$other->ulid}: 0 → 0 use(s), 1 → 0 VND")
        ->expectsOutputToContain('2 promotion(s) drifted (report only: nothing corrected).')
        ->assertSuccessful();
    Log::shouldHaveReceived('warning')->with('Promotion counters drifted', [
        'promotion' => $promotion->ulid, 'stored_uses' => 3, 'counted_uses' => 1, 'stored_vnd' => 20_000, 'counted_vnd' => 5_833, 'over_limit' => false, 'corrected' => false,
    ])->once();
    expect(ptbCounts($promotion))->toBe([3, 20_000, 1])->and(ptbRecounts())->toBe([]);

    $this->artisan('billing:reconcile-promotions', ['--fix' => true])->expectsOutputToContain('Corrected 2 promotion(s).')->assertSuccessful();
    expect(ptbCounts($promotion))->toBe([1, 5_833, 1])
        ->and(ptbRow($other->ulid)->used_vnd)->toBe(0)
        ->and(ptbRow($promotion->ulid)->updated_at)->toEqual($promotion->updated_at);
    $trail = [
        ['promotion' => $promotion->ulid, 'name' => 'Chào hè', 'from' => ['used_count' => 3, 'used_vnd' => 20_000], 'to' => ['used_count' => 1, 'used_vnd' => 5_833]],
        ['promotion' => $other->ulid, 'name' => 'Chào hè', 'from' => ['used_count' => 0, 'used_vnd' => 1], 'to' => ['used_count' => 0, 'used_vnd' => 0]],
    ];
    expect(ptbRecounts())->toEqual($trail);

    $this->artisan('billing:reconcile-promotions', ['--fix' => true])->expectsOutputToContain('Corrected 0 promotion(s).')->assertSuccessful();
    expect(ptbRecounts())->toEqual($trail);
});

it('corrects nothing when the correction cannot be put on the trail', function (): void {
    $promotion = ptbPromotion();
    ptbPlant($promotion, 3, 20_000);
    DB::listen(function (QueryExecuted $q): void {
        if (str_starts_with($q->sql, 'insert into "audit_logs"')) {
            throw new RuntimeException('no trail');
        }
    });

    expect(fn () => Artisan::call('billing:reconcile-promotions', ['--fix' => true]))->toThrow(RuntimeException::class, 'no trail')
        ->and(ptbCounts($promotion))->toBe([3, 20_000, 0])
        ->and(ptbRecounts())->toBe([]);
});

it('writes each counter at most at its limit when a promotion gave more than it allows, says so, corrects the others and fails', function (): void {
    $uses = ptbPromotion(maxUses: 1);
    $money = ptbPromotion(code: 'HETTIEN', budgetVnd: 10_000);
    $other = ptbPromotion(code: 'KHAC');
    foreach (['THULAI' => $uses, 'HETTIEN' => $money] as $code => $promotion) {
        ptbOrder($code, paid: false);
        ptbPlant($promotion, 0, 0);
        ptbOrder($code, paid: false);
    }
    ptbPlant($other, 4, 0);

    $this->artisan('billing:reconcile-promotions', ['--fix' => true])
        ->expectsOutputToContain("{$uses->ulid}: 1 → 2 use(s), 10000 → 20000 VND (more than the promotion allows: --fix writes its limit, which a later take-back or cancellation opens again;")
        ->expectsOutputToContain("{$money->ulid}: 1 → 2 use(s), 10000 → 20000 VND (more than the promotion allows: --fix writes its limit, which a later take-back or cancellation opens again;")
        ->expectsOutputToContain('Corrected 1 promotion(s).')
        ->assertFailed();
    expect(array_slice(ptbCounts($uses), 0, 2))->toBe([1, 20_000])
        ->and(array_slice(ptbCounts($money), 0, 2))->toBe([2, 10_000])
        ->and(ptbRow($other->ulid)->used_count)->toBe(0)
        ->and(array_column(ptbRecounts(), 'to'))->toEqual([['used_count' => 1, 'used_vnd' => 20_000], ['used_count' => 2, 'used_vnd' => 10_000], ['used_count' => 0, 'used_vnd' => 0]]);

    // nothing more can be written, and it is still said
    $this->artisan('billing:reconcile-promotions', ['--fix' => true])
        ->expectsOutputToContain("{$uses->ulid}: 1 → 2 use(s), 20000 → 20000 VND")
        ->expectsOutputToContain('Corrected 0 promotion(s).')
        ->assertFailed();
    expect(array_slice(ptbCounts($uses), 0, 2))->toBe([1, 20_000])->and(ptbRecounts())->toHaveCount(3);
});

it('opens again after a take-back a promotion corrected to its limit, until it is stopped; once corrected again, nothing is reported', function (): void {
    $promotion = ptbPromotion(budgetVnd: 10_000);
    $first = ptbOrder();
    ptbPlant($promotion, 0, 0);
    $second = ptbOrder();
    $this->artisan('billing:reconcile-promotions', ['--fix' => true])->expectsOutputToContain('stop the promotion, and run --fix again')->assertFailed();
    expect(ptbCounts($promotion))->toBe([2, 10_000, 0])->and(ptbRefusal(fn () => ptbOrder(paid: false)))->toBe('promotion_used_up');

    // the first order's money is counted off the limit, while the second still has all of it
    ptbTake($first, 1, 1);
    expect(ptbCounts($promotion))->toBe([2, 0, 1]);
    app(CancelCheckout::class)->handle(ptbStaff(), ptbOrder(paid: false));
    app(StopPromotion::class)->handle(ptbStaff(), $promotion->ulid);
    expect(ptbRefusal(fn () => ptbOrder(paid: false)))->toBe('promotion_ended')
        ->and(ptbRefusal(fn () => ptbTake($second, 1, 1)))->toBe('counter_too_low');

    $this->artisan('billing:reconcile-promotions', ['--fix' => true])->expectsOutputToContain('Corrected 1 promotion(s).')->assertSuccessful();
    ptbTake($second, 1, 1);
    expect(array_slice(ptbCounts($promotion), 0, 2))->toBe([2, 0]);
    $this->artisan('billing:reconcile-promotions')->expectsOutputToContain('0 promotion(s) drifted')->assertSuccessful();
});

it('corrects the money of a promotion used more often than it allows, so every order can still be taken back', function (): void {
    $promotion = ptbPromotion(maxUses: 1);
    $first = ptbOrder();
    ptbPlant($promotion, 0, 0);
    $second = ptbOrder();
    ptbTake($first, 1, 1);
    expect(ptbCounts($promotion))->toBe([1, 0, 1])
        ->and(ptbRefusal(fn () => ptbTake($second, 1, 1)))->toBe('counter_too_low');

    $this->artisan('billing:reconcile-promotions', ['--fix' => true])->assertFailed();
    expect(ptbCounts($promotion))->toBe([1, 10_000, 1]);
    ptbTake($second, 1, 1);
    expect(ptbCounts($promotion))->toBe([1, 0, 2]);
});

it('counts and corrects one promotion alone when it is named, and fails when there is none', function (): void {
    $named = ptbPromotion();
    $other = ptbPromotion(code: 'KHAC');
    ptbPlant($named, 2, 5);
    ptbPlant($other, 3, 7);

    $this->artisan('billing:reconcile-promotions', ['promotion' => $named->ulid])->expectsOutputToContain('1 promotion(s) drifted')->assertSuccessful();
    expect(ptbCounts($named))->toBe([2, 5, 0]);
    $this->artisan('billing:reconcile-promotions', ['promotion' => $named->ulid, '--fix' => true])->expectsOutputToContain('Corrected 1 promotion(s).')->assertSuccessful();
    expect(ptbCounts($named))->toBe([0, 0, 0])->and(ptbCounts($other))->toBe([3, 7, 0]);
    $this->artisan('billing:reconcile-promotions', ['promotion' => (string) Str::ulid(), '--fix' => true])->expectsOutputToContain('There is no promotion')->assertFailed();
    expect(ptbCounts($other))->toBe([3, 7, 0]);
});

it('runs the re-count each night without correcting, on one server, at a minute no other re-count takes', function (): void {
    $nightly = collect(app(Schedule::class)->events())->filter(fn (Event $e): bool => str_contains((string) $e->command, 'reconcile'));
    $ours = $nightly->filter(fn (Event $e): bool => str_contains((string) $e->command, 'billing:reconcile-promotions'))->values();

    expect($ours)->toHaveCount(1)
        ->and($ours[0]->command)->not->toContain('--fix')
        ->and($ours[0]->onOneServer)->toBeTrue()
        ->and($ours[0]->withoutOverlapping)->toBeTrue()
        ->and($nightly->filter(fn (Event $e): bool => $e->expression === $ours[0]->expression))->toHaveCount(1);
});
