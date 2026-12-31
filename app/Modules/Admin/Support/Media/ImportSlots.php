<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use App\Modules\Media\Exceptions\DriveFileRefusedException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * How many chosen files are fetched at the same moment: each holds a worker and a database connection while
 * it downloads. A place is a cache lock of its own, given back when the work ends, whatever its end; one whose
 * request was cut off comes back by itself after SECONDS.
 */
final readonly class ImportSlots
{
    public const int PER_MEMBER = 2;

    public const int ON_PLATFORM = 6;

    /** When a place comes back by itself: well past the longest a request may run (octane.max_execution_time). */
    private const int SECONDS = 60;

    /**
     * Runs $work in one of the member's places and one of the platform's.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws DriveFileRefusedException busy, when either has none left
     */
    public function run(int $userId, callable $work): mixed
    {
        $held = [];
        try {
            $held[] = self::take('member:'.$userId, self::PER_MEMBER);
            $held[] = self::take('platform', self::ON_PLATFORM);

            return $work();
        } finally {
            foreach ($held as $place) {
                $place->release();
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
