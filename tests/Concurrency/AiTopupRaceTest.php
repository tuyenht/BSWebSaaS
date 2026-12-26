<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Ai\AskForMoreAi;
use App\Modules\Billing\Actions\CloseAiTopupRequest;
use App\Modules\Billing\Actions\TakeAiTopupRequest;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Two people at once on the requests for more AI words or images. PHP runs one statement at a time, so a race
 * is staged on two real connections: the first runs on pgsql_admin and stays uncommitted while the second runs
 * on the app connection with a short lock_timeout. The second must wait for the first (55P03), and once the
 * first commits, hear what happened instead of writing again.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate ai_topup_requests, site_notifications, platform_notifications, users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Queue::fake();
});

/** Runs $work in a transaction of $connection that gives up on a lock quickly; the SQLSTATE when it does. */
function atrOn(string $connection, Closure $work, ?int $site = null): mixed
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection($connection);
    $run = function () use ($work): mixed {
        DB::statement("set local lock_timeout = '300ms'");

        return $work();
    };

    try {
        return $site === null ? DB::transaction($run) : app(Tenancy::class)->enter($site, $run);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::setDefaultConnection($previous);
    }
}

function atrMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'manager', ['settings.manage', 'billing.manage']));
    app(TeamContext::class)->forget();

    return $user;
}

function atrStaff(string $name): User
{
    $user = User::factory()->create(['name' => $name]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function atrRequest(): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('ai_topup_requests')->insert(['ulid' => $ulid, 'code' => 'MT-ABCDEF', 'site_id' => 1, 'tenant_id' => 1, 'kind' => 'words']);

    return $ulid;
}

function atrCount(string $table, string $column, string $value): int
{
    return DB::connection('pgsql_admin')->table($table)->where($column, $value)->count();
}

it('keeps one request of two sent at once', function (): void {
    atrStaff('Lan');
    [$one, $two] = [atrMember(), atrMember()];
    $ask = fn (string $connection, User $user): Closure => fn (): array => app(AskForMoreAi::class)->ask(User::on($connection)->findOrFail($user->id), AiTopupKind::Words);
    $second = null;

    $first = atrOn('pgsql_admin', function () use ($ask, $one, $two, &$second): array {
        $answer = $ask('pgsql_admin', $one)();
        $second = atrOn('pgsql', $ask('pgsql', $two), 1);

        return $answer;
    }, 1);
    $retry = atrOn('pgsql', $ask('pgsql', $two), 1);

    expect($first['sent'])->toBeTrue()
        ->and($second)->toBe('55P03')
        ->and($retry['sent'])->toBeFalse()
        ->and($retry['request']['ulid'])->toBe($first['request']['ulid'])
        ->and(atrCount('ai_topup_requests', 'status', 'new'))->toBe(1)
        ->and(atrCount('platform_notifications', 'kind', 'ai.topup_requested'))->toBe(1)
        ->and(atrCount('audit_logs', 'action', 'settings.ai_topup.requested'))->toBe(1);
});

it('gives back the request that was committed between its look and its insert', function (): void {
    atrStaff('Lan');
    $user = atrMember();
    $other = null;
    DB::listen(function (QueryExecuted $query) use (&$other): void {
        // right after the first look for an open request, somebody else's is saved
        if ($other === null && $query->connectionName === 'pgsql' && str_contains($query->sql, 'from "ai_topup_requests"')) {
            $other = ''; // atrRequest() runs queries of its own
            $other = atrRequest();
        }
    });

    $answer = atrOn('pgsql', fn (): array => app(AskForMoreAi::class)->ask($user, AiTopupKind::Words, 'Cần thêm'), 1);

    expect($answer['sent'])->toBeFalse()
        ->and($answer['request']['ulid'])->toBe($other)
        ->and(atrCount('ai_topup_requests', 'status', 'new'))->toBe(1)
        ->and(atrCount('platform_notifications', 'kind', 'ai.topup_requested'))->toBe(0)
        ->and(atrCount('audit_logs', 'action', 'settings.ai_topup.requested'))->toBe(0);
});

it('lets one of two people take a request, and names them to the other', function (): void {
    [$lan, $minh] = [atrStaff('Lan'), atrStaff('Minh')];
    $ulid = atrRequest();
    $second = null;

    $first = atrOn('pgsql_admin', function () use ($lan, $minh, $ulid, &$second): array {
        $answer = app(TakeAiTopupRequest::class)->handle($lan, $ulid);
        $second = atrOn('pgsql', fn (): array => app(TakeAiTopupRequest::class)->handle($minh, $ulid));

        return $answer;
    });
    $retry = atrOn('pgsql', fn (): array => app(TakeAiTopupRequest::class)->handle($minh, $ulid));

    expect($first['done'])->toBeTrue()
        ->and($second)->toBe('55P03')
        ->and($retry)->toBe(['done' => false, 'say' => 'Lan đã nhận xử lý yêu cầu MT-ABCDEF.'])
        ->and(atrCount('ai_topup_requests', 'handled_by', (string) $lan->id))->toBe(1)
        ->and(atrCount('audit_logs', 'action', 'billing.ai_topup.taken'))->toBe(1);
});

it('closes a request once when two people close it at once', function (): void {
    [$lan, $minh] = [atrStaff('Lan'), atrStaff('Minh')];
    $ulid = atrRequest();
    $second = null;

    $first = atrOn('pgsql_admin', function () use ($lan, $minh, $ulid, &$second): array {
        $answer = app(CloseAiTopupRequest::class)->handle($lan, $ulid, 'Đã cộng 50.000 từ');
        $second = atrOn('pgsql', fn (): array => app(CloseAiTopupRequest::class)->handle($minh, $ulid, 'Không cộng'));

        return $answer;
    });
    $retry = atrOn('pgsql', fn (): array => app(CloseAiTopupRequest::class)->handle($minh, $ulid, 'Không cộng'));

    expect($first['done'])->toBeTrue()
        ->and($second)->toBe('55P03')
        ->and($retry)->toBe(['done' => false, 'say' => 'Yêu cầu MT-ABCDEF đã được Lan đóng.'])
        ->and(atrCount('ai_topup_requests', 'result', 'Đã cộng 50.000 từ'))->toBe(1)
        ->and(atrCount('audit_logs', 'action', 'billing.ai_topup.closed'))->toBe(1);
});
