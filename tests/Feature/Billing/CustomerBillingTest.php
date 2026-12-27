<?php

use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The website side's read of what the customer pays (CustomerBilling): billing_checkouts carries a
 * site_id with no row-level security, and the lines and e-invoices carry none at all, so the reader is
 * what keeps one customer — and one website of the same customer — from reading another's orders. A
 * reference from elsewhere is "not found", exactly like one that does not exist; lists go newest first
 * by keyset with an ulid cursor; only `billing.manage` on the current website opens it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
    // a second customer with its own website 3
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

/**
 * An order of customer $tenant for website $site (null: the whole account) with one line, paid with an
 * e-invoice requested when $invoice; each in its own transaction, so each is newer than the one before.
 *
 * @return array{ulid: string, code: string, invoice: string|null}
 */
function cbillOrder(int $tenant, ?int $site, bool $invoice = false): array
{
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => 'cb.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => $site === null ? 'account' : 'site',
    ]);
    $ulid = (string) Str::ulid();
    $code = Str::upper(Str::random(10));
    $id = DB::transaction(function () use ($item, $tenant, $site, $ulid, $code): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => $code, 'tenant_id' => $tenant, 'site_id' => $site, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    $invoiceUlid = null;
    if ($invoice) {
        DB::update(
            "update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?",
            ['FT'.Str::upper(Str::random(10)), $id],
        );
        $invoiceUlid = (string) Str::ulid();
        DB::table('einvoices')->insert([
            'ulid' => $invoiceUlid, 'checkout_id' => $id, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
            'buyer_snapshot' => json_encode([
                'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Hà Nội',
                'invoice_email' => 'ketoan@example.test',
            ]),
        ]);
    }

    return ['ulid' => $ulid, 'code' => $code, 'invoice' => $invoiceUlid];
}

/** What $user reads through the reader while website $site is the current one. */
function cbillAs(User $user, int $site, Closure $read): mixed
{
    return app(Tenancy::class)->enter($site, fn () => $read(app(CustomerBilling::class), $user->fresh() ?? $user));
}

it('shows a website only its own orders, never another customer\'s or another website\'s', function (): void {
    $mine = cbillOrder(1, 1, invoice: true);
    $sister = cbillOrder(1, 2, invoice: true);   // the same customer's other website
    $account = cbillOrder(1, null);              // the whole account (an AI pack): not a website's order
    $other = cbillOrder(2, 3, invoice: true);    // another customer
    $owner1 = blockLibraryUser(1, 'owner');
    $owner3 = blockLibraryUser(3, 'owner');

    $list1 = cbillAs($owner1, 1, fn (CustomerBilling $b, User $u) => $b->orders($u));
    $list3 = cbillAs($owner3, 3, fn (CustomerBilling $b, User $u) => $b->orders($u));
    expect(array_column($list1['rows'], 'ulid'))->toBe([$mine['ulid']])
        ->and(array_column($list3['rows'], 'ulid'))->toBe([$other['ulid']]);

    // every other reference is simply not found, by ulid, by code (any case) and by invoice
    foreach ([$sister, $account, $other] as $foreign) {
        expect(cbillAs($owner1, 1, fn (CustomerBilling $b, User $u) => $b->order($u, $foreign['ulid'])))->toBeNull()
            ->and(cbillAs($owner1, 1, fn (CustomerBilling $b, User $u) => $b->order($u, strtolower($foreign['code']))))->toBeNull();
        if ($foreign['invoice'] !== null) {
            expect(cbillAs($owner1, 1, fn (CustomerBilling $b, User $u) => $b->invoice($u, $foreign['invoice'])))->toBeNull();
        }
    }
    foreach ([$mine, $sister] as $foreign) {
        expect(cbillAs($owner3, 3, fn (CustomerBilling $b, User $u) => $b->order($u, $foreign['code'])))->toBeNull()
            ->and(cbillAs($owner3, 3, fn (CustomerBilling $b, User $u) => $b->invoice($u, (string) $foreign['invoice'])))->toBeNull();
    }
    // a cursor from another customer's list gives nothing, not that customer's next rows
    expect(cbillAs($owner1, 1, fn (CustomerBilling $b, User $u) => $b->orders($u, $other['ulid'])))->toBe(['rows' => [], 'next' => null]);

    // the website's own order reads in full, with its lines and its invoice, and no bigint id anywhere
    $order = cbillAs($owner1, 1, fn (CustomerBilling $b, User $u) => $b->order($u, strtolower($mine['code'])));
    expect($order['order']['ulid'])->toBe($mine['ulid'])
        ->and($order['order']['status'])->toBe('paid')
        ->and($order['order']['amount_vnd'])->toBe(110_000)
        ->and($order['lines'])->toBe([[
            'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000, 'discount_vnd' => 0, 'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000, 'promotion_vnd' => 0,
        ]])
        ->and(array_column($order['invoices'], 'ulid'))->toBe([$mine['invoice']])
        ->and(array_key_exists('id', $order['order']))->toBeFalse();
    $invoice = cbillAs($owner1, 1, fn (CustomerBilling $b, User $u) => $b->invoice($u, (string) $mine['invoice']));
    expect($invoice['order_ulid'])->toBe($mine['ulid'])
        ->and($invoice['invoice']['status'])->toBe('requested');
});

it('pages a website\'s orders newest first by keyset', function (): void {
    $ulids = [];
    for ($i = 0; $i < 5; $i++) {
        $ulids[] = cbillOrder(1, 1)['ulid'];
        cbillOrder(1, 2); // the sister website's orders, between them, never in the pages
    }
    $owner = blockLibraryUser(1, 'owner');

    $seen = [];
    $after = null;
    $pages = 0;
    do {
        $page = cbillAs($owner, 1, fn (CustomerBilling $b, User $u) => $b->orders($u, $after, 2));
        $seen = [...$seen, ...array_column($page['rows'], 'ulid')];
        $after = $page['next'];
        $pages++;
    } while ($after !== null && $pages < 10);

    expect($seen)->toBe(array_reverse($ulids))
        ->and($pages)->toBe(3);
});

it('reads in a bounded number of queries', function (): void {
    for ($i = 0; $i < 3; $i++) {
        cbillOrder(1, 1, invoice: true);
    }
    $owner = blockLibraryUser(1, 'owner');
    $code = DB::table('billing_checkouts')->where('site_id', 1)->value('code');

    $queries = countQueries(fn () => cbillAs($owner, 1, fn (CustomerBilling $b, User $u) => [$b->orders($u, null, 50), $b->order($u, (string) $code)]));

    // tenancy, the permission check and one site lookup per read, then one query per list, order, lines, invoices,
    // and what the orders buy (OrderSubject): two or three per read, however many orders
    expect($queries)->toBeLessThanOrEqual(20);
});

it('opens only to billing.manage on the current website', function (): void {
    $order = cbillOrder(1, 1, invoice: true);
    $owner = blockLibraryUser(1, 'owner');
    $admin = blockLibraryUser(1, 'admin');
    $editor = blockLibraryUser(1, 'editor');
    $accountant = blockLibraryUser(1, 'accountant', ['billing.manage']);
    $owner3 = blockLibraryUser(3, 'owner');

    $reads = [
        fn (CustomerBilling $b, User $u) => $b->orders($u),
        fn (CustomerBilling $b, User $u) => $b->order($u, $order['ulid']),
        fn (CustomerBilling $b, User $u) => $b->invoice($u, (string) $order['invoice']),
    ];
    foreach ($reads as $read) {
        // the website's admin and editor do not hold it; another customer's owner holds it on website 3 only
        foreach ([$admin, $editor, $owner3] as $who) {
            expect(fn () => cbillAs($who, 1, $read))->toThrow(AuthorizationException::class);
        }
        // no website context: nobody reads
        expect(fn () => $read(app(CustomerBilling::class), $owner))->toThrow(AuthorizationException::class);
        // the owner, and a member the owner gave the permission to, do
        expect(cbillAs($owner, 1, $read))->not->toBeNull()
            ->and(cbillAs($accountant, 1, $read))->not->toBeNull();
    }
});

it('opens to a member given billing.manage directly, on that website only', function (): void {
    [$order1] = [cbillOrder(1, 1), cbillOrder(2, 3)];
    // an editor on both websites, whose role does not hold it; given it by name on website 1
    $member = blockLibraryUser(1, 'editor');
    app(Tenancy::class)->enter(3, fn () => grantRole($member, 'editor', PermissionRegistry::tenantRoleTemplates('corporate')['editor']['permissions']));
    app(Tenancy::class)->enter(1, fn () => $member->givePermissionTo('billing.manage'));
    app(TeamContext::class)->forget();
    $member = $member->fresh() ?? $member;
    $orders = fn (CustomerBilling $b, User $u): array => array_column($b->orders($u)['rows'], 'ulid');

    expect(cbillAs($member, 1, $orders))->toBe([$order1['ulid']])
        ->and(fn () => cbillAs($member, 3, $orders))->toThrow(AuthorizationException::class);
});

it('asks the current website afresh, whatever one user instance read on another website before', function (): void {
    $order1 = cbillOrder(1, 1);
    cbillOrder(2, 3);
    // one person: the owner of website 1, an editor (no billing.manage) on website 3
    $user = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(3, fn () => grantRole($user, 'editor', PermissionRegistry::tenantRoleTemplates('corporate')['editor']['permissions']));
    app(TeamContext::class)->forget();
    $user = $user->fresh() ?? $user;
    $orders = fn (CustomerBilling $b) => array_column($b->orders($user)['rows'], 'ulid');

    // the SAME instance throughout (no fresh()): an earlier check on website 1 loaded its roles there ...
    expect(app(Tenancy::class)->enter(1, fn () => $user->hasPermissionTo('billing.manage') ? $orders(app(CustomerBilling::class)) : null))->toBe([$order1['ulid']])
        ->and($user->relationLoaded('roles'))->toBeTrue()
        // ... and website 3, which has its own order, still says no
        ->and(fn () => app(Tenancy::class)->enter(3, fn () => $orders(app(CustomerBilling::class))))->toThrow(AuthorizationException::class)
        // the other way round: what website 3 loaded does not stick to website 1
        ->and(app(Tenancy::class)->enter(3, fn () => $user->unsetRelation('roles')->hasPermissionTo('billing.manage')))->toBeFalse()
        ->and(app(Tenancy::class)->enter(1, fn () => $orders(app(CustomerBilling::class))))->toBe([$order1['ulid']]);

    // a team forced elsewhere (the platform's) is not the current website: no read
    expect(fn () => app(Tenancy::class)->enter(1, function () use ($orders) {
        app(TeamContext::class)->force(PermissionRegistry::PLATFORM_TEAM_ID);
        try {
            return $orders(app(CustomerBilling::class));
        } finally {
            app(TeamContext::class)->forget();
        }
    }))->toThrow(AuthorizationException::class);
});
