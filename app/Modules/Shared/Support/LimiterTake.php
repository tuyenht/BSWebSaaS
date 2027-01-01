<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Takes one place on a RateLimiter counter: counted first, then compared, so that of two requests at the
 * same moment only the one within the number passes. Asking first and counting after lets both pass.
 *
 * The look before it frees a full counter whose window is over, and leaves one that is full as it is. In the
 * instant a counter is new, the framework may write its first count over those added at that same moment: a
 * few more than the number can pass then, never without end.
 */
final class LimiterTake
{
    /** True when this request is within $max for the $seconds that began with the counter's first count. */
    public static function one(string $key, int $max, int $seconds): bool
    {
        return ! RateLimiter::tooManyAttempts($key, $max) && RateLimiter::hit($key, $seconds) <= $max;
    }
}
