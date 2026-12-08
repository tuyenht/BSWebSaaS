<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Two translations of one website racing for its last AI words of the month. Each charges its words
 * in one statement (an upsert that refuses to go past the limit), so the second waits on the month's
 * row until the first commits, then sees the first's count and is refused: the quota is never
 * passed and nothing is counted twice. Another website does not wait. The translate screen adds cache locks on
 * top (one call per website, EntryAiTranslation), so in the app the row is held only briefly; this is
 * the guarantee underneath, whatever calls charge().
 *
 * PHP runs one statement at a time, so the race is staged on two real connections: the first
 * translation's charge runs on pgsql_admin and stays uncommitted while the second runs on the app
 * connection with a short lock_timeout.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 / 2; the cascade empties ai_word_usage
});

/** The second translation's charge: site $site, $words against $limit, waiting at most 300 ms for the row. */
function awlCharge(int $site, int $words, int $limit): ?int
{
    return app(Tenancy::class)->enter($site, function () use ($words, $limit): ?int {
        DB::statement("set local lock_timeout = '300ms'");

        return app(AiWordQuota::class)->charge($words, $limit);
    });
}

function awlPeriod(int $site): string
{
    return app(Tenancy::class)->enter($site, fn (): string => app(AiWordQuota::class)->period());
}

function awlUsed(int $site): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_word_usage')->where('site_id', $site)->value('words_used');
}

it('lets exactly one of two translations near the limit pass', function (): void {
    expect(awlCharge(1, 90, 100))->toBe(90); // 10 words left
    $period = awlPeriod(1);
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();

    try {
        // the first translation charged its 8 words and has not committed yet
        $passed = $admin->select('update ai_word_usage set words_used = words_used + 8 where site_id = 1 and period = ?::date and words_used + 8 <= 100 returning words_used', [$period]);
        expect($passed)->toHaveCount(1);

        $waited = null;
        try {
            awlCharge(1, 8, 100);
        } catch (QueryException $e) {
            $waited = $e->errorInfo[0] ?? null;
        }
        expect($waited)->toBe('55P03'); // it waited on the row: it did not pass on the old count

        // another website is not held up
        expect(awlCharge(2, 8, 100))->toBe(8);
    } finally {
        $admin->commit();
    }

    // once the first committed, the second does not fit: refused, nothing counted
    expect(awlCharge(1, 8, 100))->toBeNull()
        ->and(awlUsed(1))->toBe(98)
        ->and(awlUsed(2))->toBe(8);
});

it('lets exactly one of two first charges of a month pass when only one fits', function (): void {
    $period = awlPeriod(1);
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();

    try {
        // the first translation of the month inserted the row and has not committed yet
        $admin->insert('insert into ai_word_usage (site_id, period, words_used) values (1, ?::date, 60)', [$period]);

        $waited = null;
        try {
            awlCharge(1, 60, 100);
        } catch (QueryException $e) {
            $waited = $e->errorInfo[0] ?? null;
        }
        expect($waited)->toBe('55P03'); // the insert waits on the other's row instead of making a second one
    } finally {
        $admin->commit();
    }

    expect(awlCharge(1, 60, 100))->toBeNull()
        ->and(awlCharge(1, 40, 100))->toBe(100)
        ->and(awlUsed(1))->toBe(100);
});
