<?php

use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiUsageRefused;
use App\Modules\Shared\Ai\AiHold;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * AI credit lots (migrations 2137_01_01_000000 and 000100): units a customer bought once, spent after
 * the month's allowance, the lot that expires first first. A paid AI top-up gives its lot through
 * ai_credit_grant(checkout ulid), once; ai_usage_hold / ai_usage_settle / ai_usage_pool count them.
 * Per customer, month and book: room = max(0, limit − (used − from_lots)) + live lots − live holds.
 *
 * seedTenancy: tenant 1 owns sites 1 and 2. Here tenant 2 owns site 3.
 */

beforeEach(function (): void {
    seedTenancy();
    resetAiLedger();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_credit_lots restart identity');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

function aclPeriod(): string
{
    return app(AiQuotaBook::class)->period();
}

/** A catalog item: an AI pack by default (one-off, 12 months, account-wide); its id. */
function aclItem(string $book = 'words', int $units = 1000, ?int $validMonths = 12, string $kind = 'ai_pack', string $recurrence = 'once'): int
{
    $pack = $kind === 'ai_pack';

    return (int) DB::connection('pgsql_admin')->table('billing_items')->insertGetId([
        'code' => 'acl.'.Str::lower(Str::random(12)), 'kind' => $kind, 'recurrence' => $recurrence,
        'scope' => $pack ? 'account' : 'site', 'book' => $pack ? $book : null, 'units' => $pack ? $units : null,
        'valid_months' => $pack && $recurrence === 'once' ? $validMonths : null,
    ]);
}

/**
 * A checkout of $lines ([item id, quantity] each) opened for $tenant, then paid ($appliedAt: when the
 * payment was confirmed) or cancelled, as $status says; its ulid and id.
 *
 * @param  list<array{0: int, 1: int}>  $lines
 * @return array{ulid: string, id: int}
 */
function aclCheckout(array $lines, string $purpose = 'topup', string $status = 'paid', ?Carbon $appliedAt = null, int $tenant = 1, ?int $site = 1): array
{
    $admin = DB::connection('pgsql_admin');
    $ulid = (string) Str::ulid();
    $net = array_sum(array_map(static fn (array $l): int => 100_000 * $l[1], $lines));
    $id = $admin->transaction(function () use ($admin, $ulid, $net, $lines, $purpose, $tenant, $site): int {
        $id = (int) $admin->table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => Str::upper(Str::random(10)), 'tenant_id' => $tenant, 'site_id' => $site, 'purpose' => $purpose,
            'net_vnd' => $net, 'vat_vnd' => 0, 'amount_vnd' => $net, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        foreach ($lines as [$item, $quantity]) {
            $admin->table('billing_checkout_lines')->insert([
                'checkout_id' => $id, 'item_id' => $item, 'label' => 'Gói AI', 'quantity' => $quantity, 'unit_price_vnd' => 100_000,
                'net_vnd' => 100_000 * $quantity, 'tax_code' => 'none', 'vat_rate_bp' => 0,
            ]);
        }

        return $id;
    });
    if ($status === 'paid') {
        $at = ($appliedAt ?? now('UTC'))->format('Y-m-d H:i:s.uP');
        $admin->table('billing_checkouts')->where('id', $id)->update([
            'status' => 'paid', 'gateway_ref' => 'FT'.Str::upper(Str::random(10)), 'received_vnd' => $net, 'paid_at' => $at, 'applied_at' => $at,
        ]);
    } elseif ($status === 'cancelled') {
        $admin->table('billing_checkouts')->where('id', $id)->update(['status' => 'cancelled']);
    }

    return ['ulid' => $ulid, 'id' => $id];
}

/** ai_credit_grant as the app runs it (app_user, no website context): the lot's ulid, or the SQLSTATE. */
function aclGrant(string $checkoutUlid): string
{
    try {
        return (string) DB::scalar('select public.ai_credit_grant(?)', [$checkoutUlid]);
    } catch (QueryException $e) {
        return 'SQLSTATE '.(is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown');
    }
}

/**
 * A lot of $units of $book for $tenant expiring at $expiresAt, written straight into the table (as the
 * grant would, with any expiry), on an open top-up checkout of its own; the lot's id.
 */
function aclLot(int $units, Carbon $expiresAt, string $book = 'words', int $tenant = 1): int
{
    $checkout = aclCheckout([[aclItem($book), 1]], status: 'open', tenant: $tenant, site: null);
    $created = $expiresAt->copy()->subDays(30);

    return (int) DB::connection('pgsql_admin')->table('ai_credit_lots')->insertGetId([
        'ulid' => $checkout['ulid'], 'tenant_id' => $tenant, 'checkout_id' => $checkout['id'], 'book' => $book,
        'units_total' => $units, 'units_left' => $units, 'expires_at' => $expiresAt->format('Y-m-d H:i:s.uP'),
        'created_at' => ($created->isFuture() ? now() : $created)->format('Y-m-d H:i:s.uP'),
    ]);
}

function aclLeft(int $lot): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_credit_lots')->where('id', $lot)->value('units_left');
}

/**
 * ai_usage_settle on the app connection inside $site's context: outcome, used, held, from_lots and
 * lots_left, or the SQLSTATE.
 *
 * @return array<string, int|string>|string
 */
function aclSettle(int $site, int $units, int $limit, ?string $hold = null, string $book = 'words', ?string $ulid = null, int $cost = 100): array|string
{
    $ulid ??= (string) Str::ulid();
    try {
        $row = app(Tenancy::class)->enter($site, fn (): mixed => DB::selectOne(
            'select outcome, used, held, from_lots, lots_left from public.ai_usage_settle(p_ulid => ?, p_request_ulid => ?, '
            .'p_attempt => 1::smallint, p_part => null, p_task => ?, p_channel_id => 1, p_key_id => 1, p_status => ?, '
            .'p_error_code => null, p_input_tokens => 0, p_output_tokens => 0, p_cache_read_tokens => 0, p_cache_write_tokens => 0, '
            .'p_images => 0::smallint, p_search_calls => 0::smallint, p_cost_micro_usd => ?::bigint, p_book => ?, p_units => ?::integer, '
            .'p_hold_ulid => ?, p_limit => ?::bigint, p_period => ?::date, p_latency_ms => null, p_user_id => null)',
            [$ulid, $ulid, $book === 'images' ? 'image_generate' : 'translate', 'ok', $cost, $book, $units, $hold, $limit, aclPeriod()],
        ));
    } catch (QueryException $e) {
        return 'SQLSTATE '.(is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown');
    }
    $row = (array) $row;

    return ['outcome' => (string) $row['outcome'], 'used' => (int) $row['used'], 'held' => (int) $row['held'], 'from_lots' => (int) $row['from_lots'], 'lots_left' => (int) $row['lots_left']];
}

/** A hold through the app's ledger (committed on its own connection): the units left, or null. */
function aclHold(int $site, int $units, int $limit, int $seconds = 300, ?string $ulid = null, string $book = 'words'): ?int
{
    return app(Tenancy::class)->enter($site, fn (): ?int => app(AiUsageLedger::class)->hold($ulid ?? (string) Str::ulid(), aclPeriod(), $book, $units, $limit, $seconds));
}

/** A hold of $units words through the app's book (AiQuotaBook), taken with the limit $limit, by site $site. */
function aclBookHold(int $site, int $units, int $limit): AiHold
{
    $hold = new AiHold((string) Str::ulid(), AiTask::Translate, $units, $limit, aclPeriod(), 300, $site);
    expect(app(Tenancy::class)->enter($site, fn (): ?int => app(AiUsageBook::class)->hold($hold)))->not->toBeNull();

    return $hold;
}

/** The charge of $units through the app's book (AiQuotaBook) inside the hold's website: the month's used units after. */
function aclBookSettle(AiHold $hold, int $units, string $attempt): ?int
{
    return app(Tenancy::class)->enter((int) $hold->siteId, fn (): ?int => app(AiUsageBook::class)->settle($hold, $attempt, 'ok', $units));
}

/** @return array<string, mixed> the units charged and the error code of attempt $ulid */
function aclEvent(string $ulid): array
{
    return (array) DB::connection('pgsql_admin')->table('ai_usage_events')->where('ulid', $ulid)->first(['units_charged', 'error_code']);
}

/** @return array<string, int> */
function aclPool(int $site, string $book = 'words'): array
{
    $row = (array) app(Tenancy::class)->enter($site, fn (): mixed => DB::selectOne('select used, held, from_lots, lots_left from public.ai_usage_pool(?::date, ?)', [aclPeriod(), $book]));

    return array_map('intval', $row);
}

/** @return array<string, int> */
function aclMonth(int $tenant = 1, ?string $period = null): array
{
    $row = DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', $tenant)->where('period', $period ?? aclPeriod())
        ->first(['words_used', 'words_from_lots', 'images_used', 'images_from_lots']);

    return $row === null ? [] : array_map('intval', (array) $row);
}

/** The SQLSTATE $run fails with on the privileged connection, or null. */
function aclAdminFails(Closure $run): ?string
{
    try {
        DB::connection('pgsql_admin')->transaction(fn () => $run(DB::connection('pgsql_admin')));
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }

    return null;
}

it('keeps the lots in a platform table with its checks, its spending index and a guard', function (): void {
    $admin = DB::connection('pgsql_admin');
    $columns = collect($admin->select("select column_name, data_type, is_nullable from information_schema.columns where table_schema = 'public' and table_name = 'ai_credit_lots' order by ordinal_position"))
        ->mapWithKeys(fn (object $c): array => [$c->column_name => $c->data_type.($c->is_nullable === 'NO' ? ' not null' : '')])->all();
    expect($columns)->toBe([
        'id' => 'bigint not null', 'ulid' => 'character not null', 'tenant_id' => 'bigint not null', 'checkout_id' => 'bigint not null',
        'book' => 'character varying not null', 'units_total' => 'integer not null', 'units_left' => 'integer not null',
        'expires_at' => 'timestamp with time zone not null', 'created_at' => 'timestamp with time zone not null',
        'updated_at' => 'timestamp with time zone not null',
    ])
        ->and($admin->scalar("select indexdef from pg_indexes where indexname = 'ai_credit_lots_spend_index'"))
        ->toBe('CREATE INDEX ai_credit_lots_spend_index ON public.ai_credit_lots USING btree (tenant_id, book, expires_at, id)')
        ->and($admin->scalar("select relrowsecurity from pg_class where oid = 'public.ai_credit_lots'::regclass"))->toBeFalse();

    $checkout = aclCheckout([[aclItem(), 1]], status: 'open');
    $row = fn (array $with = []): array => ['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'checkout_id' => $checkout['id'], 'book' => 'words', 'units_total' => 10, 'units_left' => 10, 'expires_at' => now()->addYear(), ...$with];
    expect(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->insert($row(['units_left' => 11]))))->toBe('23514')
        ->and(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->insert($row(['units_left' => -1]))))->toBe('23514')
        ->and(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->insert($row(['units_total' => 0, 'units_left' => 0]))))->toBe('23514')
        ->and(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->insert($row(['book' => 'video']))))->toBe('23514')
        ->and(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->insert($row(['expires_at' => now()->subSecond()]))))->toBe('23514')
        ->and(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->insert($row())))->toBeNull()
        ->and(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->insert($row())))->toBe('23505'); // one lot per checkout

    // the guard holds even for the privileged role: units_left only goes down, nothing else changes, no delete
    $lot = (int) $admin->table('ai_credit_lots')->value('id');
    $update = fn (array $set): ?string => aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->where('id', $lot)->update($set));
    expect($update(['book' => 'images']))->toBe('23514')
        ->and($update(['units_total' => 20]))->toBe('23514')
        ->and($update(['expires_at' => now()->addYears(2)]))->toBe('23514')
        ->and($update(['tenant_id' => 2]))->toBe('23514')
        ->and($update(['units_left' => 9]))->toBeNull()
        ->and($update(['units_left' => 10]))->toBe('23514')
        ->and(aclAdminFails(fn ($db) => $db->table('ai_credit_lots')->where('id', $lot)->delete()))->toBe('23514')
        ->and(aclLeft($lot))->toBe(9);

    // the month's lot columns start at 0 and never pass what was used
    $admin->table('ai_usage_monthly')->insert(['tenant_id' => 1, 'period' => aclPeriod(), 'words_used' => 5, 'images_used' => 2]);
    $month = fn (array $set): ?string => aclAdminFails(fn ($db) => $db->table('ai_usage_monthly')->where('tenant_id', 1)->update($set));
    expect(aclMonth())->toBe(['words_used' => 5, 'words_from_lots' => 0, 'images_used' => 2, 'images_from_lots' => 0])
        ->and($month(['words_from_lots' => 6]))->toBe('23514')
        ->and($month(['images_from_lots' => 3]))->toBe('23514')
        ->and($month(['words_from_lots' => -1]))->toBe('23514')
        ->and($month(['words_from_lots' => 5, 'images_from_lots' => 2]))->toBeNull();
});

it('lets the app read the lots but write them only through the functions, owned by ai_owner', function (): void {
    aclLot(10, now()->addYear());
    $state = function (Closure $run): ?string {
        try {
            app(Tenancy::class)->enter(1, $run);
        } catch (QueryException $e) {
            return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
        }

        return null;
    };
    $checkout = (int) DB::connection('pgsql_admin')->table('billing_checkouts')->value('id');

    expect($state(fn () => DB::table('ai_credit_lots')->count()))->toBeNull()
        ->and($state(fn () => DB::insert("insert into ai_credit_lots (ulid, tenant_id, checkout_id, book, units_total, units_left, expires_at) values ('X', 1, ?, 'words', 5, 5, now() + interval '1 day')", [$checkout])))->toBe('42501')
        ->and($state(fn () => DB::update('update ai_credit_lots set units_left = 0')))->toBe('42501')
        ->and($state(fn () => DB::delete('delete from ai_credit_lots')))->toBe('42501')
        ->and($state(fn () => DB::update('update ai_usage_monthly set words_from_lots = 0')))->toBe('42501')
        ->and($state(fn () => DB::scalar("select public.ai_credit_lots_left(1, 'words', now())")))->toBe('42501')
        ->and(aclLeft((int) DB::connection('pgsql_admin')->table('ai_credit_lots')->value('id')))->toBe(10);

    $procs = collect(DB::connection('pgsql_admin')->select(<<<'SQL'
        select p.proname, p.pronargs, pg_get_userbyid(p.proowner) as owner, p.prosecdef,
               array_to_string(p.proconfig, '|') as config,
               has_function_privilege('app_user', p.oid, 'EXECUTE') as app,
               coalesce(array_to_string(p.proacl, ',') ~ '(^|,)=X', true) as public_exec
        from pg_proc p join pg_namespace n on n.oid = p.pronamespace
        where n.nspname = 'public' and p.proname in ('ai_credit_grant', 'ai_credit_lots_left', 'ai_usage_settle', 'ai_usage_pool', 'ai_usage_hold')
        order by p.proname, p.pronargs
        SQL))->map(fn (object $p): string => implode(' ', [$p->proname, $p->pronargs, $p->owner, $p->prosecdef ? 'definer' : 'invoker', $p->config, $p->app ? 'app' : 'no-app', $p->public_exec ? 'public' : 'no-public']))->all();

    expect($procs)->toBe([
        'ai_credit_grant 1 ai_owner definer search_path=pg_catalog, pg_temp|TimeZone=UTC app no-public',
        'ai_credit_lots_left 3 ai_owner invoker search_path=pg_catalog, pg_temp no-app no-public',
        'ai_usage_hold 4 ai_owner definer search_path=pg_catalog, pg_temp|TimeZone=UTC no-app no-public',  // the aggregate hold of 2108_000100, closed to the app
        'ai_usage_hold 6 ai_owner definer search_path=pg_catalog, pg_temp|TimeZone=UTC app no-public',
        'ai_usage_pool 2 ai_owner definer search_path=pg_catalog, pg_temp|TimeZone=UTC app no-public',
        'ai_usage_settle 23 ai_owner definer search_path=pg_catalog, pg_temp|TimeZone=UTC app no-public',
    ]);
});

it('gives a paid AI top-up one lot, once, sized and dated from the checkout and its item', function (): void {
    $applied = now('UTC')->subMonthNoOverflow()->startOfMonth()->addDays(9)->setTime(3, 4, 5, 678901);
    $words = aclCheckout([[aclItem('words', 5_000, 12), 3]], appliedAt: $applied);

    expect(aclGrant($words['ulid']))->toBe($words['ulid'])
        ->and(aclGrant($words['ulid']))->toBe($words['ulid']); // a replayed confirmation: the same lot

    $lot = (array) DB::connection('pgsql_admin')->selectOne(
        "select ulid, tenant_id, checkout_id, book, units_total, units_left, to_char(expires_at at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') as expires from ai_credit_lots",
    );
    expect(DB::connection('pgsql_admin')->table('ai_credit_lots')->count())->toBe(1)
        ->and($lot)->toBe([
            'ulid' => $words['ulid'], 'tenant_id' => 1, 'checkout_id' => $words['id'], 'book' => 'words',
            'units_total' => 15_000, 'units_left' => 15_000, 'expires' => $applied->copy()->addMonthsNoOverflow(12)->format('Y-m-d H:i:s.u'),
        ]);

    // another customer's pack of images, valid two months
    $images = aclCheckout([[aclItem('images', 40, 2), 1]], appliedAt: $applied, tenant: 2, site: 3);
    expect(aclGrant($images['ulid']))->toBe($images['ulid'])
        ->and((array) DB::connection('pgsql_admin')->selectOne(
            "select tenant_id, book, units_total, to_char(expires_at at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') as expires from ai_credit_lots where checkout_id = ?",
            [$images['id']],
        ))->toBe(['tenant_id' => 2, 'book' => 'images', 'units_total' => 40, 'expires' => $applied->copy()->addMonthsNoOverflow(2)->format('Y-m-d H:i:s.u')]);
});

it('refuses a grant for anything but a paid top-up of exactly one one-off AI pack, writing nothing', function (): void {
    $pack = aclItem();
    $cases = [
        'open' => aclCheckout([[$pack, 1]], status: 'open')['ulid'],
        'cancelled' => aclCheckout([[$pack, 1]], status: 'cancelled')['ulid'],
        'paid service' => aclCheckout([[$pack, 1]], purpose: 'service')['ulid'],
        'two lines' => aclCheckout([[$pack, 1], [aclItem('images', 10), 1]])['ulid'],
        'not an AI pack' => aclCheckout([[aclItem(kind: 'service'), 1]])['ulid'],
        'monthly AI pack' => aclCheckout([[aclItem(recurrence: 'monthly'), 1]])['ulid'],
        'past an integer' => aclCheckout([[aclItem('words', 1_000_000), 2_148]])['ulid'],
        'unknown' => (string) Str::ulid(),
    ];

    expect(array_map(aclGrant(...), $cases))->toBe(array_fill_keys(array_keys($cases), 'SQLSTATE 22023'))
        ->and(DB::connection('pgsql_admin')->table('ai_credit_lots')->count())->toBe(0);

    // the largest pack that fits is given
    $fits = aclCheckout([[aclItem('words', 1_000_000), 2_147]]);
    expect(aclGrant($fits['ulid']))->toBe($fits['ulid'])
        ->and((int) DB::connection('pgsql_admin')->table('ai_credit_lots')->value('units_total'))->toBe(2_147_000_000);
});

it('spends the month first and the lot only past it: limit 100, lot 50, used 120 leaves 30', function (): void {
    $lot = aclLot(50, now()->addMonths(6));

    expect(aclSettle(1, 100, 100))->toBe(['outcome' => 'settled', 'used' => 100, 'held' => 0, 'from_lots' => 0, 'lots_left' => 50])
        ->and(aclLeft($lot))->toBe(50)
        ->and(aclSettle(2, 20, 100))->toBe(['outcome' => 'settled', 'used' => 120, 'held' => 0, 'from_lots' => 20, 'lots_left' => 30])
        ->and(aclLeft($lot))->toBe(30)
        ->and(aclMonth())->toBe(['words_used' => 120, 'words_from_lots' => 20, 'images_used' => 0, 'images_from_lots' => 0])
        ->and(aclPool(2))->toBe(['used' => 120, 'held' => 0, 'from_lots' => 20, 'lots_left' => 30]);

    // exactly 30 are left for a hold: 31 do not fit, 30 do with nothing over
    expect(aclHold(1, 31, 100))->toBeNull()
        ->and(aclHold(1, 30, 100))->toBe(0)
        ->and(aclHold(2, 1, 100))->toBeNull()
        ->and(aclPool(1))->toBe(['used' => 120, 'held' => 30, 'from_lots' => 20, 'lots_left' => 30]);

    // another customer's lot pays nothing of this one's
    expect(aclSettle(3, 1, 0)['outcome'])->toBe('clamped')
        ->and(aclLeft($lot))->toBe(30);
});

it('spends the lot that expires first first, then the lower id, whenever each was bought', function (): void {
    $soon = now()->addDays(30)->startOfSecond();
    $late = aclLot(10, now()->addDays(300));        // bought first, expires last
    $first = aclLot(10, $soon);
    $tie = aclLot(10, $soon);                        // same expiry, higher id

    expect(aclSettle(1, 15, 0))->toMatchArray(['outcome' => 'settled', 'used' => 15, 'from_lots' => 15, 'lots_left' => 15])
        ->and([aclLeft($late), aclLeft($first), aclLeft($tie)])->toBe([10, 0, 5])
        ->and(aclSettle(1, 10, 0))->toMatchArray(['outcome' => 'settled', 'used' => 25, 'from_lots' => 25, 'lots_left' => 5])
        ->and([aclLeft($late), aclLeft($first), aclLeft($tie)])->toBe([5, 0, 0]);
});

it('never counts or spends an expired lot', function (): void {
    $expired = aclLot(50, now()->subHour());

    expect(aclHold(1, 1, 0))->toBeNull()
        ->and(aclSettle(1, 1, 0))->toMatchArray(['outcome' => 'clamped', 'used' => 0, 'from_lots' => 0, 'lots_left' => 0])
        ->and(aclPool(1))->toBe(['used' => 0, 'held' => 0, 'from_lots' => 0, 'lots_left' => 0])
        ->and(aclLeft($expired))->toBe(50);   // what was left unused at expiry stays recorded
});

it('lets a hold count only a lot that outlives it, while a settle may still spend that lot', function (): void {
    $lot = aclLot(40, now()->addSeconds(200));

    expect(aclHold(1, 10, 0, 300))->toBeNull();
    $hold = (string) Str::ulid();
    expect(aclHold(1, 10, 0, 100, $hold))->toBe(30)
        // a charge without a hold counts the lot until it expires, minus the live hold
        ->and(aclSettle(2, 5, 0))->toMatchArray(['outcome' => 'settled', 'used' => 5, 'held' => 10, 'from_lots' => 5, 'lots_left' => 35])
        ->and(aclSettle(1, 10, 0, $hold))->toMatchArray(['outcome' => 'settled', 'used' => 15, 'held' => 0, 'from_lots' => 15, 'lots_left' => 25])
        ->and(aclLeft($lot))->toBe(25);
});

it('charges only what the lots still pay when a lot was spent elsewhere after the hold, flagged over_limit', function (): void {
    $lot = aclLot(30, now()->addDay());
    $hold = (string) Str::ulid();
    expect(aclHold(1, 20, 0, 300, $hold))->toBe(10);

    // another month's charge (at the month boundary) took 25 of the lot meanwhile
    DB::connection('pgsql_admin')->table('ai_credit_lots')->where('id', $lot)->update(['units_left' => 5]);

    $ulid = (string) Str::ulid();
    expect(aclSettle(1, 20, 0, $hold, ulid: $ulid, cost: 777))->toBe(['outcome' => 'clamped', 'used' => 5, 'held' => 0, 'from_lots' => 5, 'lots_left' => 0])
        ->and(aclLeft($lot))->toBe(0)
        ->and((array) DB::connection('pgsql_admin')->table('ai_usage_events')->where('ulid', $ulid)->first(['units_charged', 'error_code', 'cost_micro_usd']))
        ->toBe(['units_charged' => 5, 'error_code' => 'over_limit', 'cost_micro_usd' => 777])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
});

it('charges nothing from a lot that expired after the hold, without an error', function (): void {
    $lot = aclLot(30, now()->addDay());
    $hold = (string) Str::ulid();
    expect(aclHold(1, 20, 0, 300, $hold))->toBe(10);

    // a hold counts only lots that outlive it, so this cannot happen by the clock alone: the guard is
    // switched off for this one write to stage it
    $admin = DB::connection('pgsql_admin');
    $admin->transaction(function () use ($admin, $lot): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('ai_credit_lots')->where('id', $lot)->update(['expires_at' => now()->subMinute()]);
    });

    expect(aclSettle(1, 20, 0, $hold))->toBe(['outcome' => 'clamped', 'used' => 0, 'held' => 0, 'from_lots' => 0, 'lots_left' => 0])
        ->and(aclLeft($lot))->toBe(30)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_events')->value('error_code'))->toBe('over_limit');
});

it('counts lots apart per book', function (): void {
    $images = aclLot(5, now()->addMonth(), 'images');

    expect(aclSettle(1, 1, 0))->toMatchArray(['outcome' => 'clamped', 'used' => 0, 'lots_left' => 0])
        ->and(aclSettle(1, 3, 1, book: 'images'))->toMatchArray(['outcome' => 'settled', 'used' => 3, 'from_lots' => 2, 'lots_left' => 3])
        ->and(aclLeft($images))->toBe(3)
        ->and(aclMonth())->toBe(['words_used' => 0, 'words_from_lots' => 0, 'images_used' => 3, 'images_from_lots' => 2])
        ->and(aclPool(1, 'images'))->toBe(['used' => 3, 'held' => 0, 'from_lots' => 2, 'lots_left' => 3]);
});

it('starts every month at 0 from lots while a lot carries over from one month to the next', function (): void {
    $previous = now('Asia/Ho_Chi_Minh')->startOfMonth()->subMonthNoOverflow()->toDateString();
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->insert(['tenant_id' => 1, 'period' => $previous, 'words_used' => 500, 'words_from_lots' => 200]);
    $lot = aclLot(100, now()->addMonths(3));

    expect(aclPool(1))->toBe(['used' => 0, 'held' => 0, 'from_lots' => 0, 'lots_left' => 100])
        ->and(aclSettle(1, 120, 100))->toMatchArray(['used' => 120, 'from_lots' => 20, 'lots_left' => 80])
        ->and(aclLeft($lot))->toBe(80)
        ->and(aclMonth(1, $previous))->toMatchArray(['words_used' => 500, 'words_from_lots' => 200]);
});

it('never gives lot units back when the limit rises mid-month, and spends lots first once it drops', function (): void {
    $lot = aclLot(50, now()->addMonths(6));
    aclSettle(1, 120, 100);                           // 20 from the lot

    // the plan went up to 200: the 20 stay paid by the lot, and the month (100 of its 200 paid so far)
    // pays the next 90 whole, though used (210) passes the limit
    expect(aclSettle(1, 90, 200))->toMatchArray(['outcome' => 'settled', 'used' => 210, 'from_lots' => 20, 'lots_left' => 30])
        // room = max(0, 200 − (210 − 20)) + 30 = 40
        ->and(aclHold(2, 41, 200))->toBeNull()
        ->and(aclHold(2, 40, 200, 300, $hold = (string) Str::ulid()))->toBe(0)
        ->and(app(Tenancy::class)->enter(2, fn (): int => app(AiUsageLedger::class)->release($hold)))->toBe(40)
        // the plan went down to 50, under what the month already paid (190): all of the next charge is the lot's
        ->and(aclSettle(1, 10, 50))->toMatchArray(['outcome' => 'settled', 'used' => 220, 'from_lots' => 30, 'lots_left' => 20])
        ->and(aclHold(2, 21, 50))->toBeNull()
        ->and(aclLeft($lot))->toBe(20);
});

it('clamps a charge without a hold to the room, lots counted, and records it once however often it is replayed', function (): void {
    $lot = aclLot(5, now()->addMonth());
    $ulid = (string) Str::ulid();

    expect(aclSettle(1, 20, 10, ulid: $ulid))->toBe(['outcome' => 'clamped', 'used' => 15, 'held' => 0, 'from_lots' => 5, 'lots_left' => 0])
        ->and(aclSettle(1, 20, 10, ulid: $ulid))->toBe(['outcome' => 'duplicate', 'used' => 15, 'held' => 0, 'from_lots' => 5, 'lots_left' => 0])
        ->and(aclLeft($lot))->toBe(0)
        ->and((array) DB::connection('pgsql_admin')->table('ai_usage_events')->where('ulid', $ulid)->first(['units_charged', 'error_code']))
        ->toBe(['units_charged' => 15, 'error_code' => 'over_limit'])
        ->and(aclMonth())->toBe(['words_used' => 15, 'words_from_lots' => 5, 'images_used' => 0, 'images_from_lots' => 0]);
});

it('replays a settle that took lot units without taking them again', function (): void {
    $lot = aclLot(50, now()->addMonth());
    $ulid = (string) Str::ulid();

    expect(aclSettle(1, 10, 0, ulid: $ulid))->toBe(['outcome' => 'settled', 'used' => 10, 'held' => 0, 'from_lots' => 10, 'lots_left' => 40])
        ->and(aclSettle(2, 10, 0, ulid: $ulid))->toBe(['outcome' => 'duplicate', 'used' => 10, 'held' => 0, 'from_lots' => 10, 'lots_left' => 40])
        ->and(aclLeft($lot))->toBe(40)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_events')->count())->toBe(1);
});

it('counts exactly as before when the customer has no lot', function (): void {
    $hold = (string) Str::ulid();

    expect(aclHold(1, 60, 100, 300, $hold))->toBe(40)
        ->and(aclHold(2, 41, 100))->toBeNull()
        ->and(aclSettle(1, 55, 100, $hold))->toBe(['outcome' => 'settled', 'used' => 55, 'held' => 0, 'from_lots' => 0, 'lots_left' => 0])
        ->and(aclSettle(2, 50, 100))->toBe(['outcome' => 'clamped', 'used' => 100, 'held' => 0, 'from_lots' => 0, 'lots_left' => 0])
        ->and(aclPool(1))->toBe(['used' => 100, 'held' => 0, 'from_lots' => 0, 'lots_left' => 0]);
});

it('settles a hold against the allowance valid when it ends, so a raised allowance pays before any lot', function (): void {
    aiWordsPlan(100);
    $lot = aclLot(50, now()->addMonths(6));
    $hold = aclBookHold(1, 100, 100);                 // room at 100: 100 + the lot's 50

    // the plan rises to 1000 while the part runs, and another part of the customer charges 80
    aiWordsPlan(1000);
    expect(aclSettle(2, 80, 1000))->toMatchArray(['outcome' => 'settled', 'used' => 80, 'from_lots' => 0]);

    // 180 of 1000: the allowance pays the whole part (with the hold's 100 the lot would have paid 80)
    $attempt = (string) Str::ulid();
    expect(aclBookSettle($hold, 100, $attempt))->toBe(180)
        ->and(aclLeft($lot))->toBe(50)
        ->and(aclMonth())->toMatchArray(['words_used' => 180, 'words_from_lots' => 0])
        ->and(aclEvent($attempt))->toBe(['units_charged' => 100, 'error_code' => null]);
});

it('charges a hold in full from a raised allowance when the customer has no lot', function (): void {
    aiWordsPlan(100);
    $hold = aclBookHold(1, 100, 100);

    aiWordsPlan(1000);
    expect(aclSettle(2, 80, 1000))->toMatchArray(['outcome' => 'settled', 'used' => 80]);

    // with the hold's 100 only 20 would be charged, flagged over_limit
    $attempt = (string) Str::ulid();
    expect(aclBookSettle($hold, 100, $attempt))->toBe(180)
        ->and(aclMonth())->toMatchArray(['words_used' => 180, 'words_from_lots' => 0])
        ->and(aclEvent($attempt))->toBe(['units_charged' => 100, 'error_code' => null]);
});

it('charges a part started inside the allowance in full though the allowance dropped while it ran, spending no lot', function (): void {
    aiWordsPlan(100);
    $lot = aclLot(50, now()->addMonths(6));
    $hold = aclBookHold(1, 60, 100);

    // the plan drops to 50: the hold reserved 60 of 100, so the month pays all 60 (as before credit lots)
    aiWordsPlan(50);
    $attempt = (string) Str::ulid();
    expect(aclBookSettle($hold, 60, $attempt))->toBe(60)
        ->and(aclLeft($lot))->toBe(50)
        ->and(aclMonth())->toMatchArray(['words_used' => 60, 'words_from_lots' => 0])
        ->and(aclEvent($attempt))->toBe(['units_charged' => 60, 'error_code' => null])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
});

it('charges a part in full from the hold\'s allowance when its website went to the trash while it ran, spending no lot', function (): void {
    // a pool above the registry default (20,000 words), already past it
    aiWordsPlan(100_000);
    aclSettle(2, 30_000, 100_000);
    $lot = aclLot(50, now()->addMonths(6));
    $hold = aclBookHold(1, 60, 100_000);

    // the website's own pool is unreadable once trashed: the registry default must never stand in for it
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['deleted_at' => now()]);
    $attempt = (string) Str::ulid();
    expect(aclBookSettle($hold, 60, $attempt))->toBe(30_060)
        ->and(aclLeft($lot))->toBe(50)
        ->and(aclEvent($attempt))->toBe(['units_charged' => 60, 'error_code' => null]);
});

it('charges a settle only up to the limit it is given when no lot pays, flagged over_limit and answered clamped', function (): void {
    aiWordsPlan(100);
    aclSettle(1, 50, 100);

    $hold = (string) Str::ulid();
    expect(aclHold(1, 10, 100, 300, $hold))->toBe(40)
        ->and(aclSettle(1, 10, 50, $hold))->toBe(['outcome' => 'clamped', 'used' => 50, 'held' => 0, 'from_lots' => 0, 'lots_left' => 0]);
});

it('gives back the lot already there on a replay after it expired, and refuses a first grant that comes too late', function (): void {
    $applied = now('UTC')->subMonthsNoOverflow(13);

    // granted in time, a year ago: the lot ran out a month ago
    $granted = aclCheckout([[aclItem('words', 1000, 12), 1]], appliedAt: $applied);
    DB::connection('pgsql_admin')->table('ai_credit_lots')->insert([
        'ulid' => $granted['ulid'], 'tenant_id' => 1, 'checkout_id' => $granted['id'], 'book' => 'words',
        'units_total' => 1000, 'units_left' => 400, 'expires_at' => $applied->copy()->addMonthsNoOverflow(12)->format('Y-m-d H:i:s.uP'),
        'created_at' => $applied->format('Y-m-d H:i:s.uP'),
    ]);
    expect(aclGrant($granted['ulid']))->toBe($granted['ulid'])
        ->and(DB::connection('pgsql_admin')->table('ai_credit_lots')->count())->toBe(1);

    // never granted while it was valid: refused with the function's own error, nothing written
    $late = aclCheckout([[aclItem('words', 1000, 12), 1]], appliedAt: $applied);
    $message = null;
    try {
        DB::scalar('select public.ai_credit_grant(?)', [$late['ulid']]);
    } catch (QueryException $e) {
        $message = $e->getMessage();
    }
    expect(aclGrant($late['ulid']))->toBe('SQLSTATE 22023')
        ->and($message)->toContain('ran out on')
        ->and(DB::connection('pgsql_admin')->table('ai_credit_lots')->count())->toBe(1);
});

it('refuses a limit past 2^62 with the ledger\'s own error before any sum can overflow, and counts one at it', function (): void {
    $lot = aclLot(50, now()->addMonth());
    $max = 4_611_686_018_427_387_904;

    $refused = null;
    try {
        aclHold(1, 10, PHP_INT_MAX);
    } catch (AiUsageRefused $e) {
        $refused = $e->reason;
    }
    expect($refused)->toBe('input')
        ->and(aclSettle(1, 10, PHP_INT_MAX))->toBe('SQLSTATE 22023')
        ->and(aclHold(1, 10, $max))->toBe($max + 40)
        ->and(aclSettle(2, 10, $max))->toMatchArray(['outcome' => 'settled', 'used' => 10, 'from_lots' => 0, 'lots_left' => 50])
        ->and(aclLeft($lot))->toBe(50);
});
