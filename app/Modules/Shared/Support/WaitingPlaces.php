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
 * suggestions, the webhook test, the test mails, files from Drive, a picture by its address and the reading of an
 * old website take a place; a new kind of long wait takes one too. Only these are counted here.
 * One website holds at most PER_SITE of them, whatever it waits for, so another one still finds a place.
 * Each kind of wait keeps a limit of its own and takes its place here last, once it is within that limit; with
 * no place free it answers as it does when it is busy. Work on the queue holds no web worker and takes none.
 *
 * A place is two cache locks, the website's and the platform's: taking one never waits, and one whose request was cut off comes back by itself.
 */
final class WaitingPlaces
{
    /** The workers production runs (`--workers` in docker-compose.prod.yml) less one: change the two together. */
    public const int PLACES = 3;

    /** The places one website may hold at once: never all of them. */
    public const int PER_SITE = self::PLACES - 1;

    /** The lock key of each place, followed by its number; a website's own by `site:`, its id and the number. */
    public const string KEY = 'waiting-place:';

    /** Cache drivers whose locks every worker shares (an array store is one worker's own: tests only). */
    private const array LOCK_DRIVERS = ['redis', 'memcached', 'dynamodb'];

    /**
     * A free place for a wait of this website, held until giveBack() or for $seconds (never fewer than the caller's
     * own lock lasts); null when all are taken or the website holds its most, or when the cache store's locks are
     * not shared, so that nothing can be counted. $siteId: 0 for the platform's own work.
     *
     * @return non-empty-list<Lock>|null the locks of the place, in the order they were taken
     */
    public static function take(int $siteId, int $seconds): ?array
    {
        if (! self::sharedLocks()) {
            report(new RuntimeException('Long waits inside web requests need a cache store whose locks every worker shares (Valkey)'));

            return null;
        }
        $own = self::lock(self::KEY.'site:'.$siteId.':', self::PER_SITE, $seconds);
        if ($own === null) {
            return null;
        }
        $place = null;
        try {
            $place = self::lock(self::KEY, self::PLACES, $seconds);
        } finally {
            if ($place === null) {
                self::giveBack([$own]);
            }
        }

        return $place === null ? null : [$own, $place];
    }

    /**
     * Gives the locks back, the last one taken first: who finds the first one free finds the others free too. A
     * release that fails is reported and left to the lock's own end, and what the wait gave stands.
     *
     * @param  list<Lock>  $locks  those of a place, or of a wait with its own before them
     */
    public static function giveBack(array $locks): void
    {
        foreach (array_reverse($locks) as $lock) {
            try {
                $lock->release();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** One of $number locks that is free, now held; null when none is. */
    private static function lock(string $key, int $number, int $seconds): ?Lock
    {
        for ($i = 0; $i < $number; $i++) {
            $lock = Cache::lock($key.$i, $seconds);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** Whether the cache store's locks are seen at once by every worker. */
    public static function sharedLocks(): bool
    {
        $driver = config('cache.stores.'.Cast::string(config('cache.default')).'.driver');

        return in_array($driver, self::LOCK_DRIVERS, true) || ($driver === 'array' && app()->runningUnitTests());
    }
}
