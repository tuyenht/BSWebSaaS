<?php

declare(strict_types=1);

use App\Modules\Billing\Support\InvoiceRecords;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * The staff lists of the e-invoices issued and of the requests withdrawn (InvoiceRecords): newest first, equal
 * times by id, paged by a cursor that names an invoice by its ulid; found by order code or number; each page one
 * query in the order of its own index (migration 2144), which is pinned here with the reader's own queries.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    irtReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

afterEach(function (): void {
    irtReset();
});

function irtReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_items restart identity cascade');
}

function irtStaff(string $role = 'support'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/**
 * $n paid orders (codes «A0000001»…), each with an issued original (numbers 1…, the $n-th the newest, two and two
 * at one moment) and a withdrawn adjustment of 10 000 ₫ and 1 000 ₫ of tax of it. Written with the guards switched
 * off, by the privileged role: what is read is tested here, not how it came to be.
 */
function irtPlant(int $n, ?int $by = null): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($n, $by): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->statement(<<<'SQL'
            insert into billing_checkouts (ulid, code, tenant_id, site_id, purpose, net_vnd, vat_vnd, amount_vnd, pricing_version, status, gateway,
                gateway_ref, received_vnd, created_at, expires_at, paid_at, applied_at, opened_xact)
            select '01JFC' || lpad(n::text, 21, '0'), 'A' || lpad(n::text, 7, '0'), 1, 1, 'service', 100000, 10000, 110000, 1, 'paid', 'self',
                'FT' || n, 110000, now() - interval '400 days', now() - interval '397 days', now() - interval '399 days', now() - interval '399 days', '0'
            from generate_series(1, ?::int) n
            SQL, [$n]);
        $admin->statement(<<<'SQL'
            insert into einvoices (ulid, checkout_id, kind, provider, status, series, number, issued_at, lookup_code, buyer_snapshot, created_at)
            select '01JFX' || right(c.ulid, 21), c.id, 'original', 'bkav', 'issued', '1C26TBS', c.id, now() - interval '300 days' + (c.id / 2) * interval '1 second',
                'BK' || c.id, '{"buyer_kind": "person", "buyer_name": "Nguyễn Minh Thư", "invoice_email": "thu@example.test"}', now() - interval '390 days'
            from billing_checkouts c order by c.id
            SQL);
        $admin->statement(<<<'SQL'
            insert into einvoices (ulid, checkout_id, kind, replaces_id, provider, status, adjust_net_vnd, adjust_vat_vnd, withdrawn_at, withdrawn_by, withdrawn_reason, buyer_snapshot, created_at)
            select '01JFW' || right(e.ulid, 21), e.checkout_id, 'adjustment', e.id, 'bkav', 'failed', -10000, -1000, e.issued_at + interval '1 day', ?::bigint, 'Nhập nhầm',
                e.buyer_snapshot, now() - interval '200 days'
            from einvoices e where e.kind = 'original' order by e.id
            SQL, [$by]);
    });
    DB::connection('pgsql_admin')->statement('analyze billing_checkouts');
    DB::connection('pgsql_admin')->statement('analyze einvoices');
}

/** The ulids of the pages of $read, one after the other. */
function irtPages(Closure $read): array
{
    $seen = [];
    $after = null;
    do {
        $page = $read($after);
        $seen[] = array_column($page['rows'], 'invoice');
        $after = $page['next'];
    } while ($after !== null && count($seen) < 50);

    return $seen;
}

/** @return list<array{sql: string, bindings: array<array-key, mixed>}> the queries $run sends that read the invoices of a page */
function irtReads(Closure $run): array
{
    $reads = [];
    $on = true;
    DB::listen(function ($query) use (&$reads, &$on): void {
        if ($on && str_starts_with($query->sql, 'with page as')) {
            $reads[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        }
    });
    $run();
    $on = false;

    return $reads;
}

/** @param  array{sql: string, bindings: array<array-key, mixed>}  $read */
function irtPlan(array $read, string $options = 'costs off'): string
{
    return collect(DB::select("explain ({$options}) ".$read['sql'], $read['bindings']))->pluck('QUERY PLAN')->implode("\n");
}

it('lists both newest first, equal times by id, page after page with none twice and none left out', function (): void {
    $staff = irtStaff();
    irtPlant(45);
    $records = app(InvoiceRecords::class);
    $newest = fn (string $prefix): array => array_map(fn (int $n): string => $prefix.str_pad((string) $n, 21, '0', STR_PAD_LEFT), range(45, 1));

    foreach (['01JFX' => fn (?string $after): array => $records->issued($staff, '', $after), '01JFW' => fn (?string $after): array => $records->withdrawn($staff, $after)] as $prefix => $read) {
        $pages = irtPages($read);
        expect(array_map(count(...), $pages))->toBe([20, 20, 5])->and(array_merge(...$pages))->toBe($newest($prefix));
    }
    expect(fn () => $records->issued($staff, '', '01JFW000000000000000000001'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $records->withdrawn($staff, "x' or 1=1"))->toThrow(InvalidArgumentException::class);
});

it('gives what each list shows and no bigint id, each page in one query', function (): void {
    $staff = irtStaff();
    irtPlant(3, $staff->id);
    $records = app(InvoiceRecords::class);
    $reads = irtReads(function () use ($records, $staff, &$issued, &$withdrawn): void {
        $issued = $records->issued($staff)['rows'];
        $withdrawn = $records->withdrawn($staff)['rows'];
    });

    expect($reads)->toHaveCount(2)
        ->and($issued[0])->toMatchArray(['kind' => 'original', 'code' => 'A0000003', 'amount_vnd' => 110_000, 'buyer_name' => 'Nguyễn Minh Thư', 'of' => null,
            'series' => '1C26TBS', 'number' => 3, 'lookup_code' => 'BK3', 'lookup_url' => null, 'corrected' => false])
        ->and($withdrawn[0])->toMatchArray(['kind' => 'adjustment', 'code' => 'A0000003', 'of' => ['series' => '1C26TBS', 'number' => 3], 'adjust_net_vnd' => -10_000,
            'adjust_vat_vnd' => -1_000, 'withdrawn_by' => $staff->name, 'reason' => 'Nhập nhầm'])
        ->and(array_keys($issued[0] + $withdrawn[0]))->not->toContain('id', 'checkout_id');

    // the account is gone: its name is, the row stays
    DB::connection('pgsql_admin')->table('einvoices')->update(['updated_at' => now()]);
    $reader = irtStaff();
    DB::connection('pgsql_admin')->table('users')->where('id', $staff->id)->delete();
    expect(array_column($records->withdrawn($reader)['rows'], 'withdrawn_by'))->toBe(['', '', '']);
});

it('finds an issued invoice by its order code or its number, however either is typed, and by both for eight digits', function (): void {
    $staff = irtStaff();
    irtPlant(9);
    // an order whose code is all digits, the number of another order's invoice; and one number in two series
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_checkouts')->where('id', 2)->update(['code' => '00000007']);
        $admin->table('einvoices')->where('number', 9)->update(['series' => '1C27TBS', 'number' => 5]);
    });
    $records = app(InvoiceRecords::class);
    $found = fn (string $typed): array => array_map(fn (array $r): string => $r['code'].'/'.$r['number'], $records->issued($staff, $typed)['rows']);

    expect($found('A0000003'))->toBe(['A0000003/3'])
        ->and($found(" a000\u{00A0}0003 "))->toBe(['A0000003/3'])
        ->and($found('4'))->toBe(['A0000004/4'])
        ->and($found('00000004'))->toBe(['A0000004/4'])
        ->and($found('0000 0005'))->toBe(['A0000009/5', 'A0000005/5'])
        ->and($found('00000007'))->toBe(['A0000007/7', '00000007/2'])
        ->and($found("  \u{200B}"))->toHaveCount(9);

    // a search is paged as the list is
    $first = $records->issued($staff, '5', null, 1);
    expect($first['next'])->not->toBeNull()
        ->and(array_column($records->issued($staff, '5', $first['next'], 1)['rows'], 'code'))->toBe(['A0000005'])
        ->and($records->issued($staff, '5', $first['next'], 1)['next'])->toBeNull();

    // what is neither is not looked for at all
    $reads = irtReads(function () use ($found): void {
        foreach (['A000000', 'A00000031', '1C26TBS 00000003', 'A000000%', '0', '123456789', "' or 1=1 --", 'Nguyễn', '−4'] as $typed) {
            expect($found($typed))->toBe([]);
        }
    });
    expect($reads)->toBe([]);
});

it('reads neither list for anyone without the right to view payments', function (): void {
    $member = User::factory()->create();
    expect(fn () => app(InvoiceRecords::class)->issued($member))->toThrow(AuthorizationException::class)
        ->and(fn () => app(InvoiceRecords::class)->issued($member, 'not a code'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(InvoiceRecords::class)->withdrawn($member))->toThrow(AuthorizationException::class);
});

it('reads every page and every search through an index, in its order', function (): void {
    $staff = irtStaff();
    irtPlant(4000);
    $records = app(InvoiceRecords::class);
    $reads = irtReads(function () use ($records, $staff): void {
        $records->issued($staff, '', $records->issued($staff)['next']);
        $records->withdrawn($staff, $records->withdrawn($staff)['next']);
        $records->issued($staff, '1234');
        $records->issued($staff, 'A0001234');
        $records->issued($staff, '00001234');
    });
    expect($reads)->toHaveCount(7);
    foreach ([
        ['einvoices_issued_index'], ['einvoices_issued_index'], ['einvoices_withdrawn_index'], ['einvoices_withdrawn_index'],
        ['einvoices_issued_number_index'], ['billing_checkouts_code_unique', 'einvoices_checkout_index'],
        ['einvoices_issued_number_index', 'billing_checkouts_code_unique', 'einvoices_checkout_index'],
    ] as $i => $indexes) {
        $plan = irtPlan($reads[$i]);
        foreach ($indexes as $index) {
            expect($plan)->toContain($index);
        }
        expect($plan)->not->toContain('Seq Scan on einvoices')->not->toContain('Seq Scan on billing_checkouts');
    }
});
