<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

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
 */
final class LimiterGiveBack
{
    /** KEYS[1] the counter, ARGV[1] the amount; the counter keeps its expiry. Returns what is left. */
    private const string SCRIPT = <<<'LUA'
        local current = tonumber(redis.call('GET', KEYS[1]))
        if current == nil then
            return 0
        end
        local left = current - tonumber(ARGV[1])
        if left < 0 then
            left = 0
        end
        redis.call('SET', KEYS[1], left, 'KEEPTTL')
        return left
        LUA;

    /** Takes $amount off the counter $key (a RateLimiter key) and returns what is left. */
    public static function apply(string $key, int $amount): int
    {
        if ($amount <= 0) {
            return Cast::int(RateLimiter::attempts($key));
        }

        $limiter = config('cache.limiter');
        $store = Cache::store(is_string($limiter) ? $limiter : null)->getStore();
        if ($store instanceof RedisStore) {
            $counter = $store->getPrefix().RateLimiter::cleanRateLimiterKey($key);
            $connection = $store->connection();

            // phpredis takes EVAL's arguments in its own order, which Laravel's connection puts right;
            // any other client takes them as Redis does.
            return Cast::int($connection instanceof PhpRedisConnection
                ? $connection->eval(self::SCRIPT, 1, $counter, $amount)
                : $connection->command('eval', [self::SCRIPT, 1, $counter, $amount]));
        }

        $current = Cast::int(RateLimiter::attempts($key));
        if ($current <= 0) {
            return 0;
        }

        // The counter exists, so this only lowers it (its expiry is not used). Not atomic: see above.
        return RateLimiter::decrement($key, 60, min($amount, $current));
    }
}
