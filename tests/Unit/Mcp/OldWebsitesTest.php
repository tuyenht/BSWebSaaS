<?php

declare(strict_types=1);

use App\Modules\Import\Enums\WpReadProblem;
use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpRest;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Mcp\Support\CallNotes;
use App\Modules\Mcp\Support\OldWebsites;
use App\Modules\Mcp\Support\OpenWebsite;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/*
 * How old websites are read for the tools: one at a time on the whole platform, so many requests a minute to
 * each, and nothing at all when the lock cannot be asked for. DNS is answered here and every request faked.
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
    $app->instance('config', new Repository(['tenancy' => ['primary_base' => 'web.example']]));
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
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    Container::setInstance(null);
});

function mcpOldStore(Container $app, ArrayStore $store): void
{
    $cache = new Store($store);
    $app->instance('cache', $cache);
    $app->instance(StoreContract::class, $cache);
    $app->instance(Limiter::class, new Limiter($cache));
}

/** The reading alone, which asks nothing of the website. */
function mcpOldRead(Closure $read, CallNotes $notes = new CallNotes, string $host = 'cu.example'): mixed
{
    $bare = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();

    return (new OldWebsites($bare(OpenWebsite::class), $bare(SiteDirectory::class)))->read(SourceHost::of($host, ['moi.example']), $notes, $read);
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
    expect($notes->requests)->toBe(4)->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(4);

    RateLimiter::increment('mcp-old-host:cu.example', amount: 52);
    mcpOldRead($ask, host: 'www.cu.example');
    expect((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(OldWebsites::PER_OLD_HOST);

    foreach (['cu.example', 'www.cu.example'] as $host) {
        expect(mcpOldProblem(static fn () => mcpOldRead($ask, host: $host)))->toBe(ToolProblem::Busy);
    }
    expect(mcpOldFree())->toBeTrue();
    Http::assertSentCount(8);
    mcpOldRead($ask, host: 'khac.example');
    Http::assertSentCount(12);
});

it('begins no reading that could pass the limit', function (): void {
    RateLimiter::increment('mcp-old-host:cu.example', amount: OldWebsites::PER_OLD_HOST - OldWebsites::REQUESTS + 1);

    expect(mcpOldProblem(static fn () => mcpOldRead(static fn (): int => 1)))->toBe(ToolProblem::Busy);
});

it('counts the requests of a reading that failed', function (): void {
    Http::fake(['*' => Http::response('', 403)]);
    $notes = new CallNotes;
    mcpOldProblem(static fn () => mcpOldRead(static fn (WpRest $old): array => $old->types(), $notes));

    expect($notes->requests)->toBeGreaterThan(0)->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe($notes->requests);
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
