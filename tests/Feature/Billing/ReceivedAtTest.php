<?php

use App\Modules\Billing\Actions\ApplyPaidCheckout;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\FakeBillingGateway;

/*
 * The bank's received time staff type when confirming a transfer (ConfirmPayment, «Thời điểm nhận tiền»):
 * kept as the checkout's payment time (paid_at), bounded by now and by the minute the order the money was
 * sent for was opened, and read by every "paid in time" rule instead of the confirm clock: a plan change whose
 * money came in its time to pay applies however late staff confirm it, while the platform has not cancelled
 * it (ExpireBilling's days of grace); one whose money came in after it waits for staff. Run with the tenant
 * assertion strict, on the starting catalog with lpk, biz and ind open, a bank account and the customer's
 * invoice details. An order's opening and deadline are frozen, so they are planted back in time with the
 * checks switched off (privileged role only).
 */

const RCV_RETURN = 'https://a.test/admin/thanh-toan';

const RCV_SITE = 'SITEA000000000000000000001';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    rcvReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
});

afterEach(function (): void {
    rcvReset();
});

function rcvReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function rcvStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function rcvItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** Website 1's ready plan biz running monthly, 5 days into its period (its ends an hour past whole days); its id. */
/** Website 1 on biz, monthly, active, its period ending in $endsIn days (and an hour); its id. */
function rcvRunning(int $endsIn = 25): int
{
    $price = (int) DB::table('billing_item_prices')->where('item_id', rcvItem('plan.biz'))->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->orderByDesc('id')->value('id');

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rcvItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $price, 'status' => 'active',
        'current_period_start' => DB::raw("now() - make_interval(days => 30 - {$endsIn}) + interval '1 hour'"),
        'current_period_end' => DB::raw("now() + make_interval(days => {$endsIn}) + interval '1 hour'"),
    ]);
}

/** Website 1 asking now to move up from biz to ind (its time to pay: 3 days from now). */
function rcvChange(User $staff): OpenedCheckout
{
    return app(ChangeSitePlan::class)->plan($staff, RCV_SITE, 'plan.ind', RCV_RETURN);
}

/** A first plan biz for website 1, opened by staff and waiting for payment. */
function rcvPlan(User $staff): OpenedCheckout
{
    return app(OpenCheckout::class)->plan($staff, RCV_SITE, 'plan.biz', 'monthly', RCV_RETURN);
}

/** Checkout $ulid opened, and given its deadline, $back (an SQL interval) earlier. */
function rcvShift(string $ulid, string $back): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $back): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update('update billing_checkouts set created_at = created_at - ?::interval, expires_at = expires_at - ?::interval where ulid = ?', [$back, $back, $ulid]);
    });
}

/** @return array{id: int, status: string, attention: string|null, created: CarbonImmutable, expires: CarbonImmutable, paid: CarbonImmutable|null, applied: CarbonImmutable|null} */
function rcvCheckout(string $ulid): array
{
    $c = DB::table('billing_checkouts')->where('ulid', $ulid)->first(['id', 'status', 'attention', 'created_at', 'expires_at', 'paid_at', 'applied_at']);

    return ['id' => (int) $c->id, 'status' => $c->status, 'attention' => $c->attention, 'created' => CarbonImmutable::parse($c->created_at),
        'expires' => CarbonImmutable::parse($c->expires_at), 'paid' => $c->paid_at === null ? null : CarbonImmutable::parse($c->paid_at),
        'applied' => $c->applied_at === null ? null : CarbonImmutable::parse($c->applied_at)];
}

/** The reason $run is refused with; null when it goes through. */
function rcvRefusal(Closure $run): ?CheckoutRefused
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e;
    }

    return null;
}

/** @return list<array<string, mixed>> the Audit lines of $action, oldest first */
function rcvAudits(string $action): array
{
    return DB::table('audit_logs')->where('action', $action)->orderBy('id')->pluck('meta')
        ->map(fn ($meta): array => json_decode((string) $meta, true))->all();
}

it('applies a plan change whose money came in its time to pay though staff confirm it days later, after it expired, keeping the bank\'s time as the payment time', function (): void {
    $staff = rcvStaff();
    $sub = rcvRunning();
    $opened = rcvChange($staff);
    // opened four days ago: its three days to pay ended yesterday, and the expiry run marked it expired
    rcvShift($opened->ulid, '4 days');
    expect(app(ExpireBilling::class)->checkouts())->toBe(1);
    $before = rcvCheckout($opened->ulid);
    $received = $before['expires']->subHours(2);

    expect($before['status'])->toBe('expired')
        ->and(ApplyPaidCheckout::changeStillFits($before['id'], $sub, CarbonImmutable::now()))->toBeFalse()
        ->and(ApplyPaidCheckout::changeStillFits($before['id'], $sub, $received))->toBeTrue()
        ->and(ApplyPaidCheckout::changeStillFits($before['id'], $sub, $before['expires']))->toBeTrue();

    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVWEEKEND', $received);
    $after = rcvCheckout($opened->ulid);

    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and($after['status'])->toBe('paid')
        ->and($after['paid']?->equalTo($received))->toBeTrue()
        ->and($after['applied']?->greaterThan($after['expires']))->toBeTrue()
        ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.ind'))
        ->and(DB::table('billing_attention_items')->count())->toBe(0)
        ->and(CarbonImmutable::parse(rcvAudits('billing.checkout.paid')[0]['received_at'])->equalTo($received))->toBeTrue();
});

it('records for staff, applying nothing, a plan change whose money came in after its time to pay, however soon staff confirm it', function (): void {
    $staff = rcvStaff();
    $sub = rcvRunning();
    $opened = rcvChange($staff);
    rcvShift($opened->ulid, '4 days');
    $received = rcvCheckout($opened->ulid)['expires']->addMinute();

    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVLATE', $received);

    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(rcvCheckout($opened->ulid)['status'])->toBe('open')
        ->and(rcvCheckout($opened->ulid)['paid'])->toBeNull()
        ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.biz'))
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FTRCVLATE')
        ->and(rcvAudits('billing.checkout.transfer_recorded')[0]['why'])->toBe('changed')
        ->and(CarbonImmutable::parse(rcvAudits('billing.checkout.transfer_recorded')[0]['received_at'])->equalTo($received))->toBeTrue();
});

it('lets money received in time wait for staff once the platform cancelled the change for lack of a confirm within its days of grace', function (): void {
    $staff = rcvStaff();
    $sub = rcvRunning();
    $opened = rcvChange($staff);
    // its time to pay ended more than LATE_DAYS ago
    rcvShift($opened->ulid, (3 + ExpireBilling::LATE_DAYS + 1).' days');
    expect(app(ExpireBilling::class)->changeCheckouts())->toBe(1);
    $received = rcvCheckout($opened->ulid)['expires']->subHour();

    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVGRACE', $received);

    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(rcvCheckout($opened->ulid))->toMatchArray(['status' => 'cancelled', 'attention' => 'paid_cancelled', 'paid' => null])
        ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.biz'))
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FTRCVGRACE');
});

/** The renewal pass, with checkout switched on (the platform opens no order while it is off). */
function rcvRenew(): void
{
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    expect(Artisan::call('billing:renew'))->toBe(0);
}

/** @return list<string> subscription $sub's renewal orders' statuses, oldest first */
function rcvRenewals(int $sub): array
{
    return DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->orderBy('id')->pluck('status')->all();
}

it('opens the renewal beside a change in its days of grace, and the change paid in time first cancels the renewal', function (int $late, bool $applies): void {
    $gateway = FakeBillingGateway::install();
    $staff = rcvStaff();
    // the period ends in five days: its renewal is due
    $sub = rcvRunning(5);
    $opened = rcvChange($staff);
    // its three days to pay ended $late days ago, and nothing marked it expired yet
    rcvShift($opened->ulid, (3 + $late).' days');
    $received = rcvCheckout($opened->ulid)['expires']->subHour();

    rcvRenew();
    $renewals = rcvRenewals($sub);
    $renewal = (string) DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->value('ulid');
    $left = rcvCheckout($opened->ulid)['status'];
    $toldBefore = $gateway->cancelled();
    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVRENEW', $received);

    expect($renewals)->toBe(['open']);
    if ($applies) {
        // left waiting for ExpireBilling, expired so that the renewal is the one open checkout; the gateway
        // told, after the commit, of the renewal the change cancelled and of nothing else
        expect($left)->toBe('expired')
            ->and($done->result)->toBe(ConfirmedPayment::APPLIED)
            ->and($gateway->cancelled())->toBe([$renewal])
            ->and(rcvCheckout($opened->ulid)['status'])->toBe('paid')
            ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.ind'))
            ->and(rcvRenewals($sub))->toBe(['cancelled'])
            ->and(array_column(rcvAudits('billing.checkout.replaced'), 'was'))->toBe(['open'])
            ->and(DB::table('billing_attention_items')->count())->toBe(0);
        // the next pass opens the renewal again, at the plan the change moved to
        rcvRenew();
        expect(rcvRenewals($sub))->toBe(['cancelled', 'open'])
            ->and((int) DB::table('billing_checkout_lines as l')->join('billing_checkouts as c', 'c.id', '=', 'l.checkout_id')
                ->where('c.subscription_id', $sub)->where('c.purpose', 'renew')->where('c.status', 'open')->value('l.item_id'))->toBe(rcvItem('plan.ind'));
    } else {
        // past its days of grace: replaced by the renewal, its money waits for staff, the gateway told of
        // nothing more by the confirm
        expect($left)->toBe('cancelled')
            ->and($done->result)->toBe(ConfirmedPayment::RECORDED)
            ->and($gateway->cancelled())->toBe($toldBefore)
            ->and($gateway->cancelled())->not->toContain($renewal)
            ->and(rcvCheckout($opened->ulid))->toMatchArray(['status' => 'cancelled', 'attention' => 'paid_cancelled', 'paid' => null])
            ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.biz'))
            ->and(rcvRenewals($sub))->toBe(['open'])
            ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FTRCVRENEW');
    }
})->with([
    'two days after its time to pay' => [2, true],
    'eight days after its time to pay' => [8, false],
]);

it('sends the money of a change in its days of grace to staff once the renewal opened beside it was paid first, the plan unchanged', function (): void {
    $gateway = FakeBillingGateway::install();
    $staff = rcvStaff();
    $sub = rcvRunning(5);
    $opened = rcvChange($staff);
    // its time to pay ended two days ago
    rcvShift($opened->ulid, '5 days');
    $received = rcvCheckout($opened->ulid)['expires']->subHour();
    rcvRenew();
    $renewal = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->first(['ulid', 'amount_vnd']);

    $first = app(ConfirmPayment::class)->handle($staff, $renewal->ulid, (int) $renewal->amount_vnd, 'FTRCVRENEWPAID', CarbonImmutable::now());
    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVLATER', $received);

    expect($first->result)->toBe(ConfirmedPayment::APPLIED)
        ->and($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(rcvCheckout($opened->ulid))->toMatchArray(['status' => 'expired', 'paid' => null])
        ->and(rcvRenewals($sub))->toBe(['paid'])
        ->and($gateway->cancelled())->toBe([])
        ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.biz'))
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FTRCVLATER')
        ->and(array_column(rcvAudits('billing.checkout.transfer_recorded'), 'why'))->toBe(['changed']);
});

it('lets the customer\'s new change replace one in its days of grace at once, the money for the old one then waiting for staff', function (int $late): void {
    $staff = rcvStaff();
    $sub = rcvRunning();
    $opened = rcvChange($staff);
    rcvShift($opened->ulid, (3 + $late).' days');
    $received = rcvCheckout($opened->ulid)['expires']->subHour();

    $second = rcvChange($staff);
    $gateway = FakeBillingGateway::install();
    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVSECOND', $received);

    expect(rcvCheckout($second->ulid)['status'])->toBe('open')
        ->and($gateway->cancelled())->toBe([])
        ->and(DB::table('billing_checkouts')->where('status', 'open')->count())->toBe(1)
        ->and($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(rcvCheckout($opened->ulid))->toMatchArray(['status' => 'cancelled', 'attention' => 'paid_cancelled', 'paid' => null])
        ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.biz'))
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FTRCVSECOND');
})->with([
    'two days after its time to pay' => [2],
    'eight days after its time to pay' => [8],
]);

it('opens the owed renewal beside a change in its days of grace whose period ended, the change\'s money then waiting for staff', function (): void {
    $staff = rcvStaff();
    // the period ends in two days: the change can be paid until a day before
    $sub = rcvRunning(2);
    $opened = rcvChange($staff);
    // three days on: the change's time to pay ended two days ago (in its grace), and the period yesterday
    rcvShift($opened->ulid, '3 days');
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($opened, $sub): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update(<<<'SQL'
            update billing_checkouts set composition = jsonb_set(composition, '{period,end}',
                to_jsonb(((composition->'period'->>'end')::timestamptz - interval '3 days')::text)) where ulid = ?
            SQL, [$opened->ulid]);
        $admin->update("update subscriptions set current_period_start = current_period_start - interval '3 days', current_period_end = current_period_end - interval '3 days' where id = ?", [$sub]);
    });
    expect(Artisan::call('billing:roll'))->toBe(0)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('past_due');
    $received = rcvCheckout($opened->ulid)['expires']->subHour();

    rcvRenew();
    $gateway = FakeBillingGateway::install();
    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVOWED', $received);

    expect(rcvRenewals($sub))->toBe(['open'])
        ->and($gateway->cancelled())->toBe([])
        ->and($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(rcvCheckout($opened->ulid))->toMatchArray(['status' => 'expired', 'paid' => null])
        ->and((int) DB::table('subscriptions')->where('id', $sub)->value('item_id'))->toBe(rcvItem('plan.biz'))
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FTRCVOWED');
});

it('records the transfer of the renewal a change paid in time cancelled as money paid for a cancelled order, the plan and period unchanged', function (): void {
    $gateway = FakeBillingGateway::install();
    $staff = rcvStaff();
    $sub = rcvRunning(5);
    $opened = rcvChange($staff);
    // its time to pay ended two days ago
    rcvShift($opened->ulid, '5 days');
    $received = rcvCheckout($opened->ulid)['expires']->subHour();
    rcvRenew();
    $renewal = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);
    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVCHANGE', $received)->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(rcvRenewals($sub))->toBe(['cancelled']);
    $period = DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id', 'status', 'current_period_start', 'current_period_end']);
    $told = $gateway->cancelled();

    $done = app(ConfirmPayment::class)->handle($staff, $renewal->ulid, (int) $renewal->amount_vnd, 'FTRCVRENEWLATE', CarbonImmutable::now());

    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(rcvCheckout($renewal->ulid))->toMatchArray(['status' => 'cancelled', 'attention' => 'paid_cancelled', 'paid' => null, 'applied' => null])
        ->and($item = DB::table('billing_attention_items')->where('kind', 'transfer')->sole(['checkout_id', 'bank_ref', 'received_vnd', 'resolved_at']))->not->toBeNull()
        ->and([(int) $item->checkout_id, $item->bank_ref, (int) $item->received_vnd, $item->resolved_at])
        ->toBe([rcvCheckout($renewal->ulid)['id'], 'FTRCVRENEWLATE', (int) $renewal->amount_vnd, null])
        ->and(array_column(rcvAudits('billing.checkout.transfer_recorded'), 'why'))->toBe(['cancelled'])
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id', 'status', 'current_period_start', 'current_period_end']))->toEqual($period)
        ->and((int) $period->item_id)->toBe(rcvItem('plan.ind'))
        ->and(rcvAudits('billing.subscription.renewal_paid'))->toBe([])
        ->and($gateway->cancelled())->toBe($told);
});

it('rolls a paid renewal while a change to the custom plan waits expired in its days of grace, its staged set left waiting, its money then waiting for staff', function (): void {
    $staff = rcvStaff();
    $sub = rcvRunning(5);
    $opened = app(ChangeSitePlan::class)->composition($staff, RCV_SITE, ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.lang' => 1], RCV_RETURN);
    $staged = DB::table('subscription_item_sets')->where('subscription_id', $sub)->sole(['id', 'state', 'checkout_id']);
    // its time to pay ended two days ago
    rcvShift($opened->ulid, '5 days');
    $received = rcvCheckout($opened->ulid)['expires']->subHour();
    rcvRenew();
    $renewal = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);
    expect(app(ConfirmPayment::class)->handle($staff, $renewal->ulid, (int) $renewal->amount_vnd, 'FTRCVROLLED', CarbonImmutable::now())->result)
        ->toBe(ConfirmedPayment::APPLIED);
    // time passes to a minute after the period's end: the renewal and the change priced for it follow it
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($opened, $sub): void {
        $admin->statement('set local session_replication_role = replica');
        $shift = (string) $admin->scalar("select (current_period_end - (now() - interval '1 minute'))::text from subscriptions where id = ?", [$sub]);
        $admin->update('update subscriptions set current_period_start = current_period_start - ?::interval, current_period_end = current_period_end - ?::interval where id = ?', [$shift, $shift, $sub]);
        $admin->update(<<<'SQL'
            update billing_checkouts set composition = jsonb_set(composition, '{renewal,from}',
                to_jsonb(to_char(((composition->'renewal'->>'from')::timestamptz - ?::interval) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')))
            where subscription_id = ? and purpose = 'renew'
            SQL, [$shift, $sub]);
        $admin->update(<<<'SQL'
            update billing_checkouts set composition = jsonb_set(composition, '{period,end}',
                to_jsonb(to_char(((composition->'period'->>'end')::timestamptz - ?::interval) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')))
            where ulid = ?
            SQL, [$shift, $opened->ulid]);
    });
    $end = CarbonImmutable::parse((string) DB::table('subscriptions')->where('id', $sub)->value('current_period_end'));
    expect(RenewalCheckouts::nextPaid($sub))->toBeTrue();

    expect(Artisan::call('billing:roll'))->toBe(0);
    $rolled = DB::table('subscriptions')->where('id', $sub)->first(['status', 'item_id', 'current_period_start', 'current_period_end']);
    $changeId = rcvCheckout($opened->ulid)['id'];

    expect(rcvAudits('billing.subscription.renewed'))->toHaveCount(1)
        ->and($rolled->status)->toBe('active')
        ->and((int) $rolled->item_id)->toBe(rcvItem('plan.biz'))
        ->and(CarbonImmutable::parse($rolled->current_period_start)->equalTo($end))->toBeTrue()
        ->and(CarbonImmutable::parse($rolled->current_period_end)->greaterThan($end))->toBeTrue()
        // the staged set waits on, the change it waits on still payable (open or expired, the database's rule)
        ->and(rcvCheckout($opened->ulid)['status'])->toBe('expired')
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->sole(['id', 'state', 'checkout_id']))->toEqual($staged)
        ->and([$staged->state, (int) $staged->checkout_id])->toBe(['staged', $changeId])
        // the next period paid no longer stands between the change and its payment: the period it was priced for has
        ->and(RenewalCheckouts::nextPaid($sub))->toBeFalse()
        ->and(ApplyPaidCheckout::changeStillFits($changeId, $sub, $received))->toBeFalse();

    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVAFTERROLL', $received);

    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(rcvCheckout($opened->ulid))->toMatchArray(['status' => 'expired', 'paid' => null])
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['status', 'item_id', 'current_period_start', 'current_period_end']))->toEqual($rolled)
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->sole(['id', 'state', 'checkout_id']))->toEqual($staged)
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FTRCVAFTERROLL')
        ->and(array_column(rcvAudits('billing.checkout.transfer_recorded'), 'why'))->toBe(['changed']);
});

it('refuses a received time after now, or before the minute the order was opened, writing nothing, and takes one from that minute', function (): void {
    $staff = rcvStaff();
    $opened = rcvPlan($staff);
    rcvShift($opened->ulid, '1 hour');
    $minute = rcvCheckout($opened->ulid)['created']->startOfMinute();
    $confirm = fn (CarbonImmutable $at) => app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVBOUND', $at);

    $future = rcvRefusal(fn () => $confirm(CarbonImmutable::now()->addMinutes(2)));
    $early = rcvRefusal(fn () => $confirm($minute->subSecond()));

    expect($future?->reason)->toBe(CheckoutRefused::RECEIVED_IN_FUTURE)
        ->and($early?->reason)->toBe(CheckoutRefused::RECEIVED_BEFORE_ORDER)
        ->and(rcvRefusal(fn () => $confirm($minute->subDay()))?->reason)->toBe(CheckoutRefused::RECEIVED_BEFORE_ORDER)
        ->and($future?->text())->not->toBe('billing.refusal.received_in_future')
        ->and($early?->text())->not->toBe('billing.refusal.received_before_order')
        ->and(rcvCheckout($opened->ulid))->toMatchArray(['status' => 'open', 'paid' => null, 'applied' => null])
        ->and(DB::table('billing_attention_items')->count())->toBe(0)
        ->and(rcvAudits('billing.checkout.paid'))->toBe([])
        ->and($confirm($minute)->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(rcvCheckout($opened->ulid)['paid']?->equalTo($minute))->toBeTrue()
        ->and(DB::table('subscriptions')->where('site_id', 1)->value('status'))->toBe('active');
});

it('refuses a received time before the order also when the money only waits for staff, recording nothing', function (): void {
    $staff = rcvStaff();
    $opened = rcvPlan($staff);
    app(CancelCheckout::class)->handle($staff, $opened->ulid);
    $minute = rcvCheckout($opened->ulid)['created']->startOfMinute();

    expect(rcvRefusal(fn () => app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTRCVGONE', $minute->subMinute()))?->reason)
        ->toBe(CheckoutRefused::RECEIVED_BEFORE_ORDER)
        ->and(rcvCheckout($opened->ulid)['attention'])->toBeNull()
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('moves a transfer that came in before the order it moves to was opened, bounded by the order it was sent for', function (): void {
    $staff = rcvStaff();
    $old = rcvPlan($staff);
    rcvShift($old->ulid, '2 hours');
    $oldMinute = rcvCheckout($old->ulid)['created']->startOfMinute();
    app(CancelCheckout::class)->handle($staff, $old->ulid);
    $received = $oldMinute->addMinutes(5);
    expect(app(ConfirmPayment::class)->handle($staff, $old->ulid, $old->amountVnd, 'FTRCVMOVE', $received)->result)->toBe(ConfirmedPayment::RECORDED);
    $new = rcvPlan($staff);
    $item = (string) DB::table('billing_attention_items')->where('bank_ref', 'FTRCVMOVE')->value('ulid');
    $move = fn (CarbonImmutable $at) => app(ResolveAttentionItem::class)->move($staff, $item, $new->ulid, $at, 'Khách nhờ chuyển sang đơn mới');

    expect($received->lessThan(rcvCheckout($new->ulid)['created']->startOfMinute()))->toBeTrue()
        ->and(rcvRefusal(fn () => $move($oldMinute->subSecond()))?->reason)->toBe(CheckoutRefused::RECEIVED_BEFORE_ORDER)
        ->and(rcvRefusal(fn () => $move(CarbonImmutable::now()->addHour()))?->reason)->toBe(CheckoutRefused::RECEIVED_IN_FUTURE)
        ->and(DB::table('billing_attention_items')->where('ulid', $item)->value('resolution'))->toBeNull()
        ->and($move($received)->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(rcvCheckout($new->ulid)['status'])->toBe('paid')
        ->and(rcvCheckout($new->ulid)['paid']?->equalTo($received))->toBeTrue()
        ->and(DB::table('billing_attention_items')->where('ulid', $item)->value('resolution'))->toBe('moved');
});
