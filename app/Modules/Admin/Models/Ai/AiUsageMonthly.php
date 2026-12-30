<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A subscription's AI month: cost, attempts, and per book what was used and what is held — pooled for
 * every website of the customer (owner 06/12/2026). Platform table (D6, keyed by tenant_id): the app
 * only reads it; every write goes through the ai_usage_* functions (Admin\Support\Ai\AiUsageLedger).
 * A website screen reading it must name its own tenant. The platform's own calls have one row per month
 * with no tenant: cost and calls only, never units (ai_usage_settle_platform()).
 *
 * @property int $id
 * @property int|null $tenant_id null: the platform's own month
 * @property Carbon $period
 * @property int $cost_micro_usd
 * @property int $calls
 * @property int $words_used
 * @property int $words_held
 * @property int $images_used
 * @property int $images_held
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiUsageMonthly extends Model
{
    #[\Override]
    protected $table = 'ai_usage_monthly';

    #[\Override]
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'period' => 'date',
            'cost_micro_usd' => 'integer',
            'calls' => 'integer',
            'words_used' => 'integer',
            'words_held' => 'integer',
            'images_used' => 'integer',
            'images_held' => 'integer',
        ];
    }
}
