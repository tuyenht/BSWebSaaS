<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Feature/Mcp/helpers.php';

/*
 * The same refresh token, or the same one-time code, exchanged twice at the same moment. The rival, a PHP
 * process of its own, makes the exchange and holds its transaction open just before the commit until Postgres
 * shows ours waiting on it; ours then reads what it committed. One exchange gives a token, never both.
 */

const MCP_RACE_MARK = 7_204_911;

const MCP_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $keys, $form, $platformHost, $mark] = $argv;
    config(['mcp.connections.enabled' => true, 'tenancy.platform_host' => $platformHost]);
    Laravel\Passport\Passport::loadKeysFrom($keys);
    $held = false;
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
    echo app(App\Modules\Mcp\Actions\ExchangeToken::class)->handle(json_decode($form, true))->getStatusCode();
    PHP;

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
    mcpWebsites();
});

it('gives one token for one refresh token or code, however close two exchanges are', function (string $kind, int $live): void {
    $client = mcpRegistered();
    $code = mcpCodeForm($client, mcpCode(mcpStaff(1), $client));
    $form = $kind === 'code' ? $code : mcpRefreshForm($client, mcpExchange($code)->assertOk()->json('refresh_token'));

    $rival = new Process(
        [PHP_BINARY, '-r', MCP_RIVAL, '--', base_path(), (string) Passport::$keyPath, (string) json_encode($form), (string) config('tenancy.platform_host'), (string) MCP_RACE_MARK],
        env: ['APP_KEY' => (string) config('app.key')],
    );
    $rival->setTimeout(60);
    $rival->start();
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
    $ours = mcpExchange($form);
    $rival->wait();

    expect($rival->getOutput())->toBe('200', $rival->getErrorOutput())
        ->and($ours->getStatusCode())->toBe(400)
        ->and($ours->json('error'))->toBe('invalid_grant')
        ->and(DB::table('oauth_access_tokens')->where('client_id', $client)->where('revoked', false)->count())->toBe($live);
})->with([
    'two windows renewing together keep the new token' => ['refresh token', 1],
    'a code sent twice ends what it gave' => ['code', 0],
]);
