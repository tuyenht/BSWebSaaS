<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

/**
 * The one pace of every purge by host name, shared by all queue workers: a bucket of tokens in
 * Valkey, one token for each Cloudflare call of up to 100 names. It refills by one every
 * `purge_pace_seconds` and holds at most `purge_burst`, so a quiet platform purges an edit at once
 * and a busy one stays inside the rate Cloudflare allows the account. A pace of 0 means no limit (a paid plan's rate is far
 * above what is sent).
 */
final class EdgePurgePace
{
    public const string KEY = 'edge_purge:pace';

    /** Tokens that what can wait (a sweep, names the edge refused before) leaves for the websites' own edits. */
    public const int LEAVE = 5;

    /** The wait answered when Valkey does not run the script (ms). */
    private const int UNKNOWN_MS = 30_000;

    /** KEYS[1] the bucket. ARGV: now (ms), ms per token, size, tokens to leave. Returns 0 when granted, else the ms until it would be. */
    private const string SCRIPT = <<<'LUA'
        local now = tonumber(ARGV[1])
        local per = tonumber(ARGV[2])
        local size = tonumber(ARGV[3])
        local needed = 1 + tonumber(ARGV[4])
        local bucket = redis.call('HMGET', KEYS[1], 'tokens', 'at')
        local tokens = tonumber(bucket[1]) or size
        local at = tonumber(bucket[2]) or now
        tokens = math.min(size, tokens + math.max(0, now - at) / per)
        local wait = 0
        if tokens >= needed then
            tokens = tokens - 1
        else
            wait = math.ceil((needed - tokens) * per)
        end
        redis.call('HSET', KEYS[1], 'tokens', tostring(tokens), 'at', ARGV[1])
        redis.call('PEXPIRE', KEYS[1], math.ceil(size * per) + 1000)
        return wait
        LUA;

    /**
     * Ask for the token of one call, keeping $leave of them for others (never so many that a full
     * bucket would refuse). 0 when it is taken; otherwise the milliseconds until it could be. When
     * Valkey cannot answer, the fault is reported and the answer is a short wait, never a grant.
     */
    public function take(int $leave = 0): int
    {
        $per = max(0, Cast::int(config('storefront.edge_cache.purge_pace_seconds'), 15)) * 1000;
        if ($per === 0) {
            return 0;
        }
        $size = max(1, Cast::int(config('storefront.edge_cache.purge_burst'), 20));
        $leave = max(0, min($leave, $size - 1));

        try {
            $wait = Redis::eval(self::SCRIPT, 1, self::KEY, (int) now()->getTimestampMs(), $per, $size, $leave);
            // phpredis answers false for a script Valkey refused (out of memory, a key of the wrong kind)
            if (! is_int($wait)) {
                throw new RuntimeException('Valkey refused the script of the edge purge pace.');
            }

            return $wait;
        } catch (Throwable $e) {
            report($e);

            return self::UNKNOWN_MS;
        }
    }
}
