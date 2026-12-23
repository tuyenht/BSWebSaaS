<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Redis;

/**
 * The one pace of every purge by host name, shared by all queue workers: a bucket of tokens in
 * Valkey, one token a Cloudflare call. It refills by one every `purge_pace_seconds` and holds at
 * most `purge_burst`, so a quiet platform purges an edit at once and a busy one stays inside the
 * zone's rate. A pace of 0 means no limit (a paid plan's rate is far above what is sent).
 */
final class EdgePurgePace
{
    public const string KEY = 'edge_purge:pace';

    /** KEYS[1] the bucket. ARGV: now (ms), ms per token, size, tokens asked, tokens to leave. Returns 0 when granted, else the ms until it would be. */
    private const string SCRIPT = <<<'LUA'
        local now = tonumber(ARGV[1])
        local per = tonumber(ARGV[2])
        local size = tonumber(ARGV[3])
        local asked = tonumber(ARGV[4])
        local leave = tonumber(ARGV[5])
        local bucket = redis.call('HMGET', KEYS[1], 'tokens', 'at')
        local tokens = tonumber(bucket[1]) or size
        local at = tonumber(bucket[2]) or now
        tokens = math.min(size, tokens + math.max(0, now - at) / per)
        local wait = 0
        if tokens - asked >= leave then
            tokens = tokens - asked
        else
            wait = math.ceil((asked + leave - tokens) * per)
        end
        redis.call('HSET', KEYS[1], 'tokens', tostring(tokens), 'at', ARGV[1])
        redis.call('PEXPIRE', KEYS[1], math.ceil(size * per) + 1000)
        return wait
        LUA;

    /**
     * Ask for tokens, keeping $leave of them for others. 0 when they are taken; otherwise the
     * milliseconds until they could be. A call for more than the bucket holds asks for all of it,
     * and what is left for others never makes a request impossible.
     */
    public function take(int $tokens = 1, int $leave = 0): int
    {
        $per = max(0, Cast::int(config('storefront.edge_cache.purge_pace_seconds'), 15)) * 1000;
        if ($per === 0) {
            return 0;
        }
        $size = max(1, Cast::int(config('storefront.edge_cache.purge_burst'), 20));
        $tokens = max(1, min($tokens, $size));
        $leave = max(0, min($leave, $size - $tokens));

        return Cast::int(Redis::eval(self::SCRIPT, 1, self::KEY, (int) now()->getTimestampMs(), $per, $size, $tokens, $leave));
    }
}
