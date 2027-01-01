<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * The places the long waits inside web requests share, whatever they wait for: a request that waits for another
 * service keeps its worker, so these waits together always leave one for pages. AI translations and title
 * suggestions, the webhook test, files from Drive and the reading of an old website take a place; a new kind of
 * long wait takes one too.
 * Each kind of wait keeps a limit of its own and takes its place here last, once it is within that limit; with
 * no place free it answers as it does when it is busy. Work on the queue holds no web worker and takes none.
 *
 * A place is a cache lock: taking one never waits, and one whose request was cut off comes back by itself.
 */
final class WaitingPlaces
{
    /** The workers production runs (`--workers` in docker-compose.prod.yml) less one: change the two together. */
    public const int PLACES = 3;

    /** The lock key of each place, followed by its number. */
    public const string KEY = 'waiting-place:';

    /** Cache drivers whose locks every worker shares (an array store is one worker's own: tests only). */
    private const array LOCK_DRIVERS = ['redis', 'memcached', 'dynamodb'];

    /**
     * A free place, held until giveBack() or for $seconds (never fewer than the caller's own lock lasts); null
     * when all are taken, or when the cache store's locks are not shared, so that nothing can be counted.
     */
    public static function take(int $seconds): ?Lock
    {
        if (! self::sharedLocks()) {
            report(new RuntimeException('Long waits inside web requests need a cache store whose locks every worker shares (Valkey)'));

            return null;
        }
        for ($place = 0; $place < self::PLACES; $place++) {
            $lock = Cache::lock(self::KEY.$place, $seconds);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** Gives a place back. A release that fails is reported and left to the place's own end, and what the wait gave stands. */
    public static function giveBack(Lock $place): void
    {
        try {
            $place->release();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Whether the cache store's locks are seen at once by every worker. */
    public static function sharedLocks(): bool
    {
        $driver = config('cache.stores.'.Cast::string(config('cache.default')).'.driver');

        return in_array($driver, self::LOCK_DRIVERS, true) || ($driver === 'array' && app()->runningUnitTests());
    }
}
