<?php

declare(strict_types=1);

use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Feature/Mcp/helpers.php';

/*
 * Two things that must not both happen, at the same moment: one refresh token or code exchanged twice, a
 * password change or a passkey's removal beside a consent or an exchange, and a consent or an exchange beside
 * the person being taken off the platform's staff. The rival, a PHP process of its own, does one of them and holds its
 * transaction open just before the commit until Postgres shows ours waiting on it; ours then reads what it
 * committed. A rival nobody waited on fails, so each test also proves the lock. The last test holds the
 * person's row itself and lets a rival run into it.
 */

const MCP_RACE_MARK = 7_204_911;

const MCP_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $keys, $act, $with, $platformHost, $mark, $stopsAtCommit] = $argv;
    $with = json_decode($with, true);
    config(['mcp.connections.enabled' => true, 'tenancy.platform_host' => $platformHost]);
    Laravel\Passport\Passport::loadKeysFrom($keys);
    $held = $stopsAtCommit !== 'yes';
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$held, $mark): void {
        if ($held) {
            return;
        }
        $held = true;
        $db = Illuminate\Support\Facades\DB::connection();
        $db->select('select pg_advisory_xact_lock(?)', [(int) $mark]);
        $db->statement(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'nobody ever waited on the rival';
            END $$
            SQL);
    });
    $user = fn () => App\Modules\Identity\Models\User::query()->findOrFail($with['user']);
    echo match ($act) {
        'exchange' => app(App\Modules\Mcp\Actions\ExchangeToken::class)->handle($with)->getStatusCode(),
        'consent' => app(App\Modules\Mcp\Actions\AllowConnection::class)->handle(
            App\Modules\Mcp\Support\ConsentRequest::fromQuery($with['query']), 1, $user(), Illuminate\Http\Request::create('/')),
        'password' => Illuminate\Support\Facades\DB::transaction(function () use ($user): string {
            $person = $user()->lockUnderSamePassword();
            $person->forceFill(['password' => 'a-new-password-456'])->save();
            event(new App\Modules\Identity\Events\PasswordChanged($person));

            return 'changed';
        }),
        'stop' => app(App\Modules\Tenancy\Context\Tenancy::class)->enter(1, fn () => app(App\Modules\Mcp\Actions\StopConnection::class)
            ->handle($with['grant'], $user(), App\Modules\Mcp\Enums\StopReason::Command)) ? 'stopped' : 'nothing',
        'removal' => (function () use ($user, $with): string {
            $actor = App\Modules\Identity\Models\User::query()->findOrFail($with['actor']);
            app(App\Modules\Rbac\Actions\ManagePlatformStaff::class)->remove($actor, $user(), 'super_admin');

            return 'removed';
        })(),
        'after a removal' => (function () use ($user): string {
            event(new App\Modules\Rbac\Events\PlatformStaffRemoved($user()));

            return 'told';
        })(),
    };
    PHP;

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
    mcpWebsites();
});

/** @param  array<string, mixed>  $with */
function mcpRivalStarted(string $act, array $with, bool $stopsAtCommit): Process
{
    $rival = new Process(
        [PHP_BINARY, '-r', MCP_RIVAL, '--', base_path(), (string) Passport::$keyPath, $act, (string) json_encode($with), (string) config('tenancy.platform_host'), (string) MCP_RACE_MARK, $stopsAtCommit ? 'yes' : 'no'],
        env: ['APP_KEY' => (string) config('app.key')],
    );
    $rival->setTimeout(60);
    $rival->start();

    return $rival;
}

/**
 * Starts the rival and returns once it stands just before its commit.
 *
 * @param  array<string, mixed>  $with
 */
function mcpRival(string $act, array $with): Process
{
    $rival = mcpRivalStarted($act, $with, true);
    try {
        DB::statement(sprintf(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted AND classid = 0 AND objid = %d AND pid <> pg_backend_pid()) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the rival never came to its commit';
            END $$
            SQL, MCP_RACE_MARK));
    } catch (QueryException $e) {
        $rival->wait();

        throw new RuntimeException('The rival never came to its commit: '.$rival->getOutput().$rival->getErrorOutput(), 0, $e);
    }

    return $rival;
}

/** What the rival's part ended with, once it is done. */
function mcpRivalSaid(Process $rival): string
{
    $rival->wait();

    return $rival->getOutput().$rival->getErrorOutput();
}

function mcpLiveTokens(string $client): int
{
    return DB::table('oauth_access_tokens')->where('client_id', $client)->where('revoked', false)->count()
        + DB::table('oauth_refresh_tokens')->whereIn('access_token_id', DB::table('oauth_access_tokens')->where('client_id', $client)->select('id'))->where('revoked', false)->count();
}

it('gives one token for one refresh token or code, however close two exchanges are', function (string $kind, int $live): void {
    $client = mcpRegistered();
    $code = mcpCodeForm($client, mcpCode(mcpStaff(), $client));
    $form = $kind === 'code' ? $code : mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token'));

    $rival = mcpRival('exchange', $form);
    $ours = mcpExchange($form);

    expect(mcpRivalSaid($rival))->toBe('200')
        ->and($ours->getStatusCode())->toBe(400)
        ->and($ours->json('error'))->toBe('invalid_grant')
        ->and(DB::table('oauth_access_tokens')->where('client_id', $client)->where('revoked', false)->count())->toBe($live);
})->with([
    'two windows renewing together keep the new token' => ['refresh token', 1],
    'a code sent twice ends what it gave' => ['code', 0],
]);

/** $user chooses a new password. */
function mcpPasswordToChange(User $user): Closure
{
    return fn () => mcpNewPassword($user);
}

/** $user removes a passkey on their account screen. They have it already: adding one waits on their row too. */
function mcpPasskeyToRemove(User $user): Closure
{
    $passkey = Passkey::query()->create(['user_id' => $user->id, 'rp_id' => request()->getHost(), 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Laptop văn phòng']);

    return function () use ($user, $passkey): void {
        // on the passkey's own address, whatever was asked for since
        app()->instance('request', Request::create('https://'.$passkey->rp_id.'/account'));
        expect(app(AccountPasskeys::class)->remove($user, $passkey->ulid))->not->toBeNull();
    };
}

it('refuses a consent that meets a password change on its way', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client)));

    $rival = mcpRival('password', ['user' => $user->id]);
    $ours = mcpDecide($key);

    expect(mcpRivalSaid($rival))->toBe('changed')
        ->and($ours->getStatusCode())->toBe(400)
        ->and(mcpGrant($client))->toBeNull()
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('ends a consent that a password change or a passkey\'s removal meets on its way', function (Closure $prepare): void {
    $user = mcpStaff();
    $change = $prepare($user);
    $client = mcpRegistered();

    $rival = mcpRival('consent', ['user' => $user->id, 'query' => (string) parse_url(mcpConsentUrl($client), PHP_URL_QUERY)]);
    $change();
    $address = mcpRivalSaid($rival);
    parse_str((string) parse_url($address, PHP_URL_QUERY), $answer);

    expect($address)->toStartWith(MCP_CALLBACK.'?code=');
    mcpExchange(mcpCodeForm($client, $answer['code']))->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    expect(mcpLiveTokens($client))->toBe(0);
})->with([
    'a new password' => [mcpPasswordToChange(...)],
    'a passkey removed' => [mcpPasskeyToRemove(...)],
]);

it('gives nothing for a code or refresh token that meets a password change on its way', function (string $kind): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $code = mcpCodeForm($client, mcpCode($user, $client));
    $form = $kind === 'code' ? $code : mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token'));

    $rival = mcpRival('password', ['user' => $user->id]);
    $ours = mcpExchange($form);

    expect(mcpRivalSaid($rival))->toBe('changed')
        ->and($ours->getStatusCode())->toBe(401)
        ->and($ours->json('error'))->toBe('invalid_client')
        ->and(mcpLiveTokens($client))->toBe(0);
})->with(['code', 'refresh token']);

it('ends what an exchange gave when a password change or a passkey\'s removal meets it on its way', function (string $kind, Closure $prepare): void {
    $user = mcpStaff();
    $change = $prepare($user);
    $client = mcpRegistered();
    $code = mcpCodeForm($client, mcpCode($user, $client));
    $form = $kind === 'code' ? $code : mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token'));

    $rival = mcpRival('exchange', $form);
    $change();

    expect(mcpRivalSaid($rival))->toBe('200')
        ->and(DB::table('oauth_access_tokens')->where('client_id', $client)->count())->toBe($kind === 'code' ? 1 : 2)
        ->and(mcpLiveTokens($client))->toBe(0);
})->with(['code', 'refresh token'])->with([
    'a new password' => [mcpPasswordToChange(...)],
    'a passkey removed' => [mcpPasskeyToRemove(...)],
]);

it('ends a connection whose consent was on its way when the person was taken off the staff', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();

    $rival = mcpRival('consent', ['user' => $user->id, 'query' => (string) parse_url(mcpConsentUrl($client), PHP_URL_QUERY)]);
    mcpOffStaff($user);
    $address = mcpRivalSaid($rival);
    parse_str((string) parse_url($address, PHP_URL_QUERY), $answer);

    expect($address)->toStartWith(MCP_CALLBACK.'?code=');
    // invited back before the application traded its code
    mcpStaffRole($user->fresh(), 'super_admin');
    mcpExchange(mcpCodeForm($client, $answer['code']))->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    expect(mcpLiveTokens($client))->toBe(0);
});

it('refuses a consent that comes while the person is being taken off the staff', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client)));

    // the request sees them as staff still, and comes to their row while the removal holds it
    $rival = mcpRival('removal', ['user' => $user->id, 'actor' => mcpStaff()->id]);
    $ours = mcpDecide($key);

    expect(mcpRivalSaid($rival))->toBe('removed')
        ->and($ours->getStatusCode())->toBe(403)
        ->and($ours->getContent())->toContain(__('mcp.stop.not_member.title'))
        ->and(mcpGrant($client))->toBeNull()
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('ends what an exchange gave when the person is taken off the staff meanwhile', function (string $kind): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $code = mcpCodeForm($client, mcpCode($user, $client));
    $form = $kind === 'code' ? $code : mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token'));

    $rival = mcpRival('exchange', $form);
    mcpOffStaff($user);

    expect(mcpRivalSaid($rival))->toBe('200')
        ->and(DB::table('oauth_access_tokens')->where('client_id', $client)->count())->toBe($kind === 'code' ? 1 : 2)
        ->and(mcpLiveTokens($client))->toBe(0);
})->with(['code', 'refresh token']);

it('waits for the person before it holds the application', function (string $act): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $code = $act === 'consent' ? [] : mcpCodeForm($client, mcpCode($user, $client));
    $with = match ($act) {
        'code' => $code,
        'refresh token' => mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token')),
        'consent' => ['user' => $user->id, 'query' => (string) parse_url(mcpConsentUrl($client), PHP_URL_QUERY)],
        'stop' => ['user' => $user->id, 'grant' => mcpGrant($client)?->id],
        'after a removal' => ['user' => $user->id],
    };

    // A password change that has the person's row and comes to the application's next: if the rival had that one
    // already and still needed the person's, neither could go on.
    [$rival, $free] = DB::transaction(function () use ($user, $client, $act, $with): array {
        $user->lockUnderSamePassword();
        $rival = mcpRivalStarted(in_array($act, ['code', 'refresh token'], true) ? 'exchange' : $act, $with, false);
        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the rival never waited for the person';
            END $$
            SQL);

        return [$rival, DB::table('oauth_clients')->where('id', $client)->lock('for update skip locked')->value('id') !== null];
    });

    expect($free)->toBeTrue()
        ->and(mcpRivalSaid($rival))->toStartWith(match ($act) {
            'consent' => MCP_CALLBACK.'?code=',
            'stop' => 'stopped',
            'after a removal' => 'told',
            default => '200',
        });
})->with(['code', 'refresh token', 'consent', 'stop', 'after a removal']);
