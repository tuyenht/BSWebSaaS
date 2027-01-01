<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An earlier version of a website's header and footer, both as they were stored. Tenant table (site_id +
 * RLS). Written and read only through Admin\Support\Settings\ChromeVersions, which keeps the newest 20.
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property array<string, mixed> $header
 * @property array<string, mixed> $footer
 * @property int|null $saved_by
 * @property Carbon $saved_at
 * @property-read User|null $savedBy
 */
final class SiteChromeVersion extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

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
            'header' => 'array',
            'footer' => 'array',
            'saved_by' => 'integer',
            'saved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function savedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saved_by');
    }
}
