<?php

use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Admin\Support\ListMenuKit;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\SignInRules;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryItemCounts;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Monitoring\Jobs\SendErrorNotice;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Permission;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Support\EdgePurgeAnswer;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Storefront\EdgeCache\EdgePurgeLine;
use App\Modules\Storefront\EdgeCache\EdgePurgePace;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Assert;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Arch', 'Concurrency');

/*
|--------------------------------------------------------------------------
| Query Budget helper (CLAUDE.md §6)
|--------------------------------------------------------------------------
| Counts the DB queries executed during a callback so Query Budget tests
| can assert a hard ceiling per hot route and catch N+1 regressions.
*/
function countQueries(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

/*
|--------------------------------------------------------------------------
| Age of an order
|--------------------------------------------------------------------------
| An order is dated by the database when it is opened, and its dates are frozen. A test that needs an
| older one opens it, then moves its dates with the guards off for that one statement.
*/
function backdateCheckout(string $ulid, DateTimeInterface $made, DateTimeInterface $payBy): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $made, $payBy): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_checkouts')->where('ulid', $ulid)->update(['created_at' => $made, 'expires_at' => $payBy]);
    });
}

/*
|--------------------------------------------------------------------------
| Category totals helper
|--------------------------------------------------------------------------
| The categories of $siteId whose stored items_count differs from a fresh count of their posts
| and products: taxonomy id → [stored, counted]. Empty when every write path kept the totals.
| Call OUTSIDE any site context (it enters the site itself).
*/
function categoryCountDrift(int $siteId): array
{
    return app(Tenancy::class)->enter($siteId, function (): array {
        $stored = [];
        foreach (Taxonomy::query()->get(['id', 'items_count']) as $taxonomy) {
            $stored[$taxonomy->id] = $taxonomy->items_count;
        }
        $counted = app(CategoryItemCounts::class)->actual(array_keys($stored));

        $drift = [];
        foreach ($stored as $id => $count) {
            if (($counted[$id] ?? 0) !== $count) {
                $drift[$id] = [$count, $counted[$id] ?? 0];
            }
        }

        return $drift;
    });
}

/*
|--------------------------------------------------------------------------
| Tenancy seed helper (Gate #1)
|--------------------------------------------------------------------------
| Seeds one tenant + sites A(1)/B(2) + domains a.test/b.test via the PRIVILEGED
| admin connection (so RLS does not block setup). Assertions then run on the
| default app_user connection.
*/
function seedTenancy(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate tenant_probes, domains, sites, tenants restart identity cascade');
    // The trail names a record by its number and no foreign key ties it to a website, while the numbers
    // restart: a line an earlier test left would be read as this test's own.
    // Deleted, not truncated: a truncate rebuilds every month's partition, about 70 ms at each call.
    $admin->statement('delete from audit_logs');
    // The settings of the plans are the platform's, no website's: one a test turned on (the invitation to a higher
    // plan) would change the words of every lock in the tests after it.
    $admin->table('platform_settings')->where('group_name', 'plans')->delete();
    // A removed website's code stays reserved (never issued again); truncate removes none, but a test
    // that deleted site A or B would otherwise keep its code from the next seed.
    $admin->table('reserved_site_codes')->where('reason', 'deleted_site')->delete();
    // Old media folders owned by a website: truncate fires no delete trigger, and the ids restart.
    $admin->table('reserved_site_codes')->where('reason', 'legacy_key')->whereNotNull('site_id')->delete();

    $admin->table('tenants')->insert([
        'ulid' => 'TENANT0000000000000000001', 'name' => 'T1', 'settings' => '{}',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('sites')->insert([
        ['ulid' => 'SITEA000000000000000000001', 'tenant_id' => 1, 'code' => 'aaaaaa', 'name' => 'A', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ['ulid' => 'SITEB000000000000000000001', 'tenant_id' => 1, 'code' => 'bbbbbb', 'name' => 'B', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $admin->table('domains')->insert([
        ['site_id' => 1, 'hostname' => 'a.test', 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'hostname' => 'b.test', 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()],
    ]);
    // Default-locale source of truth (site_locales.is_default): one vi default per site, so
    // SiteLocale::default() resolves without hitting the fallback path.
    $admin->table('site_locales')->insert([
        ['site_id' => 1, 'locale' => 'vi', 'is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'locale' => 'vi', 'is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
}

/**
 * Website B handed to a second customer (T2) with invoice details at the self gateway, for a test that
 * needs two websites waiting for their first plan's payment at once: one customer has one such website at
 * a time (OpenCheckout's pending_site_exists).
 */
function siteBToSecondCustomer(): void
{
    $admin = DB::connection('pgsql_admin');
    $customer = (int) $admin->table('tenants')->insertGetId([
        'ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('sites')->where('id', 2)->update(['tenant_id' => $customer]);
    DB::table('billing_accounts')->insert([
        'tenant_id' => $customer, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000002', 'buyer_kind' => 'person',
        'buyer_name' => 'Trần Thị Bình', 'invoice_email' => 'binh@anvinh.test',
    ]);
}

/**
 * Removes every plan with the sales items made for it (a plan's item holds the plan, RESTRICT): the
 * items' prices, texts, grants and components go with them. Websites come off their plan first
 * (sites.plan_id holds the plan, RESTRICT), as customers do (tenants.plan_id, SET NULL). Written on
 * the privileged connection.
 */
function deleteAllPlans(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement('update sites set plan_id = null where plan_id is not null');
    $admin->statement('truncate billing_items restart identity cascade');
    $admin->statement('delete from plans');
}

/**
 * Takes back the platform's promotions (billingPromotionsDown), the AI credit lots (aiCreditLotsDown), the
 * custom plan's sets (2127, 2128, 2129) and the price tiers (2130), for a test that rolls back an earlier
 * billing migration whose tables they hold or whose guards they replace; customPlanSetsUp() builds them again,
 * after that test's own up(). 2130's down(), then 2127's, undo all four (2128's indexes and 2129's constraint
 * go with the columns they cover), so this also runs inside a transaction the test opened. Run as the migrator
 * runs them: on the privileged connection.
 */
function customPlanSetsDown(): void
{
    billingPromotionsDown();
    aiCreditLotsDown();
    $tiers = require database_path('migrations/2130_01_01_000000_create_billing_item_price_tiers.php');
    $migration = require database_path('migrations/2127_01_01_000000_create_subscription_item_sets.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $down = function () use ($tiers, $migration): void {
            $tiers->down();
            $migration->down();
        };
        if (DB::transactionLevel() > 0) {
            $down();
        } else {
            try {
                DB::transaction($down);
            } catch (Throwable $e) {
                // a refused rollback (a customer on the custom plan) takes nothing back, so the credit lots and
                // the promotions taken back above, already committed, come back too: a later test in the same
                // lane needs them
                aiCreditLotsUp();
                billingPromotionsUp();

                throw $e;
            }
        }
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** Builds the custom plan's sets, the price tiers, the AI credit lots and the promotions again (customPlanSetsDown), each file as the migrator runs it: 2128 outside a transaction. */
function customPlanSetsUp(): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        foreach (['2127_01_01_000000_create_subscription_item_sets', '2128_01_01_000000_index_subscription_items_by_set', '2129_01_01_000000_make_subscription_items_unique_per_set', '2130_01_01_000000_create_billing_item_price_tiers'] as $file) {
            $migration = require database_path("migrations/{$file}.php");
            $migration->withinTransaction ? DB::transaction(fn () => $migration->up()) : $migration->up();
        }
    } finally {
        DB::setDefaultConnection($default);
    }
    aiCreditLotsUp();
    billingPromotionsUp();
}

/**
 * Runs $method of the two migrations that let an invoice request be withdrawn, in their order (the other way round
 * for down). A test that builds `einvoices` again from the migration that created it calls this with 'up' last,
 * outside a transaction: the table comes back without what they added.
 */
function eiWithdrawalMigrations(string $method): void
{
    $files = ['2144_01_01_000000_add_withdrawal_to_einvoices', '2144_01_01_000100_index_issued_and_withdrawn_einvoices'];
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        foreach ($method === 'down' ? array_reverse($files) : $files as $file) {
            $migration = require database_path("migrations/{$file}.php");
            $migration->withinTransaction ? DB::transaction(fn () => $migration->{$method}()) : $migration->{$method}();
        }
    } finally {
        DB::setDefaultConnection($default);
    }
}

/**
 * Takes back the platform's promotions, whose tables hold checkouts and catalog items, and what they take off
 * the lines of a checkout, on the privileged connection, inside the caller's transaction when it has one.
 * Refused, with nothing taken back, once a promotion was approved or used, or an order discounted.
 * billingPromotionsUp() builds them again, empty.
 */
function billingPromotionsDown(): void
{
    billingPromotionsRun('down');
}

function billingPromotionsUp(): void
{
    billingPromotionsRun('up');
}

function billingPromotionsRun(string $way): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        // the discount of the checkout lines reads the promotions' uses: built after their tables, taken back before
        $files = ['2140_01_01_000000_create_billing_promotion_tables', '2141_01_01_000000_add_promotion_discount_to_billing_checkout_lines',
            '2141_01_01_000100_validate_promotion_discount_of_billing_checkout_lines'];
        $run = function () use ($files, $way): void {
            foreach ($way === 'up' ? $files : array_reverse($files) as $file) {
                (require database_path("migrations/{$file}.php"))->{$way}();
            }
        };
        DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    } finally {
        DB::setDefaultConnection($default);
    }
}

/**
 * Takes back the AI credit lots and the ledger functions that spend them (back to those of 2108), newest
 * file first, on the privileged connection, inside the caller's transaction when it has one; the lots hold
 * paid top-up checkouts and read the catalog. aiCreditLotsUp() builds them again.
 */
function aiCreditLotsDown(): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        foreach (['2137_01_01_000100_spend_ai_credit_lots_in_the_ledger', '2137_01_01_000000_create_ai_credit_lots'] as $file) {
            $migration = require database_path("migrations/{$file}.php");
            DB::transactionLevel() > 0 ? $migration->down() : DB::transaction(fn () => $migration->down());
        }
    } finally {
        DB::setDefaultConnection($default);
    }
}

function aiCreditLotsUp(): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        foreach (['2137_01_01_000000_create_ai_credit_lots', '2137_01_01_000100_spend_ai_credit_lots_in_the_ledger'] as $file) {
            $migration = require database_path("migrations/{$file}.php");
            DB::transactionLevel() > 0 ? $migration->up() : DB::transaction(fn () => $migration->up());
        }
    } finally {
        DB::setDefaultConnection($default);
    }
}

/**
 * Empties the pooled AI ledger (global, so seedTenancy's cascade does not reach it): the months, the
 * day rollup, the attempts log, the running parts' holds (committed on their own connection, so
 * they outlive the test that took them) and the credit lots.
 */
function resetAiLedger(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_credit_lots restart identity');
    $admin->statement('select public.ai_usage_months_ensure()');
}

/**
 * Takes $places of the places long waits inside web requests share, each for a website of its own.
 *
 * @return list<non-empty-list<Lock>|null>
 */
function holdWaitingPlaces(int $places): array
{
    return array_map(static fn (int $n): ?array => WaitingPlaces::take(900_000 + $n, 3600), range(1, $places));
}

/**
 * Leaves website $site no place: «all» of them are taken by others, or «own», only its own share is.
 *
 * @return list<non-empty-list<Lock>|null>
 */
function leaveNoWaitingPlace(int $site, string $taken): array
{
    return $taken === 'all'
        ? holdWaitingPlaces(WaitingPlaces::PLACES)
        : array_map(static fn (): ?array => WaitingPlaces::take($site, 3600), range(1, WaitingPlaces::PER_SITE));
}

/** How many of those places are free now; they stay free. */
function freeWaitingPlaces(): int
{
    $free = [];
    while (($place = WaitingPlaces::take(910_000 + count($free), 60)) !== null) {
        $free[] = $place;
    }
    array_walk($free, WaitingPlaces::giveBack(...));

    return count($free);
}

/**
 * Puts customer $tenant on a fresh plan whose monthly AI words are $words (`ai.words_monthly` is
 * customer-wide: only the plan sets it, shared by all the customer's websites). Written on the
 * privileged connection, so it is committed at once. The plan key is unique per call.
 */
function aiWordsPlan(int $words, int $tenant = 1): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'ai-words-'.strtolower((string) Str::ulid()), 'name' => 'AI words '.$words, 'is_active' => true,
        'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'ai.words_monthly', 'value' => (string) $words]);
    $admin->table('tenants')->where('id', $tenant)->update(['plan_id' => $plan]);
    // every website of the customer carries its plan, as ChangeCustomerPlan keeps it
    $admin->table('sites')->where('tenant_id', $tenant)->update(['plan_id' => $plan]);
}

/** $units AI words customer $tenant bought beside its plan's, usable for $days more days; expired when negative (committed at once). */
function aiWordsBought(int $units, int $tenant = 1, int $days = 30): void
{
    $admin = DB::connection('pgsql_admin');
    $ulid = (string) Str::ulid();
    $item = (int) $admin->table('billing_items')->insertGetId([
        'code' => 'bought.'.Str::lower(Str::random(12)), 'kind' => 'ai_pack', 'recurrence' => 'once',
        'scope' => 'account', 'book' => 'words', 'units' => $units, 'valid_months' => 12,
    ]);
    // one transaction: a purchase is checked against its lines when it commits
    $checkout = $admin->transaction(function () use ($admin, $ulid, $tenant, $item): int {
        $id = (int) $admin->table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => Str::upper(Str::random(10)), 'tenant_id' => $tenant, 'site_id' => null, 'purpose' => 'topup',
            'net_vnd' => 100_000, 'vat_vnd' => 0, 'amount_vnd' => 100_000, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        $admin->table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Gói AI', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'none', 'vat_rate_bp' => 0,
        ]);

        return $id;
    });
    $admin->table('ai_credit_lots')->insert([
        'ulid' => $ulid, 'tenant_id' => $tenant, 'checkout_id' => $checkout, 'book' => 'words',
        'units_total' => $units, 'units_left' => $units,
        'expires_at' => now('UTC')->addDays($days)->format('Y-m-d H:i:s.uP'),
        'created_at' => now('UTC')->subDays(60)->format('Y-m-d H:i:s.uP'),
    ]);
}

/** The permanent code of a site, the first folder of its media keys (read on the privileged connection). */
function siteCode(int $siteId): string
{
    $code = DB::connection('pgsql_admin')->table('sites')->where('id', $siteId)->value('code');

    return is_string($code) ? $code : '';
}

/**
 * Storage keys that are not clean relative paths ({own}/{other} = the codes of sites 1/2). Storage
 * rewrites several of them to a path under site 2's code, so the database and the application must
 * both refuse every one, whatever its first segment looks like.
 *
 * @return array<string, string>
 */
function uncleanMediaKeys(): array
{
    return [
        'dot segment before another code' => './{other}/anh-abcd.png',
        'backslash after another code' => '{other}\anh-abcd.png',
        'parent segment' => 'a/../{other}/anh-abcd.png',
        'parent segment after own code' => '{own}/../{other}/anh-abcd.png',
        'dot segment' => '{own}/./anh-abcd.png',
        'empty segment' => '{own}//anh-abcd.png',
        'leading slash' => '/{own}/anh-abcd.png',
        'trailing slash' => '{own}/anh-abcd.png/',
        'bare code' => '{own}/',
        'single segment' => 'anh-abcd.png',
        'staging' => '_incoming/a/01abc.png',
        'empty' => '',
        'leading space' => ' {own}/anh-abcd.png',
        'final newline' => "{own}/anh-abcd.png\n",
        'tab' => "{own}/anh\tabcd.png",
        'escape character' => "{own}/anh\x1babcd.png",
        'non-ascii letter' => '{own}/ảnh-abcd.png',
    ];
}

/** $key with {own}/{other} replaced by the codes of sites 1 and 2. */
function withSiteCodes(string $key): string
{
    return str_replace(['{own}', '{other}'], [siteCode(1), siteCode(2)], $key);
}

/**
 * Runs $run as a single-site install (`media.tenant_prefix` off). Such an install keeps its uploads
 * under the fixed collections, which its database leaves open; the test database is a multi-site
 * one, where those folders are closed, so they are opened for the run and closed again afterwards.
 *
 * @template T
 *
 * @param  Closure(): T  $run
 * @return T
 */
function inSingleSiteMode(Closure $run): mixed
{
    $admin = DB::connection('pgsql_admin');
    $closed = fn () => $admin->table('reserved_site_codes')->whereIn('code', MediaKey::COLLECTIONS)->whereNull('site_id');
    $frozen = $closed()->where('reason', 'legacy_key')->pluck('code')->all();
    $closed()->where('reason', 'legacy_key')->update(['reason' => 'collection']);
    $added = array_values(array_diff(MediaKey::COLLECTIONS, $closed()->pluck('code')->all()));
    foreach ($added as $code) {
        $admin->table('reserved_site_codes')->insert(['code' => $code, 'reason' => 'collection']);
    }
    config(['media.tenant_prefix' => false]);

    try {
        return $run();
    } finally {
        config(['media.tenant_prefix' => true]);
        $closed()->whereIn('code', $added)->where('reason', 'collection')->delete();
        $closed()->whereIn('code', $frozen)->where('reason', 'collection')->update(['reason' => 'legacy_key']);
    }
}

/**
 * Give a seeded site the catalog module (its plan has products): the products list and the product
 * editor show their plan card and refuse every write otherwise.
 */
function enableCatalog(int $siteId = 1): void
{
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore([
        ['site_id' => $siteId, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
}

/**
 * Give a seeded site the members module (its plan has «Thành viên»): the members screen shows its plan
 * card and refuses every action otherwise.
 */
function enableMembers(int $siteId = 1): void
{
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore([
        ['site_id' => $siteId, 'module_key' => 'users', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
}

/** Gives website $siteId the `roles` module, as enableMembers() gives it `users`: without it «Nhóm quyền» is locked. */
function enableRoles(int $siteId = 1): void
{
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore([
        ['site_id' => $siteId, 'module_key' => 'roles', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
}

/** The snapshot the page $html carries for the Livewire component $name, as the browser sends it back. */
function screenSnapshot(string $html, string $name): string
{
    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[wire\\:snapshot]') as $root) {
        $snapshot = (string) $root->getAttribute('wire:snapshot');
        if (data_get(json_decode($snapshot, true), 'memo.name') === $name) {
            return $snapshot;
        }
    }

    throw new RuntimeException("The page has no component [{$name}].");
}

/** What the browser posts for one call on a component of the page it has open, straight to the update address $url. */
function postLivewire(string $url, string $snapshot, string $method, array $params = []): TestResponse
{
    return test()->call('POST', $url, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEWIRE' => '1'], content: (string) json_encode([
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => $method, 'params' => $params, 'metadata' => []]]]],
    ]));
}

/**
 * Fills the shared copy of the platform's name and support channels, as an earlier request would have
 * (every test starts with an empty cache), and forgets what this process remembers of it.
 */
function warmPlatformBrand(): void
{
    app(PlatformBrand::class)->name();
    app()->forgetInstance(PlatformBrand::class);
}

/** Fills the shared copy of the minutes a session may go unused, as a request of the last minute has in production. */
function warmIdleMinutes(): void
{
    app(SignInRules::class)->idleMinutes();
}

/** Fills the shared copy of which AI providers may be called, as a request of the last minute has in production. */
function warmAiProviderStates(): void
{
    app(StoredAiKeys::class)->mayCall('anthropic');
    app()->forgetInstance(StoredAiKeys::class);
}

/**
 * Gives website $siteId `forms.attachments` as its own value (written on the privileged connection), so
 * its forms may take drawings and pictures once config('forms.attachments_by_plan') is on: the switch
 * defaults to off for a website with no plan, as seedTenancy's websites are.
 */
function enableFormAttachments(int $siteId = 1): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => 'forms.attachments', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

/**
 * Gives each website of $siteIds `tracking.integrations` as its own value (written on the privileged
 * connection), as a paid plan gives it: without it a website switches on, prints and sends no tracking
 * tool, and seedTenancy's websites have no plan.
 */
function enableTrackingIntegrations(int ...$siteIds): void
{
    foreach ($siteIds === [] ? [1] : $siteIds as $siteId) {
        DB::connection('pgsql_admin')->table('site_features')->upsert(
            [['site_id' => $siteId, 'feature_key' => 'tracking.integrations', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
            ['site_id', 'feature_key'],
            ['value', 'updated_at'],
        );
    }
}

/*
|--------------------------------------------------------------------------
| RBAC reset helper (P0.3)
|--------------------------------------------------------------------------
| Clears the (global, non-RLS) authz tables + spatie cache + team-context
| override so each RBAC test starts from a deterministic, leak-free state.
*/
function truncateRbac(): void
{
    DB::connection('pgsql_admin')->statement(
        'truncate roles, permissions, model_has_roles, model_has_permissions, role_has_permissions restart identity cascade'
    );

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(TeamContext::class)->forget();
}

/*
|--------------------------------------------------------------------------
| Tenant role grant helper (P0.3 / W3)
|--------------------------------------------------------------------------
| Create a tenant role carrying the given permissions in the CURRENT site context
| and assign it to the user (mirrors how ProvisionSite instantiates role templates).
| Call inside Tenancy::enter so the spatie team (= site_id) + RLS are the right site.
*/

/**
 * @param  list<string>  $permissions
 */
function grantRole(User $user, string $name, array $permissions): void
{
    $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
    $role->syncPermissions($permissions);
    $user->assignRole($role);
}

/**
 * A new user who may manage $site's menus. Call OUTSIDE any site context: it enters the site
 * itself (an inner Tenancy::enter would clear the outer one's site when it returns).
 */
function menuEditor(int $site): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('menus.manage', PermissionRegistry::GUARD);
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'menu-editor', ['menus.manage']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/**
 * A new member of $site holding the corporate role template $template (or exactly $permissions
 * when given). Call OUTSIDE any site context.
 *
 * @param  list<string>|null  $permissions
 */
function blockLibraryUser(int $site, string $template, ?array $permissions = null): User
{
    $spec = PermissionRegistry::tenantRoleTemplates('corporate')[$template]['permissions'] ?? [];
    $permissions ??= $spec === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $spec;
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $template, $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/*
|--------------------------------------------------------------------------
| Storefront content seed helper (P1.3)
|--------------------------------------------------------------------------
| Seeds one published `page` (Page-JSON hero) + its home route inside the given
| site's context, so storefront render tests have real content to resolve.
*/
function seedHomepage(int $site, string $title = 'Home', string $path = '/'): void
{
    app(Tenancy::class)->enter($site, function () use ($title, $path): void {
        $entry = Entry::query()->create([
            'type' => 'page',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $entry->translations()->create([
            'locale' => 'vi',
            'title' => $title,
            'slug' => 'home',
            'status' => 'published',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => $title]]]],
        ]);

        SiteRoute::query()->create(['locale' => 'vi', 'path' => $path, 'entry_id' => $entry->id]);
    });
}

/*
|--------------------------------------------------------------------------
| Structured data of a storefront page
|--------------------------------------------------------------------------
| A page prints exactly one `application/ld+json` script holding one `@graph`. These return its
| nodes in order (a lone object counts as one node); a page with a second script, or a script that
| is not valid JSON, fails the test.
*/

/** @return list<array<string, mixed>> */
function ldNodes(string $html): array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $found);
    expect(count($found[1]))->toBeLessThanOrEqual(1, 'A page prints one JSON-LD script');
    if ($found[1] === []) {
        return [];
    }
    $data = json_decode($found[1][0], true, 512, JSON_THROW_ON_ERROR);

    return array_values(is_array($data['@graph'] ?? null) ? $data['@graph'] : [$data]);
}

/** The first node of $type in the page's structured data, or null. @return array<string, mixed>|null */
function ldNode(string $html, string $type): ?array
{
    foreach (ldNodes($html) as $node) {
        if (($node['@type'] ?? null) === $type) {
            return $node;
        }
    }

    return null;
}

/*
|--------------------------------------------------------------------------
| Breach-check (HIBP) test double
|--------------------------------------------------------------------------
| Password::defaults() carries ->uncompromised(), which calls the HaveIBeenPwned
| range API. Swap the verifier so password tests never touch the network: default
| treats the password as safe; pass true to simulate a breached password.
*/
function fakePwnedVerifier(bool $compromised = false): void
{
    app()->instance(UncompromisedVerifier::class, new class($compromised) implements UncompromisedVerifier
    {
        public function __construct(private bool $compromised) {}

        /**
         * @param  array<string, mixed>  $data
         */
        public function verify($data): bool
        {
            return ! $this->compromised;
        }
    });
}

/*
|--------------------------------------------------------------------------
| Error-notice helpers (Monitoring module)
|--------------------------------------------------------------------------
| Turn the notices on for one test: a recipient, a sender on the `monitoring` mailer with the
| array transport (nothing leaves the box), and a Valkey key prefix of its own so the counters of
| one test never meet another's. The notice jobs are held by a queue fake (only those: every other
| job runs as usual) and sendMonitoringNotices() plays the `monitoring` queue's worker. Returns the
| prefix; forgetMonitoringKeys() removes its keys.
*/
function enableMonitoring(): string
{
    $prefix = 'monitoring-test:'.Str::lower(Str::random(12)).':';

    config([
        'monitoring.to' => 'owner@example.test',
        'monitoring.key_prefix' => $prefix,
        'mail.mailers.monitoring.transport' => 'array',
        'mail.mailers.monitoring.host' => 'smtp.example.test',
        'mail.mailers.monitoring.from' => ['address' => 'alerts@platform.example.test', 'name' => 'Platform alerts'],
    ]);
    Mail::purge('monitoring');
    fakeMonitoringQueue();

    return $prefix;
}

/** Hold the notice jobs, each after the serialize round trip a real queue gives it. */
function fakeMonitoringQueue(): void
{
    Queue::fake([SendErrorNotice::class])->serializeAndRestore();
}

/** @return list<SendErrorNotice> the notice jobs queued since the last send */
function queuedMonitoringNotices(): array
{
    $jobs = [];

    foreach (Queue::pushed(SendErrorNotice::class)->all() as $job) {
        if ($job instanceof SendErrorNotice) {
            $jobs[] = $job;
        }
    }

    return $jobs;
}

/** What the `monitoring` queue's worker does: run each queued notice job once. */
function sendMonitoringNotices(): void
{
    $jobs = queuedMonitoringNotices();
    fakeMonitoringQueue(); // a fresh list: a notice is sent once

    foreach ($jobs as $job) {
        app()->call([$job, 'handle']);
    }
}

function forgetMonitoringKeys(string $prefix): void
{
    $connectionPrefix = (string) config('database.redis.options.prefix');

    try {
        $keys = Redis::keys($prefix.'*');
    } catch (Throwable) {
        return; // a test that broke the connection on purpose wrote nothing
    }

    foreach (is_array($keys) ? $keys : [] as $key) {
        Redis::del(Str::after((string) $key, $connectionPrefix));
    }
}

/**
 * The notices the `monitoring` mailer actually handed to its transport.
 *
 * @return list<Email>
 */
function monitoringMails(string $mailer = 'monitoring'): array
{
    $transport = Mail::mailer($mailer)->getSymfonyTransport();

    if (! $transport instanceof ArrayTransport) {
        return [];
    }

    $mails = [];

    foreach ($transport->messages() as $sent) {
        $message = $sent instanceof SentMessage ? $sent->getOriginalMessage() : null;

        if ($message instanceof Email) {
            $mails[] = $message;
        }
    }

    return $mails;
}

/**
 * Every product of the site has search words, and they are exactly the words of its names and SKU now:
 * `catalog:search-words` finds nothing to correct (the same splitting the write path uses).
 */
function expectProductSearchWordsCurrent(int $siteId): void
{
    $words = (int) DB::connection('pgsql_admin')->table('product_search_words')->where('site_id', $siteId)->count();
    $products = (int) DB::connection('pgsql_admin')->table('products')->where('site_id', $siteId)->count();
    expect($products)->toBeGreaterThan(0)->and($words)->toBeGreaterThanOrEqual($products);

    test()->artisan('catalog:search-words', ['--site' => $siteId])->expectsOutputToContain('corrected 0.')->assertSuccessful();
}

/**
 * The storefront search words (SiteSearchWords) of the site are exactly the words its stored titles,
 * names, codes and short descriptions make now: `search:words` finds nothing to correct, and at least
 * one row exists in each of $tables.
 *
 * @param  list<string>  $tables
 */
function expectSiteSearchWordsCurrent(int $siteId, array $tables = ['entry_search_words', 'product_site_words', 'taxonomy_search_words']): void
{
    foreach ($tables as $table) {
        expect((int) DB::connection('pgsql_admin')->table($table)->where('site_id', $siteId)->count())->toBeGreaterThan(0, $table);
    }

    test()->artisan('search:words', ['--site' => $siteId])->expectsOutputToContain('corrected 0.')->assertSuccessful();
}

/**
 * The stored storefront words of one item: locale => word => weight (every weight 1 for categories).
 *
 * @return array<string, array<string, int>>
 */
function siteWordsOf(string $table, int $siteId, int $itemId): array
{
    return SiteSearchWords::stored($table, $siteId, [$itemId])[$itemId] ?? [];
}

/**
 * Empty the contact button tap buffer (ContactClickCounter) of the two test sites and of site 999
 * (a site that does not exist), and the set of sites with buffered taps. Valkey is shared by every
 * test and outlives a test's tables.
 */
function forgetContactClicks(): void
{
    $keys = ['contact_clicks:dirty'];
    foreach ([1, 2, 999] as $site) {
        array_push($keys, "contact_clicks:{$site}", "contact_clicks:flushing:{$site}", "contact_clicks:applying:{$site}");
    }
    Redis::del(...$keys);
}

/*
|--------------------------------------------------------------------------
| Edge cache recorder
|--------------------------------------------------------------------------
| Records every purge instead of calling an edge (Cloudflare); a.test / b.test sit in its zone.
| With $hostsAccepted false it can take no purge by host now, as when its rate is used up.
*/
function edgeCacheRecorder(bool $hostsAccepted = true): object
{
    $fake = new class($hostsAccepted) implements EdgeCache
    {
        /** @var list<array{0: string, 1: list<string>}> */
        public array $calls = [];

        public function __construct(private bool $hostsAccepted) {}

        public function purgeHosts(array $hosts): EdgePurgeAnswer
        {
            $this->calls[] = ['hosts', $hosts];

            return $this->hostsAccepted ? EdgePurgeAnswer::Done : EdgePurgeAnswer::NotNow;
        }

        public function purgeUrls(array $urls): bool
        {
            $this->calls[] = ['urls', $urls];

            return true;
        }
    };
    forgetEdgePurgeLine();
    app()->instance(EdgeCache::class, $fake);
    app()->forgetInstance(EdgeCachePurges::class); // built with the null driver during the seeding
    config(['tenancy.base_domains' => ['test']]);   // a.test / b.test sit in the purged zone

    return $fake;
}

/**
 * The authenticator code for the 30-second step `$steps` away from now (0 = the one the app shows).
 * An app code passes once, so a fixture that turns two-step sign-in on uses the previous step's code
 * (-1), and the current code is still free for the sign-in or check under test.
 */
function totpCode(string $secret, int $steps = 0): string
{
    $engine = new Google2FA;

    return $engine->oathTotp($secret, $engine->getTimestamp() + $steps);
}

/** $user passed the first step of signing in and waits at the second one, on $host (default: the current request's). */
function stageSecondStep(User $user, ?string $host = null): void
{
    if ($host !== null) {
        app()->instance('request', Request::create("http://{$host}/"));
    }
    PassedFirstStep::begin($user);
}

/**
 * The next statement of the app connection that starts with $sql and carries $bindings meets a lock
 * conflict, once. PostgreSQL itself raises it, so what the statement runs in is aborted for real; Laravel
 * knows a conflict by these very words. The closure returned says whether that moment came.
 *
 * @param  list<mixed>  $bindings
 */
function lockConflictOnce(string $sql, array $bindings = []): Closure
{
    return onceBefore($sql, $bindings, fn () => DB::unprepared("do \$\$ begin raise exception 'deadlock detected' using errcode = '40P01'; end \$\$"));
}

/**
 * The connection is gone, for real, when the app connection is about to send its next statement that starts
 * with $sql and carries $bindings, once. The closure returned says whether that moment came.
 *
 * @param  list<mixed>  $bindings
 */
function connectionLostOnce(string $sql, array $bindings = []): Closure
{
    return onceBefore($sql, $bindings, fn () => DB::select('select pg_terminate_backend(pg_backend_pid())'));
}

/** @param  list<mixed>  $bindings */
function onceBefore(string $sql, array $bindings, Closure $do): Closure
{
    $done = false;
    DB::connection('pgsql')->beforeExecuting(function (string $query, array $with) use ($sql, $bindings, $do, &$done): void {
        if ($done || ! str_starts_with($query, $sql) || array_diff($bindings, array_filter($with, is_scalar(...))) !== []) {
            return;
        }
        $done = true;
        $do();
    });

    return static function () use (&$done): bool {
        return $done;
    };
}

/**
 * Has $work happen, committed, at the worst moment: once, on a second connection (the default one
 * meanwhile), right before the app connection next locks a member's row. The closure returned says
 * whether that moment came.
 */
function justBeforeMemberLock(Closure $work): Closure
{
    $done = false;
    DB::connection('pgsql')->beforeExecuting(function (string $sql) use ($work, &$done): void {
        if ($done || preg_match('/ from "users" where .* for (?:update|share)$/', $sql) !== 1) {
            return;
        }
        $done = true;
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        // never waits forever on a row the app connection already holds
        DB::statement("set lock_timeout = '3s'");
        try {
            $work();
        } finally {
            DB::statement('reset lock_timeout');
            DB::setDefaultConnection($default);
        }
    });

    return static function () use (&$done): bool {
        return $done;
    };
}

/**
 * Whether $code fits one of the steps the app's window accepts now (±2 steps, as TwoFactorService
 * checks), remembering nothing: for fixtures that need a code the service would refuse. The service
 * itself only checks a code by taking it.
 */
function totpFits(string $secret, string $code): bool
{
    return (new Google2FA)->verifyKey($secret, $code, 2) !== false;
}

/**
 * A long list as the browser shows it with every row menu opened: each row's empty menu template
 * (`data-lm`, App\Modules\Admin\Support\ListMenuKit) holds the panel and the parts the server listed
 * for that row, filled with the row's words as resources/js/admin-list-menu.js builds it, and the
 * list's kit of parts is left out, so what a row may do is read from the row alone.
 */
function listMenusOpen(string $html): string
{
    $kits = [];
    $html = preg_replace_callback('/<template data-lm-kit="([^"]*)"[^>]*>((?:<template data-lmp="[^"]*">.*?<\/template>)*)<\/template>/s',
        function (array $m) use (&$kits): string {
            preg_match_all('/<template data-lmp="([^"]*)">(.*?)<\/template>/s', $m[2], $parts, PREG_SET_ORDER);
            $kits[html_entity_decode($m[1])] = array_column($parts, 2, 1);

            return '';
        }, $html) ?? throw new RuntimeException('the row menus could not be read: '.preg_last_error_msg());

    return preg_replace_callback('/(<template x-if="[^"]*" wire:key="[^"]*" data-lm=\'([^\']*)\'>)<\/template>/',
        function (array $m) use ($kits): string {
            [$name, $panel, $ids, $words] = json_decode($m[2], true, 512, JSON_THROW_ON_ERROR);
            $kit = $kits[$name] ?? throw new RuntimeException("no kit {$name} for a row menu");
            $items = implode('', array_map(fn (string $id): string => $kit[$id], $ids));

            return $m[1].ListMenuKit::fill(str_replace(ListMenuKit::MARK, $items, $kit[$panel]), $words).'</template>';
        }, $html) ?? throw new RuntimeException('the row menus could not be filled: '.preg_last_error_msg());
}

// assertSeeHtml / assertDontSeeHtml on a long list with its row menus opened (listMenusOpen), for a
// chain that goes on to call the component
Testable::macro('assertMenusSeeHtml', function (string $value): Testable {
    /** @var Testable $this */
    Assert::assertStringContainsString($value, listMenusOpen($this->html()));

    return $this;
});
Testable::macro('assertMenusDontSeeHtml', function (string $value): Testable {
    /** @var Testable $this */
    Assert::assertStringNotContainsString($value, listMenusOpen($this->html()));

    return $this;
});

/** A 40 × 20 JPEG; with an orientation, the EXIF block a phone writes for a turned photo. */
function jpegOf40x20(?int $orientation = null): string
{
    ob_start();
    imagejpeg(imagecreatetruecolor(40, 20));
    $jpeg = (string) ob_get_clean();
    if ($orientation === null) {
        return $jpeg;
    }
    // one TIFF directory holding one entry: tag 0x0112 (orientation), SHORT, count 1
    $exif = "Exif\0\0II*\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, $orientation, 0).pack('V', 0);

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

/**
 * Sets the platform's own outbox up (platform_settings, group email), for a mail that is queued only when one
 * is there. The caller takes it away again: delete the group, or truncate the table.
 */
function seedPlatformOutbox(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->updateOrInsert(['group_name' => 'email', 'key' => 'config'], [
        'value' => json_encode(['method' => 'smtp_password', 'smtp' => ['host' => 'smtp.platform.test', 'port' => 587, 'username' => 'relay', 'password' => 'sealed']]),
    ]);
}

/** Empty the purge line and its pace: Valkey is shared by every test and outlives a test's tables. */
function forgetEdgePurgeLine(): void
{
    Redis::del(EdgePurgePace::KEY, ...EdgePurgeLine::KEYS);
}

/**
 * What waits in the purge line, sorted: `s:<website id>` and `h:<host name>`. Reads only.
 *
 * @return list<string>
 */
function edgeLineMembers(): array
{
    $members = Redis::zrange('edge_purge:line', 0, -1);
    sort($members);

    return $members;
}

/** @return list<int> the websites waiting in the purge line */
function edgeLineSites(): array
{
    $sites = array_values(EdgePurgeLine::split(edgeLineMembers())['sites']);
    sort($sites);

    return $sites;
}

/** From here on edgeLineAnnounced() counts what is put in the purge line. For tests that only read the line. */
function countEdgeLine(): void
{
    Redis::set('edge_purge:version', 9_000_000_000_000); // ahead of the clock, so each add is one more
}

/** How many websites and host names were put in the purge line since countEdgeLine(), a repeated one counted again. */
function edgeLineAnnounced(): int
{
    return (int) Redis::get('edge_purge:version') - 9_000_000_000_000;
}

/** A queued run of the purge line starts: its one-job lock goes, as it does on a worker. */
function releaseEdgeLineLock(): void
{
    (new UniqueLock(Cache::driver()))->release(new PurgeEdgeLine);
}

/** One run of the purge line's job. */
function runEdgeLine(): void
{
    releaseEdgeLineLock();
    app()->call([new PurgeEdgeLine, 'handle']);
}
