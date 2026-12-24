<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * How many page views a website had on its own calendar `day` (`page_view_daily`). Tenant table
 * (site_id + RLS). Written only by `page-views:flush` (one upsert per website and run); the last
 * KEEP_DAYS days are kept (`page-views:prune`). Holds no visitor data. The number is indicative:
 * a view is lost when Valkey is down, so nothing may be billed by it.
 *
 * @property int $id
 * @property int $site_id
 * @property CarbonImmutable $day
 * @property int $views
 * @property CarbonImmutable $updated_at
 */
final class PageViewDaily extends Model
{
    use BelongsToSite;

    /** Days kept, the website's own today included. */
    public const int KEEP_DAYS = 400;

    public const CREATED_AT = null;

    #[\Override]
    protected $table = 'page_view_daily';

    #[\Override]
    protected $guarded = ['id', 'site_id'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return ['day' => 'immutable_date', 'views' => 'integer', 'updated_at' => 'immutable_datetime'];
    }
}
