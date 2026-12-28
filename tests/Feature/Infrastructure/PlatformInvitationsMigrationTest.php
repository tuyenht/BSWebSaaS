<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_invitations restart identity cascade');
});

function platformInvitationRow(array $with = []): array
{
    return [
        'ulid' => (string) Str::ulid(), 'email' => 'nhung@example.test', 'role' => 'support',
        'token_hash' => hash('sha256', Str::random(20)), 'expires_at' => now()->addDay(), 'sent_at' => now(), ...$with,
    ];
}

function platformInvitationState(Closure $write): string
{
    try {
        $write();
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return 'ok';
}

it('refuses a second open row for an address, a role outside the platform and two outcomes at once', function (): void {
    $table = fn () => DB::table('platform_invitations');
    $insert = fn (array $with): string => platformInvitationState(fn () => $table()->insert(platformInvitationRow($with)));

    expect($insert([]))->toBe('ok')
        ->and($insert(['email' => 'NHUNG@example.test']))->toBe('23505')
        ->and($insert(['email' => 'a@example.test', 'role' => 'owner']))->toBe('23514')
        ->and($insert(['email' => 'b@example.test', 'accepted_at' => now(), 'revoked_at' => now()]))->toBe('23514');

    $table()->update(['revoked_at' => now()]);
    expect($insert([]))->toBe('ok');   // a closed row no longer holds the address
});

it('lets the app answer a row and remove an old one, but never move one to another address', function (): void {
    DB::table('platform_invitations')->insert(platformInvitationRow());

    expect(platformInvitationState(fn () => DB::table('platform_invitations')->update(['email' => 'x@example.test'])))->toBe('42501')
        ->and(platformInvitationState(fn () => DB::statement('truncate platform_invitations')))->toBe('42501')
        ->and(platformInvitationState(fn () => DB::table('platform_invitations')->update(['revoked_at' => now()])))->toBe('ok')
        ->and(platformInvitationState(fn () => DB::table('platform_invitations')->delete()))->toBe('ok');
});

it('goes down and up again', function (): void {
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $migration = require database_path('migrations/2171_01_01_000000_create_platform_invitations_table.php');
    $sent = [];
    DB::connection('pgsql_admin')->listen(function (QueryExecuted $query) use (&$sent): void {
        $sent[] = $query->sql;
    });

    try {
        $migration->down();
        // the limit on waiting for a lock is the first statement, both ways: `users` is never held up by a wait
        expect($sent[0] ?? null)->toBe("SET LOCAL lock_timeout = '5s'")
            ->and(Schema::hasTable('platform_invitations'))->toBeFalse();
        $sent = [];
        $migration->up();
        expect($sent[0] ?? null)->toBe("SET LOCAL lock_timeout = '5s'");
        $migration->down();
        $migration->up();
        expect(Schema::hasTable('platform_invitations'))->toBeTrue();
    } finally {
        DB::setDefaultConnection($previous);
    }
});
