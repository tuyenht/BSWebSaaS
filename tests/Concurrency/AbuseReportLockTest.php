<?php

declare(strict_types=1);

use App\Modules\Signup\Notifications\AbuseReportNotification;
use App\Modules\Signup\Support\AbuseReportKind;
use App\Modules\Signup\Support\AbuseReportResult;
use App\Modules\Signup\Support\AbuseReports;
use App\Modules\Signup\Support\ReportedWebsite;
use App\Modules\Signup\Support\SignupStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Two reports about one website at once. They are stored one after the other: a second press in the same
 * browser waits until the first is committed, then finds its row and is neither stored nor mailed again;
 * another person's waits too, and is stored. A report about another website does not wait.
 *
 * PHP runs one statement at a time, so it is staged on two real connections: the first report is written
 * on pgsql_admin under the website's lock and stays uncommitted while the second is sent on the app
 * connection with a short lock_timeout.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 / 2
    Cache::flush();
    Notification::fake();
    config(['support.mailbox' => 'hotro@platform.test', 'signup.store' => null, 'signup.report' => []]);
    DB::connection('pgsql_admin')->statement('truncate abuse_reports restart identity');
    seedPlatformOutbox();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate abuse_reports restart identity');
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'email')->delete();
});

/** Sends the same report about site $site from the browser $sender, waiting at most 300 ms for its lock. */
function arlSend(int $site, string $sender = 'one'): AbuseReportResult
{
    return DB::transaction(function () use ($site, $sender): AbuseReportResult {
        DB::statement("set local lock_timeout = '300ms'");

        return app(AbuseReports::class)->send(new ReportedWebsite($site, "s{$site}.test", "https://s{$site}.test/"), AbuseReportKind::Fraud, 'Giả mạo', null, 'vi', '203.0.113.7', $sender);
    });
}

it('makes the second report about one website wait for the first, then finds it stored', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();

    try {
        $admin->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [AbuseReports::lockName(1)]);
        $admin->table('abuse_reports')->insert([
            'ulid' => $code = (string) Str::ulid(), 'site_id' => 1, 'website_host' => 's1.test', 'kind' => 'fraud',
            'description' => 'Giả mạo', 'reporter_email' => null, 'locale' => 'vi', 'is_mailed' => true, 'created_at' => now(),
        ]);

        // as the first send left it, just before its commit
        SignupStore::repository()->put(AbuseReports::sameKey('one', 1, AbuseReportKind::Fraud, 'Giả mạo', null), $code, 600);

        $waited = [];
        foreach (['one', 'two'] as $sender) {
            try {
                arlSend(1, $sender);
            } catch (QueryException $e) {
                $waited[] = $e->errorInfo[0] ?? null;
            }
        }
        expect($waited)->toBe(['55P03', '55P03'])
            ->and(arlSend(2))->toBe(AbuseReportResult::Kept);
    } finally {
        $admin->commit();
    }

    expect(arlSend(1))->toBe(AbuseReportResult::Kept)
        ->and(DB::table('abuse_reports')->where('site_id', 1)->count())->toBe(1)
        ->and(DB::table('abuse_reports')->where('site_id', 2)->count())->toBe(1);
    Notification::assertSentOnDemandTimes(AbuseReportNotification::class, 1); // the other website's

    expect(arlSend(1, 'two'))->toBe(AbuseReportResult::Kept)
        ->and(DB::table('abuse_reports')->where('site_id', 1)->count())->toBe(2);
    Notification::assertSentOnDemandTimes(AbuseReportNotification::class, 2);
});
