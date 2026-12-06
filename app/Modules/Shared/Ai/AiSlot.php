<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One running part of an AI job (AiGateway::acquire()): the website's slot it holds (its index among
 * the website's `concurrent` ones) and the platform's, as cache locks, and the units it holds against
 * the website's book while it runs (AiGateway::reserve(), a cache value that expires with the locks).
 * Released once, by the caller: at once when the part fails, after the request commits when it wrote
 * (so its hold covers the charge until other requests can see it). A release that fails (the cache store down) is reported
 * and left to the locks' own expiry, so it never turns a finished part into an error that rolls it back.
 */
final class AiSlot
{
    private bool $released = false;

    /** @param  list<Lock>  $locks */
    public function __construct(
        public readonly AiTask $task,
        public readonly int $siteId,
        public readonly int $index,
        private readonly array $locks,
    ) {}

    /** The cache key of the units the part in the website's slot $index holds. */
    public static function holdKey(AiTask $task, int $siteId, int $index): string
    {
        return 'ai-'.$task->value.':hold:'.$siteId.':'.$index;
    }

    /** Let the hold and the locks go (once). */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        try {
            Cache::forget(self::holdKey($this->task, $this->siteId, $this->index));
        } catch (Throwable $e) {
            report($e);
        }
        self::releaseAll($this->locks);
    }

    /** @param  list<Lock>  $locks */
    public static function releaseAll(array $locks): void
    {
        foreach ($locks as $lock) {
            try {
                $lock->release();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
