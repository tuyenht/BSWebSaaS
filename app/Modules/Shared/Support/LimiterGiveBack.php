<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Closure;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Takes counts back off a RateLimiter counter (one counted for something that then did not happen) in
 * one step: never below zero, and never creating a counter that has already expired. On the Redis
 * (Valkey) store, which every server process shares, the read and the write run as one Lua script, so a
 * count another request adds at the same moment is never lost or wiped. Every other store reads, then
 * lowers, in two steps. In one process's store (the array store of the tests) nothing comes in between;
 * in a store the processes share (the `database` default) two give-backs at the same moment can both
 * read the last count, and the counter is left at -1 with a 60-second window instead of its own (how
 * RateLimiter::increment rewrites a value equal to its amount), so one ask more than the limit may get
 * through. Production runs on Valkey.
 *
 * A count goes back to the window it was taken in: with $endsBy (endsBy(), read right after counting) a
 * counter whose window ends later is a new one that never held it, and is left alone. endsBy() is the latest that
 * end can be, so a new window that starts in the very second of the count passes for the old one; where that
 * matters, windowEnd() gives the counter's own end.
 */
final class LimiterGiveBack
{
    /** KEYS[1] the counter, KEYS[2] when its window ends, ARGV[1] the amount, ARGV[2] $endsBy or 0; the counter keeps its expiry. Returns what is left. */
    private const string SCRIPT = <<<'LUA'
        local current = tonumber(redis.call('GET', KEYS[1]))
        if current == nil then
            return 0
        end
        local ends = tonumber(redis.call('GET', KEYS[2]))
        if tonumber(ARGV[2]) > 0 and ends ~= nil and ends > tonumber(ARGV[2]) then
            return current
        end
        local left = current - tonumber(ARGV[1])
        if left < 0 then
            left = 0
        end
        redis.call('SET', KEYS[1], left, 'KEEPTTL')
        return left
        LUA;

    /** The latest moment a window of $seconds that has just counted can end: read it right after the count. */
    public static function endsBy(int $seconds): int
    {
        return now()->getTimestamp() + $seconds;
    }

    /** When the window of counter $key (a RateLimiter key) ends, as the counter keeps it: read it right after the count. Null: no window is open. */
    public static function windowEnd(string $key): ?int
    {
        $limiter = config('cache.limiter');
        $end = Cast::int(Cache::store(is_string($limiter) ? $limiter : null)->get(RateLimiter::cleanRateLimiterKey($key).':timer'));

        return $end > 0 ? $end : null;
    }

    /**
     * Gives $amount, just counted on $key, back if the transaction (or savepoint) running now rolls back:
     * a counter in the cache does not roll back with the database. A closure is asked for the amount then.
     * A counter store that fails keeps the higher count: reported, never thrown, as it would break the rollback.
     *
     * @param  int|Closure(): int  $amount
     */
    public static function onRollBack(string $key, int $endsBy, int|Closure $amount = 1): void
    {
        DB::afterRollBack(static function () use ($key, $endsBy, $amount): void {
            try {
                self::apply($key, $amount instanceof Closure ? $amount() : $amount, $endsBy);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** Takes $amount off the counter $key (a RateLimiter key), in the window that ends by $endsBy when given, and returns what is left. */
    public static function apply(string $key, int $amount, ?int $endsBy = null): int
    {
        if ($amount <= 0) {
            return Cast::int(RateLimiter::attempts($key));
        }

        $limiter = config('cache.limiter');
        $store = Cache::store(is_string($limiter) ? $limiter : null)->getStore();
        if ($store instanceof RedisStore) {
            $counter = $store->getPrefix().RateLimiter::cleanRateLimiterKey($key);
            $arguments = [$counter, $counter.':timer', $amount, $endsBy ?? 0];
            $connection = $store->connection();

            // phpredis takes EVAL's arguments in its own order, which Laravel's connection puts right;
            // any other client takes them as Redis does.
            return Cast::int($connection instanceof PhpRedisConnection
                ? $connection->eval(self::SCRIPT, 2, ...$arguments)
                : $connection->command('eval', [self::SCRIPT, 2, ...$arguments]));
        }

        $current = Cast::int(RateLimiter::attempts($key));
        if ($current <= 0) {
            return 0;
        }
        if ($endsBy !== null && (self::windowEnd($key) ?? 0) > $endsBy) {
            return $current;
        }

        // The counter exists, so this only lowers it (its expiry is not used). Not atomic: see above.
        return RateLimiter::decrement($key, 60, min($amount, $current));
    }
}
