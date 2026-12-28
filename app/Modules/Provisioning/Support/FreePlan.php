<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Plan;
use RuntimeException;

/** The free trial plan on sale, which a signed-up customer and a website waiting for its first payment start on. */
final class FreePlan
{
    /** Its id, held on sale (a share lock) until the caller's transaction ends. */
    public static function lockedId(): int
    {
        $id = Plan::query()->where('is_free', true)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->sharedLock()->value('id');

        return $id === null ? throw new RuntimeException('No free trial plan is on sale: there is no plan to start on.') : Cast::int($id);
    }
}
