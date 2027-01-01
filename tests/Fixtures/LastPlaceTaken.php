<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Override;

/**
 * A rate limiter on which another request takes the last place of one counter right after the request under
 * test has seen it free: what happens when the two arrive at the same moment.
 */
final class LastPlaceTaken extends CacheRateLimiter
{
    private bool $taken = false;

    private function __construct(private readonly string $watched, private readonly int $seconds)
    {
        $limiter = config('cache.limiter');
        parent::__construct(Cache::store(is_string($limiter) ? $limiter : null));
    }

    /** Leaves one place free on $key, to be taken by the other request. */
    public static function on(string $key, int $max, int $seconds = 3600): void
    {
        if ($max > 1) {
            RateLimiter::increment($key, $seconds, $max - 1);
        }
        RateLimiter::swap(new self($key, $seconds));
    }

    #[Override]
    public function tooManyAttempts($key, $maxAttempts): bool
    {
        $full = parent::tooManyAttempts($key, $maxAttempts);
        if ($key === $this->watched && ! $this->taken) {
            $this->taken = true;
            $this->hit($key, $this->seconds);
        }

        return $full;
    }
}
