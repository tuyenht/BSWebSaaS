<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Database\PostgresConnection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Takes counts back off a RateLimiter counter (one counted for something that then did not happen) in
 * one step: never below zero, and never creating a counter that has already expired. On the Redis
 * (Valkey) store, which every server process shares, the read and the write run as one Lua script, so a
 * count another request adds at the same moment is never lost or wiped; on the database store in PostgreSQL
 * (the `database` default) they are one UPDATE. Every other store reads, then lowers, in two steps: nothing
 * comes in between in one process's store (the array store of the tests).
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

    /** The same on the database store, which keeps a whole number as `i:5;`. Bound: amount, counter, now, its `:timer`, now, $endsBy or null. */
    private const string UPDATE = <<<'SQL'
        update %1$s as c set value = 'i:' || greatest(0, substring(c.value from '^i:(-?\d+);$')::bigint - ?) || ';'
        where c.key = ? and c.expiration > ? and c.value ~ '^i:-?\d+;$'
          and not exists (
              select 1 from %1$s as t where t.key = ? and t.expiration > ?
                and substring(t.value from '^i:(\d+);$')::bigint > ?::bigint
          )
        SQL;

    /** The latest moment a window of $seconds that has just counted can end: read it right after the count. */
    public static function endsBy(int $seconds): int
    {
        return now()->getTimestamp() + $seconds;
    }

    /** When the window of counter $key (a RateLimiter key) ends, as the counter keeps it: read it right after the count. Null: no window is open. */
    public static function windowEnd(string $key): ?int
    {
        $end = Cast::int(Cache::store(self::name())->get(RateLimiter::cleanRateLimiterKey($key).':timer'));

        return $end > 0 ? $end : null;
    }

    /**
     * Gives $amount, just counted on $key, back if the transaction (or savepoint) running now rolls back:
     * a counter in the cache does not roll back with the database. A closure is asked for the amount then.
     * A counter store that fails keeps the higher count: reported, never thrown, as it would break the rollback.
     * Counted in the transaction itself (the database store on the same connection), it has rolled back already.
     *
     * @param  int|Closure(): int  $amount
     */
    public static function onRollBack(string $key, int $endsBy, int|Closure $amount = 1): void
    {
        DB::afterRollBack(static function () use ($key, $endsBy, $amount): void {
            try {
                $store = Cache::store(self::name())->getStore();
                if ($store instanceof DatabaseStore && $store->getConnection() === DB::connection()) {
                    return;
                }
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

        $store = Cache::store(self::name())->getStore();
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

        if ($store instanceof DatabaseStore && ($connection = $store->getConnection()) instanceof PostgresConnection) {
            $counter = $store->getPrefix().RateLimiter::cleanRateLimiterKey($key);
            $now = now()->getTimestamp();
            $connection->update(
                sprintf(self::UPDATE, $connection->getQueryGrammar()->wrapTable(Cast::string(config('cache.stores.'.self::name().'.table'), 'cache'))),
                [$amount, $counter, $now, $counter.':timer', $now, $endsBy],
            );

            return Cast::int(RateLimiter::attempts($key));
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

    /** The store RateLimiter keeps its counters in, as the cache manager names it. */
    private static function name(): string
    {
        $limiter = config('cache.limiter');

        return is_string($limiter) ? $limiter : Cast::string(config('cache.default'));
    }
}
