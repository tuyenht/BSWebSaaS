<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One person with one page, post or product open in its editor (edit_sessions). Written and read
 * through EditPresence only; `presence:purge` deletes what is left behind.
 *
 * @property int $id
 * @property int $site_id
 * @property int|null $entry_id
 * @property int|null $product_id
 * @property int $user_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $seen_at
 */
final class EditSession extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'edit_sessions';

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'seen_at' => 'immutable_datetime',
        ];
    }
}
