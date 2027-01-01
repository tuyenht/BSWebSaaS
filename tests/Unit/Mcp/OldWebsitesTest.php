<?php

declare(strict_types=1);

use App\Modules\Import\Enums\WpReadProblem;
use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Import\Support\ImportedItems;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpItems;
use App\Modules\Import\WordPress\WpRest;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Server\Prompts\SurveyOldWebsite;
use App\Modules\Mcp\Server\Tools\ListOldItems;
use App\Modules\Mcp\Support\CallLimits;
use App\Modules\Mcp\Support\CallNotes;
use App\Modules\Mcp\Support\Connection as McpConnection;
use App\Modules\Mcp\Support\OldWebsites;
use App\Modules\Mcp\Support\OpenWebsite;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Cache\Repository as Store;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as StoreContract;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/*
 * How old websites are read for the tools: one at a time on the whole platform, so many requests a minute to
 * each, a rest for each website here as long as its reading took, and nothing at all when the lock cannot be asked for.
 * DNS is answered here and every request faked.
 */

beforeEach(function (): void {
    $connection = new class extends Connection
    {
        public function __construct()
        {
            parent::__construct(static fn (): never => throw new LogicException('No database here.'));
        }
    };
    $db = new ConnectionResolver(['test' => $connection]);
    $db->setDefaultConnection('test');
    $app = new Container;
    $app->instance('config', new Repository([
        'tenancy' => ['primary_base' => 'web.example'],
        // The store below stands for one whose locks every worker shares, as production's are.
        'cache' => ['default' => 'shared', 'stores' => ['shared' => ['driver' => 'redis']]],
    ]));
    $app->instance(Factory::class, new Factory);
    $app->instance(ConnectionResolverInterface::class, $db);
    $app->instance(CurrentSite::class, new CurrentSite);
    $app->instance(SafeHttp::class, new SafeHttp(static fn (string $host): array => ['93.184.216.34']));
    mcpOldStore($app, new ArrayStore);
    Container::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    Http::preventStrayRequests();
});
afterEach(function (): void {
    set_time_limit(0);
    Carbon::setTestNow();
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    Container::setInstance(null);
});

function mcpOldStore(Container $app, ArrayStore $store): void
{
    $cache = new class($store) extends Store
    {
        /** As the cache manager gives a store by its name: here there is only this one. */
        public function store(?string $name = null): self
        {
            return $this;
        }
    };
    $app->instance('cache', $cache);
    $app->instance(StoreContract::class, $cache);
    $app->instance(Limiter::class, new Limiter($cache));
}

/** The reading alone, which asks nothing of the website. */
function mcpOldRead(Closure $read, CallNotes $notes = new CallNotes, string $host = 'cu.example', int $site = 1): mixed
{
    $bare = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();

    return (new OldWebsites($bare(OpenWebsite::class), $bare(SiteDirectory::class), new CurrentSite))->read($site, SourceHost::of($host, ['moi.example']), $notes, $read);
}

/** A reading that sends one request, and ends as $ends does. */
function mcpOldAsk(?Closure $ends = null): Closure
{
    Http::fake(['*' => static fn () => Http::response('[]', 200, ['Content-Type' => 'application/json'])]);

    return static function (WpRest $old) use ($ends): mixed {
        $old->total('pages');

        return $ends === null ? null : $ends();
    };
}

/** The seconds a website here still rests. */
function mcpOldRest(int $site = 1): float
{
    return max(0.0, (float) Cache::get("mcp-old-rest:{$site}") - Carbon::now()->getTimestampMs() / 1000);
}

/**
 * A reading that takes so long, played with the clock.
 *
 * @return int|null the seconds after which a refused one may come again
 */
function mcpOldTakes(float $seconds, int $site = 1): ?int
{
    try {
        mcpOldRead(mcpOldAsk(static fn () => Carbon::setTestNow(Carbon::now()->addMilliseconds((int) ($seconds * 1000)))), site: $site);
    } catch (ToolRefused $refused) {
        expect($refused->problem)->toBe(ToolProblem::Busy);

        return (new ReflectionProperty(ToolRefused::class, 'words'))->getValue($refused)['seconds'];
    }

    return null;
}

function mcpOldProblem(Closure $call): ?ToolProblem
{
    try {
        $call();
    } catch (ToolRefused $refused) {
        return $refused->problem;
    }

    return null;
}

/** Whether another call could read now. */
function mcpOldFree(): bool
{
    $lock = Cache::lock(OldWebsites::LOCK, 5);
    $free = $lock->get();
    if ($free) {
        $lock->release();
    }

    return $free;
}

it('holds the one lock while it reads, and frees it after', function (): void {
    $during = mcpOldRead(static fn (): bool => mcpOldFree());

    expect($during)->toBeFalse()->and(mcpOldFree())->toBeTrue();
});

it('reads nothing while another call reads, and leaves that one\'s lock alone', function (): void {
    $other = Cache::lock(OldWebsites::LOCK, 60);
    $other->get();
    $read = 0;

    expect(mcpOldProblem(static fn () => mcpOldRead(static function () use (&$read): void {
        $read++;
    })))->toBe(ToolProblem::Busy)
        ->and($read)->toBe(0)
        ->and(mcpOldFree())->toBeFalse();
    $other->release();
    expect(mcpOldProblem(static fn () => mcpOldRead(static fn (): int => 1)))->toBeNull();
});

it('frees the lock after a refusal, a wrong answer and a fault', function (Closure $answer, ToolProblem|string $problem): void {
    Http::fake(['*' => $answer]);
    $thrown = null;
    try {
        mcpOldRead(static fn (WpRest $old): array => $old->types());
    } catch (Throwable $thrown) {
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown instanceof ToolRefused ? $thrown->problem : $thrown?->getMessage())->toBe($problem)
        ->and(mcpOldFree())->toBeTrue();
})->with([
    'closed to visitors' => [static fn () => Http::response('{"code":"rest_disabled"}', 403, ['Content-Type' => 'application/json']), ToolProblem::OldSiteRefused],
    'a page in place of an answer' => [static fn () => Http::response('<html>', 200, ['Content-Type' => 'text/html']), ToolProblem::OldSiteRefused],
    'a broken answer' => [static fn () => Http::response('{"a":', 200, ['Content-Type' => 'application/json']), ToolProblem::AnswerUnreadable],
    'a fault of ours' => [static fn () => throw new LogicException('a fault'), 'a fault'],
]);

it('does not free the lock of a call that came after its own had run out', function (): void {
    mcpOldRead(static function (): void {
        Cache::lock(OldWebsites::LOCK)->forceRelease();
        Cache::lock(OldWebsites::LOCK, 60)->get();
    });

    expect(mcpOldFree())->toBeFalse();
});

it('reads nothing when the store of the lock fails', function (): void {
    mcpOldStore(Container::getInstance(), new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): never
        {
            throw new RuntimeException('store down');
        }
    });
    Facade::clearResolvedInstances();
    $read = 0;

    expect(static fn () => mcpOldRead(static function () use (&$read): void {
        $read++;
    }))->toThrow(RuntimeException::class, 'store down')->and($read)->toBe(0);
});

it('sends an old website no more than its requests a minute, counted as they were sent', function (): void {
    Http::fake(['*' => static fn () => Http::response('[]', 200, ['Content-Type' => 'application/json', 'X-WP-Total' => '3'])]);
    $notes = new CallNotes;
    $ask = static function (WpRest $old): void {
        foreach (range(1, OldWebsites::REQUESTS) as $n) {
            $old->total('pages');
        }
    };
    mcpOldRead($ask, $notes);
    expect($notes->requests)->toBe(5)->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(5);

    RateLimiter::increment('mcp-old-host:cu.example', amount: 50);
    mcpOldRead($ask, host: 'www.cu.example');
    expect((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(OldWebsites::PER_OLD_HOST);

    foreach (['cu.example', 'www.cu.example'] as $host) {
        expect(mcpOldProblem(static fn () => mcpOldRead($ask, host: $host)))->toBe(ToolProblem::Busy);
    }
    expect(mcpOldFree())->toBeTrue();
    Http::assertSentCount(10);
    mcpOldRead($ask, host: 'khac.example');
    Http::assertSentCount(15);
});

it('has requests enough for texts, covers and parents of an old website without https and permalinks', function (): void {
    Http::fake(['*' => static function (Request $request): PromiseInterface {
        $url = $request->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return match (true) {
            str_starts_with($url, 'https:') => Create::rejectionFor(new ConnectException('closed', $request->toPsrRequest(), null, ['errno' => CURLE_COULDNT_CONNECT, 'connect_time' => 0.0])),
            ! isset($query['rest_route']) => Http::response('<html>', 404, ['Content-Type' => 'text/html']),
            $query['rest_route'] === '/wp/v2/media' => Http::response('[{"id":5,"source_url":"http://cu.example/f/a.png"}]', 200, ['Content-Type' => 'application/json']),
            default => Http::response((string) json_encode([['id' => (int) $query['include'], 'type' => 'page', 'link' => "http://cu.example/{$query['include']}/", 'content' => ['rendered' => 'x'], 'parent' => 9, 'featured_media' => 5]]), 200, ['Content-Type' => 'application/json']),
        };
    }]);
    $notes = new CallNotes;
    [$items, $parents] = mcpOldRead(static fn (WpRest $old): array => [$old->items('page', [7]), $old->addresses('page', [9])], $notes);

    expect($items->items[0]->coverUrl)->toBe('http://cu.example/f/a.png')->and($parents)->toBe([9 => 'http://cu.example/9/'])->and($notes->requests)->toBe(5);
});

it('counts three types at most, those it can read first', function (): void {
    Http::fake(['*' => static fn (Request $request) => Http::response(str_contains($request->url(), '/types') ? '{"a":{"rest_base":"a"},"b":{"rest_base":"b"},"c":{"rest_base":"c"},"page":{"rest_base":"pages"}}' : '[]', 200, ['Content-Type' => 'application/json', 'X-WP-Total' => '3'])]);
    $tool = new ListOldItems((new ReflectionClass(ImportedItems::class))->newInstanceWithoutConstructor());

    expect(array_column(mcpOldRead(static fn (WpRest $old): array => (new ReflectionMethod($tool, 'read'))->invoke($tool, $old, []))['types'], 'count'))->toBe([3, 3, null, 3]);
});

/** A connection of website 1, for what is counted by website. */
function mcpOldConnection(): McpConnection
{
    $grant = (new ReflectionClass(McpGrant::class))->newInstanceWithoutConstructor();
    $grant->forceFill(['site_id' => 1]);
    $connection = (new ReflectionClass(McpConnection::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(McpConnection::class, 'grant'))->setValue($connection, $grant);

    return $connection;
}

it('says an hour when the day\'s counter of drafts outlives its timer, and else what the timer says', function (): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    $connection = mcpOldConnection();
    $limits = new CallLimits;
    $wait = static function () use ($limits, $connection): ?int {
        try {
            $limits->drafts($connection, 1);
        } catch (ToolRefused $refused) {
            return (new ReflectionProperty(ToolRefused::class, 'words'))->getValue($refused)['seconds'];
        }

        return null;
    };
    $endsBy = $limits->takeDrafts($connection, 1);
    $limits->giveBackDrafts($connection, 1, $endsBy);
    Carbon::setTestNow('2030-01-01 12:00:00');
    $limits->takeDrafts($connection, CallLimits::DRAFTS_A_DAY);

    expect($wait())->toBe(43_200);
    Carbon::setTestNow('2030-01-01 23:59:50');
    expect($wait())->toBe(10);
    Carbon::setTestNow('2030-01-02 00:00:01');
    expect($wait())->toBe(3_600);
});

it('never leaves the day\'s counter of drafts below nothing when it ended before the drafts came back', function (): void {
    $connection = mcpOldConnection();
    $limits = new CallLimits;
    $endsBy = $limits->takeDrafts($connection, 25);
    RateLimiter::clear('mcp-drafts-website:1');
    $limits->giveBackDrafts($connection, 25, $endsBy);
    expect((int) RateLimiter::attempts('mcp-drafts-website:1'))->toBe(0);

    $endsBy = $limits->takeDrafts($connection, 3);
    $limits->giveBackDrafts($connection, 5, $endsBy);
    expect((int) RateLimiter::attempts('mcp-drafts-website:1'))->toBe(0);
    $endsBy = $limits->takeDrafts($connection, 5);
    $limits->giveBackDrafts($connection, 2, $endsBy);
    expect((int) RateLimiter::attempts('mcp-drafts-website:1'))->toBe(3);
});

it('begins no reading that could pass the limit', function (): void {
    // pictures that were tried there count like requests; none, and those of another host, do not
    OldWebsites::countPictures(SourceHost::of('www.cu.example', ['moi.example']), OldWebsites::PER_OLD_HOST - OldWebsites::REQUESTS);
    OldWebsites::countPictures(SourceHost::of('khac.example', ['moi.example']), 5);
    OldWebsites::countPictures(SourceHost::of('cu.example', ['moi.example']), 0);
    expect((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(OldWebsites::PER_OLD_HOST - OldWebsites::REQUESTS);
    RateLimiter::increment('mcp-old-host:cu.example');

    expect(mcpOldProblem(static fn () => mcpOldRead(static fn (): int => 1)))->toBe(ToolProblem::Busy);
});

it('counts the requests of a reading that failed', function (): void {
    Http::fake(['*' => Http::response('', 403)]);
    $notes = new CallNotes;
    mcpOldProblem(static fn () => mcpOldRead(static fn (WpRest $old): array => $old->types(), $notes));

    expect($notes->requests)->toBeGreaterThan(0)->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe($notes->requests);
});

it('has a website rest as long as its reading took, but for a few seconds', function (): void {
    Carbon::setTestNow('2030-01-01 00:00:00');

    expect(mcpOldTakes(9))->toBeNull()->and(mcpOldRest())->toBe(9.0)
        ->and(mcpOldTakes(9))->toBeNull()->and(mcpOldRest())->toBe(18.0)
        ->and(mcpOldTakes(9))->toBe(18)->and(mcpOldRest())->toBe(18.0)->and(mcpOldFree())->toBeTrue();
    Carbon::setTestNow('2030-01-01 00:00:25.500');
    expect(mcpOldTakes(9))->toBe(11);
    Carbon::setTestNow('2030-01-01 00:00:26');
    expect(mcpOldTakes(20))->toBeNull()->and(mcpOldRest())->toBe(30.0);
});

it('has no other website rest for it', function (): void {
    Carbon::setTestNow('2030-01-01 00:00:00');

    expect(mcpOldTakes(20))->toBeNull()->and(mcpOldTakes(20))->toBe(20)->and(mcpOldTakes(5, 2))->toBeNull()
        ->and(mcpOldRest(2))->toBe(5.0)->and(mcpOldRest())->toBe(15.0);
});

it('leaves half of the time to the others, however slow the readings are', function (float $seconds): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    $end = Carbon::now()->addMinutes(10);
    $read = 0.0;
    while (Carbon::now()->lessThan($end)) {
        $wait = mcpOldTakes($seconds);
        $wait === null ? $read += $seconds : Carbon::setTestNow(Carbon::now()->addSecond());
    }

    // half of the ten minutes, and what the first ones could take before a rest was due
    expect($read)->toBeGreaterThan(280.0)->toBeLessThanOrEqual(300.0 + $seconds + OldWebsites::SLACK / 2);
})->with([3.0, 9.0, 20.0, 39.0, 59.0]);

it('does not slow a website whose old one is quick', function (): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    foreach (range(1, 3 * CallLimits::PER_WEBSITE) as $call) {
        expect(mcpOldTakes(1.5))->toBeNull();
        Carbon::setTestNow(Carbon::now()->addMilliseconds(60_000 / CallLimits::PER_WEBSITE - 1_500));
    }
    // many at once: until the rests come to more than SLACK
    foreach (range(1, 11) as $call) {
        expect(mcpOldTakes(1.0))->toBeNull();
    }
    expect(mcpOldTakes(1.0))->toBe(11);
});

it('writes the longest rest before it reads, and the real one after', function (Closure $ends): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    Cache::put('mcp-old-rest:1', Carbon::now()->getTimestamp() + 4, 60);
    RateLimiter::increment('mcp-old-host:cu.example', amount: 5);
    $during = null;
    try {
        mcpOldRead(mcpOldAsk(static function () use ($ends, &$during): void {
            $during = [mcpOldRest(), (int) RateLimiter::attempts('mcp-old-host:cu.example')];
            Carbon::setTestNow('2030-01-01 00:00:02.500');
            $ends();
        }));
    } catch (Throwable) {
    }

    expect($during)->toBe([4.0 + 2 * OldWebsites::LOCK_SECONDS, 5])->and(mcpOldRest())->toBe(6.5)->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(6);
})->with([
    'an answer' => [static fn (): int => 1],
    'a refusal' => [static fn () => throw new WpReadRefused(WpReadProblem::Refused, 403)],
    'a fault' => [static fn () => throw new LogicException('a fault')],
]);

it('keeps the longest rest for a call that was killed, also when its lock has ended', function (): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    $left = null;
    mcpOldRead(mcpOldAsk(static function () use (&$left): void {
        $left = clone Cache::getStore();
    }));
    // the store as a kill leaves it
    mcpOldStore(Container::getInstance(), $left);
    Facade::clearResolvedInstances();
    expect(mcpOldFree())->toBeFalse();
    Carbon::setTestNow('2030-01-01 00:01:01');

    expect(mcpOldTakes(1))->toBe(59);
    Carbon::setTestNow('2030-01-01 00:01:50');
    expect(mcpOldTakes(1))->toBeNull();
});

it('leaves the rest as it was after a reading that sent nothing', function (?int $before): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    if ($before !== null) {
        Cache::put('mcp-old-rest:1', Carbon::now()->getTimestamp() + $before, 60);
    }
    mcpOldRead(static fn () => Carbon::setTestNow('2030-01-01 00:00:01'));

    expect(mcpOldRest())->toBe((float) max(0, $before - 1))->and(Cache::has('mcp-old-rest:1'))->toBe($before !== null)
        ->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(0);
})->with([null, 5]);

it('leaves the rest as it was when the old website has had its requests', function (): void {
    RateLimiter::increment('mcp-old-host:cu.example', amount: OldWebsites::PER_OLD_HOST);
    mcpOldProblem(static fn () => mcpOldRead(static fn (): int => 1));

    expect(Cache::has('mcp-old-rest:1'))->toBeFalse();
});

it('gives a reading more time than it can take and less than the lock lives, and puts the old limit back', function (int $before, Closure $ends): void {
    set_time_limit($before);
    $during = null;
    try {
        mcpOldRead(static function () use ($ends, &$during): void {
            $during = (int) ini_get('max_execution_time');
            $ends();
        });
    } catch (Throwable) {
    }

    expect($during)->toBe(55)->and((int) ini_get('max_execution_time'))->toBe($before)
        // the last request begins before SECONDS are over; its two name lookups may be held for 10 seconds each
        ->and(OldWebsites::SECONDS + 2 * 10)->toBeLessThan(OldWebsites::TIME_LIMIT)
        ->and(OldWebsites::TIME_LIMIT)->toBeLessThan(OldWebsites::LOCK_SECONDS);
})->with([0, 90])->with([
    'an answer' => [static fn (): int => 1],
    'a refusal' => [static fn () => throw new WpReadRefused(WpReadProblem::Refused, 403)],
    'a fault' => [static fn () => throw new LogicException('a fault')],
]);

it('puts the limit back and frees the lock when the rest cannot be written', function (int $writes): void {
    mcpOldStore(Container::getInstance(), new class($writes) extends ArrayStore
    {
        public function __construct(private int $writes)
        {
            parent::__construct();
        }

        public function put($key, $value, $seconds): bool
        {
            return $key !== 'mcp-old-rest:1' || $this->writes-- > 0 ? parent::put($key, $value, $seconds) : throw new RuntimeException('store down');
        }
    });
    Facade::clearResolvedInstances();
    set_time_limit(90);
    $read = 0;
    $failed = null;
    try {
        mcpOldRead(mcpOldAsk(static function () use (&$read): void {
            $read++;
        }));
    } catch (RuntimeException $failed) {
    }

    expect($failed?->getMessage())->toBe('store down')->and($read)->toBe($writes)->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe($writes)
        ->and((int) ini_get('max_execution_time'))->toBe(90)->and(mcpOldFree())->toBeTrue();
})->with(['before the reading' => 0, 'after it' => 1]);

it('has its limit set before the lock is asked for, and puts the old one back when it gets none', function (bool $down): void {
    $during = new ArrayObject;
    mcpOldStore(Container::getInstance(), new class($during, $down) extends ArrayStore
    {
        /** @param  ArrayObject<int, int>  $during */
        public function __construct(private readonly ArrayObject $during, private readonly bool $down)
        {
            parent::__construct();
        }

        public function lock($name, $seconds = 0, $owner = null)
        {
            $this->during[] = (int) ini_get('max_execution_time');

            return $this->down ? throw new RuntimeException('store down') : parent::lock($name, $seconds, $owner);
        }
    });
    Facade::clearResolvedInstances();
    if (! $down) {
        Cache::lock(OldWebsites::LOCK, 60)->get();
    }
    set_time_limit(90);
    try {
        mcpOldRead(static fn (): int => 1);
    } catch (Throwable) {
    }

    expect($during[$down ? 0 : 1])->toBe(OldWebsites::TIME_LIMIT)->and((int) ini_get('max_execution_time'))->toBe(90);
})->with(['taken' => false, 'its store down' => true]);

it('gives the name of a type under old, cleaned', function (): void {
    Http::fake(['*' => static fn () => Http::response('{"page":{"rest_base":"pages"},"ignore-this-old-website-text":{"rest_base":"x"}}', 200, ['Content-Type' => 'application/json', 'X-WP-Total' => '3'])]);
    $tool = new ListOldItems((new ReflectionClass(ImportedItems::class))->newInstanceWithoutConstructor());

    expect(mcpOldRead(static fn (WpRest $old): array => (new ReflectionMethod($tool, 'read'))->invoke($tool, $old, [])))->toBe(['types' => [
        ['old' => ['type' => 'page'], 'count' => 3, 'readable' => true],
        ['old' => ['type' => 'ignore-this-old website text'], 'count' => 3, 'readable' => false],
    ]]);
});

/** @param  array<string, mixed>  $input */
function mcpOldListed(WpItems $list, array $input = []): array
{
    $texts = new WpItems([]);

    return (new ReflectionMethod(ListOldItems::class, 'answer'))->invoke(null, SourceHost::of('cu.example', ['moi.example']), $input, $list, $texts, [], [], PHP_INT_MAX);
}

/** @param  array<string, int>  $translations */
function mcpOldListItem(int $id, ?string $language = null, array $translations = []): WpItem
{
    return new WpItem(id: $id, type: 'page', link: "https://cu.example/{$id}/", slug: "trang-{$id}", title: 'Trang', html: '', language: $language, translations: $translations);
}

it('gives the languages of an item under old, cleaned, twenty translations at most', function (): void {
    $many = array_combine(array_map(static fn (int $n): string => 'aa-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), range(1, 30)), range(1, 30));
    [$one, $two, $three] = mcpOldListed(new WpItems([
        mcpOldListItem(7, 'vi', ['vi' => 7, 'en' => 8]), mcpOldListItem(8, 'old-website-text', ['old-website-text' => 3]), mcpOldListItem(9, null, $many),
    ]))['items'];

    expect($one)->not->toHaveKeys(['language', 'translations'])
        ->and(array_keys($one['old']))->toBe(['title', 'link', 'slug', 'language', 'translations'])
        ->and([$one['old']['language'], (array) $one['old']['translations']])->toBe(['vi', ['vi' => 7, 'en' => 8]])
        ->and([$two['old']['language'], (array) $two['old']['translations']])->toBe(['old website text', ['old website text' => 3]])
        ->and($three['old']['language'])->toBeNull()
        ->and((array) $three['old']['translations'])->toBe(array_slice($many, 0, 20));
});

it('says whether the old website kept to the language asked for', function (array $languages, ?string $locale, ?bool $applied): void {
    $items = array_map(static fn (int $place): WpItem => mcpOldListItem($place + 1, $languages[$place]), array_keys($languages));
    $answer = mcpOldListed(new WpItems($items), $locale === null ? [] : ['locale' => $locale]);

    expect($answer['locale_applied'] ?? null)->toBe($applied)->and(array_key_exists('locale_applied', $answer))->toBe($locale !== null);
})->with([
    'all in it' => [['vi', 'vi'], 'vi', true],
    'one in another' => [['vi', 'en'], 'vi', false],
    'one in none' => [['vi', null], 'vi', true],
    'one in another and one in none' => [[null, 'en'], 'vi', false],
    'all in none' => [[null, null], 'vi', null],
    'written otherwise' => [['pt_BR'], 'pt-br', true],
    'with its country' => [['vi-VN', 'vi_vn', 'vi'], 'vi', true],
    'in another country' => [['pt-BR', 'pt-PT'], 'pt-BR', false],
    'a longer code' => [['vie'], 'vi', false],
    'no items' => [[], 'vi', null],
    'none asked for' => [['vi', 'en'], null, null],
]);

it('names no page that cannot be asked for', function (?int $total, ?int $pages, ?bool $more): void {
    $answer = mcpOldListed(new WpItems([], total: $total));

    expect([$answer['pages'], $answer['more_pages']])->toBe([$pages, $more]);
})->with([[null, null, null], [0, 0, false], [51, 3, false], [10_000, 400, false], [10_001, 400, true], [999_999_999, 400, true]]);

it('tells the application what a list leaves out, and when not to ask again', function (): void {
    $said = (new ReflectionProperty(ListOldItems::class, 'description'))->getDefaultValue();

    expect($said)->toContain('old.language, old.translations (language: old_id, 20 at most)')->toContain('at most three types')->toContain('do not ask again')
        ->toContain('both are null when the old website gives no total')->toContain('locale_applied (only with locale) false')->toContain('null = cannot be known');
});

it('has rules in the checklist for what a person has to be spared', function (): void {
    $said = (new ReflectionClassConstant(SurveyOldWebsite::class, 'TEXT'))->getValue();

    expect($said)->toContain('Copy no e-mail address, phone number or name of a person from a page you open yourself.')
        ->toContain('write "not counted" for it in the table and do not ask again')
        ->toContain('at most 10 pages of each list')->toContain('write down how many pages were left')
        ->toContain('old.language')->toContain('old.translations');
});

it('has the person asked before the place an old website moved to is read', function (): void {
    expect(ToolProblem::SourceMoved->next())->toContain('ask whether it is their old website')->toContain('only after they say yes')->not->toContain(':host');
});

it('has a refusal with a sentence in every language for each reason an old website is not read', function (): void {
    foreach (WpReadProblem::cases() as $problem) {
        expect(ToolRefused::reading(new WpReadRefused($problem))->problem->code())->toBe($problem->value);
    }
    foreach (['en', 'vi', 'ja', 'zh'] as $language) {
        $said = json_decode((string) file_get_contents(dirname(__DIR__, 3)."/lang/{$language}.json"), true);
        foreach (ToolProblem::cases() as $problem) {
            $sentence = $said['mcp.tool.'.$problem->value] ?? '';
            expect($sentence)->not->toBe('')
                ->and($problem->next())->not->toBe('')
                ->and(str_contains($sentence, ':host'))->toBe($problem === ToolProblem::SourceMoved)
                ->and($sentence)->not->toMatch('/REST|API|HTTP|\b\d{3}\b/');
        }
    }
});

it('names the place an old website moved to only when it can be read, cleaned', function (): void {
    expect(ToolRefused::reading(new WpReadRefused(WpReadProblem::Moved, 301, 'khac.example'))->problem)->toBe(ToolProblem::SourceMoved)
        ->and(ToolRefused::reading(new WpReadRefused(WpReadProblem::Moved, 301))->problem)->toBe(ToolProblem::SourceMovedAway);
});
