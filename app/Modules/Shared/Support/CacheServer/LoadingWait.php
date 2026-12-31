<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\CacheServer;

/**
 * The time one request or queued job may spend waiting for a cache server that is still reading its
 * data back after a restart. The time runs from the first refusal, whatever the number of commands and
 * connections, so nobody waits longer than the limit in all. Once it ran out, every later command of
 * the same request fails at once.
 *
 * Bound as scoped (SharedServiceProvider): Octane and the queue worker drop it between two requests or
 * jobs, so the next one has its own time.
 */
final class LoadingWait
{
    private const int FIRST_PAUSE_MICROSECONDS = 25_000;

    private const int LONGEST_PAUSE_MICROSECONDS = 200_000;

    /** When the server first refused (hrtime, nanoseconds). */
    private ?int $since = null;

    private int $pause = self::FIRST_PAUSE_MICROSECONDS;

    /** Pause before asking again; false, without a pause, when the time is over. */
    public function pause(float $limitSeconds): bool
    {
        $now = hrtime(true);
        $this->since ??= $now;
        $left = (int) ($limitSeconds * 1_000_000) - intdiv($now - $this->since, 1000);

        if ($left <= 0) {
            return false;
        }

        usleep(min($this->pause, $left));
        $this->pause = min($this->pause * 2, self::LONGEST_PAUSE_MICROSECONDS);

        return true;
    }
}
