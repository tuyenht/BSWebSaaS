<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * How many page views a website had on its own calendar `day` (`page_view_daily`): the views of its
 * pages, posts, category pages, post and product lists, tag pages and products, as the page-view beacons
 * report them (RecordEntryView, RecordPageView); not a missing page, a search's results, a preview or the
 * admin. Tenant table (site_id + RLS). Written
 * only by `page-views:flush` (one upsert per website and run); the last KEEP_DAYS days are kept
 * (`page-views:prune`). This table holds no visitor data and not which page was seen; beside it, a view of
 * a page or post adds to that entry's running total (entries.view_count) and VisitorLimit counts an
 * address for one minute. The number is indicative: a view is lost when Valkey is down, and one sender
 * can add to it within the visitor limit, so nothing may be billed by it.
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

    /** The most `views` can hold (a PostgreSQL integer): a day's count stops there. */
    public const int MAX_VIEWS = 2_147_483_647;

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
