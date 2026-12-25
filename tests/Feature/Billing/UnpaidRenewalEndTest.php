<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\CancelSubscription;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Actions\RollPeriod;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Notifications\PlanEnding;
use App\Modules\Billing\Notifications\PlanPastDue;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OwedRenewal;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\NotificationFake;

/*
 * A plan whose renewal stays unpaid (billing:roll, RollPeriod): when it falls past due and its customer can
 * pay the renewal, a day is promised and told by mail and reminded once three days before. It ends `expired`
 * the days staff have to confirm a transfer after that day (ExpireBilling::LATE_DAYS), the website back on its
 * customer's plan with everything it holds, and never without a mail that named the day at least three days
 * before it. A payment before the end wins. A plan whose customer cannot pay from that day on, or has paid
 * something staff must settle, is not ended: the promise is taken back, the command names it, and a new day is
 * promised once it can be paid. The clock is the database's, so time passes by moving the rows back (ureAge()).
 */

const URE_SITE = 'SITEA000000000000000000001';

beforeEach(function (): void {
    ureReset();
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
    ureCheckout(true);
    Notification::fake();
});

afterEach(function (): void {
    ureReset();
});

function ureReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function ureCheckout(bool $on): void
{
    DB::table('platform_settings')->upsert(
        [['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now()]],
        ['group_name', 'key'], ['value', 'updated_at'],
    );
}

function ureStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function urePlan(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('plan_id');
}

/** Runs $work on the privileged connection with the guards off, as time passing or a planted state would leave the rows. */
function urePlanted(Closure $work): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($work): void {
        $admin->statement('set local session_replication_role = replica');
        $work($admin);
    });
}

/** Website $site on plan.biz, active, its month ending in 5 days; its subscription id. */
function ureRunning(int $site = 1, array $with = []): int
{
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update(['plan_id' => urePlan('plan.biz')]);

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'status' => 'active',
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')
            ->whereNull('cancelled_at')->orderByDesc('effective_from')->orderByDesc('id')->value('id'),
        'current_period_start' => DB::raw("now() - interval '26 days'"), 'current_period_end' => DB::raw("now() + interval '5 days'"),
        ...$with,
    ]);
}

/** $interval passes for subscription $sub: its period, its promised day and its orders lie that much further back. */
function ureAge(int $sub, string $interval): void
{
    urePlanted(function ($admin) use ($sub, $interval): void {
        $old = $admin->scalar('select current_period_end from subscriptions where id = ?', [$sub]);
        $admin->update(<<<'SQL'
            update subscriptions
            set current_period_start = current_period_start - ?::interval, current_period_end = current_period_end - ?::interval,
                ends_unpaid_at = ends_unpaid_at - ?::interval, ending_reminded_at = ending_reminded_at - ?::interval
            where id = ?
            SQL, [$interval, $interval, $interval, $interval, $sub]);
        $admin->update(<<<'SQL'
            update billing_checkouts c
            set created_at = c.created_at - ?::interval, expires_at = c.expires_at - ?::interval,
                composition = case when (c.composition->'renewal'->>'from')::timestamptz = ?::timestamptz
                    then jsonb_set(c.composition, '{renewal,from}', to_jsonb(to_char(s.current_period_end at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')))
                    else c.composition end
            from subscriptions s
            where s.id = c.subscription_id and c.subscription_id = ?
            SQL, [$interval, $interval, $old, $sub]);
    });
}

/** Website 1's plan with its renewal opened in time and its period over a minute ago, not rolled yet; its subscription id. */
function ureLapsed(array $with = []): int
{
    $sub = ureRunning(with: $with);
    expect(app(OpenRenewal::class)->handle($sub))->not->toBeNull();
    ureAge($sub, '5 days 1 minute');

    return $sub;
}

/** Subscription $sub's newest renewal order (ulid, code, amount_vnd, status). */
function ureOrder(int $sub): object
{
    return DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->orderByDesc('id')->first(['id', 'ulid', 'code', 'amount_vnd', 'status']);
}

/** Staff confirm the transfer for $sub's newest renewal order, which the bank received $daysAgo days ago. */
function urePay(User $staff, int $sub, int $daysAgo = 0): string
{
    $order = ureOrder($sub);

    return app(ConfirmPayment::class)->handle($staff, $order->ulid, (int) $order->amount_vnd, 'FTURE'.Str::upper(Str::random(8)), now()->subDays($daysAgo))->result;
}

function ureSub(int $sub): object
{
    return DB::table('subscriptions')->where('id', $sub)->first(['ulid', 'status', 'current_period_end', 'ends_unpaid_at', 'ending_reminded_at']);
}

/** Whether the SQL condition $holds is true of subscription $sub. */
function ureIs(int $sub, string $holds): bool
{
    return (bool) DB::scalar("select coalesce({$holds}, false) from subscriptions where id = ?", [$sub]);
}

/** The roll; what it printed. */
function ureRoll(int $exit = 0): string
{
    expect(Artisan::call('billing:roll'))->toBe($exit);

    return Artisan::output();
}

/** The mails of class $class sent so far, oldest first, as [address, mail text]. */
function ureMails(string $class): array
{
    $sent = [];
    Notification::assertSentOnDemand($class, function (object $mail, array $channels, AnonymousNotifiable $to) use (&$sent): bool {
        // rendered in the mail's own language, as the sender does
        $was = app()->getLocale();
        app()->setLocale($mail->locale);
        $text = $mail->toMail($to);
        app()->setLocale($was);
        $sent[] = [$to->routes['mail'], implode("\n", [$text->subject, ...$text->introLines])];

        return true;
    });

    return $sent;
}

/** The day subscription $sub was promised, as the mails write it on the clock of website 1. */
function ureDay(int $sub): string
{
    return (string) DB::scalar("select to_char(ends_unpaid_at at time zone 'Asia/Ho_Chi_Minh', 'HH24:MI \"ngày\" DD/MM/YYYY') from subscriptions where id = ?", [$sub]);
}

/** A mailer whose queue is down; $levels: the open transactions at each send. */
function ureQueueDown(): NotificationFake
{
    $down = new class extends NotificationFake
    {
        /** @var list<int> */
        public array $levels = [];

        #[Override]
        public function send($notifiables, $notification): void
        {
            $this->levels[] = DB::transactionLevel();

            throw new RuntimeException('the queue is down');
        }
    };
    Notification::swap($down);

    return $down;
}

/** A plan rolled past due and promised its day, never paid: reminded in time, and ended once the staff's days after its day are over. */
function ureUnpaidToItsEnd(int $sub): void
{
    ureAge($sub, '11 days');
    ureRoll();
    expect(ureIs($sub, 'ending_reminded_at is not null'))->toBeTrue();
    ureAge($sub, (RollPeriod::NOTICE_DAYS + ExpireBilling::LATE_DAYS).' days');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('expired');
}

function ureMeta(string $action): array
{
    return json_decode((string) DB::table('audit_logs')->where('action', $action)->orderByDesc('id')->value('meta'), true) ?? [];
}

it('promises, when a plan falls past due, that it ends 14 days after its period, and tells the customer once what to pay, how, by when and that nothing is deleted', function (): void {
    $sub = ureLapsed();
    $order = ureOrder($sub);

    $output = ureRoll();
    $promised = ureSub($sub);
    ureRoll();
    ureRoll();

    $day = ureDay($sub);
    $mails = ureMails(PlanPastDue::class);
    expect($promised->status)->toBe('past_due')
        ->and($output)->toContain('1 past due')
        ->and(ureIs($sub, "ends_unpaid_at = current_period_end + interval '14 days' and ending_reminded_at is null"))->toBeTrue()
        ->and(ureSub($sub))->toEqual($promised)
        ->and($mails)->toHaveCount(1)
        ->and($mails[0][0])->toBe('an@anvinh.test')
        ->and($mails[0][1])->toContain('A (a.test)')
        ->and($mails[0][1])->toContain($order->code)
        ->and($mails[0][1])->toContain(number_format((int) $order->amount_vnd, 0, ',', '.').' ₫')
        ->and($mails[0][1])->toContain('0123456789')
        ->and($mails[0][1])->toContain('Công ty TNHH Bảo Sơn')
        ->and($mails[0][1])->toContain($day.' (GMT+7)')
        ->and($mails[0][1])->toContain('Gói vẫn được giữ với đầy đủ tính năng.')
        ->and($mails[0][1])->toContain('không có nội dung hay dữ liệu nào bị xóa')
        ->and($mails[0][1])->not->toContain($promised->ulid)
        ->and($mails[0][1])->not->toContain('billing.mail')
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.end_promised')->count())->toBe(1)
        ->and(ureMeta('billing.subscription.end_promised'))->toMatchArray(['subscription' => $promised->ulid, 'code' => $order->code]);
    Notification::assertSentOnDemandTimes(PlanEnding::class, 0);
});

it('writes the promised day in the website\'s own time zone', function (): void {
    DB::connection('pgsql_admin')->table('site_settings')->insert(['site_id' => 1, 'group_name' => 'general', 'key' => 'timezone', 'value' => json_encode(['tz' => 'Asia/Tokyo']), 'created_at' => now(), 'updated_at' => now()]);
    $sub = ureLapsed();

    ureRoll();

    $day = (string) DB::scalar("select to_char(ends_unpaid_at at time zone 'Asia/Tokyo', 'HH24:MI \"ngày\" DD/MM/YYYY') from subscriptions where id = ?", [$sub]);
    expect(ureMails(PlanPastDue::class)[0][1])->toContain($day.' (GMT+9)');
});

it('keeps the plan on day 13, reminds once three days before the day, and ends the plan once the days staff have after it are over: the website back on its customer\'s plan with what it holds, its order cancelled', function (): void {
    // room for both websites once this one pays no more: it is not past its customer's limit
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->updateOrInsert(['plan_id' => urePlan('plan.lpk'), 'feature_key' => 'sites.max'], ['value' => '2']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => urePlan('plan.lpk')]);
    $sub = ureLapsed();
    $order = ureOrder($sub);
    $entry = app(Tenancy::class)->enter(1, fn (): int => (int) Entry::query()->create(['type' => 'post', 'status' => 'draft'])->id);
    ureRoll();

    ureAge($sub, '10 days 23 hours');
    ureRoll();
    Notification::assertSentOnDemandTimes(PlanEnding::class, 0);

    ureAge($sub, '1 hour');
    $reminding = ureRoll();
    ureRoll();
    $mails = ureMails(PlanEnding::class);
    expect($mails)->toHaveCount(1)
        ->and($mails[0][0])->toBe('an@anvinh.test')
        ->and($mails[0][1])->toContain($order->code)
        ->and($mails[0][1])->toContain('không có nội dung hay dữ liệu nào bị xóa')
        ->and($reminding)->toContain('1 reminded')
        ->and(ureIs($sub, 'ending_reminded_at is not null'))->toBeTrue();

    ureAge($sub, '2 days');                                                      // day 13
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due')
        ->and(ureOrder($sub)->status)->not->toBe('cancelled');

    ureAge($sub, '1 day');                                                       // day 14, the day told: staff may still confirm
    $locking = [];
    DB::listen(function (QueryExecuted $query) use (&$locking): void {
        if (preg_match('/\bfor\s+(no\s+key\s+)?update\b/i', $query->sql) === 1) {
            $locking[] = $query->sql;
        }
    });
    $told = ureSub($sub);
    ureRoll();
    expect(ureIs($sub, 'ends_unpaid_at <= now()'))->toBeTrue()
        ->and(ureSub($sub))->toEqual($told)
        ->and($locking)->toBe([]);

    ureAge($sub, '6 days 23 hours');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due')
        ->and(ureOrder($sub)->status)->not->toBe('cancelled');

    ureAge($sub, '1 hour');                                                      // day 21
    $promised = strtotime((string) ureSub($sub)->ends_unpaid_at);
    $output = ureRoll();
    $again = ureRoll();

    $ended = ureSub($sub);
    $meta = ureMeta('billing.subscription.expired_unpaid');
    expect([$ended->status, $ended->ends_unpaid_at, $ended->ending_reminded_at])->toBe(['expired', null, null])
        ->and($output)->toContain('1 ended unpaid')
        ->and($again)->toContain('0 ended unpaid')
        ->and(ureOrder($sub)->status)->toBe('cancelled')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(DB::table('tenants')->where('id', 1)->value('plan_id'))
        ->and(app(Tenancy::class)->enter(1, fn (): bool => Entry::query()->whereKey($entry)->exists()))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.expired_unpaid')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.ended')->count())->toBe(0)
        ->and($meta)->toMatchArray(['subscription' => $ended->ulid, 'checkouts_cancelled' => [$order->ulid]])
        ->and(strtotime($meta['promised']))->toBe($promised)
        ->and(strtotime($meta['told_at']))->toBeLessThanOrEqual($promised - RollPeriod::NOTICE_DAYS * 86400 + 60)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse();
    Notification::assertSentOnDemandTimes(PlanPastDue::class, 1);
    Notification::assertSentOnDemandTimes(PlanEnding::class, 1);
});

it('renews a plan paid on its last day, its commitment kept, and carries no promised day into the next period', function (): void {
    $staff = ureStaff();
    $sub = ureLapsed(['commitment_months' => 6, 'commitment_ends_at' => DB::raw("now() + interval '6 months'")]);
    $commitment = DB::table('subscriptions')->where('id', $sub)->first(['commitment_months', 'commitment_ends_at']);
    ureRoll();
    ureAge($sub, '13 days 23 hours');
    ureRoll();

    expect(urePay($staff, $sub))->toBe(ConfirmedPayment::APPLIED);
    ureAge($sub, '2 hours');                                                     // the promised day passes before the next roll
    ureRoll();

    $renewed = ureSub($sub);
    expect([$renewed->status, $renewed->ends_unpaid_at, $renewed->ending_reminded_at])->toBe(['active', null, null])
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['commitment_months', 'commitment_ends_at']))->toEqual($commitment)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(urePlan('plan.biz'))
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.expired_unpaid')->count())->toBe(0);
});

it('renews a plan whose transfer reached the bank before the day and is confirmed in the days staff have after it', function (): void {
    $staff = ureStaff();
    $sub = ureLapsed();
    ureRoll();
    ureAge($sub, '11 days');
    ureRoll();
    ureAge($sub, '9 days');                                                      // six days after the day told
    ureRoll();

    expect(urePay($staff, $sub, daysAgo: 7))->toBe(ConfirmedPayment::APPLIED);
    ureAge($sub, '2 days');                                                      // staff's days are over before the next roll
    ureRoll();

    $renewed = ureSub($sub);
    expect([$renewed->status, $renewed->ends_unpaid_at, $renewed->ending_reminded_at])->toBe(['active', null, null])
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(urePlan('plan.biz'))
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('leaves to staff a transfer that comes after the plan ended', function (): void {
    $staff = ureStaff();
    $sub = ureLapsed();
    ureRoll();
    ureUnpaidToItsEnd($sub);

    expect(urePay($staff, $sub))->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->whereNull('resolved_at')->count())->toBe(1)
        ->and(ureSub($sub)->status)->toBe('expired');
});

/** A newer price of nothing, for renewals in force before subscription $sub's period ended. */
function ureRenewsForNothing(int $sub): void
{
    urePlanted(function ($admin) use ($sub): void {
        $admin->update("update billing_item_prices set effective_from = now() - interval '1 year' where id = (select price_id from subscriptions where id = ?)", [$sub]);
        $admin->insert(<<<'SQL'
            insert into billing_item_prices (item_id, effective_from, price_vnd, apply_to, yearly_months)
            select item_id, now() - interval '2 months', 0, 'renewal', null from subscriptions where id = ?
            SQL, [$sub]);
    });
}

/** What keeps the customer from paying, or staff from ending: planted on a plan already promised a day. */
function ureBlocks(): array
{
    return [
        RenewalHeldBack::NO_YEARLY_FIGURE => function (int $sub): void {
            urePlanted(function ($admin) use ($sub): void {
                $price = $admin->table('subscriptions')->where('id', $sub)->value('price_id');
                $admin->update("update billing_item_prices set effective_from = now() - interval '1 year' where id = ?", [$price]);
                $admin->insert(<<<'SQL'
                    insert into billing_item_prices (item_id, effective_from, price_vnd, apply_to, yearly_months)
                    select item_id, now() - interval '2 months', 319000, 'renewal', null from subscriptions where id = ?
                    SQL, [$sub]);
                $admin->update("update subscriptions set cycle = 'yearly' where id = ?", [$sub]);
            });
        },
        OwedRenewal::CHECKOUT_OFF => fn (int $sub) => ureCheckout(false),
        OwedRenewal::TRANSFER_ACCOUNT_MISSING => fn (int $sub) => DB::table('platform_settings')->where('group_name', 'billing')->where('key', TransferAccount::KEY)->delete(),
        OwedRenewal::NO_ORDER => fn (int $sub) => DB::update("update billing_checkouts set status = 'cancelled' where subscription_id = ?", [$sub]),
        OwedRenewal::TRANSFER_WAITING => fn (int $sub) => DB::table('billing_attention_items')->insert([
            'ulid' => (string) Str::ulid(), 'checkout_id' => ureOrder($sub)->id, 'kind' => 'transfer', 'gateway' => 'self', 'received_vnd' => 1_000, 'bank_ref' => 'FTUREWAIT',
        ]),
        OwedRenewal::NO_ADDRESS => fn (int $sub) => DB::connection('pgsql_admin')->table('billing_accounts')->update(['invoice_email' => 'a..b@anvinh.test']),
        OwedRenewal::ZERO_TOTAL => fn (int $sub) => ureRenewsForNothing($sub),
    ];
}

it('takes the promise back, once, when its day comes and the customer cannot pay or has paid what staff must settle: neither ended nor reminded', function (string $why): void {
    $sub = ureLapsed();
    ureRoll();
    ureBlocks()[$why]($sub);

    ureAge($sub, '12 days');
    ureRoll();
    $before = ureSub($sub);
    ureAge($sub, '30 days');
    $day = strtotime((string) ureSub($sub)->ends_unpaid_at);
    $first = ureRoll();
    $written = DB::table('subscriptions')->where('id', $sub)->first();
    $second = ureRoll();

    $meta = ureMeta('billing.subscription.end_withdrawn');
    expect($before->ends_unpaid_at)->not->toBeNull()                             // the promise stands until its day
        ->and($first)->toContain($before->ulid)
        ->and($first)->toContain($why)
        ->and($first)->toContain('1 kept past their day')
        ->and([$written->status, $written->ends_unpaid_at, $written->ending_reminded_at])->toBe(['past_due', null, null])
        ->and($second)->not->toContain($before->ulid)
        ->and($second)->toContain('0 kept past their day')
        ->and(DB::table('subscriptions')->where('id', $sub)->first())->toEqual($written)
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.end_withdrawn')->count())->toBe(1)
        ->and($meta)->toMatchArray(['subscription' => $before->ulid, 'reason' => $why])
        ->and(strtotime($meta['promised']))->toBe($day);
    Notification::assertSentOnDemandTimes(PlanEnding::class, 0);
    Notification::assertSentOnDemandTimes(PlanPastDue::class, 1);
})->with([RenewalHeldBack::NO_YEARLY_FIGURE, OwedRenewal::CHECKOUT_OFF, OwedRenewal::TRANSFER_ACCOUNT_MISSING, OwedRenewal::NO_ORDER, OwedRenewal::TRANSFER_WAITING, OwedRenewal::NO_ADDRESS, OwedRenewal::ZERO_TOTAL]);

it('takes the promise back when the customer cannot pay any more in the days staff have after the day told', function (): void {
    $sub = ureLapsed();
    ureRoll();
    ureAge($sub, '11 days');
    ureRoll();
    ureAge($sub, '5 days');                                                      // two days after the day told
    ureRoll();
    expect(ureIs($sub, 'ends_unpaid_at < now()'))->toBeTrue();

    ureCheckout(false);
    ureAge($sub, '6 days');                                                      // staff's days are over
    $output = ureRoll();

    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at is null"))->toBeTrue()
        ->and($output)->toContain('1 kept past their day');
});

/** After its promise was taken back and its renewal can be paid again: a new day, a new mail, and the end after that day. */
function ureEndsAfterItsNewDay(int $sub): void
{
    ureRoll();
    ureRoll();
    expect(ureIs($sub, "ends_unpaid_at between now() + interval '3 days' - interval '1 minute' and now() + interval '3 days' and ending_reminded_at is not null"))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.end_promised')->count())->toBe(2);
    $day = ureDay($sub);
    $mails = ureMails(PlanPastDue::class);
    expect($mails)->toHaveCount(2)
        ->and($mails[1][1])->toContain($day)
        ->and($mails[1][1])->toContain(ureOrder($sub)->code);

    ureAge($sub, '9 days 23 hours');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due');

    ureAge($sub, '1 hour');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('expired')
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.end_withdrawn')->count())->toBe(1);
}

it('promises a new day, at least three days ahead and told by a new mail, once checkout is on again, and ends the plan after it', function (): void {
    $sub = ureLapsed();
    ureRoll();
    ureCheckout(false);
    ureAge($sub, '14 days');
    ureRoll();
    ureRoll();
    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at is null"))->toBeTrue();

    ureCheckout(true);
    ureEndsAfterItsNewDay($sub);
});

it('takes the told day back when its renewal order is replaced, and promises a new one by a mail that names the new order', function (): void {
    $sub = ureLapsed();
    ureRoll();
    $old = ureOrder($sub);
    ureAge($sub, '11 days');
    ureRoll();
    expect(ureIs($sub, 'ending_reminded_at is not null'))->toBeTrue();

    app(CancelCheckout::class)->handle(ureStaff(), $old->ulid);
    expect(Artisan::call('billing:renew'))->toBe(0);
    $new = ureOrder($sub);
    expect($new->code)->not->toBe($old->code)
        ->and(ureIs($sub, "status = 'past_due' and ends_unpaid_at is null and ending_reminded_at is null"))->toBeTrue()
        ->and(ureMeta('billing.subscription.end_withdrawn'))->toMatchArray(['subscription' => ureSub($sub)->ulid, 'reason' => 'order_replaced']);

    ureRoll();
    $mails = ureMails(PlanPastDue::class);
    expect($mails)->toHaveCount(2)
        ->and($mails[1][1])->toContain($new->code)->toContain(ureDay($sub));

    // another pass that opens nothing leaves the day alone
    $day = ureSub($sub)->ends_unpaid_at;
    Artisan::call('billing:renew');
    expect(ureSub($sub)->ends_unpaid_at)->toBe($day);
});

it('names on every renewal pass a plan that runs past due with no day promised, with what staff must put right', function (string $why): void {
    $sub = $why === OwedRenewal::ZERO_TOTAL ? ureRunning() : ureLapsed();
    if ($why === OwedRenewal::ZERO_TOTAL) {
        ureAge($sub, '5 days 1 minute');
        ureRenewsForNothing($sub);
    } else {
        DB::connection('pgsql_admin')->table('billing_accounts')->update(['invoice_email' => 'a..b@anvinh.test']);
    }
    ureRoll();

    foreach ([1, 2] as $pass) {
        expect(Artisan::call('billing:renew'))->toBe(0);
        expect(Artisan::output())->toContain('Subscription '.ureSub($sub)->ulid.": past due with no day promised ({$why})")->toContain('1 held back for staff');
    }
})->with([OwedRenewal::NO_ADDRESS, OwedRenewal::ZERO_TOTAL]);

it('counts a plan with nothing to pay as failed, and ends the renewal pass with its totals, when it cannot be read while it is named', function (): void {
    $sub = ureRunning();
    ureAge($sub, '5 days 1 minute');
    ureRenewsForNothing($sub);
    ureRoll();
    DB::listen(function (): void {
        if (in_array('undated', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
            throw new RuntimeException('a read cut short');
        }
    });

    expect(Artisan::call('billing:renew'))->toBe(1)
        ->and(Artisan::output())->toContain('Subscription '.ureSub($sub)->ulid.': the renewal failed (RuntimeException)')->toContain('1 failed.');
});

it('takes the promise back, once, when a paid renewal no longer fits the plan, and promises a new day once staff settled it and an order waits again', function (): void {
    $staff = ureStaff();
    $sub = ureLapsed();
    ureRoll();
    expect(urePay($staff, $sub))->toBe(ConfirmedPayment::APPLIED);
    urePlanted(fn ($admin) => $admin->update("update subscriptions set next_cycle = 'yearly' where id = ?", [$sub]));
    ureAge($sub, '13 days');
    ureRoll();
    expect(ureSub($sub)->ends_unpaid_at)->not->toBeNull();

    ureAge($sub, '1 day');
    $first = ureRoll();
    $written = DB::table('subscriptions')->where('id', $sub)->first();
    $second = ureRoll();

    expect([$written->status, $written->ends_unpaid_at, $written->ending_reminded_at])->toBe(['past_due', null, null])
        ->and($first)->toContain('a renewal was paid for this period but no longer fits the plan')
        ->and($first)->toContain('not ended, the day promised taken back')
        ->and($first)->toContain('0 ended unpaid')
        ->and($second)->not->toContain('not ended, the day promised taken back')
        ->and(DB::table('subscriptions')->where('id', $sub)->first())->toEqual($written)
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.end_withdrawn')->count())->toBe(1)
        ->and(ureMeta('billing.subscription.end_withdrawn'))->toMatchArray(['subscription' => $written->ulid, 'reason' => OwedRenewal::PAID_UNFIT]);

    // settled by hand: the payment taken back, the plan renewing as before
    urePlanted(function ($admin) use ($sub): void {
        $admin->update('update subscriptions set next_cycle = null where id = ?', [$sub]);
        $admin->update(<<<'SQL'
            update billing_checkouts
            set status = 'cancelled', gateway_ref = null, received_vnd = null, paid_at = null, applied_at = null, attention = null
            where subscription_id = ? and status = 'paid'
            SQL, [$sub]);
    });
    expect(Artisan::call('billing:renew'))->toBe(0);
    ureEndsAfterItsNewDay($sub);
});

it('promises nothing while no renewal order can be paid, and promises at least three days once one can, the mail standing for the reminder', function (): void {
    $sub = ureRunning();
    ureAge($sub, '25 days');                                                     // 20 days past its period, no order opened

    $output = ureRoll();
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due')
        ->and(ureSub($sub)->ends_unpaid_at)->toBeNull()
        ->and($output)->toContain(OwedRenewal::NO_ORDER);
    Notification::assertNothingSent();

    expect(Artisan::call('billing:renew'))->toBe(0);
    ureRoll();
    ureRoll();

    expect(ureIs($sub, "ends_unpaid_at between now() + interval '3 days' - interval '1 minute' and now() + interval '3 days' and ending_reminded_at is not null"))->toBeTrue();
    Notification::assertSentOnDemandTimes(PlanPastDue::class, 1);

    ureAge($sub, '9 days 23 hours');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due');
    Notification::assertSentOnDemandTimes(PlanEnding::class, 0);

    ureAge($sub, '1 hour');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('expired');
});

it('counts the days from the setting when it promises, and never moves a promised day when the setting changes', function (): void {
    expect(config('billing.past_due_days'))->toBe(14);
    $sub = ureLapsed();
    ureRoll();
    config(['billing.past_due_days' => 5]);
    $promised = ureSub($sub);

    ureAge($sub, '6 days');
    ureRoll();

    expect(ureSub($sub)->status)->toBe('past_due')
        ->and(ureIs($sub, "ends_unpaid_at = current_period_end + interval '14 days'"))->toBeTrue()
        ->and($promised->ends_unpaid_at)->not->toBeNull();
});

it('ends, on the free trial, only as the trial guard allows: paused while the customer\'s other trial website is open', function (): void {
    $free = Plan::query()->create(['key' => 'ure-trial', 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free->id]);
    $sub = ureLapsed();
    ureRoll();
    ureUnpaidToItsEnd($sub);

    expect(ureSub($sub)->status)->toBe('expired')
        ->and((int) DB::table('sites')->where('id', 1)->value('plan_id'))->toBe((int) $free->id)
        ->and(DB::table('sites')->orderBy('id')->pluck('status', 'id')->all())->toBe([1 => 'paused', 2 => 'active'])
        ->and(ureMeta('billing.subscription.expired_unpaid'))->toMatchArray(['trial' => 'over_limit', 'claim' => null]);
});

it('takes the promised day back when staff set the plan to stop, which then ends as cancelled', function (): void {
    $staff = ureStaff();
    $sub = ureLapsed();
    ureRoll();
    ureAge($sub, '12 days');
    ureRoll();
    expect(ureIs($sub, 'ending_reminded_at is not null'))->toBeTrue();

    app(CancelSubscription::class)->atPeriodEnd($staff, URE_SITE);
    $stopped = ureSub($sub);
    ureRoll();

    expect([$stopped->status, $stopped->ends_unpaid_at, $stopped->ending_reminded_at])->toBe(['past_due', null, null])
        ->and(ureSub($sub)->status)->toBe('cancelled')
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.ended')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.expired_unpaid')->count())->toBe(0);
});

it('promises no day to a customer with no usable invoice address, names it, and promises one once there is an address', function (?string $address): void {
    $sub = ureLapsed();
    $accounts = DB::connection('pgsql_admin')->table('billing_accounts');
    $address === null ? $accounts->delete() : $accounts->update(['invoice_email' => $address]);

    $output = ureRoll();
    ureRoll();

    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at is null"))->toBeTrue()
        ->and($output)->toContain(ureSub($sub)->ulid)
        ->and($output)->toContain('past due with no day promised (no_address)');
    Notification::assertNothingSent();

    DB::connection('pgsql_admin')->table('billing_accounts')->updateOrInsert(['tenant_id' => 1, 'gateway' => 'self'], [
        'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'moi@anvinh.test',
    ]);
    ureRoll();

    expect(ureIs($sub, 'ends_unpaid_at is not null'))->toBeTrue()
        ->and(array_column(ureMails(PlanPastDue::class), 0))->toBe(['moi@anvinh.test']);
})->with(['no billing account' => null, 'an address no mail reaches' => 'a..b@anvinh.test']);

it('promises no day for a next period that costs nothing, and says that staff settle it', function (): void {
    $sub = ureRunning();
    ureAge($sub, '5 days 1 minute');
    ureRenewsForNothing($sub);
    expect(Artisan::call('billing:renew'))->toBe(0);

    $output = ureRoll();

    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at is null"))->toBeTrue()
        ->and($output)->toContain('past due with no day promised (zero_total)')
        ->and($output)->toContain('staff settle it by hand')
        ->and($output)->not->toContain('billing:renew');
    Notification::assertNothingSent();
});

it('tells nothing of a promise that did not commit, and promises and tells it on the next pass', function (): void {
    $sub = ureLapsed();
    $fail = true;
    DB::listen(function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'insert into "audit_logs"') && in_array('billing.subscription.end_promised', $query->bindings, true)) {
            $fail = false;
            throw new RuntimeException('a pass cut short');
        }
    });

    ureRoll(1);
    expect(ureSub($sub)->status)->toBe('active');
    Notification::assertNothingSent();

    ureRoll();
    expect(ureIs($sub, 'ends_unpaid_at is not null'))->toBeTrue();
    Notification::assertSentOnDemandTimes(PlanPastDue::class, 1);
});

it('keeps the promise it committed when the mail cannot be queued, and reminds of it three days before', function (): void {
    $sub = ureLapsed();
    $down = ureQueueDown();

    expect(app(RollPeriod::class)->handle($sub)['outcome'] ?? null)->toBe(RollPeriod::PAST_DUE)
        ->and($down->levels)->toBe([0])
        ->and(ureIs($sub, "ends_unpaid_at = current_period_end + interval '14 days' and ending_reminded_at is null"))->toBeTrue();

    Notification::fake();
    ureAge($sub, '11 days');
    ureRoll();
    expect(ureMails(PlanEnding::class))->toHaveCount(1)
        ->and(ureIs($sub, 'ending_reminded_at is not null'))->toBeTrue();
});

it('tells again on the next pass a promise three days ahead whose mail could not be queued, the day moved with it, and never ends the plan before a mail named its day', function (): void {
    $sub = ureLapsed();
    ureAge($sub, '20 days');
    $down = ureQueueDown();
    expect(ureRoll())->toContain('that mail could not be queued')->toContain('1 mail(s) not queued');
    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at > now() + interval '2 days' and ending_reminded_at is null"))->toBeTrue();

    ureAge($sub, '30 days');                                                     // long after that day and staff's days
    ureRoll();
    expect($down->levels)->toBe([0, 0])
        ->and(ureIs($sub, "status = 'past_due' and ends_unpaid_at > now() + interval '2 days' and ending_reminded_at is null"))->toBeTrue();

    Notification::fake();
    ureAge($sub, '15 minutes');
    ureRoll();
    ureRoll();
    $mails = ureMails(PlanEnding::class);
    expect($mails)->toHaveCount(1)
        ->and($mails[0][1])->toContain(ureDay($sub))
        ->and(ureIs($sub, "ends_unpaid_at between now() + interval '3 days' - interval '1 minute' and now() + interval '3 days' and ending_reminded_at is not null"))->toBeTrue();

    ureAge($sub, '9 days 23 hours');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due');
    ureAge($sub, '1 hour');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('expired');
});

it('tells the customer, and does not end the plan, when a pass died after its promise committed', function (string $after): void {
    $sub = ureLapsed();
    urePlanted(fn ($admin) => $admin->update("update subscriptions set status = 'past_due', ends_unpaid_at = now() + interval '3 days' where id = ?", [$sub]));

    ureAge($sub, $after);
    ureRoll();
    ureRoll();

    $mails = ureMails(PlanEnding::class);
    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at between now() + interval '3 days' - interval '1 minute' and now() + interval '3 days' and ending_reminded_at is not null"))->toBeTrue()
        ->and($mails)->toHaveCount(1)
        ->and($mails[0][1])->toContain(ureDay($sub));
})->with(['the next pass' => '15 minutes', 'after the day' => '4 days', 'after the days staff have' => '20 days']);

it('writes a reminder down only beside the day it named', function (): void {
    $sub = ureLapsed();
    ureRoll();
    ureAge($sub, '11 days');
    Notification::swap(new class($sub) extends NotificationFake
    {
        public function __construct(private readonly int $sub) {}

        #[Override]
        public function send($notifiables, $notification): void
        {
            DB::update("update subscriptions set ends_unpaid_at = ends_unpaid_at + interval '1 day' where id = ?", [$this->sub]);
        }
    });

    ureRoll();

    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at is not null and ending_reminded_at is null"))->toBeTrue();
});

it('reminds first, and moves the day three days ahead, when no pass ran from day 11 to day 15', function (): void {
    $sub = ureLapsed();
    ureRoll();
    ureAge($sub, '10 days');
    ureRoll();
    Notification::assertSentOnDemandTimes(PlanEnding::class, 0);

    ureAge($sub, '5 days');
    ureRoll();
    ureRoll();

    $mails = ureMails(PlanEnding::class);
    expect(ureIs($sub, "status = 'past_due' and ends_unpaid_at between now() + interval '3 days' - interval '1 minute' and now() + interval '3 days'"))->toBeTrue()
        ->and($mails)->toHaveCount(1)
        ->and($mails[0][1])->toContain(ureDay($sub));

    ureAge($sub, '9 days 23 hours');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due');
    ureAge($sub, '1 hour');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('expired');
});

it('gives three days from the reminder to a customer who could not pay until one hour before the day', function (): void {
    $sub = ureLapsed();
    ureRoll();
    ureCheckout(false);
    ureAge($sub, '13 days 23 hours');
    ureRoll();
    Notification::assertSentOnDemandTimes(PlanEnding::class, 0);

    ureCheckout(true);
    ureRoll();

    expect(ureIs($sub, "ends_unpaid_at between now() + interval '3 days' - interval '1 minute' and now() + interval '3 days' and ending_reminded_at is not null"))->toBeTrue()
        ->and(ureMails(PlanEnding::class)[0][1])->toContain(ureDay($sub));

    ureAge($sub, '1 hour');
    ureRoll();
    expect(ureSub($sub)->status)->toBe('past_due');
});

it('ends an unpaid plan, the days staff have included, before its next period could be over too', function (): void {
    expect(config('billing.past_due_days') + ExpireBilling::LATE_DAYS)->toBeLessThan(28);
});

it('reads the plans due along the renewal index, a past due plan with nothing due left out', function (): void {
    $due = ureLapsed();
    ureRoll();                                                                    // promised, reminder and end still ahead
    $sql = null;
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        if (str_contains($query->sql, 'select s.id, s.ulid, s.current_period_end')) {
            $sql = [$query->sql, $query->bindings];
        }
    });
    ureRoll();
    expect($sql)->not->toBeNull()
        ->and(DB::select(...$sql))->toBe([])
        ->and($sql[0])->not->toContain('offset');

    ureAge($due, '11 days');
    expect(array_column(DB::select(...$sql), 'id'))->toBe([$due]);

    // with many past due plans, the page is read in index order: no sort, no scan of the whole table
    urePlanted(function ($admin) use ($due): void {
        $admin->statement(<<<'SQL'
            insert into subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status, current_period_start, current_period_end, ends_unpaid_at)
            select 'URE' || lpad(n::text, 23, '0'), 1, 1000 + n, s.item_id, 'plan', 1, 'monthly', s.price_id,
                case when n % 10 = 0 then 'past_due' else 'active' end,
                now() - interval '40 days' + n * interval '1 second', case when n % 10 = 0 then now() - interval '9 days' else now() + interval '20 days' end + n * interval '1 second',
                case when n % 10 = 0 then now() + interval '5 days' end
            from generate_series(1, 20000) n, subscriptions s where s.id = ?
            SQL, [$due]);
    });
    DB::connection('pgsql_admin')->statement('analyze subscriptions');
    $plan = implode("\n", array_map(static fn (object $r): string => (string) current((array) $r), DB::connection('pgsql_admin')->select('explain (analyze, buffers, costs off) '.$sql[0], $sql[1])));

    expect($plan)->toContain('subscriptions_renewal_index')
        ->and($plan)->not->toContain('Seq Scan on subscriptions')
        ->and($plan)->not->toContain('Sort Key');
});

function ureMigration(): Migration
{
    return require database_path('migrations/2180_01_01_000000_add_unpaid_end_to_subscriptions.php');
}

it('holds a promised day to a past due plan, and a reminder to a promised day', function (string $set): void {
    $sub = ureRunning();
    if (str_contains($set, 'ending_reminded_at')) {
        urePlanted(fn ($admin) => $admin->update("update subscriptions set status = 'past_due' where id = ?", [$sub]));
    }

    expect(fn () => DB::update("update subscriptions set {$set} where id = ?", [$sub]))->toThrow(QueryException::class, 'subscriptions_unpaid_end_check');
})->with(['a day on an active plan' => 'ends_unpaid_at = now()', 'a reminder without a day' => 'ending_reminded_at = now()']);

it('goes back and forth with a day promised: down() drops the columns and keeps the plan past due, up() brings them back empty', function (): void {
    $sub = ureLapsed();
    ureRoll();
    $columns = fn (): array => DB::connection('pgsql_admin')->table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'subscriptions')
        ->whereIn('column_name', ['ends_unpaid_at', 'ending_reminded_at'])->orderBy('column_name')->get(['column_name', 'data_type', 'is_nullable', 'column_default'])
        ->map(fn (object $c): array => array_values((array) $c))->all();
    $before = $columns();
    $run = function (string $way): void {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction(fn () => ureMigration()->{$way}());
        } finally {
            DB::setDefaultConnection($default);
        }
    };

    $run('down');
    try {
        expect($columns())->toBe([])
            ->and(DB::connection('pgsql_admin')->table('pg_constraint')->where('conname', 'subscriptions_unpaid_end_check')->count())->toBe(0)
            ->and(DB::connection('pgsql_admin')->table('subscriptions')->where('id', $sub)->value('status'))->toBe('past_due');
    } finally {
        $run('up');
    }

    expect($before)->toBe([['ending_reminded_at', 'timestamp with time zone', 'YES', null], ['ends_unpaid_at', 'timestamp with time zone', 'YES', null]])
        ->and($columns())->toBe($before)
        ->and((bool) DB::connection('pgsql_admin')->scalar("select has_column_privilege('app_user', 'subscriptions', 'ends_unpaid_at', 'UPDATE') and has_column_privilege('app_user', 'subscriptions', 'ending_reminded_at', 'UPDATE')"))->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('subscriptions')->where('id', $sub)->whereNull('ends_unpaid_at')->count())->toBe(1);
});
