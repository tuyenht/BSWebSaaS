<?php

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The sales catalog tables (billing-pricing-spec §2.2, issue #1312). Platform-wide (D6). The database
 * itself keeps each kind of item to its shape, grants to a boolean or a whole number, one source text
 * per item, and the dated tables (prices, costs, discount rules) append-only for the app: a row is
 * added, and a price or rule not yet in force may be cancelled once; nothing is changed or deleted.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups, billing_items restart identity cascade');
});

/** The SQLSTATE $run fails with, or null when it does not fail. */
function bcFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }

    return null;
}

/**
 * Adds an item as the app; a feature unless $with says otherwise.
 *
 * @param  array<string, mixed>  $with
 */
function bcItem(array $with = []): int
{
    return (int) DB::table('billing_items')->insertGetId([
        'code' => 'feature.'.Str::lower(Str::random(10)), 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);
}

function bcPlan(): int
{
    return (int) DB::connection('pgsql_admin')->table('plans')->insertGetId([
        'key' => 'bc-'.Str::lower(Str::random(8)), 'name' => 'Gói thử', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('keeps each kind of item to its own shape', function (): void {
    $planId = bcPlan();
    $pack = ['kind' => 'ai_pack', 'book' => 'words', 'units' => 20_000, 'scope' => 'account'];

    expect(bcFailure(fn () => bcItem()))->toBeNull()
        ->and(bcFailure(fn () => bcItem(['code' => 'plan.x', 'kind' => 'plan', 'plan_id' => $planId, 'ai_words_monthly' => 5000])))->toBeNull()
        ->and(bcFailure(fn () => bcItem(['kind' => 'plan'])))->toBe('23514')                                  // a plan item names its plan
        ->and(bcFailure(fn () => bcItem(['plan_id' => bcPlan()])))->toBe('23514')                              // only a plan item does
        ->and(bcFailure(fn () => bcItem(['code' => 'plan.y', 'kind' => 'plan', 'plan_id' => $planId])))->toBe('23505') // one item per plan
        ->and(bcFailure(fn () => bcItem(['kind' => 'plan', 'plan_id' => bcPlan(), 'recurrence' => 'once'])))->toBe('23514')
        ->and(bcFailure(fn () => bcItem(['kind' => 'plan', 'plan_id' => bcPlan(), 'scope' => 'account'])))->toBe('23514')
        ->and(bcFailure(fn () => bcItem(['ai_words_monthly' => 100])))->toBe('23514')                         // included AI is a plan's
        ->and(bcFailure(fn () => bcItem($pack)))->toBeNull()
        ->and(bcFailure(fn () => bcItem([...$pack, 'units' => null])))->toBe('23514')                         // a pack counts its units
        ->and(bcFailure(fn () => bcItem([...$pack, 'scope' => 'site'])))->toBe('23514')                      // AI packs are the account's
        ->and(bcFailure(fn () => bcItem([...$pack, 'recurrence' => 'once'])))->toBe('23514')                  // a top-up has a validity
        ->and(bcFailure(fn () => bcItem([...$pack, 'recurrence' => 'once', 'valid_months' => 12])))->toBeNull()
        ->and(bcFailure(fn () => bcItem([...$pack, 'valid_months' => 12])))->toBe('23514')                    // a monthly pack has none
        ->and(bcFailure(fn () => bcItem([...$pack, 'book' => 'videos'])))->toBe('23514')
        ->and(bcFailure(fn () => bcItem(['units' => 3])))->toBe('23514')                                      // units are a pack's
        ->and(bcFailure(fn () => bcItem(['kind' => 'bundle'])))->toBe('23514')
        ->and(bcFailure(fn () => bcItem(['code' => 'FEATURE.SAME'])))->toBeNull()
        ->and(bcFailure(fn () => bcItem(['code' => 'feature.same'])))->toBe('23505');                         // codes ignore case
});

it('puts a service level under a service only, one level, never under itself', function (): void {
    $service = bcItem(['code' => 'service.build', 'kind' => 'service', 'recurrence' => 'once']);
    $feature = bcItem();

    expect(bcFailure(fn () => bcItem(['code' => 'service.build.1', 'kind' => 'service', 'recurrence' => 'once', 'parent_item_id' => $service])))->toBeNull()
        ->and(bcFailure(fn () => bcItem(['parent_item_id' => $service])))->toBe('23514')                     // a feature has no parent
        ->and(bcFailure(fn () => DB::table('billing_items')->where('id', $service)->update(['parent_item_id' => $service])))->toBe('23514')
        ->and(bcFailure(fn () => DB::table('billing_items')->where('id', $service)->delete()))->toBe('23503')  // its levels hold it
        ->and(bcFailure(fn () => DB::table('billing_items')->where('id', $feature)->delete()))->toBeNull();
});

it('grants a boolean or a whole number that is not negative', function (): void {
    $item = bcItem();
    $grant = fn (string $key, string $json): Closure => fn () => DB::table('billing_item_grants')->insert(['item_id' => $item, 'feature_key' => $key, 'value' => $json]);

    expect(bcFailure($grant('module.news', 'true')))->toBeNull()
        ->and(bcFailure($grant('users.max', '5')))->toBeNull()
        ->and(bcFailure($grant('media.storage_mb', '0')))->toBeNull()
        ->and(bcFailure($grant('users.max', '7')))->toBe('23505')                  // one value per key
        ->and(bcFailure($grant('a.text', '"yes"')))->toBe('23514')
        ->and(bcFailure($grant('a.negative', '-1')))->toBe('23514')
        ->and(bcFailure($grant('a.fraction', '1.5')))->toBe('23514')
        ->and(bcFailure($grant('a.null', 'null')))->toBe('23514')
        ->and(bcFailure($grant('a.list', '[1]')))->toBe('23514')
        ->and(bcFailure($grant('a.huge', '1e10')))->toBe('23514');                     // read as an int
});

it('keeps prices, costs and discount rules append-only for the app, cancelling only what is not in force yet', function (): void {
    $admin = DB::connection('pgsql_admin');
    $item = bcItem();
    // rows already in force are install data, written by the privileged role
    $inForce = (int) $admin->table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now()->subDay(), 'price_vnd' => 39_000]);
    $next = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now()->addMonth(), 'price_vnd' => 49_000]);
    $admin->table('billing_item_costs')->insert(['item_id' => $item, 'effective_from' => now()->subDay(), 'cost_vnd' => 5_000]);
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates', 'min_order_qty' => 3]);
    $rule = ['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 500];
    $ruleInForce = (int) $admin->table('billing_discount_rules')->insertGetId([...$rule, 'effective_from' => now()->subDay()]);
    $ruleNext = (int) DB::table('billing_discount_rules')->insertGetId([...$rule, 'effective_from' => now()->addWeek()]);
    $cancel = fn (string $table, int $id): Closure => fn () => DB::table($table)->where('id', $id)->update(['cancelled_at' => now()]);

    expect(bcFailure(fn () => DB::update('update billing_item_prices set price_vnd = 1')))->toBe('42501')
        ->and(bcFailure(fn () => DB::delete('delete from billing_item_prices')))->toBe('42501')
        ->and(bcFailure(fn () => DB::update('update billing_item_costs set cost_vnd = 1')))->toBe('42501')
        ->and(bcFailure(fn () => DB::delete('delete from billing_item_costs')))->toBe('42501')
        ->and(bcFailure(fn () => DB::update('update billing_discount_rules set discount_bp = 0')))->toBe('42501')
        ->and(bcFailure(fn () => DB::delete('delete from billing_discount_rules')))->toBe('42501')
        // the app never adds a row that starts in the past: that would rewrite what was in force
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now()->subHour(), 'price_vnd' => 1])))->toBe('23514')
        ->and(bcFailure(fn () => DB::table('billing_item_costs')->insert(['item_id' => $item, 'effective_from' => now()->subHour(), 'cost_vnd' => 1])))->toBe('23514')
        ->and(bcFailure(fn () => DB::table('billing_discount_rules')->insert([...$rule, 'min_value' => 30, 'effective_from' => now()->subHour()])))->toBe('23514')
        // a price or rule in force stays; one not in force yet is cancelled once
        ->and(bcFailure($cancel('billing_item_prices', $inForce)))->toBe('23514')
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->where('id', $next)->update(['cancelled_by' => null])))->toBeNull()   // nothing changes
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->where('id', $next)->update(['cancelled_at' => '2000-01-01 00:00:00+00'])))->toBeNull()
        ->and(bcFailure($cancel('billing_item_prices', $next)))->toBe('23514')
        ->and(bcFailure($cancel('billing_discount_rules', $ruleInForce)))->toBe('23514')
        ->and(bcFailure($cancel('billing_discount_rules', $ruleNext)))->toBeNull()
        // one live price per item and time, one live step per rule and time: a cancelled one makes room again
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => DB::table('billing_item_prices')->where('id', $next)->value('effective_from'), 'price_vnd' => 45_000])))->toBeNull()
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => DB::table('billing_item_prices')->where('id', $next)->value('effective_from'), 'price_vnd' => 46_000])))->toBe('23505')
        ->and(bcFailure(fn () => DB::table('billing_discount_rules')->insert([...$rule, 'effective_from' => DB::table('billing_discount_rules')->where('id', $ruleNext)->value('effective_from')])))->toBeNull()
        ->and(bcFailure(fn () => DB::table('billing_discount_rules')->insert([...$rule, 'effective_from' => DB::table('billing_discount_rules')->where('id', $ruleNext)->value('effective_from')])))->toBe('23505')
        // an item with a price is never deleted
        ->and(bcFailure(fn () => DB::table('billing_items')->where('id', $item)->delete()))->toBe('23503');

    // the database stamps the cancel time, whatever the app sent (it sent the year 2000)
    $row = DB::connection('pgsql_admin')->selectOne('select cancelled_at >= created_at as stamped from billing_item_prices where id = ?', [$next]);
    expect($row->stamped)->toBeTrue()
        // a new row is neither cancelled nor notified
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now()->addYear(), 'price_vnd' => 1, 'cancelled_at' => now()])))->toBe('23514')
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now()->addYear(), 'price_vnd' => 1, 'notified_at' => now()])))->toBe('23514')
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now()->addYear(), 'price_vnd' => 1, 'cancelled_by' => User::factory()->create()->id])))->toBe('23514');
});

it('records once that a price notice went out, and clears an erased staff account from dated rows', function (): void {
    $item = bcItem();
    $staff = User::factory()->create();
    $price = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now()->addMonth(), 'price_vnd' => 49_000, 'created_by' => $staff->id]);
    $cancelled = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now()->addMonths(2), 'price_vnd' => 59_000, 'created_by' => $staff->id]);
    DB::table('billing_item_prices')->where('id', $cancelled)->update(['cancelled_at' => now(), 'cancelled_by' => $staff->id]);
    $notify = fn (string $at): Closure => fn (): int => DB::table('billing_item_prices')->where('id', $price)->update(['notified_at' => $at]);

    expect(bcFailure($notify('2000-01-01 00:00:00+00')))->toBeNull()
        // stamped by the database, whatever the app sent
        ->and(DB::connection('pgsql_admin')->selectOne('select notified_at >= created_at as stamped from billing_item_prices where id = ?', [$price])->stamped)->toBeTrue()
        ->and(bcFailure($notify('2001-01-01 00:00:00+00')))->toBe('23514')                                                   // once
        // the app cannot hide who set or cancelled a row while that account exists
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->where('id', $cancelled)->update(['cancelled_by' => null])))->toBe('23514')
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->where('id', $price)->update(['cancelled_by' => null])))->toBeNull()   // nothing changes
        ->and(bcFailure(fn () => DB::table('billing_item_prices')->where('id', $cancelled)->update(['notified_at' => now()])))->toBe('23514')
        // erasing the account clears its id from every row, a cancelled one too (ON DELETE SET NULL)
        ->and(bcFailure(fn () => DB::connection('pgsql_admin')->table('users')->where('id', $staff->id)->delete()))->toBeNull()
        ->and(DB::table('billing_item_prices')->whereNotNull('created_by')->orWhereNotNull('cancelled_by')->count())->toBe(0);
});

it('keeps an item what it is: code, kind, plan, book, size, recurrence, term, scope and parent never change', function (): void {
    $pack = bcItem(['code' => 'ai.words.ws', 'kind' => 'ai_pack', 'book' => 'words', 'units' => 30_000, 'scope' => 'account']);
    $change = fn (array $set): Closure => fn () => DB::table('billing_items')->where('id', $pack)->update($set);

    expect(bcFailure($change(['units' => 300_000])))->toBe('23514')
        ->and(bcFailure($change(['book' => 'images'])))->toBe('23514')
        ->and(bcFailure($change(['code' => 'ai.words.big'])))->toBe('23514')
        ->and(bcFailure($change(['code' => 'AI.WORDS.WS'])))->toBe('23514')                          // case too
        ->and(bcFailure($change(['recurrence' => 'once', 'valid_months' => 12])))->toBe('23514')
        ->and(bcFailure($change(['is_sold' => true, 'sort_order' => 5, 'is_recommended' => true])))->toBeNull()
        ->and(bcFailure(fn () => bcItem(['book' => 'words'])))->toBe('23514');                     // a book is an AI pack's

    // one column at a time, each change one the CHECKs allow on a new item, so only the guard refuses it
    $once = bcItem(['code' => 'ai.words.once', 'kind' => 'ai_pack', 'book' => 'words', 'units' => 20_000, 'scope' => 'account', 'recurrence' => 'once', 'valid_months' => 12]);
    $service = bcItem(['code' => 'service.a', 'kind' => 'service']);
    $other = bcItem(['code' => 'service.b', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'account']);   // allowed when new
    $level = bcItem(['code' => 'service.a.1', 'kind' => 'service', 'recurrence' => 'once', 'parent_item_id' => $service]);
    $set = fn (int $id, array $values): Closure => fn () => DB::table('billing_items')->where('id', $id)->update($values);

    expect(bcFailure($set($once, ['valid_months' => 6])))->toBe('23514')
        ->and(bcFailure($set($service, ['recurrence' => 'once'])))->toBe('23514')
        ->and(bcFailure($set($service, ['scope' => 'account'])))->toBe('23514')
        ->and(bcFailure($set($level, ['parent_item_id' => $other])))->toBe('23514')
        ->and(bcFailure($set($service, ['discount_group' => null, 'is_quote_only' => true])))->toBeNull();
});

it('keeps an item\'s discount group while it has a price in force, in the database itself', function (): void {
    DB::table('billing_discount_groups')->insert([['key' => 'content_updates'], ['key' => 'custom_pack']]);
    $priced = bcItem(['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'content_updates']);
    $scheduled = bcItem(['code' => 'service.page', 'kind' => 'service', 'discount_group' => 'content_updates']);
    $cancelled = bcItem(['code' => 'service.lang', 'kind' => 'service', 'discount_group' => 'content_updates']);
    DB::table('billing_item_prices')->insert([
        ['item_id' => $priced, 'effective_from' => now(), 'price_vnd' => 50_000],
        ['item_id' => $scheduled, 'effective_from' => now()->addDays(3), 'price_vnd' => 50_000],
        ['item_id' => $cancelled, 'effective_from' => now()->addDays(3), 'price_vnd' => 50_000],
    ]);
    DB::table('billing_item_prices')->where('item_id', $cancelled)->update(['cancelled_at' => now()]);
    $group = fn (int $id, ?string $key): Closure => fn () => DB::table('billing_items')->where('id', $id)->update(['discount_group' => $key]);

    expect(bcFailure($group($priced, 'custom_pack')))->toBe('23514')
        ->and(bcFailure($group($priced, null)))->toBe('23514')
        ->and(bcFailure($group($priced, 'CONTENT_UPDATES')))->toBeNull()                                   // the same group
        ->and(bcFailure(fn () => DB::table('billing_items')->where('id', $priced)->update(['is_sold' => true, 'sort_order' => 3])))->toBeNull()
        ->and(bcFailure($group($scheduled, 'custom_pack')))->toBeNull()                                    // not in force yet
        ->and(bcFailure($group($cancelled, null)))->toBeNull()
        ->and(bcFailure(fn () => DB::connection('pgsql_admin')->table('billing_items')->where('id', $priced)->update(['discount_group' => null])))->toBe('23514');
});

it('cannot be fooled by a table the app names pg_roles', function (): void {
    $item = bcItem();
    // a temporary table is searched before the system catalog unless the function pins its path
    $backdate = fn () => DB::transaction(function () use ($item): void {
        DB::statement('create temp table pg_roles (rolname name, rolsuper boolean, rolbypassrls boolean) on commit drop');
        DB::statement('insert into pg_roles values (current_user, true, true)');
        DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now()->subYear(), 'price_vnd' => 1]);
    });

    expect(bcFailure($backdate))->toBe('23514')
        ->and(DB::table('billing_item_prices')->count())->toBe(0);
});

it('pins the guards to the system catalog, so a table the app names pg_roles cannot pass for a superuser', function (): void {
    $config = DB::connection('pgsql_admin')->table('pg_proc')
        ->whereIn('proname', ['billing_dated_row_guard', 'billing_item_identity_guard'])
        ->orderBy('proname')->pluck('proconfig', 'proname')->all();

    expect($config)->toBe([
        'billing_dated_row_guard' => '{"search_path=pg_catalog, pg_temp"}',
        'billing_item_identity_guard' => '{"search_path=pg_catalog, pg_temp"}',
    ]);
});

it('checks the values of a price and a discount rule', function (): void {
    $item = bcItem();
    $day = 0;
    $price = function (array $with) use ($item, &$day): Closure {
        $from = now()->addDays(++$day);

        return fn () => DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => $from, 'price_vnd' => 1, ...$with]);
    };
    DB::table('billing_discount_groups')->insert(['key' => 'custom_pack']);
    $rule = fn (array $with): Closure => fn () => DB::table('billing_discount_rules')->insert(['group_key' => 'custom_pack', 'basis' => 'task_count', 'min_value' => 2, 'discount_bp' => 500, 'effective_from' => now(), ...$with]);

    expect(bcFailure($price(['yearly_months' => 10])))->toBeNull()
        ->and(bcFailure($price(['price_vnd' => -1])))->toBe('23514')
        ->and(bcFailure($price(['yearly_months' => 6])))->toBe('23514')
        ->and(bcFailure($price(['tax_code' => 'exempt'])))->toBe('23514')           // no tax, no rate
        ->and(bcFailure($price(['tax_code' => 'exempt', 'vat_rate_bp' => 0])))->toBeNull()
        ->and(bcFailure($price(['vat_rate_bp' => 2500])))->toBe('23514')
        ->and(bcFailure($price(['apply_to' => 'everyone'])))->toBe('23514')
        ->and(bcFailure($price(['reason' => 'whim'])))->toBe('23514')
        ->and(bcFailure($rule([])))->toBeNull()
        ->and(bcFailure($rule(['discount_bp' => 6000])))->toBe('23514')             // at most 50% off
        ->and(bcFailure($rule(['basis' => 'mood'])))->toBe('23514')
        ->and(bcFailure($rule(['group_key' => 'unknown'])))->toBe('23503')
        ->and(bcFailure(fn () => DB::table('billing_discount_groups')->insert(['key' => 'x', 'min_order_qty' => 0])))->toBe('23514');
});

it('keeps one source text per item, short names and at most twelve benefits', function (): void {
    $item = bcItem();
    $text = fn (string $locale, string $status, array $with = []): Closure => fn () => DB::table('billing_item_translations')->insert(['item_id' => $item, 'locale' => $locale, 'name' => 'Tin tức', 'status' => $status, ...$with]);

    expect(bcFailure($text('vi', 'source', ['benefits' => '{"Đăng bài","Danh mục"}'])))->toBeNull()
        ->and(bcFailure($text('en', 'source')))->toBe('23505')
        ->and(bcFailure($text('en', 'approved')))->toBeNull()
        ->and(bcFailure($text('en', 'ai_draft')))->toBe('23505')                     // one text per locale
        ->and(bcFailure($text('ja', 'machine')))->toBe('23514')
        ->and(bcFailure($text('ko', 'ai_draft', ['name' => str_repeat('a', 81)])))->toBe('22001')
        ->and(bcFailure($text('zh', 'ai_draft', ['benefits' => '{'.implode(',', array_fill(0, 13, 'x')).'}'])))->toBe('23514')
        ->and(DB::table('billing_item_translations')->where('item_id', $item)->where('locale', 'vi')->value('benefits'))->toBe('{"Đăng bài","Danh mục"}');
});

it('marks no plan free unless told', function (): void {
    expect(DB::table('plans')->where('id', bcPlan())->value('is_free'))->toBeFalse();
});

it('rolls back and builds again', function (): void {
    $run = function (string $file, string $method): void {
        $migration = require database_path("migrations/{$file}.php");
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction(fn () => $migration->{$method}());
        } finally {
            DB::setDefaultConnection($default);
        }
    };
    $tables = fn (): int => (int) DB::connection('pgsql_admin')->scalar("select count(*) from pg_tables where schemaname = 'public' and tablename like 'billing\\_%'");

    try {
        // the custom plan's sets, the composition role and the clock-read item guard change catalog tables, the attention items, invoices,
        // checkouts and subscriptions hold catalog items and prices, and 2124 hardens their guards: they go
        // first and come back last
        customPlanSetsDown();
        $run('2126_01_01_000000_add_composition_role_to_billing_items', 'down');
        $run('2125_01_01_000000_create_billing_attention_items', 'down');
        $run('2124_01_01_000000_harden_billing_guards', 'down');
        $run('2123_01_01_000000_create_einvoices', 'down');
        $run('2122_01_01_000000_create_billing_checkouts', 'down');
        $run('2121_01_01_000000_create_billing_accounts_and_subscriptions', 'down');
        $run('2114_01_01_000000_lock_billing_item_discount_group_once_priced', 'down');
        $run('2110_01_01_000100_add_billing_items_for_existing_plans', 'down');
        $run('2110_01_01_000000_create_billing_catalog_tables', 'down');
        expect($tables())->toBe(0)
            ->and(DB::connection('pgsql_admin')->scalar("select count(*) from information_schema.columns where table_name = 'plans' and column_name = 'is_free'"))->toBe(0);
    } finally {
        $run('2110_01_01_000000_create_billing_catalog_tables', 'up');
        $run('2110_01_01_000100_add_billing_items_for_existing_plans', 'up');
        $run('2114_01_01_000000_lock_billing_item_discount_group_once_priced', 'up');
        $run('2121_01_01_000000_create_billing_accounts_and_subscriptions', 'up');
        $run('2122_01_01_000000_create_billing_checkouts', 'up');
        $run('2123_01_01_000000_create_einvoices', 'up');
        $run('2124_01_01_000000_harden_billing_guards', 'up');
        $run('2125_01_01_000000_create_billing_attention_items', 'up');
        $run('2126_01_01_000000_add_composition_role_to_billing_items', 'up');
        customPlanSetsUp();
        eiWithdrawalMigrations('up');
        // the subscriptions table went with 2121: the columns added to it since come back too
        $run('2180_01_01_000000_add_unpaid_end_to_subscriptions', 'up');
    }

    expect($tables())->toBe(20)                                                                      // the nine catalog tables, the price tiers, billing_accounts, the two checkout tables, the attention items and the six promotion tables
        ->and(bcFailure(fn () => DB::update('update billing_item_prices set price_vnd = 1')))->toBe('42501');
});
