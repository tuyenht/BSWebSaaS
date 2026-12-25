<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One walk over the website ids for a named job that may have to end in time, so that successive
 * runs reach every website. A fresh object per run.
 *
 * - Without minutes: every website in id order (Tenancy::siteIds()); the stored cursor is neither
 *   read nor written, so a hand run or a one-off always covers them all.
 * - With minutes: from the website after the stored cursor, round to the cursor again, each website
 *   at most once. The time is looked at before the next website is handed out, never during one, and
 *   at least one is handed out. The cursor moves as a website is handed out, so neither one the
 *   caller gave up on nor one that ends the whole process holds the turn: the next run starts after
 *   it and comes to it last. After a walk of them all the cursor is removed.
 */
final class SiteTurns
{
    /** The longest budget accepted: a year. */
    private const int MAX_MINUTES = 525_600;

    private int $done = 0;

    private bool $stoppedEarly = false;

    public function __construct(
        private readonly Tenancy $tenancy,
        private readonly string $job,
        private readonly ?int $minutes,
    ) {}

    /**
     * A command's --minutes option: null when not given (a bare `--minutes` reads the same: the
     * console passes no value for either), false when its value is not a whole number of minutes
     * from 1, which the command refuses rather than run without a limit.
     */
    public static function minutes(mixed $option): int|false|null
    {
        if ($option === null) {
            return null;
        }

        return filter_var($option, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_MINUTES]]);
    }

    public static function cursorKey(string $job): string
    {
        return "site-turns:{$job}";
    }

    /** @return Generator<int, int> */
    public function walk(): Generator
    {
        if ($this->minutes === null) {
            foreach ($this->tenancy->siteIds() as $siteId) {
                yield $siteId;
            }

            return;
        }

        $key = self::cursorKey($this->job);
        $deadline = now()->addMinutes($this->minutes);
        foreach ($this->from(Cast::int(Cache::get($key), 0)) as $siteId) {
            if ($this->done > 0 && now()->greaterThanOrEqualTo($deadline)) {
                $this->stoppedEarly = true;
                Log::info('Stopped on time; the other websites are left for the next run', ['job' => $this->job, 'sites' => $this->done]);

                return;
            }

            Cache::forever($key, $siteId);
            yield $siteId;
            $this->done++;
        }
        Cache::forget($key);
    }

    /** What a command's summary line ends with: empty unless websites were left for the next run. */
    public function note(): string
    {
        return $this->stoppedEarly ? ' Time was up: the other websites are left for the next run.' : '';
    }

    /** Whether the walk ended with websites still to visit. */
    public function stoppedEarly(): bool
    {
        return $this->stoppedEarly;
    }

    /**
     * Every website id once: those past the cursor first, then those up to it.
     *
     * @return Generator<int, int>
     */
    private function from(int $cursor): Generator
    {
        foreach ($this->tenancy->siteIds() as $siteId) {
            if ($siteId > $cursor) {
                yield $siteId;
            }
        }
        foreach ($this->tenancy->siteIds() as $siteId) {
            if ($siteId > $cursor) {
                return;
            }
            yield $siteId;
        }
    }
}
