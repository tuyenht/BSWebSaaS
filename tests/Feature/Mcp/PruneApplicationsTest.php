<?php

declare(strict_types=1);

use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/helpers.php';

/*
 * Clearing up: applications nobody ever allowed go when an operator asks, ended tokens go every day.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
});

/** @return list<string> the applications there are, oldest first */
function mcpApplications(): array
{
    return DB::table('oauth_clients')->orderBy('created_at')->pluck('id')->all();
}

function mcpRegisteredAgo(int $days): string
{
    $client = mcpRegistered();
    DB::connection('pgsql_admin')->table('oauth_clients')->where('id', $client)->update(['created_at' => now()->subDays($days)]);

    return $client;
}

it('deletes only applications nobody allowed, once they are old enough', function (): void {
    $user = mcpStaff(1);
    $used = mcpRegisteredAgo(90);
    mcpToken($user, $used);
    $waiting = mcpRegisteredAgo(80);
    mcpCode($user, $waiting);
    $stopped = mcpRegisteredAgo(70);
    mcpToken($user, $stopped);
    DB::table('oauth_clients')->where('id', $stopped)->update(['revoked' => true]);
    $unused = mcpRegisteredAgo(31);
    $new = mcpRegisteredAgo(29);

    $this->artisan('mcp:prune-applications', ['--dry-run' => true])->expectsOutputToContain('1 unused applications would be deleted.')->assertSuccessful();
    expect(mcpApplications())->toBe([$used, $waiting, $stopped, $unused, $new]);

    $this->artisan('mcp:prune-applications')->expectsOutputToContain('Deleted 1 unused applications.')->assertSuccessful();
    expect(mcpApplications())->toBe([$used, $waiting, $stopped, $new]);

    $this->artisan('mcp:prune-applications', ['--days' => 7])->assertSuccessful();
    expect(mcpApplications())->toBe([$used, $waiting, $stopped]);
});

it('keeps an application that a website allowed while it was being looked at', function (): void {
    $raced = mcpRegisteredAgo(40);
    $unused = mcpRegisteredAgo(35);
    $user = mcpStaff(1);
    $saved = false;
    // the connection is committed just after the first statement read the list
    DB::listen(function (QueryExecuted $query) use (&$saved, $raced, $user): void {
        if ($saved || $query->connectionName !== 'pgsql_admin' || ! str_contains($query->sql, 'skip locked')) {
            return;
        }
        $saved = true;
        DB::connection('pgsql_admin')->table('mcp_grants')->insert([
            'ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $user->id, 'oauth_client_id' => $raced, 'scopes' => '{mcp:read}',
        ]);
    });

    $this->artisan('mcp:prune-applications')->expectsOutputToContain('Deleted 1 unused applications.')->assertSuccessful();

    expect($saved)->toBeTrue()->and(mcpApplications())->toBe([$raced])->and(mcpGrant($raced))->not->toBeNull()->and($unused)->not->toBe($raced);
});

it('works through more than one round', function (): void {
    DB::table('oauth_clients')->insert(array_map(static fn (): array => [
        'id' => (string) Str::uuid7(), 'name' => 'Claude Code', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false, 'created_at' => now()->subDays(40),
    ], range(1, 501)));

    $this->artisan('mcp:prune-applications')->expectsOutputToContain('Deleted 501 unused applications.')->assertSuccessful();
});

it('refuses a role that cannot see every website\'s connections', function (): void {
    $old = mcpRegisteredAgo(40);
    $admin = config('database.connections.pgsql_admin');
    config(['database.connections.pgsql_admin' => config('database.connections.pgsql')]);
    DB::purge('pgsql_admin');

    try {
        $this->artisan('mcp:prune-applications')->expectsOutputToContain('cannot see every website')->assertFailed();
    } finally {
        config(['database.connections.pgsql_admin' => $admin]);
        DB::purge('pgsql_admin');
    }
    expect(mcpApplications())->toBe([$old]);
});

it('refuses an age that would take an application on its way to somebody\'s consent', function (): void {
    $this->artisan('mcp:prune-applications', ['--days' => 0])->assertFailed();
});

it('clears ended tokens every day, never by whether they were revoked', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'passport:purge')));

    // the trace of a renewed token is what tells that it comes back a second time
    expect($events)->toHaveCount(1)
        ->and($events[0]->command)->toContain('passport:purge --expired')->not->toContain('--revoked')
        ->and($events[0]->expression)->toBe('20 3 * * *');
});

it('clears a token a week after its end, and keeps what a renewal still needs', function (): void {
    $user = mcpStaff(1);
    $live = mcpRegistered();
    mcpToken($user, $live);
    $over = mcpRegistered();
    mcpToken($user, $over);
    $tokens = DB::connection('pgsql_admin')->table('oauth_access_tokens');
    (clone $tokens)->update(['expires_at' => now()->subDays(8)]);
    DB::connection('pgsql_admin')->table('oauth_refresh_tokens')->whereIn('access_token_id', (clone $tokens)->select('id')->where('client_id', $over))->update(['expires_at' => now()->subDays(8)]);

    $this->artisan('passport:purge', ['--expired' => true])->assertSuccessful();

    expect((clone $tokens)->pluck('client_id')->all())->toBe([$live])
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(1)
        ->and(app(Tenancy::class)->enter(1, fn (): int => DB::table('mcp_grants')->count()))->toBe(2);
});
