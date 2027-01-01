<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use App\Modules\Media\Exceptions\DriveFileRefusedException;
use App\Modules\Shared\Support\WaitingPlaces;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * How many requests wait for the service of the files at the same moment: each holds a worker and a database
 * connection, and a few workers serve every website. Each also takes one of the places all long waits share
 * (WaitingPlaces), last. A place is a cache lock of its own, given back when the work ends, whatever its end;
 * one whose request was cut off comes back by itself after SECONDS.
 */
final readonly class ImportSlots
{
    public const int PER_MEMBER = 1;

    /** Of this kind alone. That pages are always served is the number all long waits share (WaitingPlaces::PLACES). */
    public const int ON_PLATFORM = 2;

    /** When a place comes back by itself: well past the longest a request may run (octane.max_execution_time). */
    private const int SECONDS = 60;

    /**
     * Runs $work in one of the member's places, one of the platform's and one of those all long waits share.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws DriveFileRefusedException busy, when one of them has none left
     */
    public function run(int $userId, callable $work): mixed
    {
        $held = [];
        try {
            $held[] = self::take('member:'.$userId, self::PER_MEMBER);
            $held[] = self::take('platform', self::ON_PLATFORM);
            $held[] = WaitingPlaces::take(self::SECONDS) ?? throw new DriveFileRefusedException(DriveFileRefusedException::BUSY);

            return $work();
        } finally {
            foreach ($held as $place) {
                try {
                    $place->release();
                } catch (Throwable $fault) {
                    report($fault); // it comes back by itself, and what the work gave stands
                }
            }
        }
    }

    private static function take(string $whose, int $places): Lock
    {
        for ($place = 0; $place < $places; $place++) {
            $lock = Cache::lock('media-pick-slot:'.$whose.':'.$place, self::SECONDS);
            if ($lock->get()) {
                return $lock;
            }
        }

        throw new DriveFileRefusedException(DriveFileRefusedException::BUSY);
    }
}
