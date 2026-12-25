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
use App\Modules\Mcp\Server\Prompts\SurveyOldWebsite;
use App\Modules\Mcp\Server\Tools\ListOldItems;
use App\Modules\Mcp\Support\CallLimits;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/*
 * How old websites are read for the tools: one at a time on the whole platform, so many requests a minute to
 * each, so many seconds a minute for each website here, and nothing at all when the lock cannot be asked for.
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
    set_time_limit(0);
    Carbon::setTestNow();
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

/** @return array{int, int} the seconds and the requests counted now */
function mcpOldCounted(): array
{
    return [(int) RateLimiter::attempts('mcp-old-seconds:1'), (int) RateLimiter::attempts('mcp-old-host:cu.example')];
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

it('lets one website read for so many seconds a minute, and leaves the rest to the others', function (): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    RateLimiter::increment('mcp-old-seconds:1', amount: OldWebsites::SECONDS_PER_WEBSITE - 1);
    Carbon::setTestNow('2030-01-01 00:00:20');
    $sites = [];
    $read = static function (int $site) use (&$sites): ?ToolRefused {
        try {
            mcpOldRead(mcpOldAsk(static function () use (&$sites, $site): void {
                $sites[] = $site;
            }), site: $site);
        } catch (ToolRefused $refused) {
            return $refused;
        }

        return null;
    };

    // the last second of it begins one more reading
    expect($read(1))->toBeNull();
    $refused = $read(1);
    expect($refused?->problem)->toBe(ToolProblem::Busy)
        ->and((new ReflectionProperty(ToolRefused::class, 'words'))->getValue($refused))->toBe(['seconds' => 40])
        ->and($read(2))->toBeNull()->and($sites)->toBe([1, 2]);
    Carbon::setTestNow('2030-01-01 00:01:01');
    expect($read(1))->toBeNull()->and($sites)->toBe([1, 2, 1]);
});

it('does not ask for the lock for a website that has used its seconds', function (): void {
    mcpOldStore(Container::getInstance(), new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): never
        {
            throw new RuntimeException('the lock was asked for');
        }
    });
    Facade::clearResolvedInstances();
    RateLimiter::increment('mcp-old-seconds:1', amount: OldWebsites::SECONDS_PER_WEBSITE);

    expect(mcpOldProblem(static fn () => mcpOldRead(static fn (): int => 1)))->toBe(ToolProblem::Busy);
});

it('counts the seconds of a reading rounded up, however it ends', function (Closure $read, int $seconds): void {
    try {
        mcpOldRead(mcpOldAsk($read));
    } catch (Throwable) {
    }

    expect(mcpOldCounted())->toBe([$seconds, 1]);
})->with([
    'a quick one' => [static fn (): int => 1, 1],
    'over a second' => [static fn () => usleep(1_020_000), 2],
    'a refusal' => [static fn () => throw new WpReadRefused(WpReadProblem::Refused, 403), 1],
    'a fault' => [static fn () => throw new LogicException('a fault'), 1],
]);

it('counts what a reading may use before it begins, and what it used after', function (Closure $ends): void {
    RateLimiter::increment('mcp-old-seconds:1', amount: 3);
    RateLimiter::increment('mcp-old-host:cu.example', amount: 5);
    $during = null;
    try {
        mcpOldRead(mcpOldAsk(static function () use ($ends, &$during): void {
            $during = mcpOldCounted();
            $ends();
        }));
    } catch (Throwable) {
    }

    expect($during)->toBe([3 + OldWebsites::SECONDS, 5 + OldWebsites::REQUESTS])->and(mcpOldCounted())->toBe([4, 6]);
})->with([
    'an answer' => [static fn (): int => 1],
    'a refusal' => [static fn () => throw new WpReadRefused(WpReadProblem::Refused, 403)],
    'a fault' => [static fn () => throw new LogicException('a fault')],
]);

it('counts nothing for a reading that sent nothing', function (): void {
    RateLimiter::increment('mcp-old-seconds:1', amount: 3);
    mcpOldRead(static fn (): int => 1);

    expect(mcpOldCounted())->toBe([3, 0]);
});

it('counts more than was expected when a reading took longer', function (): void {
    $settle = new ReflectionMethod(OldWebsites::class, 'settle');
    $until = (new ReflectionMethod(OldWebsites::class, 'hold'))->invoke(null, 'mcp-old-seconds:1', 20);
    $settle->invoke(null, 'mcp-old-seconds:1', 20, $until, 41);

    expect(mcpOldCounted()[0])->toBe(41);
});

it('counts a reading in the minute it ends in, and lowers nothing others were counted for', function (int $others): void {
    Carbon::setTestNow('2030-01-01 00:00:00');
    RateLimiter::increment('mcp-old-seconds:1', amount: 3);
    RateLimiter::increment('mcp-old-host:cu.example', amount: 5);
    Carbon::setTestNow('2030-01-01 00:00:50');
    mcpOldRead(mcpOldAsk(static function () use ($others): void {
        Carbon::setTestNow('2030-01-01 00:01:20');
        if ($others > 0) {
            RateLimiter::increment('mcp-old-seconds:1', amount: $others);
            RateLimiter::increment('mcp-old-host:cu.example', amount: $others);
        }
    }));

    expect(mcpOldCounted())->toBe([$others + 1, $others + 1]);
})->with([0, 2, 25]);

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

it('puts the limit back and frees the lock when the use cannot be counted', function (): void {
    set_time_limit(90);
    $failed = null;
    try {
        mcpOldRead(mcpOldAsk(static function (): void {
            Container::getInstance()->instance(Limiter::class, new class(new Store(new ArrayStore)) extends Limiter
            {
                public function attempts($key): never
                {
                    throw new RuntimeException('store down');
                }
            });
            Facade::clearResolvedInstance(Limiter::class);
        }));
    } catch (RuntimeException $failed) {
    }

    expect($failed?->getMessage())->toBe('store down')->and((int) ini_get('max_execution_time'))->toBe(90)->and(mcpOldFree())->toBeTrue();
});

it('counts no seconds for a call that read nothing', function (): void {
    RateLimiter::increment('mcp-old-host:cu.example', amount: OldWebsites::PER_OLD_HOST);
    mcpOldProblem(static fn () => mcpOldRead(static fn (): int => 1));

    expect((int) RateLimiter::attempts('mcp-old-seconds:1'))->toBe(0);
});

it('does not slow a website whose old one is quick', function (): void {
    $read = 0;
    $ask = mcpOldAsk(static function () use (&$read): void {
        $read++;
    });
    foreach (range(1, CallLimits::PER_WEBSITE) as $call) {
        mcpOldRead($ask);
    }

    expect($read)->toBe(20);
});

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
    'one in none' => [['vi', null], 'vi', false],
    'written otherwise' => [['pt_BR'], 'pt-br', true],
    'no items' => [[], 'vi', true],
    'none asked for' => [['vi', 'en'], null, null],
]);

it('names no page that cannot be asked for', function (?int $total, ?int $pages, bool $more): void {
    $answer = mcpOldListed(new WpItems([], total: $total));

    expect([$answer['pages'], $answer['more_pages']])->toBe([$pages, $more]);
})->with([[null, null, false], [0, 0, false], [51, 3, false], [10_000, 400, false], [10_001, 400, true], [999_999_999, 400, true]]);

it('tells the application what a list leaves out, and when not to ask again', function (): void {
    $said = (new ReflectionProperty(ListOldItems::class, 'description'))->getDefaultValue();

    expect($said)->toContain('old.language, old.translations (language: old_id, 20 at most)')->toContain('at most three types')->toContain('do not ask again')
        ->toContain('more_pages')->toContain('locale_applied (only with locale) false');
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
