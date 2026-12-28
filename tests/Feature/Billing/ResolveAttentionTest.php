<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\ResolveAttention;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Staff resolving what waits for them in the queue of money to handle by hand: a transfer item refunded,
 * dismissed (with a note) or moved to another order of the same customer (ResolveAttentionItem), and a
 * checkout's own attention, an over-payment refunded (ResolveAttention). Each is written once, with who and
 * when, and one Audit line; the last transfer of a cancelled order settles that order's «paid_cancelled» in
 * the same transaction, whichever way it is resolved. Run with the tenant assertion strict, on the starting
 * catalog with the plan biz open, a bank account to receive the money and the customer's invoice details.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    ratReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
});

afterEach(function (): void {
    ratReset();
});

function ratReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function ratStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** Website $site's ready plan biz, opened by staff and waiting for payment. */
function ratPlan(User $staff, string $site = 'SITEA000000000000000000001'): OpenedCheckout
{
    return app(OpenCheckout::class)->plan($staff, $site, 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
}

/**
 * A cancelled order (website A's plan, or $opened) with one transfer item per [reference => amount] (the
 * order's own amount when null): «paid_cancelled» and the money waiting for staff.
 *
 * @param  array<string, int|null>  $transfers
 */
function ratCancelledWith(User $staff, array $transfers, ?OpenedCheckout $opened = null): OpenedCheckout
{
    $opened ??= ratPlan($staff);
    app(CancelCheckout::class)->handle($staff, $opened->ulid);
    foreach ($transfers as $ref => $vnd) {
        expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $vnd ?? $opened->amountVnd, $ref, now())->result)->toBe(ConfirmedPayment::RECORDED);
    }

    return $opened;
}

/** The reason $run is refused with; null when it goes through. */
function ratRefusal(Closure $run): ?CheckoutRefused
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e;
    }

    return null;
}

/** The ulid of the transfer item with reference $ref that is not dismissed (the last one when all are). */
function ratItem(string $ref): string
{
    return (string) DB::table('billing_attention_items')->where('bank_ref', $ref)->orderByRaw("resolution is distinct from 'dismissed' desc")->orderByDesc('id')->value('ulid');
}

/** @return array{resolution: string|null, by: int|null, at: bool, note: string|null} */
function ratResolved(string $ref): array
{
    $row = DB::table('billing_attention_items')->where('ulid', ratItem($ref))->first(['resolution', 'resolved_by', 'resolved_at', 'resolution_note']);

    return ['resolution' => $row->resolution, 'by' => $row->resolved_by === null ? null : (int) $row->resolved_by, 'at' => $row->resolved_at !== null, 'note' => $row->resolution_note];
}

/** @return array{attention: string|null, by: int|null, at: bool} */
function ratAttention(OpenedCheckout $opened): array
{
    $row = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first(['attention', 'attention_resolved_by', 'attention_resolved_at']);

    return ['attention' => $row->attention, 'by' => $row->attention_resolved_by === null ? null : (int) $row->attention_resolved_by, 'at' => $row->attention_resolved_at !== null];
}

/** @return list<array<string, mixed>> the meta of each Audit line $action, oldest first */
function ratAudits(string $action): array
{
    return DB::table('audit_logs')->where('action', $action)->orderBy('id')->pluck('meta')->map(fn (mixed $m): array => json_decode((string) $m, true))->all();
}

/** Signs $member in on a session in which support staff act as them. */
function ratSupportSession(User $member): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($member);
    app(SupportSession::class)->start(User::factory()->create(), $member, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

it('refuses anyone without the right to manage billing, and anyone in a support session, changing nothing', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTA' => null]);
    $new = ratPlan($staff);
    $member = User::factory()->create();
    $resolve = app(ResolveAttentionItem::class);

    expect(fn () => $resolve->refund($member, ratItem('FTA')))->toThrow(AuthorizationException::class)
        ->and(fn () => $resolve->dismiss($member, ratItem('FTA'), 'Ghi nhầm'))->toThrow(AuthorizationException::class)
        ->and(fn () => $resolve->move($member, ratItem('FTA'), $new->ulid, now()))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ResolveAttention::class)->handle($member, $old->ulid))->toThrow(AuthorizationException::class);

    ratSupportSession($staff);
    expect(fn () => $resolve->refund($staff, ratItem('FTA')))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(fn () => $resolve->move($staff, ratItem('FTA'), $new->ulid, now()))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(fn () => app(ResolveAttention::class)->handle($staff, $old->ulid))->toThrow(AuthorizationException::class, __('admin.support.locked'));

    expect(ratResolved('FTA'))->toBe(['resolution' => null, 'by' => null, 'at' => false, 'note' => null])
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => null, 'at' => false])
        ->and(DB::table('billing_checkouts')->where('ulid', $new->ulid)->value('status'))->toBe('open')
        ->and(ratAudits('billing.attention_item.resolved'))->toBe([]);
});

it('refunds the only transfer of a cancelled order: resolved once with who and when, and the order\'s attention settled in the same click', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTA' => null]);

    $settled = app(ResolveAttentionItem::class)->refund($staff, ratItem('FTA'), '  Đã hoàn qua   Vietcombank ');

    expect($settled)->toBeTrue()
        ->and(ratResolved('FTA'))->toBe(['resolution' => 'refunded', 'by' => $staff->id, 'at' => true, 'note' => 'Đã hoàn qua Vietcombank'])
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => $staff->id, 'at' => true])
        ->and(ratAudits('billing.attention_item.resolved'))->toEqual([[
            'item' => ratItem('FTA'), 'code' => $old->code, 'resolution' => 'refunded', 'received_vnd' => $old->amountVnd, 'reference' => 'FTA',
            'note' => 'Đã hoàn qua Vietcombank',
        ]])
        ->and(ratAudits('billing.checkout.attention_resolved'))->toEqual([[
            'checkout' => $old->ulid, 'code' => $old->code, 'attention' => 'paid_cancelled', 'resolution' => 'settled', 'by_item' => ratItem('FTA'), 'note' => null,
        ]]);
});

it('settles a cancelled order only with its last open transfer, whichever way each is resolved; a dismissal says why', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTA' => null, 'FTB' => 20_000]);
    $resolve = app(ResolveAttentionItem::class);

    expect($resolve->refund($staff, ratItem('FTA')))->toBeFalse()
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => null, 'at' => false])
        ->and(ratRefusal(fn () => $resolve->dismiss($staff, ratItem('FTB'), '   '))?->reason)->toBe(CheckoutRefused::NOTE_REQUIRED)
        ->and(ratResolved('FTB')['resolution'])->toBeNull();

    expect($resolve->dismiss($staff, ratItem('FTB'), 'Ghi nhầm số tiền'))->toBeTrue()
        ->and(ratResolved('FTB'))->toBe(['resolution' => 'dismissed', 'by' => $staff->id, 'at' => true, 'note' => 'Ghi nhầm số tiền'])
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => $staff->id, 'at' => true])
        ->and(count(ratAudits('billing.attention_item.resolved')))->toBe(2)
        ->and(count(ratAudits('billing.checkout.attention_resolved')))->toBe(1);
});

it('resolves a transfer once: a second click of any kind is refused in plain words and changes nothing', function (): void {
    $staff = ratStaff();
    $other = ratStaff();
    $old = ratCancelledWith($staff, ['FTA' => null]);
    $new = ratPlan($staff);
    $resolve = app(ResolveAttentionItem::class);
    $resolve->refund($staff, ratItem('FTA'), 'Đã hoàn');
    $at = DB::table('billing_attention_items')->where('bank_ref', 'FTA')->value('resolved_at');

    $refusals = [
        ratRefusal(fn () => $resolve->refund($other, ratItem('FTA'))),
        ratRefusal(fn () => $resolve->dismiss($other, ratItem('FTA'), 'Ghi nhầm')),
        ratRefusal(fn () => $resolve->move($other, ratItem('FTA'), $new->ulid, now())),
    ];

    expect(array_map(fn (?CheckoutRefused $e): ?string => $e?->reason, $refusals))->toBe(array_fill(0, 3, CheckoutRefused::ALREADY_RESOLVED))
        ->and($refusals[0]?->text())->toBe(__('billing.refusal.already_resolved'))
        ->and(ratResolved('FTA'))->toBe(['resolution' => 'refunded', 'by' => $staff->id, 'at' => true, 'note' => 'Đã hoàn'])
        ->and(DB::table('billing_attention_items')->where('bank_ref', 'FTA')->value('resolved_at'))->toBe($at)
        ->and(DB::table('billing_checkouts')->where('ulid', $new->ulid)->value('status'))->toBe('open')
        ->and(count(ratAudits('billing.attention_item.resolved')))->toBe(1)
        ->and(ratAttention($old)['by'])->toBe($staff->id);
});

it('moves the only transfer of a cancelled order to a new order of the same customer: paid and applied, the transfer moved, the old order settled, all in one click', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTMOVE' => null]);
    $new = ratPlan($staff);

    $done = app(ResolveAttentionItem::class)->move($staff, ratItem('FTMOVE'), $new->ulid, now(), 'Khách nhờ chuyển sang đơn mới');

    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('billing_checkouts')->where('ulid', $new->ulid)->first(['status', 'gateway_ref', 'received_vnd']))
        ->toEqual((object) ['status' => 'paid', 'gateway_ref' => 'FTMOVE', 'received_vnd' => $new->amountVnd])
        ->and(DB::table('subscriptions')->where('status', 'active')->count())->toBe(1)
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(ratResolved('FTMOVE'))->toBe(['resolution' => 'moved', 'by' => $staff->id, 'at' => true, 'note' => 'Khách nhờ chuyển sang đơn mới'])
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => $staff->id, 'at' => true])
        ->and(ratAudits('billing.checkout.paid')[0]['moved_from'])->toBe($old->code)
        ->and(ratAudits('billing.attention_item.resolved'))->toEqual([[
            'item' => ratItem('FTMOVE'), 'code' => $old->code, 'resolution' => 'moved', 'to' => $new->code,
            'received_vnd' => $new->amountVnd, 'reference' => 'FTMOVE', 'note' => 'Khách nhờ chuyển sang đơn mới',
        ]])
        ->and(ratAudits('billing.checkout.attention_resolved')[0]['by_item'])->toBe(ratItem('FTMOVE'));
});

it('moves a transfer to an order older than the one it waits on, locking the two orders in ascending id: the older first', function (): void {
    $staff = ratStaff();
    $target = ratPlan($staff, 'SITEB000000000000000000001');
    // an order of services: website B already waits for its first plan, and one customer has one such website at a time
    $old = ratCancelledWith($staff, ['FTNEWER' => $target->amountVnd],
        app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 1], null, 'https://a.test/admin/thanh-toan'));
    $ids = DB::table('billing_checkouts')->whereIn('ulid', [$target->ulid, $old->ulid])->pluck('id', 'ulid');
    expect($ids[$old->ulid])->toBeGreaterThan($ids[$target->ulid]);
    $locked = [];
    DB::listen(function ($query) use (&$locked): void {
        if (str_contains($query->sql, 'from billing_checkouts where') && str_contains($query->sql, 'for update')) {
            $locked[] = $query->bindings[0];
        }
    });

    $done = app(ResolveAttentionItem::class)->move($staff, ratItem('FTNEWER'), $target->ulid, now(), 'Khách trả cho website B');

    expect($locked)->toBe([$target->ulid, $ids[$old->ulid]])
        ->and($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('billing_checkouts')->where('ulid', $target->ulid)->value('status'))->toBe('paid')
        ->and(ratResolved('FTNEWER'))->toBe(['resolution' => 'moved', 'by' => $staff->id, 'at' => true, 'note' => 'Khách trả cho website B'])
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => $staff->id, 'at' => true]);
});

it('refuses a payment typed in a support session and a move made in one, on the payment Action itself, changing nothing', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTSUP' => null]);
    $new = ratPlan($staff);

    ratSupportSession($staff);
    expect(fn () => app(ConfirmPayment::class)->handle($staff, $new->ulid, $new->amountVnd, 'FTSUP', now()))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(fn () => app(ConfirmPayment::class)->handle($staff, $new->ulid, $new->amountVnd, 'FTOTHER', now()))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(fn () => app(ConfirmPayment::class)->move($staff, ratItem('FTSUP'), $new->ulid, now()))->toThrow(AuthorizationException::class, __('admin.support.locked'));

    expect(DB::table('billing_checkouts')->where('ulid', $new->ulid)->first(['status', 'gateway_ref']))->toEqual((object) ['status' => 'open', 'gateway_ref' => null])
        ->and(ratResolved('FTSUP'))->toBe(['resolution' => null, 'by' => null, 'at' => false, 'note' => null])
        ->and(DB::table('billing_attention_items')->where('bank_ref', 'FTOTHER')->exists())->toBeFalse()
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => null, 'at' => false])
        ->and(ratAudits('billing.checkout.paid'))->toBe([]);
});

it('settles the cancelled order too when staff move its last transfer by typing its reference on the new order', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTMOVE' => null, 'FTMORE' => 5_000]);
    app(ResolveAttentionItem::class)->refund($staff, ratItem('FTMORE'));
    $new = ratPlan($staff);

    expect(app(ConfirmPayment::class)->handle($staff, $new->ulid, $new->amountVnd, 'ft move', now())->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(ratResolved('FTMOVE')['resolution'])->toBe('moved')
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => $staff->id, 'at' => true]);
});

it('refuses a move that cannot pay the order chosen, in plain words, and leaves both orders as they were', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTSMALL' => 10_000, 'FTA' => null]);
    $resolve = app(ResolveAttentionItem::class);
    $paid = ratPlan($staff, 'SITEB000000000000000000001');
    app(ConfirmPayment::class)->handle($staff, $paid->ulid, $paid->amountVnd, 'FTPAID', now());
    $new = ratPlan($staff);

    expect(ratRefusal(fn () => $resolve->move($staff, ratItem('FTA'), $old->ulid, now()))?->reason)->toBe(CheckoutRefused::MOVE_SAME_ORDER)
        ->and(ratRefusal(fn () => $resolve->move($staff, ratItem('FTSMALL'), $new->ulid, now()))?->reason)->toBe(CheckoutRefused::UNDERPAID)
        ->and(ratRefusal(fn () => $resolve->move($staff, ratItem('FTA'), $paid->ulid, now()))?->reason)->toBe(CheckoutRefused::REFERENCE_WAITING)
        ->and(ratRefusal(fn () => $resolve->move($staff, ratItem('FTA'), (string) Str::ulid(), now()))?->reason)->toBe(CheckoutRefused::CHECKOUT_NOT_FOUND);

    expect(DB::table('billing_checkouts')->where('ulid', $new->ulid)->value('status'))->toBe('open')
        ->and(DB::table('billing_checkouts')->where('ulid', $paid->ulid)->value('gateway_ref'))->toBe('FTPAID')
        ->and(DB::table('billing_attention_items')->whereNotNull('resolved_at')->count())->toBe(0)
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => null, 'at' => false]);
});

it('moves a transfer to no order due less than it, chosen or named by its reference', function (): void {
    $staff = ratStaff();
    $first = ratPlan($staff);
    $big = $first->amountVnd + 50_000;
    $old = ratCancelledWith($staff, ['FTBIG' => $big], $first);
    $new = ratPlan($staff);

    expect(ratRefusal(fn () => app(ResolveAttentionItem::class)->move($staff, ratItem('FTBIG'), $new->ulid, now()))?->reason)->toBe(CheckoutRefused::REFERENCE_WAITING)
        ->and(ratRefusal(fn () => app(ConfirmPayment::class)->handle($staff, $new->ulid, $big, 'FTBIG', now()))?->reason)->toBe(CheckoutRefused::REFERENCE_WAITING)
        ->and((array) DB::table('billing_checkouts')->where('ulid', $new->ulid)->first(['status', 'gateway_ref']))->toBe(['status' => 'open', 'gateway_ref' => null])
        ->and(ratResolved('FTBIG')['at'])->toBeFalse()
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => null, 'at' => false]);
});

it('refuses, writing nothing, a move whose transfer was recorded on an order after the first read; the next click moves it and settles that order', function (): void {
    $staff = ratStaff();
    $old = ratPlan($staff);
    app(CancelCheckout::class)->handle($staff, $old->ulid);
    $new = ratPlan($staff);
    $recorded = false;
    // the first read is made outside the transaction: the transfer is recorded on the cancelled order right after it
    DB::listen(function ($query) use (&$recorded, $old, $new, $staff): void {
        if (! $recorded && str_contains($query->sql, 'left join subscriptions s on s.id = c.subscription_id')) {
            $recorded = true;
            $admin = DB::connection('pgsql_admin');
            $admin->table('billing_checkouts')->where('ulid', $old->ulid)->update(['attention' => 'paid_cancelled']);
            $admin->table('billing_attention_items')->insert([
                'ulid' => (string) Str::ulid(), 'checkout_id' => $admin->table('billing_checkouts')->where('ulid', $old->ulid)->value('id'),
                'kind' => 'transfer', 'gateway' => 'self', 'received_vnd' => $new->amountVnd, 'bank_ref' => 'FTLATE', 'created_by' => $staff->id,
            ]);
        }
    });

    $refused = ratRefusal(fn () => app(ConfirmPayment::class)->handle($staff, $new->ulid, $new->amountVnd, 'FTLATE', now()));

    expect($recorded)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::NOT_APPLIED)
        ->and(DB::table('billing_checkouts')->where('ulid', $new->ulid)->value('status'))->toBe('open')
        ->and(ratResolved('FTLATE')['resolution'])->toBeNull();

    expect(app(ConfirmPayment::class)->handle($staff, $new->ulid, $new->amountVnd, 'FTLATE', now())->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(ratResolved('FTLATE')['resolution'])->toBe('moved')
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => $staff->id, 'at' => true]);
});

it('needs a staff note to pay with a transfer staff dismissed as recorded by mistake', function (): void {
    $staff = ratStaff();
    ratCancelledWith($staff, ['FTDROP' => null]);
    app(ResolveAttentionItem::class)->dismiss($staff, ratItem('FTDROP'), 'Ghi nhầm đơn');
    $new = ratPlan($staff);

    expect(ratRefusal(fn () => app(ConfirmPayment::class)->handle($staff, $new->ulid, $new->amountVnd, 'FTDROP', now()))?->reason)->toBe(CheckoutRefused::REFERENCE_DISMISSED)
        ->and(ratRefusal(fn () => app(ResolveAttentionItem::class)->move($staff, ratItem('FTDROP'), $new->ulid, now(), 'Chuyển'))?->reason)->toBe(CheckoutRefused::ALREADY_RESOLVED)
        ->and(DB::table('billing_checkouts')->where('ulid', $new->ulid)->value('status'))->toBe('open');

    expect(app(ConfirmPayment::class)->handle($staff, $new->ulid, $new->amountVnd, 'FTDROP', now(), 'Khách chuyển lại đúng đơn')->result)->toBe(ConfirmedPayment::APPLIED);
});

it('leaves missing invoice details to the invoice step, and answers an unknown item plainly', function (): void {
    $staff = ratStaff();
    $opened = ratPlan($staff);
    DB::connection('pgsql_admin')->table('billing_accounts')->update(['buyer_name' => "\u{0001}"]);
    app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTBUYER', now());
    $item = (string) DB::table('billing_attention_items')->where('kind', 'buyer_details')->value('ulid');
    $other = ratPlan($staff, 'SITEB000000000000000000001');

    expect(ratRefusal(fn () => app(ResolveAttentionItem::class)->refund($staff, $item))?->reason)->toBe(CheckoutRefused::NOT_A_TRANSFER)
        ->and(ratRefusal(fn () => app(ResolveAttentionItem::class)->dismiss($staff, $item, 'Đã sửa'))?->reason)->toBe(CheckoutRefused::NOT_A_TRANSFER)
        ->and(ratRefusal(fn () => app(ResolveAttentionItem::class)->move($staff, $item, $other->ulid, now()))?->reason)->toBe(CheckoutRefused::NOT_A_TRANSFER)
        ->and(ratRefusal(fn () => app(ResolveAttentionItem::class)->refund($staff, (string) Str::ulid()))?->reason)->toBe(CheckoutRefused::ITEM_NOT_FOUND)
        ->and(DB::table('billing_attention_items')->where('ulid', $item)->value('resolved_at'))->toBeNull();
});

it('refuses to move money received through a gateway that records its payments itself to an order paid here', function (): void {
    $staff = ratStaff();
    $target = ratPlan($staff);
    $line = (int) DB::table('billing_items')->insertGetId(['code' => 'rat.whmcs', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $source = DB::transaction(function () use ($line): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'WHMCS00002', 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service', 'net_vnd' => 100_000,
            'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'whmcs', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $line, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    DB::table('billing_checkouts')->where('id', $source)->update(['status' => 'cancelled']);
    DB::table('billing_checkouts')->where('id', $source)->update(['attention' => 'paid_cancelled']);
    DB::table('billing_attention_items')->insert([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $source, 'kind' => 'transfer', 'gateway' => 'whmcs',
        'received_vnd' => $target->amountVnd, 'bank_ref' => 'WHMCSPAY1', 'created_by' => $staff->id,
    ]);

    expect(ratRefusal(fn () => app(ResolveAttentionItem::class)->move($staff, ratItem('WHMCSPAY1'), $target->ulid, now()))?->reason)->toBe(CheckoutRefused::PAID_THROUGH_GATEWAY)
        ->and(DB::table('billing_checkouts')->where('ulid', $target->ulid)->first(['status', 'gateway_ref']))->toEqual((object) ['status' => 'open', 'gateway_ref' => null])
        ->and(ratResolved('WHMCSPAY1')['resolution'])->toBeNull();
});

it('resolves an over-payment as refunded, once, with who and when and the excess in the Audit line', function (): void {
    $staff = ratStaff();
    $opened = ratPlan($staff);
    app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd + 50_000, 'FTOVER', now());

    expect(app(ResolveAttention::class)->handle($staff, $opened->ulid, 'Đã hoàn 50.000 đ'))->toBe('overpaid')
        ->and(ratAttention($opened))->toBe(['attention' => 'overpaid', 'by' => $staff->id, 'at' => true])
        ->and(ratAudits('billing.checkout.attention_resolved'))->toEqual([[
            'checkout' => $opened->ulid, 'code' => $opened->code, 'attention' => 'overpaid', 'resolution' => 'refunded', 'excess_vnd' => 50_000,
            'note' => 'Đã hoàn 50.000 đ',
        ]]);

    $at = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('attention_resolved_at');
    expect(ratRefusal(fn () => app(ResolveAttention::class)->handle(ratStaff(), $opened->ulid))?->reason)->toBe(CheckoutRefused::ALREADY_RESOLVED)
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('attention_resolved_at'))->toBe($at)
        ->and(ratAttention($opened)['by'])->toBe($staff->id)
        ->and(count(ratAudits('billing.checkout.attention_resolved')))->toBe(1);
});

it('refuses an order with nothing waiting, or a cancelled order whose transfers still wait; settles one whose transfers were all resolved', function (): void {
    $staff = ratStaff();
    $old = ratCancelledWith($staff, ['FTA' => null]);
    $plain = ratPlan($staff, 'SITEB000000000000000000001');

    expect(ratRefusal(fn () => app(ResolveAttention::class)->handle($staff, $plain->ulid))?->reason)->toBe(CheckoutRefused::NOTHING_TO_RESOLVE)
        ->and(ratRefusal(fn () => app(ResolveAttention::class)->handle($staff, $old->ulid))?->reason)->toBe(CheckoutRefused::TRANSFERS_WAITING)
        ->and(ratRefusal(fn () => app(ResolveAttention::class)->handle($staff, (string) Str::ulid()))?->reason)->toBe(CheckoutRefused::CHECKOUT_NOT_FOUND)
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => null, 'at' => false]);

    // a transfer resolved before its order's attention followed it (written by hand, as a move did before)
    DB::table('billing_attention_items')->where('bank_ref', 'FTA')->update(['resolution' => 'refunded', 'resolved_by' => $staff->id]);

    expect(app(ResolveAttention::class)->handle($staff, $old->ulid))->toBe('paid_cancelled')
        ->and(ratAttention($old))->toBe(['attention' => 'paid_cancelled', 'by' => $staff->id, 'at' => true])
        ->and(ratAudits('billing.checkout.attention_resolved')[0]['resolution'])->toBe('settled');
});
