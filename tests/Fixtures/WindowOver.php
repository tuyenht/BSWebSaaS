<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Override;

/**
 * The window of a counter ends between the count of the request under test and its giving back, and another
 * request is the first one of the new window: that one is not to be taken off.
 */
final class WindowOver extends CacheRateLimiter
{
    private bool $over = false;

    /** @param  Closure(): void  $then */
    private function __construct(private readonly string $watched, private readonly Closure $then)
    {
        $limiter = config('cache.limiter');
        parent::__construct(Cache::store(is_string($limiter) ? $limiter : null));
    }

    /** The window of $seconds is over, and another request counts once on $key in the new one. */
    public static function now(string $key, int $seconds = 3600): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds + 1));
        RateLimiter::increment($key, $seconds);
    }

    /**
     * At the first query, or the first one that holds $sql, after $key was counted. Returns what tells whether it came to that.
     *
     * @return Closure(): bool
     */
    public static function atQuery(string $key, int $seconds = 3600, string $sql = ''): Closure
    {
        $over = false;
        DB::listen(static function (QueryExecuted $query) use (&$over, $key, $seconds, $sql): void {
            if (! $over && str_contains($query->sql, $sql) && RateLimiter::attempts($key) > 0) {
                $over = true;
                self::now($key, $seconds);
            }
        });

        return static function () use (&$over): bool {
            return $over;
        };
    }

    /**
     * Right before the request under test counts on $last: the window of $key is over, and $last has no place left in its new one.
     */
    public static function beforeCounting(string $last, int $max, string $key, int $seconds = 3600): void
    {
        RateLimiter::swap(new self($last, static function () use ($last, $max, $key, $seconds): void {
            self::now($key, $seconds);
            RateLimiter::increment($last, $seconds, $max);
        }));
    }

    #[Override]
    public function increment($key, $decaySeconds = 60, $amount = 1): int
    {
        if ($key === $this->watched && ! $this->over) {
            $this->over = true;
            ($this->then)();
        }

        return parent::increment($key, $decaySeconds, $amount);
    }
}
