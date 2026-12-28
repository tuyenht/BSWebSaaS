<?php

use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\FirstPayment;
use App\Modules\Billing\Support\FirstPaymentState;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

/*
 * What a customer is told and shown while its website's first plan waits to be paid: how to pay an order
 * (CustomerBilling::payment()), who the invoices are made out to (CustomerBilling::buyer()), and where the
 * payment stands (FirstPayment). The tables have no row-level security: another customer's order, and another
 * website's of the same customer, are never seen. Orders are written in the state a test needs, by the
 * privileged role with the write guards off; the table's own checks still hold.
 */

beforeEach(function (): void {
    fppReset();
    $admin = DB::connection('pgsql_admin');
    // a second customer with its own website 3
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BS')->save();
});

afterEach(function (): void {
    fppReset();
});

function fppReset(): void
{
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, subscriptions, billing_accounts, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

/**
 * An order of 110 000 ₫ of customer $tenant for website $site, with the plan subscription $plan describes (null:
 * none, a service), made when the order was unless $plan says; its ulid. A website has one live plan at a time:
 * the one it had is cancelled first.
 *
 * @param  array<string, mixed>  $order
 * @param  array<string, mixed>|null  $plan
 */
function fppOrder(int $tenant = 1, int $site = 1, array $order = [], ?array $plan = []): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($tenant, $site, $order, $plan, $ulid): void {
        $admin->statement('set local session_replication_role = replica');
        if ($plan !== null) {
            $admin->table('subscriptions')->where('site_id', $site)->whereIn('status', ['pending', 'active', 'past_due'])->update(['status' => 'cancelled']);
        }
        $subscription = $plan === null ? null : $admin->table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'site_id' => $site, 'item_id' => 1, 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'status' => 'pending', 'created_at' => $order['created_at'] ?? now()->subDay(), ...$plan,
        ]);
        $admin->table('billing_checkouts')->insert([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => $tenant, 'site_id' => $site, 'subscription_id' => $subscription,
            'purpose' => $plan === null ? 'service' : 'new', 'cycle' => $plan === null ? null : 'monthly',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'created_at' => now()->subDay(), 'expires_at' => now()->addDays(6), 'opened_xact' => DB::raw("'1'::xid8"), ...$order,
        ]);
    });

    return $ulid;
}

/** The columns of an order paid at $at. */
function fppPaid(DateTimeInterface $at): array
{
    return ['status' => 'paid', 'gateway_ref' => 'FT'.Str::upper(Str::random(10)), 'received_vnd' => 110_000, 'paid_at' => $at, 'applied_at' => $at];
}

/** What a renewal order of the period from $from records. */
function fppRenewal(DateTimeInterface $from): string
{
    return (string) json_encode(['renewal' => ['from' => $from->format(DATE_ATOM), 'item' => 1, 'cycle' => 'monthly', 'set' => null]]);
}

function fppCode(string $ulid): string
{
    return (string) DB::table('billing_checkouts')->where('ulid', $ulid)->value('code');
}

/** Customer 1 on the free plan, its website 1 $status. */
function fppFreePlan(string $status = 'active', bool $free = true): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = $admin->table('plans')->insertGetId([
        'key' => 'fpp-plan', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    $admin->table('sites')->where('id', 1)->update(['status' => $status]);
}

/** @return array{state: FirstPaymentState, received: string|null} what any member of website $site is told */
function fppState(int $site = 1): array
{
    return app(Tenancy::class)->enter($site, fn (): array => app(FirstPayment::class)->state());
}

/** What $user, holding the billing right, is told on website 1: the same state with its days, and the order. */
function fppFigures(User $user): array
{
    return fppAs($user, 1, fn (CustomerBilling $b, User $u): array => app(FirstPayment::class)->figures($u));
}

/**
 * $at runs once, on the connection, just before the next query that reads the orders.
 *
 * @param  Closure(Connection): mixed  $at
 */
function fppAtRead(Closure $at): void
{
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use (&$armed, $at): void {
        if ($armed && str_contains($sql, 'billing_checkouts')) {
            $armed = false;
            $at($connection);
        }
    });
}

/** What $read answers $user on website $site. */
function fppAs(User $user, int $site, Closure $read): mixed
{
    return app(Tenancy::class)->enter($site, fn () => $read(app(CustomerBilling::class), $user->fresh() ?? $user));
}

it('names the days of a waiting order in Vietnam time to the billing right alone', function (string $now, FirstPaymentState $state): void {
    fppOrder(order: ['created_at' => '2027-03-03 15:00:00+07', 'expires_at' => '2027-03-10 15:00:00+07']);
    $owner = blockLibraryUser(1, 'owner');
    $this->travelTo(CarbonImmutable::parse($now));

    expect(fppFigures($owner)['state'])->toBe($state)
        // a member without the right reads no hint of the date
        ->and(fppState())->toBe(['state' => $state === FirstPaymentState::Late ? $state : FirstPaymentState::Waiting, 'mark' => null]);
})->with([
    'the last second of the day before the day before' => ['2027-03-08 23:59:59+07', FirstPaymentState::Waiting],
    'the first second of the day before' => ['2027-03-09 00:00:00+07', FirstPaymentState::DueTomorrow],
    'the last second of the day before' => ['2027-03-09 23:59:59+07', FirstPaymentState::DueTomorrow],
    // still 09/03 in UTC
    'the first second of the day' => ['2027-03-10 00:00:00+07', FirstPaymentState::DueToday],
    'the second before the deadline' => ['2027-03-10 14:59:59+07', FirstPaymentState::DueToday],
    'the deadline, before the nightly pass' => ['2027-03-10 15:00:00+07', FirstPaymentState::Late],
]);

it('never gives a first plan ordered again a deadline in the last days of its subscription, kept for staff to confirm', function (): void {
    $made = CarbonImmutable::parse('2027-03-01 15:00:00+07')->utc();
    $end = $made->addDays(ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS);
    // the third order of the same plan, two days before its end, with a week of its own to pay
    $ulid = fppOrder(order: ['created_at' => $end->subDays(2), 'expires_at' => $end->addDays(5)], plan: ['created_at' => $made]);
    $owner = blockLibraryUser(1, 'owner');
    $told = function (CarbonImmutable $now) use ($owner, $ulid): array {
        $this->travelTo($now);
        $payment = fppAs($owner, 1, fn (CustomerBilling $b, User $u) => $b->payment($u, $ulid));
        $figures = fppFigures($owner);

        return [$payment['expires_at']->getTimestamp(), $payment['late'], $figures['order']['expires_at']->getTimestamp(), $figures['state'], fppState()['state']];
    };
    $at = $end->getTimestamp();

    expect($told($end->subDays(2)))->toBe([$at, false, $at, FirstPaymentState::Waiting, FirstPaymentState::Waiting])
        ->and($told($end->subDay()))->toBe([$at, false, $at, FirstPaymentState::DueTomorrow, FirstPaymentState::Waiting])
        ->and($told($end->subSecond()))->toBe([$at, false, $at, FirstPaymentState::DueToday, FirstPaymentState::Waiting])
        ->and($told($end))->toBe([$at, true, $at, FirstPaymentState::Late, FirstPaymentState::Late])
        // the list of orders and the order's own page say the same moment
        ->and(fppAs($owner, 1, fn (CustomerBilling $b, User $u) => $b->orders($u)['rows'][0]['expires_at'])->getTimestamp())->toBe($at)
        ->and(fppAs($owner, 1, fn (CustomerBilling $b, User $u) => $b->order($u, $ulid)['order']['expires_at'])->getTimestamp())->toBe($at);
});

it('takes a new order of a first plan while a whole day is left to pay it, else after the day the hourly pass has surely given the plan up', function (string $now, ?string $after): void {
    $made = CarbonImmutable::parse('2027-03-01 15:00:00+07');
    $this->travelTo(CarbonImmutable::parse($now));

    expect(FirstPayment::orderAgainAfter($made)?->getTimestamp())->toBe($after === null ? null : CarbonImmutable::parse($after)->getTimestamp());
})->with([
    'a second more than a day' => ['2027-03-25 14:59:59+07', null],
    'a day' => ['2027-03-25 15:00:00+07', null],
    'a second less' => ['2027-03-25 15:00:01+07', '2027-03-29 16:00:00+07'],
    'the last days' => ['2027-03-26 15:00:00+07', '2027-03-29 16:00:00+07'],
    'given up, the pass still to come' => ['2027-03-29 15:59:59+07', '2027-03-29 16:00:00+07'],
    'the pass late' => ['2027-03-29 16:00:00+07', '2027-03-29 17:00:00+07'],
    'late into the next day' => ['2027-03-29 23:30:00+07', '2027-03-30 00:30:00+07'],
]);

it('has an open order paid until its plan takes no money any more, also once no new one is taken', function (string $now, string $status, bool $pays): void {
    $this->travelTo(CarbonImmutable::parse($now));

    expect(FirstPayment::stillToPay($status, '2027-03-30 15:00:00+07', '2027-03-01 15:00:00+07'))->toBe($pays);
})->with([
    'no new one taken' => ['2027-03-25 15:00:01+07', 'open', true],
    'the last second' => ['2027-03-26 14:59:59+07', 'open', true],
    'the last days' => ['2027-03-26 15:00:00+07', 'open', false],
    'expired' => ['2027-03-25 15:00:01+07', 'expired', false],
]);

it('is late while a transfer still starts an expired order\'s plan, and says nothing once none does', function (): void {
    $midnight = now('Asia/Ho_Chi_Minh')->startOfDay()->subDays(7)->utc();
    fppOrder(order: ['status' => 'expired', 'created_at' => now()->subDays(16), 'expires_at' => $midnight]);
    expect(fppState()['state'])->toBe(FirstPaymentState::Late);

    // its late days are over, staff may still confirm what came during them
    fppOrder(order: ['status' => 'expired', 'created_at' => now()->subDays(15), 'expires_at' => $midnight->copy()->subMinute()]);
    expect(fppState()['state'])->toBe(FirstPaymentState::None);

    fppOrder(order: ['status' => 'expired', 'created_at' => now()->subHours(3), 'expires_at' => now()->subHour()], plan: ['status' => 'cancelled']);
    expect(fppState()['state'])->toBe(FirstPaymentState::None);
});

it('says the money is received, with a mark of the order to remember, only in the period it started', function (): void {
    $at = now()->subDays(3)->startOfSecond();
    fppOrder(order: fppPaid($at), plan: ['status' => 'active', 'current_period_start' => $at, 'current_period_end' => $at->copy()->addMonth()]);
    $told = fppState();
    expect($told['state'])->toBe(FirstPaymentState::Received)
        // the same each time, whoever asks, and no ulid: that holds the time the order was made
        ->and($told['mark'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(fppState())->toBe($told)
        ->and(fppFigures(blockLibraryUser(1, 'owner'))['mark'])->toBe($told['mark']);
    // keyed: not to be worked out from the ulid alone
    $key = config('app.key');
    config(['app.key' => 'another key']);
    expect(fppState()['mark'])->not->toBe($told['mark']);
    config(['app.key' => $key]);

    $set = fn (array $values) => DB::connection('pgsql_admin')->transaction(function ($admin) use ($values): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('subscriptions')->update($values);
    });
    $set(['status' => 'past_due']);
    expect(fppState())->toBe(['state' => FirstPaymentState::None, 'mark' => null]);
    // a later period
    $set(['status' => 'active', 'current_period_start' => $at->copy()->addDay(), 'current_period_end' => $at->copy()->addMonths(2)]);
    expect(fppState())->toBe(['state' => FirstPaymentState::None, 'mark' => null]);
});

it('says where an order never paid left the website', function (string $plan, string $site, bool $free, FirstPaymentState $state): void {
    fppFreePlan($site, $free);
    fppOrder(order: ['status' => 'cancelled'], plan: ['status' => $plan]);

    $told = fppState();
    expect($told['state'])->toBe($state)->and($told['mark'] !== null)->toBe($state === FirstPaymentState::BackOnTrial);
})->with([
    'open on the free plan' => ['expired', 'active', true, FirstPaymentState::BackOnTrial],
    'paused' => ['expired', 'paused', true, FirstPaymentState::Paused],
    'suspended by staff' => ['expired', 'suspended', true, FirstPaymentState::None],
    'given a paid plan since' => ['expired', 'active', false, FirstPaymentState::None],
    'cancelled by staff' => ['cancelled', 'active', true, FirstPaymentState::None],
]);

it('reads the newest order of a first plan of this website and this customer alone', function (): void {
    fppFreePlan();
    expect(fppState()['state'])->toBe(FirstPaymentState::None);

    $others = [
        'the same customer\'s other website' => fn () => fppOrder(1, 2),
        'another customer' => fn () => fppOrder(2, 3),
        'this website under another customer' => fn () => fppOrder(2, 1),
        'a service' => fn () => fppOrder(plan: null),
        'a renewal' => fn () => fppOrder(order: ['purpose' => 'renew']),
        'an add-on' => fn () => fppOrder(order: ['purpose' => 'addon']),
        'the plan of the other website' => fn () => fppOrder(order: [
            'purpose' => 'new', 'cycle' => 'monthly', 'status' => 'expired',
            'subscription_id' => DB::connection('pgsql_admin')->table('subscriptions')->where('site_id', 2)->value('id'),
        ], plan: null),
    ];
    foreach ($others as $case => $open) {
        $open();
        expect(fppState()['state'])->toBe(FirstPaymentState::None, $case);
    }

    fppOrder(order: ['status' => 'cancelled', 'created_at' => now()->subDays(20)], plan: ['status' => 'expired']);
    expect(fppState()['state'])->toBe(FirstPaymentState::BackOnTrial);

    // ordered again
    fppOrder();
    expect(fppState()['state'])->toBe(FirstPaymentState::Waiting);
});

it('gives figures only to billing.manage on the current website', function (): void {
    $ulid = fppOrder();
    $figures = fn (CustomerBilling $b, User $u): array => app(FirstPayment::class)->figures($u);

    foreach ([blockLibraryUser(1, 'admin'), blockLibraryUser(1, 'editor'), blockLibraryUser(3, 'owner')] as $who) {
        expect(fn () => fppAs($who, 1, $figures))->toThrow(AuthorizationException::class);
    }
    $owner = blockLibraryUser(1, 'owner');
    expect(fn () => app(FirstPayment::class)->figures($owner))->toThrow(AuthorizationException::class)
        ->and(app(FirstPayment::class)->state())->toBe(['state' => FirstPaymentState::None, 'mark' => null]);

    foreach ([$owner, blockLibraryUser(1, 'accountant', ['billing.manage'])] as $who) {
        $told = fppAs($who, 1, $figures);
        expect($told['state'])->toBe(FirstPaymentState::Waiting)
            ->and($told['mark'])->toBeNull()
            ->and($told['order']['ulid'])->toBe($ulid)
            ->and($told['order']['code'])->toBe(fppCode($ulid))
            ->and($told['order']['amount_vnd'])->toBe(110_000)
            ->and($told['order']['expires_at']->getTimestamp())->toBe(CarbonImmutable::parse((string) DB::table('billing_checkouts')->where('ulid', $ulid)->value('expires_at'))->getTimestamp())
            ->and($told['order']['period_end'])->toBeNull();
    }
});

it('gives the end of the paid period once the money is received, and no order when there is nothing to say', function (): void {
    fppFreePlan();
    $owner = blockLibraryUser(1, 'owner');
    $figures = fn (CustomerBilling $b, User $u): array => app(FirstPayment::class)->figures($u);
    expect(fppAs($owner, 1, $figures))->toBe(['state' => FirstPaymentState::None, 'mark' => null, 'order' => null]);

    fppOrder(order: ['status' => 'cancelled', 'created_at' => now()->subDays(20)], plan: ['status' => 'expired']);
    $over = fppAs($owner, 1, $figures);
    expect($over['state'])->toBe(FirstPaymentState::BackOnTrial)
        ->and($over['order']['code'])->toBe((string) DB::table('billing_checkouts')->value('code'))
        ->and([$over['order']['period_end'], $over['order']['received_vnd'], $over['order']['on_trial']])->toBe([null, null, true]);

    $at = now()->subHour()->startOfSecond();
    $end = $at->copy()->addMonth();
    $ulid = fppOrder(order: fppPaid($at), plan: ['status' => 'active', 'current_period_start' => $at, 'current_period_end' => $end]);
    $told = fppAs($owner, 1, $figures);
    expect($told['mark'])->toBeString()->not->toBe($ulid)
        ->and($told['order']['ulid'])->toBe($ulid)
        ->and($told['order']['period_end']->getTimestamp())->toBe($end->getTimestamp());
});

it('asks one query, along the website\'s orders newest first', function (): void {
    fppOrder();

    app(Tenancy::class)->enter(1, function (): void {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(FirstPayment::class)->state();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        expect($log)->toHaveCount(1);

        // a table of a few rows is read whole: the plan of a table that has grown
        DB::statement('set local enable_seqscan = off');
        DB::statement('set local enable_bitmapscan = off');
        DB::statement('set local enable_sort = off');
        $plan = implode("\n", array_map(fn (object $row): string => (string) current((array) $row), DB::select('explain (costs off) '.$log[0]['query'], $log[0]['bindings'])));
        expect($plan)->toContain('billing_checkouts_site_index')->not->toContain('Sort');
    });
});

it('tells nothing when the read fails, reports it and leaves the page\'s transaction usable', function (): void {
    fppOrder();
    Exceptions::fake();

    $after = app(Tenancy::class)->enter(1, function (): array {
        $path = (string) DB::scalar("select current_setting('search_path')");
        DB::select("select set_config('search_path', 'pg_catalog', true)");
        $failed = app(FirstPayment::class)->state();
        DB::select("select set_config('search_path', ?, true)", [$path]);

        return [$failed, app(FirstPayment::class)->state()['state'], DB::table('sites')->where('id', 1)->exists()];
    });

    expect($after)->toBe([['state' => FirstPaymentState::None, 'mark' => null], FirstPaymentState::Waiting, true]);
    Exceptions::assertReported(QueryException::class);
});

it('takes a deadlock as any failed read, and the page\'s transaction stays usable', function (): void {
    fppOrder();
    Exceptions::fake();
    fppAtRead(fn (Connection $connection) => $connection->statement("do $$ begin raise exception 'deadlock detected' using errcode = '40P01'; end $$"));

    $after = app(Tenancy::class)->enter(1, fn (): array => [
        app(FirstPayment::class)->state(), DB::table('sites')->where('id', 1)->exists(), app(FirstPayment::class)->state()['state'],
    ]);

    expect($after)->toBe([['state' => FirstPaymentState::None, 'mark' => null], true, FirstPaymentState::Waiting]);
    Exceptions::assertReported(DeadlockException::class);
});

it('does not carry on when the failure took the page\'s transaction with it', function (): void {
    fppOrder();
    fppAtRead(function (Connection $connection): never {
        $connection->rollBack(0);
        throw new PDOException('no connection to the server');
    });

    expect(fn () => fppState())->toThrow(PDOException::class, 'no connection to the server');
});

it('shows how to pay a waiting order, by its ulid or its code', function (): void {
    $ulid = fppOrder();
    $code = fppCode($ulid);
    $to = new TransferInstructions('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 110_000, 'BS '.$code);

    foreach ([blockLibraryUser(1, 'owner'), blockLibraryUser(1, 'accountant', ['billing.manage'])] as $who) {
        foreach ([$ulid, $code, ' '.strtolower($code).' '] as $reference) {
            $payment = fppAs($who, 1, fn (CustomerBilling $b, User $u) => $b->payment($u, $reference));
            expect($payment['ulid'])->toBe($ulid)
                ->and($payment['code'])->toBe($code)
                ->and($payment['amount_vnd'])->toBe(110_000)
                ->and($payment['late'])->toBeFalse()
                ->and($payment['transfer']['to'])->toEqual($to)
                ->and($payment['transfer']['qr_text'])->toBe(VietQrPayload::forTransfer($to))
                ->and($payment['transfer']['qr_svg'])->toContain('<svg')->not->toContain($code)
                ->and(array_key_exists('id', $payment))->toBeFalse();
        }
    }
});

it('refuses how to pay to a member without billing.manage, and with no website', function (): void {
    $ulid = fppOrder();
    $payment = fn (CustomerBilling $b, User $u) => $b->payment($u, $ulid);

    foreach ([blockLibraryUser(1, 'admin'), blockLibraryUser(1, 'editor'), blockLibraryUser(3, 'owner')] as $who) {
        expect(fn () => fppAs($who, 1, $payment))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $payment(app(CustomerBilling::class), blockLibraryUser(1, 'owner')))->toThrow(AuthorizationException::class);
});

it('finds no payment for an order of another website or customer, nor for one a transfer would not pay', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $payment = fn (string $reference) => fppAs($owner, 1, fn (CustomerBilling $b, User $u) => $b->payment($u, $reference));
    $over = ['status' => 'expired', 'created_at' => now()->subDays(9), 'expires_at' => now()->subDays(2)];

    $running = ['status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()];
    $none = [
        'another website of the customer' => fn () => fppOrder(1, 2),
        'another customer' => fn () => fppOrder(2, 3),
        'this website under another customer' => fn () => fppOrder(2, 1),
        'paid' => fn () => fppOrder(order: fppPaid(now()), plan: $running),
        'cancelled' => fn () => fppOrder(order: ['status' => 'cancelled']),
        'through another gateway' => fn () => fppOrder(order: ['gateway' => 'whmcs']),
        'services, their late days over' => fn () => fppOrder(order: ['created_at' => now()->subDays(15), 'expires_at' => now('Asia/Ho_Chi_Minh')->startOfDay()->subDays(7)->subMinute()->utc()], plan: null),
        'a first plan, its late days over and the pass that ends it still to come' => fn () => fppOrder(order: ['status' => 'expired', 'created_at' => now()->subDays(15), 'expires_at' => now('Asia/Ho_Chi_Minh')->startOfDay()->subDays(7)->subMinute()->utc()]),
        'a top-up, which no payment applies' => fn () => fppOrder(order: ['purpose' => 'topup'], plan: null),
        'its plan ended' => fn () => fppOrder(order: $over, plan: ['status' => 'expired']),
        'its plan runs already' => fn () => fppOrder(plan: $running),
        'a renewal of a period gone by' => fn () => fppOrder(order: ['purpose' => 'renew', 'composition' => fppRenewal(now()->subMonth())], plan: $running),
    ];
    foreach ($none as $case => $open) {
        $ulid = $open();
        expect($payment($ulid))->toBeNull($case)
            ->and($payment(fppCode($ulid)))->toBeNull($case);
    }
    expect($payment('NOSUCHCODE'))->toBeNull()
        ->and($payment("x' or 1=1"))->toBeNull()
        ->and($payment(''))->toBeNull();

    // past its time to pay, its plan still waiting: a late transfer starts it
    expect($payment(fppOrder(order: $over))['late'])->toBeTrue()
        // an order of services has no plan to wait on
        ->and($payment(fppOrder(plan: null))['late'])->toBeFalse()
        ->and($payment(fppOrder(order: ['created_at' => now()->subDays(14), 'expires_at' => now('Asia/Ho_Chi_Minh')->startOfDay()->subDays(7)->utc()], plan: null))['late'])->toBeTrue();

    // the renewal of the very next period, of a plan older than a first plan may wait: its own time to pay
    $renewal = fppOrder(order: ['purpose' => 'renew', 'composition' => fppRenewal($end = now()->addDays(5)->startOfSecond())], plan: [...$running, 'created_at' => now()->subDays(60), 'current_period_end' => $end]);
    expect($payment($renewal)['ulid'])->toBe($renewal)
        ->and($payment($renewal)['late'])->toBeFalse();
});

it('shows how to pay a plan change only while its time to pay runs', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $end = now()->addDays(20)->startOfSecond();
    $change = fn (array $order): string => fppOrder(order: [
        'purpose' => 'upgrade', 'composition' => json_encode(['kind' => 'change', 'from' => ['item' => 1, 'price' => null, 'set' => null], 'period' => ['end' => $end->toIso8601String()]]), ...$order,
    ], plan: ['status' => 'active', 'current_period_start' => now()->subDays(10), 'current_period_end' => $end]);
    $payment = fn (string $ulid) => fppAs($owner, 1, fn (CustomerBilling $b, User $u) => $b->payment($u, $ulid));

    $open = $change([]);
    expect($payment($open)['amount_vnd'])->toBe(110_000);

    // the period after this one paid already, by a renewal priced on the plan the change moves from
    fppOrder(order: [
        ...fppPaid(now()), 'purpose' => 'renew', 'cycle' => 'monthly', 'composition' => fppRenewal($end),
        'subscription_id' => DB::table('billing_checkouts')->where('ulid', $open)->value('subscription_id'),
    ], plan: null);
    expect($payment($open))->toBeNull();

    expect($payment($change(['status' => 'expired', 'created_at' => now()->subDays(9), 'expires_at' => now()->subDay()])))->toBeNull();
});

it('says that no receiving account is set, the order still shown', function (): void {
    $ulid = fppOrder();
    DB::table('platform_settings')->where('group_name', 'billing')->delete();

    $payment = fppAs(blockLibraryUser(1, 'owner'), 1, fn (CustomerBilling $b, User $u) => $b->payment($u, $ulid));

    expect($payment['amount_vnd'])->toBe(110_000)
        ->and($payment['transfer'])->toBeNull();
});

it('shows the customer\'s own buyer to billing.manage alone', function (): void {
    $buyer = fn (CustomerBilling $b, User $u) => $b->buyer($u);
    $owner = blockLibraryUser(1, 'owner');
    expect(fppAs($owner, 1, $buyer))->toBeNull();

    foreach ([1 => 'Nguyễn Văn An', 2 => 'Trần Thị Bình'] as $tenant => $name) {
        DB::table('billing_accounts')->insert([
            'tenant_id' => $tenant, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT000000000000000000'.$tenant, 'buyer_kind' => 'person',
            'buyer_name' => $name, 'invoice_email' => 'khach'.$tenant.'@example.test',
        ]);
    }

    $mine = fppAs($owner, 1, $buyer);
    expect(array_diff_key($mine, ['updated_at' => 0]))->toBe([
        'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'tax_code' => null, 'address' => null, 'invoice_email' => 'khach1@example.test',
    ])
        ->and(fppAs(blockLibraryUser(1, 'accountant', ['billing.manage']), 1, $buyer)['buyer_name'])->toBe('Nguyễn Văn An')
        ->and(fppAs(blockLibraryUser(3, 'owner'), 3, $buyer)['buyer_name'])->toBe('Trần Thị Bình');

    foreach ([blockLibraryUser(1, 'admin'), blockLibraryUser(3, 'owner')] as $who) {
        expect(fn () => fppAs($who, 1, $buyer))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $buyer(app(CustomerBilling::class), $owner))->toThrow(AuthorizationException::class);
});
