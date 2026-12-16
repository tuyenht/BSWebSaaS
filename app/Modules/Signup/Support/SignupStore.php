<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * The cache store every sign-up record lives in (config signup.store, blank = the default store): it
 * must be shared by every worker and must not evict entries early. Read per call, never kept.
 */
final class SignupStore
{
    public static function repository(): Repository
    {
        $store = config('signup.store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    /** A rate limiter counting in that store. */
    public static function limiter(): RateLimiter
    {
        return new RateLimiter(self::repository());
    }
}
