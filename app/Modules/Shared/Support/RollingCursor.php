<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Cache;

/**
 * A check that takes a fixed number of rows per run and goes on where the last run stopped, so
 * successive runs reach every row. The position (the last id read, 0: the start) is kept in the
 * cache store under the caller's key.
 */
final class RollingCursor
{
    /**
     * Check the next $count rows after the stored cursor, $chunk at a time, and move the cursor on;
     * past the last row the cursor goes back to the start for the next run. It starts again from the
     * first row in this same run only when the stored cursor was already past the last one, so a run
     * never checks a row twice.
     *
     * @param  callable(int, int): array{0: int, 1: int}  $step  (after id, limit) => [rows read, last id read]
     */
    public static function roll(string $key, int $count, int $chunk, callable $step): void
    {
        $after = Cast::int(Cache::get($key), 0);
        $readThisRun = 0;
        while ($count > 0) {
            $limit = min($chunk, $count);
            [$read, $last] = $step($after, $limit);
            $count -= $read;
            $readThisRun += $read;
            if ($read < $limit) {
                if ($read === 0 && $readThisRun === 0 && $after > 0) {
                    $after = 0;   // the stored cursor was past the last row: start again now

                    continue;
                }
                $after = 0;   // past the last row: the next run starts from the first one

                break;
            }
            $after = $last;
        }
        Cache::forever($key, $after);
    }
}
