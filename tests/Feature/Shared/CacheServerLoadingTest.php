<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Listeners\SyncPermissionCache;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Horizon;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\LocalServer;

/*
 * After a restart the cache server takes connections before it has read its data back, and refuses every data
 * command until then. The app waits a moment and asks again, for a limited time per request or job in all; no
 * command, pipeline or transaction ever runs twice for it. The tests talk to the real server of the tests through
 * one that refuses the first commands (tests/Fixtures/loading-cache-server.php).
 */

/** The limit in these tests, in seconds: pauses of 25, 50, 100 and then what is left. */
const CSL_LIMIT = 0.3;

/** How late an answer may come on a busy machine, in seconds. That nothing waited twice is told by the number of times it asked, never by the clock. */
const CSL_LATE = 2.0;

/** What the names of the page's own cache keys start with. */
const CSL_CACHE = 'csl-cache-';

/** @var LocalServer|null */
$loadingServer = null;

beforeAll(function () use (&$loadingServer): void {
    $loadingServer = LocalServer::start('loading-cache-server.php');
});

afterAll(function () use (&$loadingServer): void {
    $loadingServer?->stop();
    $loadingServer = null;
});

beforeEach(function () use (&$loadingServer): void {
    $this->server = $loadingServer;
    file_put_contents($this->server->dir.'/upstream', config('database.redis.default.host').':'.config('database.redis.default.port'));

    foreach (['default', 'cache', 'counts'] as $name) {
        config(["database.redis.{$name}.url" => null, "database.redis.{$name}.host" => '127.0.0.1', "database.redis.{$name}.port" => $this->server->ports['redis']]);
    }
    config(['database.redis.default.loading_wait' => CSL_LIMIT, 'database.redis.cache.loading_wait' => CSL_LIMIT]);
    cslFreshConnections();

    cslRefuse($this->server, 0);
    cslForgetKeys();
    $this->server->clearLog();
});

afterEach(function (): void {
    cslRefuse($this->server, 0);
    cslForgetKeys();
});

/** The connections as a process that just started has them. */
function cslFreshConnections(): void
{
    app()->forgetInstance('redis');
    Redis::clearResolvedInstance('redis');
    Cache::purge('redis');
}

function cslForgetKeys(): void
{
    Redis::connection()->del('csl:text', 'csl:number', 'csl:hash', 'csl:list', 'csl:lock', 'csl:own:1', 'csl:own:2', 'csl:own:3', 'csl:own:4', 'queues:csl', 'queues:csl:notify');

    $cache = Redis::connection('cache');
    $prefix = (string) $cache->client()->getOption(\Redis::OPT_PREFIX);
    foreach ($cache->keys(CSL_CACHE.'*') as $key) {
        $cache->del(substr($key, strlen($prefix)));
    }
}

/** The server refuses the next $times data commands. */
function cslRefuse(LocalServer $server, int $times): void
{
    file_put_contents($server->dir.'/refusals', (string) $times);
}

/** @return list<string> the data commands the server got, in order; «!» marks a refused one */
function cslAsked(LocalServer $server): array
{
    $data = array_filter($server->received(), static fn (array $line): bool => ! in_array($line['command'], ['AUTH', 'SELECT'], true));

    return array_values(array_map(static fn (array $line): string => $line['command'].($line['refused'] ? '!' : ''), $data));
}

/** @return array{0: string|null, 1: float} the message of what $call threw, and its seconds */
function cslFailure(Closure $call): array
{
    $start = hrtime(true);
    $message = null;
    try {
        $call();
    } catch (RedisException $e) {
        $message = $e->getMessage();
    }

    return [$message, (hrtime(true) - $start) / 1e9];
}

it('asks again until the server has its data, and runs the command once', function (string $command, Closure $call, mixed $expected): void {
    $redis = Redis::connection();
    $redis->set('csl:text', 'xin chào');
    $redis->hset('csl:hash', 'a', '1');
    $redis->rpush('csl:list', 'x', 'y');
    $this->server->clearLog();
    cslRefuse($this->server, 2);

    expect($call($redis))->toEqual($expected)
        ->and(cslAsked($this->server))->toBe([$command.'!', $command.'!', $command]);
})->with([
    'a read' => ['GET', fn ($redis) => $redis->get('csl:text'), 'xin chào'],
    'a list read, whose refusal the client gives as false' => ['HGETALL', fn ($redis) => $redis->hgetall('csl:hash'), ['a' => '1']],
    'several keys' => ['MGET', fn ($redis) => $redis->mget(['csl:text', 'csl:none']), ['xin chào', null]],
    'a counter' => ['INCR', fn ($redis) => $redis->incr('csl:number'), 1],
    'a script' => ['EVAL', fn ($redis) => $redis->eval("return redis.call('incr', KEYS[1])", 1, 'csl:number'), 1],
    'a lock' => ['SET', fn ($redis) => $redis->set('csl:lock', 'me', 'EX', 5, 'NX'), true],
    'a blocking pop' => ['BLPOP', fn ($redis) => array_slice((array) $redis->blpop(['csl:list'], 1), 1), ['x']],
]);

it('opens a page that starts while the server is loading', function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    config(['cache.default' => 'redis', 'cache.prefix' => CSL_CACHE]);   // the real store, never the keys of the app beside it
    Cache::clearResolvedInstance('cache');
    app()->forgetInstance('cache');
    app()->forgetInstance(PermissionRegistrar::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app()->forgetInstance(PermissionRegistrar::class);
    // a whole page is drawn here, so the limit is the app's own: on a slow machine the short one runs out first
    config(['database.redis.default.loading_wait' => 2.0, 'database.redis.cache.loading_wait' => 2.0]);
    cslFreshConnections();
    $this->server->clearLog();
    $refused = fn (): string => implode("\n", array_column(array_filter($this->server->received(), static fn (array $line): bool => $line['refused']), 'key'));

    // what an Octane worker does first at every request: it reads the version of the permissions
    cslRefuse($this->server, 2);
    app(SyncPermissionCache::class)->handle();
    expect(substr_count($refused(), 'spatie.permission.cache.version'))->toBe(2);

    // then the page itself, whose first read meets the server still loading
    $this->server->clearLog();
    cslRefuse($this->server, 2);
    $this->actingAs($user->fresh())->get('http://a.test/admin/account')->assertOk();
    expect(substr_count($refused(), 'signed_in_device'))->toBe(2);
});

it('gives up after the limit with the refusal itself, thrown once', function (Closure $call): void {
    $redis = Redis::connection();
    cslRefuse($this->server, 1000);

    [$message, $seconds] = cslFailure(fn () => $call($redis));

    expect($message)->toStartWith('LOADING ')
        ->and($seconds)->toBeGreaterThanOrEqual(CSL_LIMIT - 0.01)->toBeLessThan(CSL_LIMIT + CSL_LATE)
        ->and(count(cslAsked($this->server)))->toBeLessThanOrEqual(6);
})->with([
    'a read' => [fn ($redis) => $redis->get('csl:text')],
    'a list read, never taken for an empty one' => [fn ($redis) => $redis->hgetall('csl:hash')],
    'a pipeline' => [fn ($redis) => $redis->pipeline(fn ($pipe) => $pipe->incr('csl:number'))],
]);

it('waits once per request, whatever the number of commands and connections', function (): void {
    cslRefuse($this->server, 1000);
    expect(cslFailure(fn () => Redis::connection()->get('csl:text'))[1])->toBeGreaterThanOrEqual(CSL_LIMIT - 0.01);
    $this->server->clearLog();

    $start = hrtime(true);
    foreach (['default', 'cache', 'default', 'cache', 'default', 'cache'] as $name) {
        expect(cslFailure(fn () => Redis::connection($name)->get('csl:text'))[0])->toStartWith('LOADING ');
    }
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(CSL_LATE)
        ->and(cslAsked($this->server))->toBe(array_fill(0, 6, 'GET!'));

    // what Octane does between two requests and the queue worker between two jobs
    app()->forgetScopedInstances();
    cslRefuse($this->server, 1);
    expect(Redis::connection()->get('csl:text'))->toBeNull();
});

it('never waits on the connection for numbers nobody waits for', function (): void {
    $redis = Redis::connection('counts');
    cslRefuse($this->server, 1000);

    [$message, $seconds] = cslFailure(fn () => $redis->incr('csl:number'));

    expect($message)->toStartWith('LOADING ')
        ->and($seconds)->toBeLessThan(CSL_LATE)
        ->and(cslAsked($this->server))->toBe(['INCR!']);
});

it('leaves every other refusal as it was, asked once', function (): void {
    $redis = Redis::connection();
    $redis->hset('csl:hash', 'a', '1');
    $this->server->clearLog();

    // the client gives this one as false, and throws the next
    expect($redis->incr('csl:hash'))->toBeFalse()
        ->and($redis->getLastError())->toStartWith('WRONGTYPE')
        ->and(cslFailure(fn () => $redis->eval("return redis.error_reply('OOM command not allowed')", 0))[0])->toBe('OOM command not allowed')
        ->and(cslAsked($this->server))->toBe(['INCR', 'EVAL']);
});

it('does not take an old refusal for the answer of a later command', function (): void {
    $redis = Redis::connection();
    cslRefuse($this->server, 1);
    expect($redis->client()->hGetAll('csl:hash'))->toBeFalse()
        ->and($redis->client()->getLastError())->toStartWith('LOADING');
    $this->server->clearLog();

    expect($redis->spop('csl:none'))->toBeFalse()
        ->and(cslAsked($this->server))->toBe(['SPOP']);
});

it('waits before a pipeline or a transaction opens, and runs what is in it once', function (string $kind): void {
    $redis = Redis::connection();
    cslRefuse($this->server, 2);
    $runs = 0;

    $results = $redis->{$kind}(function ($pipe) use (&$runs): void {
        $runs++;
        $pipe->incr('csl:number');
        $pipe->incr('csl:number');
    });

    expect($results)->toBe([1, 2])
        ->and($runs)->toBe(1)
        ->and(array_slice(cslAsked($this->server), 0, 3))->toBe(['PING!', 'PING!', 'PING'])
        ->and($redis->get('csl:number'))->toBe('2');
})->with(['pipeline', 'transaction']);

it('fails a pipeline of list reads the server refuses once it is open, never an empty answer', function (): void {
    $redis = Redis::connection();
    $redis->hset('csl:hash', 'a', '1');
    $this->server->clearLog();

    [$message] = cslFailure(fn () => $redis->pipeline(function ($pipe): void {
        cslRefuse($this->server, 2);   // the server restarts between the question and the commands
        $pipe->hgetall('csl:hash');
        $pipe->hgetall('csl:hash');
    }));

    expect($message)->toStartWith('LOADING ')
        ->and(cslAsked($this->server))->toBe(['PING', 'HGETALL!', 'HGETALL!'])
        ->and($redis->pipeline(fn ($pipe) => $pipe->hgetall('csl:hash')))->toEqual([['a' => '1']]);
});

it('reads no answer of another command after a transaction in a pipeline was refused', function (): void {
    $redis = Redis::connection();
    foreach (range(1, 4) as $number) {
        $redis->set("csl:own:{$number}", "của {$number}");
    }

    [$message] = cslFailure(fn () => $redis->pipeline(function ($pipe): void {
        cslRefuse($this->server, 1);
        $pipe->multi();
        $pipe->get('csl:own:1');
        $pipe->get('csl:own:2');
        $pipe->exec();
        $pipe->get('csl:own:3');
    }));
    cslRefuse($this->server, 0);

    expect($message)->not->toBeNull()
        ->and($redis->get('csl:own:4'))->toBe('của 4')
        ->and($redis->get('csl:own:1'))->toBe('của 1');
});

it('puts several jobs on the queue once each while the server is loading', function (): void {
    cslRefuse($this->server, 2);

    Queue::connection('redis')->bulk(['one', 'two'], '', 'csl');

    expect(Redis::connection()->llen('queues:csl'))->toBe(2);
});

it('does not wait inside an open transaction, which a refused command has already ended', function (): void {
    $redis = Redis::connection();
    $redis->multi();
    $this->server->clearLog();
    cslRefuse($this->server, 1);

    [$message] = cslFailure(fn () => $redis->incr('csl:number'));

    expect($message)->toStartWith('LOADING ')
        ->and(cslAsked($this->server))->toBe(['INCR!']);

    $redis->client()->discard();
    expect($redis->get('csl:number'))->toBeNull();
});

it('waits on the new connection when the restart cut the old one', function (): void {
    $redis = Redis::connection();
    $redis->set('csl:text', 'xin chào');
    touch($this->server->dir.'/cut');
    cslRefuse($this->server, 2);

    expect($redis->get('csl:text'))->toBe('xin chào');
});

it('does not run a command again when the connection broke before its answer came', function (): void {
    $redis = Redis::connection();
    $this->server->clearLog();
    touch($this->server->dir.'/cut');

    expect(cslFailure(fn () => $redis->incr('csl:number'))[0])->not->toBeNull()
        ->and(cslAsked($this->server))->toBe(['INCR'])
        ->and($redis->get('csl:number'))->toBeNull();
});

it('gives the connection of Horizon the same wait and its own prefix', function (): void {
    $kept = config('horizon.prefix');
    Horizon::use('default');
    cslFreshConnections();
    $redis = Redis::connection('horizon');
    cslRefuse($this->server, 2);

    expect($redis->get('csl:text'))->toBeNull()
        ->and($redis->client()->getOption(\Redis::OPT_PREFIX))->toBe($kept);
});

it('reports the page that found the server loading past the limit once', function (): void {
    Exceptions::fake();
    cslRefuse($this->server, 1000);
    Route::get('csl-page', fn () => Redis::connection()->get('csl:text'));

    $this->get('http://a.test/csl-page')->assertStatus(500);

    Exceptions::assertReportedCount(1);
});

it('waits about two seconds on every connection but the one for numbers nobody waits for', function (): void {
    $redis = (require config_path('database.php'))['redis'];

    expect($redis['default']['loading_wait'])->toBe(2)
        ->and($redis['cache']['loading_wait'])->toBe(2)
        ->and($redis['counts'])->not->toHaveKey('loading_wait');
});
