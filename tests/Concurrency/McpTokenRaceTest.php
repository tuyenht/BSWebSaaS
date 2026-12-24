<?php

declare(strict_types=1);

use App\Modules\Cms\Listeners\ForgetMemberCategoryScopes;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Feature/Mcp/helpers.php';

/*
 * Two things that must not both happen, at the same moment: one refresh token or code exchanged twice, a
 * password change beside a consent or an exchange, a consent beside the end of the person's last role, and
 * their last two roles taken one each. The rival, a PHP process of its own, does one of them and holds its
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
    if ($with['alone'] ?? false) {
        $app->bind(App\Modules\Cms\Listeners\ForgetMemberCategoryScopes::class, fn () => new class
        {
            public function handle(object $event): void {}
        });
    }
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
        'last role' => app(App\Modules\Tenancy\Context\Tenancy::class)->enter(1, function () use ($user, $with): string {
            $owner = App\Modules\Identity\Models\User::query()->findOrFail($with['owner']);
            auth()->setUser($owner);
            app(App\Modules\Rbac\Actions\RevokeRole::class)->handle($owner, $user(),
                App\Modules\Rbac\Models\Role::findByName('editor', App\Modules\Rbac\Registry\PermissionRegistry::GUARD));

            return 'taken';
        }),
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
    $code = mcpCodeForm($client, mcpCode(mcpStaff(1), $client));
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

it('refuses a consent that meets a password change on its way', function (): void {
    $user = mcpStaff(1);
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client)));

    $rival = mcpRival('password', ['user' => $user->id]);
    $ours = mcpDecide($key);

    expect(mcpRivalSaid($rival))->toBe('changed')
        ->and($ours->getStatusCode())->toBe(400)
        ->and(mcpGrant($client))->toBeNull()
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('ends a consent that a password change meets on its way', function (): void {
    $user = mcpStaff(1);
    $client = mcpRegistered();

    $rival = mcpRival('consent', ['user' => $user->id, 'query' => (string) parse_url(mcpConsentUrl($client), PHP_URL_QUERY)]);
    mcpNewPassword($user);
    $address = mcpRivalSaid($rival);
    parse_str((string) parse_url($address, PHP_URL_QUERY), $answer);

    expect($address)->toStartWith(MCP_CALLBACK.'?code=');
    mcpExchange(mcpCodeForm($client, $answer['code']))->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    expect(mcpLiveTokens($client))->toBe(0);
});

it('gives nothing for a code or refresh token that meets a password change on its way', function (string $kind): void {
    $user = mcpStaff(1);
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

it('ends what an exchange gave when a password change meets it on its way', function (string $kind): void {
    $user = mcpStaff(1);
    $client = mcpRegistered();
    $code = mcpCodeForm($client, mcpCode($user, $client));
    $form = $kind === 'code' ? $code : mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token'));

    $rival = mcpRival('exchange', $form);
    mcpNewPassword($user);

    expect(mcpRivalSaid($rival))->toBe('200')
        ->and(DB::table('oauth_access_tokens')->where('client_id', $client)->count())->toBe($kind === 'code' ? 1 : 2)
        ->and(mcpLiveTokens($client))->toBe(0);
})->with(['code', 'refresh token']);

it('stops a connection whose consent was on its way when the last role was taken', function (): void {
    $user = mcpStaff(1);
    $client = mcpRegistered();

    $rival = mcpRival('consent', ['user' => $user->id, 'query' => (string) parse_url(mcpConsentUrl($client), PHP_URL_QUERY)]);
    mcpTakeRole($user);
    $address = mcpRivalSaid($rival);
    parse_str((string) parse_url($address, PHP_URL_QUERY), $answer);

    expect($address)->toStartWith(MCP_CALLBACK.'?code=')
        ->and(mcpGrant($client)?->revoked_at)->not->toBeNull();
    mcpExchange(mcpCodeForm($client, $answer['code']))->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    expect(mcpLiveTokens($client))->toBe(0);
});

it('refuses a consent that comes while the last role is being taken', function (): void {
    $user = mcpStaff(1);
    $client = mcpRegistered();
    $owner = mcpOwner();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client)));

    $rival = mcpRival('last role', ['user' => $user->id, 'owner' => $owner->id]);
    $ours = mcpDecide($key);

    expect(mcpRivalSaid($rival))->toBe('taken')
        ->and($ours->getStatusCode())->toBe(403)
        ->and(mcpGrant($client))->toBeNull()
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('stops the connections when the last two roles are taken at the same moment, one each', function (): void {
    $user = mcpStaff(1);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'author', []));
    $client = mcpRegistered();
    mcpExchange(mcpCodeForm($client, mcpCode($user, $client)))->assertOk();
    // The category limits hold a lock of their own on the same event and hide this one: left out on both sides,
    // so what is shown here does not lean on them.
    app()->bind(ForgetMemberCategoryScopes::class, fn () => new class
    {
        public function handle(object $event): void {}
    });

    $rival = mcpRival('last role', ['user' => $user->id, 'owner' => mcpOwner()->id, 'alone' => true]);
    mcpTakeRole($user, 'author');

    expect(mcpRivalSaid($rival))->toBe('taken')
        ->and(mcpGrant($client)?->revoked_at)->not->toBeNull()
        ->and(mcpLiveTokens($client))->toBe(0);
});

it('waits for the person before it holds the application', function (string $act): void {
    $user = mcpStaff(1);
    $client = mcpRegistered();
    $code = $act === 'consent' ? [] : mcpCodeForm($client, mcpCode($user, $client));
    $with = match ($act) {
        'code' => $code,
        'refresh token' => mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token')),
        'consent' => ['user' => $user->id, 'query' => (string) parse_url(mcpConsentUrl($client), PHP_URL_QUERY)],
        'stop' => ['user' => $user->id, 'grant' => mcpGrant($client)?->id],
        'last role' => ['user' => $user->id, 'owner' => mcpOwner()->id],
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
            'last role' => 'taken',
            default => '200',
        });
})->with(['code', 'refresh token', 'consent', 'stop', 'last role']);
