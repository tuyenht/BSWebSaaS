<?php

use App\Modules\Admin\Support\Plans\AskToUpgrade;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Two presses of «Nhờ nâng gói» at once send one asking. The limit is read from the rows earlier askings
 * left, so each press first takes an advisory lock for the person on the website, inside its transaction.
 *
 * PHP runs one statement at a time, so the race is staged on two real connections: the first press runs
 * on pgsql_admin and stays uncommitted while the second runs on the app connection with a short
 * lock_timeout. Without the lock the second would not see the first's row and both would send; with it the
 * second waits and times out (55P03), and once the first commits it is told the member asked already.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function aurMember(string $role, array $permissions): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** One press on $connection, giving up on a lock quickly: «sent», the sentence of the refusal, or the SQLSTATE. */
function aurPress(string $connection, int $userId, ?Closure $whileOpen = null): string
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection($connection);

    try {
        return app(Tenancy::class)->enter(1, function () use ($connection, $userId, $whileOpen): string {
            DB::statement("set local lock_timeout = '300ms'");
            try {
                $answer = app(AskToUpgrade::class)->ask(User::on($connection)->findOrFail($userId), 'ai.write_post');
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }
            if ($whileOpen !== null) {
                $whileOpen();
            }

            return $answer['sent'] ? 'sent' : $answer['say'];
        });
    } finally {
        DB::setDefaultConnection($previous);
    }
}

it('lets one of two presses at once through', function (): void {
    aurMember('owner', ['billing.manage']);
    $asker = aurMember('writer', ['entries.view']);
    $other = aurMember('writer', ['entries.view']);
    $second = null;
    $otherPerson = null;

    $first = aurPress('pgsql_admin', $asker->id, function () use ($asker, $other, &$second, &$otherPerson): void {
        $second = aurPress('pgsql', $asker->id);
        $otherPerson = aurPress('pgsql', $other->id); // another person's press waits for nobody
    });
    $retry = aurPress('pgsql', $asker->id);

    $kept = fn (string $table, string $column, string $value): int => DB::connection('pgsql_admin')->table($table)->where($column, $value)->count();
    expect($first)->toBe('sent')
        ->and($second)->toBe('55P03')
        ->and($otherPerson)->toBe('sent')
        ->and($retry)->not->toBe('sent')->toContain('Bạn đã nhờ nâng gói')
        ->and($kept('site_notifications', 'kind', 'member.upgrade_requested'))->toBe(2)
        ->and($kept('audit_logs', 'action', 'settings.plan.upgrade_requested'))->toBe(2);
});
