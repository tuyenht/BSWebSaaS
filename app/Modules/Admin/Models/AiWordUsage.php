<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A website's AI words used in one month (its own time zone): the count behind its monthly AI word
 * quota. Tenant table (site_id + RLS). Written only by the atomic upsert of
 * Admin\Support\Ai\AiWordQuota::charge() and its atomic decrement refund(), read here; the app
 * holds no DELETE right on the table.
 *
 * @property int $id
 * @property int $site_id
 * @property Carbon $period the first day of the month
 * @property int $words_used
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiWordUsage extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'ai_word_usage';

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
            'words_used' => 'integer',
        ];
    }
}
