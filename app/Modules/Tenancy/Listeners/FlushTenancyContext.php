<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Listeners;

use App\Modules\Tenancy\Context\CurrentSite;

/**
 * Defense layer #3 (design.md §5): explicitly clear the "current site" singleton at
 * the end of every Octane request/task/tick — belt-and-suspenders on top of the
 * scoped binding's automatic flush, so request A never leaks into request B. Resolved when it runs:
 * Octane builds this listener from the base application, whose CurrentSite is not the request's.
 */
final class FlushTenancyContext
{
    public function handle(): void
    {
        app(CurrentSite::class)->clear();
    }
}
