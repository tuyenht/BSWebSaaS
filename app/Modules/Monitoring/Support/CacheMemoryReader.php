<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * How full the server behind the cache is, from its own INFO answer. It reads only, so it still
 * answers when the server is full and refuses writes.
 */
class CacheMemoryReader
{
    /**
     * Bytes used and the ceiling (0 = none); null when the server gave no readable answer.
     *
     * @return array{used: int, max: int}|null
     */
    public function read(): ?array
    {
        try {
            $connection = Cast::string(config('cache.stores.redis.connection'), 'cache');
            $info = Redis::connection($connection)->command('info', ['memory']);
        } catch (Throwable) {
            return null;
        }

        // phpredis answers flat, Predis under the section's name
        if (is_array($info) && is_array($info['Memory'] ?? null)) {
            $info = $info['Memory'];
        }

        if (! is_array($info) || ! is_numeric($info['used_memory'] ?? null) || ! is_numeric($info['maxmemory'] ?? null)) {
            return null;
        }

        return ['used' => (int) $info['used_memory'], 'max' => (int) $info['maxmemory']];
    }
}
