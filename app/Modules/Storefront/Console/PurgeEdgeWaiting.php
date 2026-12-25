<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Console;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Storefront\EdgeCache\EdgePurgeAlarm;
use App\Modules\Storefront\EdgeCache\EdgePurgeLine;
use App\Modules\Storefront\EdgeCache\NullEdgeCache;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use Illuminate\Console\Command;

/**
 * The every-minute safety net of the purge line: when something waits, queue PurgeEdgeLine (dropped
 * by its lock while one is already queued) and raise the alarm for what has waited too long. With
 * no edge configured it does nothing.
 */
final class PurgeEdgeWaiting extends Command
{
    protected $signature = 'storefront:purge-edge-waiting';

    protected $description = 'Queue the purge of what still waits for the edge cache';

    public function handle(EdgeCache $edge, EdgePurgeLine $line, EdgePurgeAlarm $alarm): int
    {
        if (! $edge instanceof NullEdgeCache && $line->waiting()) {
            PurgeEdgeLine::dispatch();
            $alarm->check();
        }

        return self::SUCCESS;
    }
}
