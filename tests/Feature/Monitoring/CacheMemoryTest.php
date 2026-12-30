<?php

declare(strict_types=1);

use App\Modules\Monitoring\Support\CacheMemoryReader;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;

/*
 * Hourly check of the memory of the cache server: one mail per threshold (75 and 90 percent) per
 * UTC day, sent even when the full server refuses writes, quiet without a ceiling, never a crash.
 */

/** A reader that answers what the test says: the percent of a 200 MB ceiling, or a raw answer. */
function fakeCacheMemory(int|array|null $answer): void
{
    $memory = is_int($answer) ? ['used' => $answer * 2 * 1_048_576, 'max' => 200 * 1_048_576] : $answer;

    app()->instance(CacheMemoryReader::class, new class($memory) extends CacheMemoryReader
    {
        public function __construct(private readonly ?array $memory) {}

        public function read(): ?array
        {
            return $this->memory;
        }
    });
}

/**
 * A cache store that reads like any other and refuses every write, as a full server does: by an
 * exception, or ($quietly) by answering false. $marked = the keys it held before it was full.
 */
function useRefusingCacheStore(bool $quietly = false, array $marked = []): void
{
    Cache::extend('refusing', fn () => Cache::repository(new class($quietly, $marked) extends ArrayStore
    {
        public function __construct(private readonly bool $quietly, private readonly array $marked)
        {
            parent::__construct();
        }

        public function get($key): mixed
        {
            return in_array($key, $this->marked, true) ? 1 : parent::get($key);
        }

        public function add($key, $value, $seconds): bool
        {
            return $this->refuse();
        }

        public function put($key, $value, $seconds): bool
        {
            return $this->refuse();
        }

        private function refuse(): bool
        {
            return $this->quietly ? false : throw new RedisException('OOM command not allowed');
        }

        // as with a real server: asking whether a lock is held still answers, taking one does not
        public function lock($name, $seconds = 0, $owner = null): ArrayLock
        {
            $lock = new class($this, $name, $seconds, $owner) extends ArrayLock
            {
                public bool $quietly = false;

                public function acquire(): bool
                {
                    return $this->quietly ? false : throw new RedisException('OOM command not allowed');
                }
            };
            $lock->quietly = $this->quietly;

            return $lock;
        }
    }));
    config(['cache.stores.refusing' => ['driver' => 'refusing'], 'cache.default' => 'refusing']);
}

function cacheMemoryMails(int $before): array
{
    return array_slice(monitoringMails(), $before);
}

function cacheMemoryEvent(): mixed
{
    return collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'monitoring:cache-memory'));
}

beforeEach(function (): void {
    $this->monitoringPrefix = enableMonitoring();
    config(['monitoring.locale' => 'vi', 'monitoring.cache_memory.thresholds' => [75, 90]]);
    $this->travelTo('2026-11-14 10:00:00');
    $this->before = count(monitoringMails());
});

afterEach(function (): void {
    forgetMonitoringKeys($this->monitoringPrefix);
});

it('is scheduled hourly', function (): void {
    expect(cacheMemoryEvent())->not->toBeNull()
        ->and(cacheMemoryEvent()->expression)->toBe('0 * * * *')
        ->and(cacheMemoryEvent()->withoutOverlapping)->toBeTrue()
        ->and(cacheMemoryEvent()->expiresAt)->toBe(10);
});

it('still starts the scheduled run when the lock cannot be written', function (bool $quietly): void {
    useRefusingCacheStore($quietly);
    $event = cacheMemoryEvent();

    expect($event->filtersPass(app()))->toBeTrue()
        ->and($event->shouldSkipDueToOverlapping())->toBeFalse();
})->with(['by an exception' => false, 'by answering false' => true]);

it('still honours a lock another run holds', function (): void {
    $event = cacheMemoryEvent();

    expect($event->shouldSkipDueToOverlapping())->toBeFalse()
        ->and($event->shouldSkipDueToOverlapping())->toBeTrue();

    $event->mutex->forget($event);
});

it('sends nothing below 75 percent', function (): void {
    fakeCacheMemory(74);

    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($this->before))->toBe([]);
});

it('mails once at 75 percent, in plain Vietnamese, and not again the same day', function (): void {
    fakeCacheMemory(75);

    $this->artisan('monitoring:cache-memory')->assertSuccessful();
    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    $mails = cacheMemoryMails($this->before);
    expect($mails)->toHaveCount(1)
        ->and((string) $mails[0]->getSubject())->toContain('75%')
        ->and((string) $mails[0]->getTextBody())->toContain('150 MB')->toContain('200 MB')->toContain('bị đăng xuất');
});

it('starts over on a new UTC day', function (): void {
    fakeCacheMemory(80);
    $this->artisan('monitoring:cache-memory')->assertSuccessful();
    $this->travelTo('2026-11-15 00:30:00');
    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($this->before))->toHaveCount(2);
});

it('sends the second threshold when 80 becomes 91', function (): void {
    foreach ([80, 91] as $percent) {
        fakeCacheMemory($percent);
        $this->artisan('monitoring:cache-memory')->assertSuccessful();
    }

    $mails = cacheMemoryMails($this->before);
    expect($mails)->toHaveCount(2)->and((string) $mails[1]->getSubject())->toContain('91%');
});

it('sends one mail after a jump to 95, and nothing lower later', function (): void {
    foreach ([95, 80] as $percent) {
        fakeCacheMemory($percent);
        $this->artisan('monitoring:cache-memory')->assertSuccessful();
    }

    $mails = cacheMemoryMails($this->before);
    expect($mails)->toHaveCount(1)->and((string) $mails[0]->getSubject())->toContain('95%');
});

it('says nothing when there is no ceiling', function (): void {
    Log::spy();
    fakeCacheMemory(['used' => 500_000_000, 'max' => 0]);

    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($this->before))->toBe([]);
    Log::shouldNotHaveReceived('warning');
});

it('logs a warning, sends nothing and succeeds when the answer cannot be read', function (): void {
    Log::spy();
    fakeCacheMemory(null);

    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($this->before))->toBe([]);
    Log::shouldHaveReceived('warning')->once();
});

it('does nothing when the notice mailer is off', function (): void {
    fakeCacheMemory(95);
    config(['monitoring.to' => null]);

    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($this->before))->toBe([]);
});

it('still mails when the cache store refuses writes', function (bool $quietly): void {
    useRefusingCacheStore($quietly);
    fakeCacheMemory(100);

    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($this->before))->toHaveCount(1);
})->with(['by an exception' => false, 'by answering false' => true]);

it('honours a mark written before the server was full', function (): void {
    useRefusingCacheStore(marked: [config('monitoring.key_prefix').'cache-memory:sent:2026-11-14:90']);
    fakeCacheMemory(100);

    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($this->before))->toBe([]);
});

it('does not repeat a mail that went out when a later one of the day is refused', function (): void {
    fakeCacheMemory(80);
    $this->artisan('monitoring:cache-memory')->assertSuccessful();
    expect(cacheMemoryMails($this->before))->toHaveCount(1);

    fakeCacheMemory(93);
    config(['mail.mailers.monitoring.transport' => 'smtp', 'mail.mailers.monitoring.host' => '127.0.0.1', 'mail.mailers.monitoring.port' => 1, 'mail.mailers.monitoring.timeout' => 2]);
    Mail::purge('monitoring');
    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    config(['mail.mailers.monitoring.transport' => 'array']);
    Mail::purge('monitoring');
    $before = count(monitoringMails());
    fakeCacheMemory(80);
    $this->artisan('monitoring:cache-memory')->assertSuccessful();
    expect(cacheMemoryMails($before))->toBe([]);

    fakeCacheMemory(93);
    $this->artisan('monitoring:cache-memory')->assertSuccessful();
    expect(cacheMemoryMails($before))->toHaveCount(1);
});

it('drops the marks when the mail server refuses, so the next hour tries again', function (): void {
    fakeCacheMemory(95);
    config(['mail.mailers.monitoring.transport' => 'smtp', 'mail.mailers.monitoring.host' => '127.0.0.1', 'mail.mailers.monitoring.port' => 1, 'mail.mailers.monitoring.timeout' => 2]);
    Mail::purge('monitoring');

    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    config(['mail.mailers.monitoring.transport' => 'array']);
    Mail::purge('monitoring');
    $before = count(monitoringMails());
    $this->artisan('monitoring:cache-memory')->assertSuccessful();

    expect(cacheMemoryMails($before))->toHaveCount(1);
});

it('reads both shapes of the server answer, and nothing from any other', function (): void {
    $numbers = ['used_memory' => '1048576', 'maxmemory' => '4194304'];
    $stub = new class
    {
        public mixed $answer = null;

        public function command(string $method, array $parameters = []): mixed
        {
            return $this->answer;
        }
    };
    Redis::shouldReceive('connection')->with('cache')->andReturn($stub);

    foreach ([$numbers, ['Memory' => $numbers]] as $answer) {
        $stub->answer = $answer;
        expect((new CacheMemoryReader)->read())->toBe(['used' => 1_048_576, 'max' => 4_194_304]);
    }

    foreach ([false, [], ['used_memory' => '1'], ['Memory' => []]] as $answer) {
        $stub->answer = $answer;
        expect((new CacheMemoryReader)->read())->toBeNull();
    }
});
