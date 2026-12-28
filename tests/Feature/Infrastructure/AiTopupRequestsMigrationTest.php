<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * What the database itself holds of the requests for more AI words or images, tried with raw SQL on the
 * app's own connection (app_user): its CHECKs, one open request per website and kind, and its grants.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate ai_topup_requests, site_notifications, platform_notifications restart identity cascade');
});

/** @param  array<string, mixed>  $with */
function atmRow(array $with = []): array
{
    static $n = 0;
    $n++;

    return [...[
        'ulid' => (string) Str::ulid(), 'code' => 'MT-'.strtr(str_pad((string) $n, 6, 'A', STR_PAD_LEFT), '01', 'XY'),
        'site_id' => 1, 'tenant_id' => 1, 'kind' => 'words',
    ], ...$with];
}

/** The constraint or the SQLSTATE that refused $write; null when it went through. */
function atmRefusal(Closure $write): ?string
{
    try {
        DB::transaction($write);
    } catch (QueryException $e) {
        return preg_match('/constraint "([^"]+)"/', $e->getMessage(), $m) === 1 ? $m[1] : (string) $e->getCode();
    }

    return null;
}

it('refuses what a request can never be', function (array $row, string $constraint): void {
    expect(atmRefusal(fn () => DB::table('ai_topup_requests')->insert(atmRow($row))))->toBe($constraint);
})->with([
    'an unknown kind' => [['kind' => 'videos'], 'ai_topup_requests_kind_check'],
    'an unknown state' => [['status' => 'lost', 'handled_at' => '2026-12-25 00:00:00+00'], 'ai_topup_requests_status_check'],
    'a blank message' => [['message' => " \n"], 'ai_topup_requests_message_check'],
    'a message too long' => [['message' => str_repeat('a', 501)], '22001'],
    'a result too long' => [['status' => 'done', 'handled_at' => '2026-12-25 00:00:00+00', 'closed_at' => '2026-12-25 00:00:00+00', 'result' => str_repeat('a', 301)], '22001'],
    'less than nothing left' => [['left_when_sent' => -1], 'ai_topup_requests_left_check'],
    'a code with a look-alike' => [['code' => 'MT-ABCDE0'], 'ai_topup_requests_code_check'],
    'a running number for a code' => [['code' => 'MT-412'], 'ai_topup_requests_code_check'],
    'no code' => [['code' => null], '23502'],
    'new with a handling time' => [['handled_at' => '2026-12-25 00:00:00+00'], 'ai_topup_requests_handled_check'],
    'being handled since never' => [['status' => 'in_progress'], 'ai_topup_requests_handled_check'],
    'done with no result' => [['status' => 'done', 'handled_at' => '2026-12-25 00:00:00+00', 'closed_at' => '2026-12-25 00:00:00+00'], 'ai_topup_requests_done_check'],
    'done with no time' => [['status' => 'done', 'handled_at' => '2026-12-25 00:00:00+00', 'result' => 'Xong'], 'ai_topup_requests_done_check'],
    'a result while open' => [['result' => 'Xong'], 'ai_topup_requests_done_check'],
    'a blank result' => [['status' => 'done', 'handled_at' => '2026-12-25 00:00:00+00', 'closed_at' => '2026-12-25 00:00:00+00', 'result' => ' '], 'ai_topup_requests_result_check'],
    'a website that is not there' => [['site_id' => 99], 'ai_topup_requests_site_id_fkey'],
]);

it('refuses a handler on a request nobody took', function (): void {
    $user = User::factory()->create();

    expect(atmRefusal(fn () => DB::table('ai_topup_requests')->insert(atmRow(['handled_by' => $user->id]))))->toBe('ai_topup_requests_handled_check');
});

it('holds one open request per website and kind, and any number of closed ones', function (): void {
    $done = ['status' => 'done', 'handled_at' => now(), 'closed_at' => now(), 'result' => 'Xong'];
    DB::table('ai_topup_requests')->insert(atmRow($done));
    DB::table('ai_topup_requests')->insert(atmRow($done));
    DB::table('ai_topup_requests')->insert(atmRow());
    DB::table('ai_topup_requests')->insert(atmRow(['kind' => 'images']));
    DB::table('ai_topup_requests')->insert(atmRow(['site_id' => 2]));

    expect(atmRefusal(fn () => DB::table('ai_topup_requests')->insert(atmRow())))->toBe('ai_topup_requests_one_open')
        ->and(atmRefusal(fn () => DB::table('ai_topup_requests')->insert(atmRow(['status' => 'in_progress', 'handled_at' => now()]))))->toBe('ai_topup_requests_one_open')
        ->and(DB::table('ai_topup_requests')->count())->toBe(5);
});

it('never gives one code or one public id twice', function (): void {
    $row = atmRow();
    DB::table('ai_topup_requests')->insert($row);

    expect(atmRefusal(fn () => DB::table('ai_topup_requests')->insert(atmRow(['site_id' => 2, 'code' => $row['code']]))))->toBe('ai_topup_requests_code_unique')
        ->and(atmRefusal(fn () => DB::table('ai_topup_requests')->insert(atmRow(['site_id' => 2, 'ulid' => $row['ulid']]))))->toBe('ai_topup_requests_ulid_unique');
});

it('lets the app read, add and move a request on, never delete it or change what was asked', function (): void {
    DB::table('ai_topup_requests')->insert(atmRow());
    $refused = ['DELETE' => atmRefusal(fn () => DB::delete('delete from ai_topup_requests')), 'TRUNCATE' => atmRefusal(fn () => DB::statement('truncate ai_topup_requests'))];
    foreach (['ulid' => "'x'", 'code' => "'MT-ABCDEF'", 'site_id' => '2', 'tenant_id' => '1', 'requested_by' => 'null', 'kind' => "'images'", 'message' => "'x'", 'left_when_sent' => '1', 'created_at' => 'now()'] as $column => $value) {
        $refused[$column] = atmRefusal(fn () => DB::update("update ai_topup_requests set {$column} = {$value}"));
    }

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(array_unique(array_values($refused)))->toBe(['42501'])
        ->and(atmRefusal(fn () => DB::update("update ai_topup_requests set status = 'in_progress', handled_at = now(), updated_at = now()")))->toBeNull();
});

it('keeps a request when the people on it are gone, and lets it go with its website', function (): void {
    [$asker, $staff] = User::factory()->count(2)->create()->all();
    DB::table('ai_topup_requests')->insert(atmRow(['requested_by' => $asker->id, 'status' => 'in_progress', 'handled_by' => $staff->id, 'handled_at' => now()]));
    DB::connection('pgsql_admin')->table('users')->whereIn('id', [$asker->id, $staff->id])->delete();
    $row = DB::table('ai_topup_requests')->first();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->delete();

    expect($row?->requested_by)->toBeNull()->and($row?->handled_by)->toBeNull()->and($row?->status)->toBe('in_progress')
        ->and(DB::table('ai_topup_requests')->count())->toBe(0);
});

it('rolls back and comes again, and refuses to roll back while a notice of its kinds exists', function (): void {
    $requests = require database_path('migrations/2200_01_01_000000_create_ai_topup_requests.php');
    $kinds = require database_path('migrations/2200_01_01_000100_add_ai_topup_notification_kinds.php');
    $user = User::factory()->create();
    $site = ['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $user->id, 'kind' => 'system.ai_topup_done', 'data' => '{}'];
    $staff = ['ulid' => (string) Str::ulid(), 'user_id' => $user->id, 'kind' => 'ai.topup_requested', 'data' => '{}'];
    $lists = fn (): string => (string) DB::scalar("select string_agg(pg_get_constraintdef(oid), ' ' order by conname) from pg_constraint where conname in ('site_notifications_kind_check', 'platform_notifications_kind_check')");
    $refusals = [];

    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    DB::beginTransaction();
    try {
        foreach (['site_notifications' => $site, 'platform_notifications' => $staff] as $table => $row) {
            DB::table($table)->insert($row);
            try {
                $kinds->down();
            } catch (RuntimeException $e) {
                $refusals[] = $e->getMessage();
            }
            DB::table($table)->delete();
        }
        $kinds->down();
        $requests->down();
        $gone = [Schema::hasTable('ai_topup_requests'), $lists()];
        $requests->up();
        $made = [Schema::hasTable('ai_topup_requests'), $lists()];
        $kinds->up();
        $kinds->up(); // re-runnable after a mid-run failure
        $back = [Schema::hasTable('ai_topup_requests'), $lists()];
    } finally {
        DB::rollBack(); // the table itself stays as it was
        DB::setDefaultConnection($default);
    }

    expect($refusals)->toHaveCount(2)->each->toContain('1 notices of the kind')
        ->and($gone[0])->toBeFalse()
        ->and($gone[1])->not->toContain('topup')->toContain('member.upgrade_requested')->toContain('promotion.rejected')
        ->and($made)->toBe([true, $gone[1]]) // the table's migration leaves both notice tables alone
        ->and($back[0])->toBeTrue()
        ->and($back[1])->toContain('system.ai_topup_done')->toContain('ai.topup_requested')->toContain('member.upgrade_requested');
});
