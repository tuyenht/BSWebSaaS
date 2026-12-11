<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Tighter billing guards (billing-pricing-spec §13.8; issue #1312): a billing account's buyer name,
 * invoice e-mail and a company's address are never blank; a subscription's price is «in force» by the
 * database clock, as the catalog decides it; a checkout's lines go in only in the transaction that opened
 * it, whatever their amount, and its created_at and opened_xact are that transaction's start and id
 * whatever the writer sends.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_accounts, billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_accounts, billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('plans')->where('key', 'like', 'bh-%')->delete();
});

/** The SQLSTATE $run fails with (at a statement or at commit), or null when it does not fail. */
function bhFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();

        return is_string($state) && $state !== '' ? $state : 'unknown';
    }

    return null;
}

/** The message $run fails with, or '' when it does not fail. */
function bhMessage(Closure $run): string
{
    try {
        $run();
    } catch (PDOException $e) {
        return $e->getMessage();
    }

    return '';
}

/** Waits (at most 5 s) until $ready answers true. */
function bhWaitFor(Closure $ready): void
{
    for ($i = 0; $i < 500 && ! $ready(); $i++) {
        usleep(10_000);
    }
}

/**
 * A plan and a monthly website service, each with a price in force, added as the app.
 *
 * @return array<string, int>
 */
function bhCatalog(): array
{
    $item = fn (array $with): int => (int) DB::table('billing_items')->insertGetId([
        'code' => 'bh.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);
    $price = fn (int $item): int => (int) DB::table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000,
    ]);
    $plan = $item(['kind' => 'plan', 'plan_id' => (int) DB::connection('pgsql_admin')->table('plans')->insertGetId([
        'key' => 'bh-'.Str::lower(Str::random(8)), 'name' => 'Gói thử', 'created_at' => now(), 'updated_at' => now(),
    ])]);
    $service = $item([]);

    return ['plan' => $plan, 'plan_price' => $price($plan), 'service' => $service, 'service_price' => $price($service)];
}

/**
 * A line of the monthly service × 1 at 100 000 ₫ before a 10 % tax unless $with says otherwise; its net
 * follows from its unit price, quantity and discount.
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function bhLine(array $c, array $with = []): array
{
    $line = [
        'item_id' => $c['service'], 'price_id' => $c['service_price'], 'label' => 'Dịch vụ tháng', 'quantity' => 1,
        'unit_price_vnd' => 100_000, 'discount_vnd' => 0, 'tax_code' => 'vat', 'vat_rate_bp' => 1000, ...$with,
    ];

    return ['net_vnd' => $line['unit_price_vnd'] * $line['quantity'] - $line['discount_vnd'], ...$line];
}

/**
 * Inserts the head of a one-off service checkout of website A, as the app (or $connection), with the
 * totals given; returns its id.
 *
 * @param  array<string, mixed>  $with
 */
function bhHead(int $net, int $vat, array $with = [], ?string $connection = null): int
{
    return (int) DB::connection($connection)->table('billing_checkouts')->insertGetId([
        'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
        'net_vnd' => $net, 'vat_vnd' => $vat, 'amount_vnd' => $net + $vat, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
        'expires_at' => now()->addDays(3), ...$with,
    ]);
}

/** @param  array<string, mixed>  $line */
function bhAddLine(int $checkout, array $line, ?string $connection = null): void
{
    DB::connection($connection)->table('billing_checkout_lines')->insert(['checkout_id' => $checkout, ...$line]);
}

/**
 * Opens a checkout of one default line (110 000 ₫) in one transaction, as the app (or $connection);
 * returns its id.
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 */
function bhOpen(array $c, array $with = [], ?string $connection = null): Closure
{
    return fn (): int => DB::connection($connection)->transaction(function () use ($c, $with, $connection): int {
        $id = bhHead(100_000, 10_000, $with, $connection);
        bhAddLine($id, bhLine($c), $connection);

        return $id;
    });
}

/**
 * Adds a billing account for customer 1 as the app, a person unless $with says otherwise, in a
 * transaction that is always rolled back; returns the SQLSTATE it fails with, or null.
 *
 * @param  array<string, mixed>  $with
 */
function bhAccount(array $with = []): ?string
{
    DB::beginTransaction();
    try {
        return bhFailure(fn () => DB::table('billing_accounts')->insert([
            'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001',
            'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn A', 'invoice_email' => 'a@example.test', ...$with,
        ]));
    } finally {
        DB::rollBack();
    }
}

it('refuses a blank buyer name, invoice e-mail or company address on a billing account', function (): void {
    $company = ['buyer_kind' => 'company', 'buyer_name' => 'Công ty B', 'tax_code' => '0101234567', 'address' => 'Hà Nội'];

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(bhAccount())->toBeNull()                                                    // a person with no address
        ->and(bhAccount(['address' => 'Hà Nội']))->toBeNull()
        ->and(bhAccount($company))->toBeNull()
        ->and(bhAccount(['buyer_name' => '']))->toBe('23514')
        ->and(bhAccount(['buyer_name' => '   ']))->toBe('23514')
        ->and(bhAccount(['buyer_name' => "\t\n "]))->toBe('23514')                          // tabs and line breaks are blank too
        ->and(bhAccount(['invoice_email' => '']))->toBe('23514')
        ->and(bhAccount(['invoice_email' => '  ']))->toBe('23514')
        ->and(bhAccount([...$company, 'address' => '']))->toBe('23514')
        ->and(bhAccount([...$company, 'address' => " \r\n"]))->toBe('23514')
        ->and(DB::table('billing_accounts')->count())->toBe(0);

    // the app may change the buyer fields later: the same rules hold
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', ...$company, 'invoice_email' => 'b@example.test',
    ]);
    $change = fn (array $values): Closure => fn () => DB::table('billing_accounts')->update([...$values, 'updated_at' => now()]);
    expect(bhMessage($change(['buyer_name' => ' '])))->toContain('billing_accounts_buyer_name_not_blank_check')
        ->and(bhMessage($change(['invoice_email' => ' '])))->toContain('billing_accounts_invoice_email_not_blank_check')
        ->and(bhMessage($change(['address' => ' '])))->toContain('billing_accounts_company_address_not_blank_check')
        ->and(bhFailure($change(['buyer_kind' => 'person', 'tax_code' => null, 'address' => null])))->toBeNull()   // a person needs none
        ->and(DB::table('billing_accounts')->value('buyer_name'))->toBe('Công ty B');
});

it('runs a subscription on a price that came into force while its transaction was open', function (): void {
    $c = bhCatalog();
    // a price of the plan starting in a moment, by the database clock (2 s: room for a slow runner)
    $price = (int) DB::table('billing_item_prices')->insertGetId([
        'item_id' => $c['plan'], 'effective_from' => DB::raw("clock_timestamp() + interval '2 seconds'"), 'price_vnd' => 120_000,
    ]);
    $born = fn (): int => (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $c['plan'], 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $price, 'status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
    ]);
    $startsAfter = fn (string $clock): bool => (bool) DB::scalar("select {$clock} < effective_from from billing_item_prices where id = ?", [$price]);

    DB::beginTransaction();
    try {
        $openedBefore = $startsAfter('now()');
        $early = bhMessage(fn () => DB::transaction($born));                        // a savepoint: undone on its own
        bhWaitFor(fn (): bool => ! $startsAfter('clock_timestamp()'));
        $stillBefore = $startsAfter('now()');                                         // the transaction began before the price
        $late = bhFailure($born);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }

    expect($openedBefore)->toBeTrue()
        ->and($early)->toContain("price {$price} is not in force before")
        ->and($stillBefore)->toBeTrue()
        ->and($late)->toBeNull()
        ->and(DB::table('subscriptions')->where('price_id', $price)->value('status'))->toBe('active')
        // and the catalog agrees: the price is in force, it can no longer be cancelled
        ->and(bhMessage(fn () => DB::table('billing_item_prices')->where('id', $price)->update(['cancelled_at' => now()])))->toContain('is already in force');
});

it('refuses a line added after the transaction that opened its checkout, whatever its amount', function (): void {
    $c = bhCatalog();
    $scheduled = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['service'], 'effective_from' => now()->addDays(2), 'price_vnd' => 100_000]);
    $id = bhOpen($c)();
    $later = fn (array $line): Closure => fn () => DB::transaction(fn () => bhAddLine($id, $line));
    $earlier = 'was opened by an earlier transaction, its lines are fixed';

    expect(DB::scalar('select current_user'))->toBe('app_user')
        // 0 ₫ leaves the totals as they are: before, only the totals at commit stood in the way
        ->and(bhMessage($later(bhLine($c, ['unit_price_vnd' => 0, 'price_id' => null]))))->toContain("checkout {$id} {$earlier}")
        ->and(bhMessage($later(bhLine($c, ['unit_price_vnd' => 0, 'price_id' => $scheduled]))))->toContain($earlier)
        ->and(bhMessage($later(bhLine($c, ['unit_price_vnd' => 1_000, 'price_id' => null]))))->toContain($earlier)   // at the statement, not at commit
        ->and(bhMessage($later(bhLine($c))))->toContain($earlier)
        // as the privileged role too
        ->and(bhMessage(fn () => DB::connection('pgsql_admin')->transaction(fn () => bhAddLine($id, bhLine($c, ['unit_price_vnd' => 0]), 'pgsql_admin'))))
        ->toContain($earlier)
        // an UPDATE of the checkout in the later transaction (a new row version) does not open it again
        ->and(bhMessage(fn () => DB::transaction(function () use ($id, $c): void {
            DB::table('billing_checkouts')->where('id', $id)->update(['pay_url' => 'https://pay.example.test/x', 'updated_at' => now()]);
            bhAddLine($id, bhLine($c, ['unit_price_vnd' => 0, 'price_id' => null]));
        })))->toContain($earlier)
        ->and(DB::table('billing_checkout_lines')->where('checkout_id', $id)->count())->toBe(1)
        ->and(DB::table('billing_checkouts')->where('id', $id)->value('pay_url'))->toBeNull()
        // no late line holds the scheduled price: it can still be cancelled
        ->and(bhFailure(fn () => DB::table('billing_item_prices')->where('id', $scheduled)->update(['cancelled_at' => now()])))->toBeNull();
});

it('refuses a line from a second transaction sent in the same message, which shares the first one\'s now()', function (): void {
    $c = bhCatalog();
    $scheduled = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['service'], 'effective_from' => now()->addDays(2), 'price_vnd' => 100_000]);
    $ulid = (string) Str::ulid();
    // one simple-query message: the first transaction opens a checkout with its line and commits; the
    // second checks it shares the first one's now() (so created_at alone would let it in), then adds a
    // 0 ₫ line naming the scheduled price, which would hold that price against cancellation
    $script = sprintf(<<<'SQL'
        BEGIN;
        INSERT INTO billing_checkouts (ulid, code, tenant_id, site_id, purpose, net_vnd, vat_vnd, amount_vnd, pricing_version, status, gateway, expires_at)
        VALUES ('%1$s', '%2$s', 1, 1, 'service', 100000, 10000, 110000, 1, 'open', 'self', now() + interval '3 days');
        INSERT INTO billing_checkout_lines (checkout_id, item_id, price_id, label, quantity, unit_price_vnd, net_vnd, tax_code, vat_rate_bp)
        SELECT c.id, %3$d, %4$d, 'Dich vu', 1, 100000, 100000, 'vat', 1000 FROM billing_checkouts c WHERE c.ulid = '%1$s';
        COMMIT;
        BEGIN;
        DO $$ BEGIN
            IF (SELECT c.created_at FROM billing_checkouts c WHERE c.ulid = '%1$s') <> now() THEN
                RAISE EXCEPTION 'bh: the second transaction has a now() of its own';
            END IF;
        END $$;
        INSERT INTO billing_checkout_lines (checkout_id, item_id, price_id, label, quantity, unit_price_vnd, discount_vnd, net_vnd, tax_code, vat_rate_bp)
        SELECT c.id, %3$d, %5$d, 'Gia hen', 1, 100000, 100000, 0, 'vat', 1000 FROM billing_checkouts c WHERE c.ulid = '%1$s';
        COMMIT;
        SQL, $ulid, Str::upper(Str::random(10)), $c['service'], $c['service_price'], $scheduled);

    try {
        $refused = bhMessage(fn () => DB::unprepared($script));
    } finally {
        DB::unprepared('ROLLBACK');                                                    // the failed second transaction, if any
    }
    $id = (int) DB::table('billing_checkouts')->where('ulid', $ulid)->value('id');

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and($refused)->toContain("checkout {$id} was opened by an earlier transaction, its lines are fixed")
        ->and($id)->toBeGreaterThan(0)                                                 // the first transaction committed
        ->and(DB::table('billing_checkout_lines')->where('checkout_id', $id)->pluck('net_vnd')->all())->toBe([100_000])
        // no late line holds the scheduled price: it can still be cancelled
        ->and(bhFailure(fn () => DB::table('billing_item_prices')->where('id', $scheduled)->update(['cancelled_at' => now()])))->toBeNull();
});

it('takes the lines in the transaction that opens the checkout, savepoints included', function (): void {
    $c = bhCatalog();
    $quote = fn (int $net): array => bhLine($c, ['unit_price_vnd' => $net, 'price_id' => null]);

    [$id, $ownRowVersion] = DB::transaction(function () use ($quote): array {
        $id = DB::transaction(fn (): int => bhHead(100_000, 10_000));                // the checkout in a savepoint
        // the row carries the savepoint's own transaction id, not the transaction's: xmin could not tell
        $ownRowVersion = (bool) DB::scalar(
            'select xmin::text = (pg_current_xact_id()::text::bigint % 4294967296)::text from billing_checkouts where id = ?', [$id],
        );
        DB::transaction(fn () => bhAddLine($id, $quote(60_000)));                     // a line in another savepoint
        try {
            DB::transaction(function () use ($id, $quote): void {                      // one in a savepoint undone
                bhAddLine($id, $quote(5_000));

                throw new RuntimeException('undone');
            });
        } catch (RuntimeException) {
        }
        bhAddLine($id, $quote(40_000));                                                // and one in the transaction itself

        return [$id, $ownRowVersion];
    });

    expect($ownRowVersion)->toBeFalse()
        ->and(DB::table('billing_checkout_lines')->where('checkout_id', $id)->orderBy('id')->pluck('net_vnd')->all())->toBe([60_000, 40_000])
        ->and(DB::table('billing_checkouts')->where('id', $id)->value('status'))->toBe('open');
});

it('sets a checkout\'s created_at and opened_xact to the start and id of the transaction that opens it', function (): void {
    $c = bhCatalog();
    $atStart = fn (int $id): bool => (bool) DB::scalar(
        'select created_at = now() and opened_xact = pg_current_xact_id() from billing_checkouts where id = ?', [$id],
    );

    [$past, $pastAtStart] = DB::transaction(function () use ($c, $atStart): array {
        $id = bhOpen($c, ['created_at' => now()->subDay(), 'opened_xact' => '1'])();   // a savepoint of this transaction

        return [$id, $atStart($id)];
    });
    $future = bhOpen($c, ['created_at' => now()->addYear(), 'expires_at' => now()->addYears(2)])();
    $admin = bhOpen($c, ['created_at' => now()->subYear(), 'opened_xact' => '1'], 'pgsql_admin')();   // the privileged role too
    $recent = fn (int $id): bool => (bool) DB::scalar(
        "select created_at between now() - interval '1 minute' and now() and opened_xact <> '1' from billing_checkouts where id = ?", [$id],
    );
    $openedBy = fn (int $id): string => (string) DB::table('billing_checkouts')->where('id', $id)->value(DB::raw('opened_xact::text'));

    expect($pastAtStart)->toBeTrue()
        ->and($recent($past))->toBeTrue()
        ->and($recent($future))->toBeTrue()
        ->and($recent($admin))->toBeTrue()
        ->and(count(array_unique([$openedBy($past), $openedBy($future), $openedBy($admin)])))->toBe(3)    // one per opening transaction
        // and so a deadline is after the real opening, whatever created_at the writer sent
        ->and(bhMessage(bhOpen($c, ['created_at' => now()->subDays(2), 'expires_at' => now()->subDay()])))->toContain('billing_checkouts_expiry_check');
});

it('pins the replaced guards to the system catalog and runs them as the caller', function (): void {
    $procs = DB::connection('pgsql_admin')->table('pg_proc')
        ->whereIn('proname', ['billing_checkout_guard', 'billing_checkout_line_guard', 'billing_subscription_guard'])
        ->orderBy('proname')->get(['proname', 'proconfig', 'prosecdef']);

    expect($procs->pluck('proconfig', 'proname')->all())->toBe([
        'billing_checkout_guard' => '{"search_path=pg_catalog, pg_temp"}',
        'billing_checkout_line_guard' => '{"search_path=pg_catalog, pg_temp"}',
        'billing_subscription_guard' => '{"search_path=pg_catalog, pg_temp"}',
    ])
        ->and($procs->pluck('prosecdef')->unique()->all())->toBe([false]);
});

it('rolls back to the guards 2121 and 2122 wrote, and builds again', function (): void {
    $migration = require database_path('migrations/2124_01_01_000000_harden_billing_guards.php');
    // the attention items replace the checkout guard again: they go first and come back last
    $attention = require database_path('migrations/2125_01_01_000000_create_billing_attention_items.php');
    $admin = DB::connection('pgsql_admin');
    $run = function (string $method) use ($migration, $attention): void {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction(function () use ($method, $migration, $attention): void {
                if ($method === 'down') {
                    $attention->down();
                    $migration->down();
                } else {
                    $migration->up();
                    $attention->up();
                }
            });
        } finally {
            DB::setDefaultConnection($default);
        }
    };
    // a body as the migration that wrote it defines it, as Postgres keeps it (the heredoc's indent removed)
    $written = function (string $file, string $name): string {
        $source = (string) file_get_contents(database_path("migrations/{$file}"));
        expect(preg_match('/CREATE FUNCTION public\.'.$name.'\(\) RETURNS trigger\n\s+LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS \$fn\$(.*?)\$fn\$;/s', $source, $m))->toBe(1);

        return (string) preg_replace('/^ {12}/m', '', $m[1]);
    };
    $earlier = [
        'billing_checkout_guard' => $written('2122_01_01_000000_create_billing_checkouts.php', 'billing_checkout_guard'),
        'billing_checkout_line_guard' => $written('2122_01_01_000000_create_billing_checkouts.php', 'billing_checkout_line_guard'),
        'billing_subscription_guard' => $written('2121_01_01_000000_create_billing_accounts_and_subscriptions.php', 'billing_subscription_guard'),
    ];
    $bodies = fn (): array => $admin->table('pg_proc')->whereIn('proname', array_keys($earlier))->orderBy('proname')->pluck('prosrc', 'proname')->all();
    $column = fn (): int => (int) $admin->scalar("select count(*) from pg_attribute where attrelid = 'public.billing_checkouts'::regclass and attname = 'opened_xact' and not attisdropped");
    $checks = fn (): array => $admin->table('pg_constraint')->whereRaw("conrelid = 'public.billing_accounts'::regclass")
        ->where('conname', 'like', '%not_blank%')->orderBy('conname')->pluck('convalidated', 'conname')->all();

    // up() and down() each wait at most 5 s for their locks: read inside a transaction then rolled back
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $migration->down();
        $timeouts = [$admin->scalar("select current_setting('lock_timeout')")];
        $admin->statement("SET LOCAL lock_timeout = '0'");
        $migration->up();
        $timeouts[] = $admin->scalar("select current_setting('lock_timeout')");
    } finally {
        $admin->rollBack();
        DB::setDefaultConnection($default);
    }
    expect($timeouts)->toBe(['5s', '5s']);

    try {
        customPlanSetsDown();                                                                         // they replace the subscription guard again
        $run('down');
        $down = [$bodies(), $checks(), $column()];
        // a row the CHECKs refuse, written while they are gone: up() validates them and stops on it
        $admin->table('billing_accounts')->insert([
            'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001',
            'buyer_kind' => 'person', 'buyer_name' => '  ', 'invoice_email' => 'a@example.test',
        ]);
        $blocked = bhMessage(fn () => $run('up'));
    } finally {
        $admin->table('billing_accounts')->delete();
        $run('up');
        customPlanSetsUp();
    }

    expect($down)->toBe([$earlier, [], 0])                                             // word for word, no CHECK and no opened_xact left
        ->and($blocked)->toContain('billing_accounts_buyer_name_not_blank_check')
        ->and($checks())->toBe([
            'billing_accounts_buyer_name_not_blank_check' => true,
            'billing_accounts_company_address_not_blank_check' => true,
            'billing_accounts_invoice_email_not_blank_check' => true,
        ])
        ->and($column())->toBe(1)
        ->and($bodies()['billing_subscription_guard'])->toContain('price_from > clock_timestamp()')
        ->and($bodies()['billing_checkout_guard'])->toContain('NEW.opened_xact := pg_current_xact_id();')
        ->and($bodies()['billing_checkout_line_guard'])->toContain('checkout_xact <> pg_current_xact_id() OR checkout_opened <> now()');

    $c = bhCatalog();
    $id = bhOpen($c)();
    expect(bhAccount(['buyer_name' => ' ']))->toBe('23514')                            // the CHECKs are back
        ->and(bhMessage(fn () => DB::transaction(fn () => bhAddLine($id, bhLine($c, ['unit_price_vnd' => 0])))))
        ->toContain('was opened by an earlier transaction');                           // and the line guard
});
