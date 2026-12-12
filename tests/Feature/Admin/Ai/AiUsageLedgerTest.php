<?php

use App\Modules\Admin\Models\Ai\AiUsageEvent;
use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiSettlement;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiUsageRefused;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

/*
 * The AI ledger (issue #1260): the quota and the spend are pooled per subscription — the customer
 * (tenant) whose plan every one of its websites follows — while each attempt's event keeps its
 * website. Every write goes through ai_usage_settle/hold/release, which take the website from the
 * tenant context, never from the caller, and write all or nothing. A hold is one row that expires
 * (ai_usage_holds, migration 2108_01_01_000200), committed at once on its own connection.
 *
 * seedTenancy: tenant 1 owns sites 1 and 2. Here tenant 2 owns site 3.
 */

beforeEach(function (): void {
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily restart identity');
    $admin->statement('select public.ai_usage_months_ensure()');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily restart identity');
});

function aulPeriod(): string
{
    return now('UTC')->startOfMonth()->toDateString();
}

/** @param  array<string, mixed>  $with */
function aulAttempt(array $with = []): AiAttempt
{
    $ulid = (string) Str::ulid();

    return new AiAttempt(...[
        'ulid' => $ulid,
        'requestUlid' => $ulid,
        'attempt' => 1,
        'task' => 'translate',
        'channelId' => 7,
        'keyId' => 3,
        'status' => 'ok',
        'period' => aulPeriod(),
        'costMicroUsd' => 250,
        'book' => 'words',
        'units' => 10,
        'limit' => 100,
        'inputTokens' => 1200,
        'outputTokens' => 900,
        ...$with,
    ]);
}

/**
 * A ULID whose time is $time, built by hand: Ulid::generate() with a future time would make every later
 * ULID of this process monotonic after it (Symfony keeps the last time), poisoning later tests.
 */
function aulUlidAt(DateTimeImmutable $time): string
{
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $ms = (int) $time->format('Uv');
    $head = '';
    for ($i = 9; $i >= 0; $i--) {
        $head .= $alphabet[($ms >> (5 * $i)) & 31];
    }
    $tail = '';
    for ($i = 0; $i < 16; $i++) {
        $tail .= $alphabet[random_int(0, 31)];
    }

    return $head.$tail;
}

function aulSettle(int $site, AiAttempt $attempt): AiSettlement
{
    return app(Tenancy::class)->enter($site, fn (): AiSettlement => app(AiUsageLedger::class)->settle($attempt));
}

/** The reason the ledger refused $run, or null when it did not. */
function aulRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (AiUsageRefused $e) {
        return $e->reason;
    }

    return null;
}

/** @return array<string, int> */
function aulMonth(int $tenant): array
{
    $row = DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', $tenant)->where('period', aulPeriod())->first();

    return $row === null ? [] : array_map('intval', array_intersect_key((array) $row, array_flip(['cost_micro_usd', 'calls', 'words_used', 'words_held', 'images_used', 'images_held'])));
}

function aulEvents(): int
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->count();
}

it('records an attempt — its event, its cost, its units and the day — in one call', function (): void {
    $attempt = aulAttempt(['part' => 2, 'latencyMs' => 840]);

    $result = aulSettle(1, $attempt);

    expect($result->outcome)->toBe('settled')
        ->and($result->used)->toBe(10)
        ->and($result->held)->toBe(0)
        ->and(aulMonth(1))->toMatchArray(['cost_micro_usd' => 250, 'calls' => 1, 'words_used' => 10, 'words_held' => 0]);

    $event = app(Tenancy::class)->enter(1, fn () => AiUsageEvent::query()->sole());
    expect($event->ulid)->toBe($attempt->ulid)
        ->and($event->site_id)->toBe(1)
        ->and($event->tenant_id)->toBe(1)
        ->and($event->part)->toBe(2)
        ->and($event->units_charged)->toBe(10)
        ->and($event->cost_micro_usd)->toBe(250)
        ->and((int) $event->created_at->format('Uv'))->toBe((int) Ulid::fromString($attempt->ulid)->getDateTime()->format('Uv'));

    $day = (array) DB::connection('pgsql_admin')->table('ai_usage_daily')->sole();
    expect($day)->toMatchArray(['channel_id' => 7, 'key_id' => 3, 'task' => 'translate', 'stripe' => 1, 'calls' => 1, 'failed' => 0, 'cost_micro_usd' => 250, 'words_charged' => 10, 'input_tokens' => 1200]);
});

it('records the prompt cache\'s read and written tokens on the event, beside all the input tokens', function (): void {
    expect(aulSettle(1, aulAttempt(['inputTokens' => 2_100, 'cacheReadTokens' => 300, 'cacheWriteTokens' => 1_700, 'costMicroUsd' => 2_255]))->outcome)->toBe('settled');

    $event = app(Tenancy::class)->enter(1, fn () => AiUsageEvent::query()->sole());
    expect([$event->input_tokens, $event->cache_read_tokens, $event->cache_write_tokens, $event->cost_micro_usd])->toBe([2_100, 300, 1_700, 2_255]);
    $day = (array) DB::connection('pgsql_admin')->table('ai_usage_daily')->sole();
    expect($day)->toMatchArray(['input_tokens' => 2_100, 'cost_micro_usd' => 2_255]);
});

it('pools the quota of every website of one subscription, and never goes past it', function (): void {
    // adapted: a charge without a hold past the limit is no longer refused (its cost would be lost):
    // it is charged only what is left and answered `clamped`
    aulSettle(1, aulAttempt(['units' => 60]));

    // site 2 belongs to the same customer: 40 words are left for both
    $over = aulSettle(2, aulAttempt(['units' => 41]));
    expect($over->isClamped())->toBeTrue()
        ->and($over->used)->toBe(100)
        ->and(aulSettle(1, aulAttempt(['units' => 1]))->outcome)->toBe('clamped')
        ->and(aulMonth(1))->toMatchArray(['words_used' => 100, 'calls' => 3]);

    // another customer has its own pool
    expect(aulSettle(3, aulAttempt(['units' => 90]))->used)->toBe(90)
        ->and(aulMonth(2))->toMatchArray(['words_used' => 90]);

    // a cost-only attempt (nothing charged) always records its cost, whatever the quota
    expect(aulSettle(1, aulAttempt(['book' => null, 'units' => 0, 'limit' => null, 'costMicroUsd' => 40]))->outcome)->toBe('settled')
        ->and(aulMonth(1))->toMatchArray(['words_used' => 100, 'cost_micro_usd' => 790, 'calls' => 4]);
});

it('records the full cost of an attempt past the limit, charging only what is left, flagged over_limit', function (): void {
    // adapted: the settle used to refuse (AIQTA) and write nothing, so the provider's bill for that
    // call never reached the month's or the day's cost
    aulSettle(1, aulAttempt(['units' => 95]));
    $over = aulAttempt(['units' => 6, 'costMicroUsd' => 999, 'inputTokens' => 70, 'outputTokens' => 30]);

    expect(aulSettle(1, $over)->outcome)->toBe('clamped');
    $event = (array) DB::connection('pgsql_admin')->table('ai_usage_events')->where('ulid', $over->ulid)->sole();
    expect($event)->toMatchArray(['units_charged' => 5, 'cost_micro_usd' => 999, 'error_code' => 'over_limit', 'input_tokens' => 70, 'output_tokens' => 30])
        ->and(aulMonth(1))->toMatchArray(['words_used' => 100, 'cost_micro_usd' => 1249, 'calls' => 2]);
    $day = (array) DB::connection('pgsql_admin')->table('ai_usage_daily')->sole();
    expect($day)->toMatchArray(['calls' => 2, 'cost_micro_usd' => 1249, 'words_charged' => 100, 'input_tokens' => 1270]);

    // nothing left: charged 0, the cost still recorded
    expect(aulSettle(2, aulAttempt(['units' => 1, 'costMicroUsd' => 5]))->outcome)->toBe('clamped')
        ->and(aulMonth(1))->toMatchArray(['words_used' => 100, 'cost_micro_usd' => 1254, 'calls' => 3]);
});

it('writes nothing at all when an attempt is refused', function (): void {
    aulSettle(1, aulAttempt(['units' => 95]));
    // a charge through a hold that is gone
    $refused = aulAttempt(['units' => 1, 'costMicroUsd' => 999, 'holdUlid' => (string) Str::ulid()]);

    expect(aulRefusal(fn () => aulSettle(1, $refused)))->toBe('expired')
        ->and(aulEvents())->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_events')->where('ulid', $refused->ulid)->exists())->toBeFalse()
        ->and(aulMonth(1))->toMatchArray(['words_used' => 95, 'cost_micro_usd' => 250, 'calls' => 1])
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_daily')->sum('calls'))->toBe(1);
});

it('settles an attempt once, however often it is replayed', function (): void {
    $attempt = aulAttempt(['units' => 30]);

    $first = aulSettle(1, $attempt);
    $again = aulSettle(1, $attempt);
    $fromSibling = aulSettle(2, $attempt);

    expect($first->isDuplicate())->toBeFalse()
        ->and($again->isDuplicate())->toBeTrue()
        ->and($again->used)->toBe(30)
        ->and($fromSibling->isDuplicate())->toBeTrue()
        ->and(aulEvents())->toBe(1)
        ->and(aulMonth(1))->toMatchArray(['words_used' => 30, 'cost_micro_usd' => 250, 'calls' => 1])
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_daily')->sum('calls'))->toBe(1);
});

it('holds units before a call so that used + held never passes the limit', function (): void {
    // adapted for per-row holds (2108_01_01_000200): a hold is named by its ulid and expires, the
    // settle takes the part's units from its hold (p_hold_ulid) instead of an aggregate count
    $ledger = app(AiUsageLedger::class);
    $period = aulPeriod();
    [$a, $b, $c, $d] = [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()];

    $left = app(Tenancy::class)->enter(1, fn () => [
        $ledger->hold($a, $period, 'words', 60, 100, 300),
        $ledger->hold($b, $period, 'words', 50, 100, 300),  // site 1's own second part: 10 more than fit
    ]);
    expect($left)->toBe([40, null]);

    // site 2 shares the pool: its hold sees site 1's
    expect(app(Tenancy::class)->enter(2, fn () => $ledger->hold($c, $period, 'words', 41, 100, 300)))->toBeNull()
        ->and(app(Tenancy::class)->enter(2, fn () => $ledger->hold($d, $period, 'words', 40, 100, 300)))->toBe(0);

    // the first part used 55 of its 60: charged 55, its hold gone, 5 come back
    $settled = aulSettle(1, aulAttempt(['units' => 55, 'holdUlid' => $a]));
    expect($settled->used)->toBe(55)
        ->and($settled->held)->toBe(40)
        // a hold is the website's own: site 2 cannot charge through site 1's (gone anyway) hold
        ->and(aulRefusal(fn () => aulSettle(2, aulAttempt(['units' => 1, 'holdUlid' => $a]))))->toBe('expired')
        // nor take more than its own hold held
        ->and(aulRefusal(fn () => aulSettle(2, aulAttempt(['units' => 41, 'holdUlid' => $d]))))->toBe('input');

    // site 2's part never ran
    expect(app(Tenancy::class)->enter(2, fn () => $ledger->release($d)))->toBe(40)
        ->and(app(Tenancy::class)->enter(2, fn () => $ledger->release($d)))->toBe(0)
        ->and(aulMonth(1))->toMatchArray(['words_used' => 55, 'words_held' => 0])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
});

it('keeps the books apart', function (): void {
    aulSettle(1, aulAttempt(['book' => 'images', 'units' => 3, 'limit' => 3, 'task' => 'image_generate']));

    // adapted: past the images limit the charge is clamped to 0, never taken from the words
    expect(aulSettle(1, aulAttempt(['book' => 'images', 'units' => 1, 'limit' => 3, 'task' => 'image_generate']))->outcome)->toBe('clamped')
        ->and(aulSettle(1, aulAttempt(['units' => 100]))->used)->toBe(100)
        ->and(aulMonth(1))->toMatchArray(['images_used' => 3, 'words_used' => 100]);
});

it('takes the website from the tenant context and refuses without one', function (): void {
    $ledger = app(AiUsageLedger::class);

    expect(aulRefusal(fn () => DB::transaction(fn () => $ledger->settle(aulAttempt()))))->toBe('context')
        ->and(aulRefusal(fn () => $ledger->hold((string) Str::ulid(), aulPeriod(), 'words', 1, 10, 60)))->toBe('context')
        ->and(aulEvents())->toBe(0);

    // site 3 (another customer) writes its own website and customer, and site 1 sees none of it
    aulSettle(3, aulAttempt());
    expect((array) DB::connection('pgsql_admin')->table('ai_usage_events')->select('site_id', 'tenant_id')->sole())->toMatchArray(['site_id' => 3, 'tenant_id' => 2])
        ->and(app(Tenancy::class)->enter(1, fn () => DB::table('ai_usage_events')->count()))->toBe(0)
        ->and(app(Tenancy::class)->enter(3, fn () => DB::table('ai_usage_events')->count()))->toBe(1);
});

it('refuses an attempt that did not start within the last two days, and bad values', function (): void {
    $old = aulUlidAt(new DateTimeImmutable('-3 days'));
    $future = aulUlidAt(new DateTimeImmutable('+1 hour'));

    expect(aulRefusal(fn () => aulSettle(1, aulAttempt(['ulid' => $old]))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['ulid' => $future]))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['ulid' => 'not-a-ulid']))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['period' => now('UTC')->subMonths(2)->startOfMonth()->toDateString()]))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['period' => now('UTC')->startOfMonth()->addDays(3)->toDateString()]))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['limit' => null]))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['book' => null]))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['task' => 'vertex_magic']))))->toBe('input')
        ->and(aulRefusal(fn () => aulSettle(1, aulAttempt(['costMicroUsd' => -1]))))->toBe('input')
        ->and(aulEvents())->toBe(0)
        ->and(aulMonth(1))->toBe([]);
});

it('keeps the request transaction usable after a refusal', function (): void {
    $done = app(Tenancy::class)->enter(1, function (): string {
        $ledger = app(AiUsageLedger::class);
        try {
            // adapted: a charge past the limit is clamped now, never refused; a charge through a hold
            // that is gone still is
            $ledger->settle(aulAttempt(['units' => 1, 'holdUlid' => (string) Str::ulid()]));
        } catch (AiUsageRefused) {
            // refused in its own savepoint
        }

        return $ledger->settle(aulAttempt(['units' => 7]))->outcome;
    });

    expect($done)->toBe('settled')
        ->and(aulMonth(1))->toMatchArray(['words_used' => 7, 'calls' => 1]);
});

it('lets the app read the ledger but write it only through the functions', function (): void {
    aulSettle(1, aulAttempt());
    $state = function (Closure $run): ?string {
        try {
            app(Tenancy::class)->enter(1, $run);
        } catch (QueryException $e) {
            return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
        }

        return null;
    };

    expect($state(fn () => DB::table('ai_usage_monthly')->count()))->toBeNull()
        ->and($state(fn () => DB::table('ai_usage_daily')->count()))->toBeNull()
        ->and($state(fn () => DB::update('update ai_usage_monthly set words_used = 0')))->toBe('42501')
        ->and($state(fn () => DB::insert('insert into ai_usage_monthly (tenant_id, period) values (9, ?::date)', [aulPeriod()])))->toBe('42501')
        ->and($state(fn () => DB::update('update ai_usage_daily set calls = 0')))->toBe('42501')
        ->and($state(fn () => DB::update('update ai_usage_events set units_charged = 0')))->toBe('42501')
        ->and($state(fn () => DB::delete('delete from ai_usage_events')))->toBe('42501')
        ->and($state(fn () => DB::insert("insert into ai_usage_events (ulid, site_id, tenant_id, request_ulid, attempt, task, channel_id, status, created_at) values ('X', 1, 1, 'X', 1, 'translate', 1, 'ok', now())")))->toBe('42501')
        ->and(aulMonth(1))->toMatchArray(['words_used' => 10]);
});
