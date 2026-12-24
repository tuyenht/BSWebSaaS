<?php

declare(strict_types=1);

namespace App\Modules\Signup\Models;

use App\Modules\Signup\Support\AbuseReportKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * GLOBAL table (D6): what a visitor reported about a free-trial website (migration 2142_01_01_000000).
 * The platform's data, never the website's: only the Signup module names the table, and nothing in a
 * website's admin may read it, so its owner never learns who reported. Written only through
 * Signup\Support\AbuseReports; never updated; deleted after 12 months (Signup\Console\PurgeAbuseReports).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $site_id
 * @property string $website_host
 * @property AbuseReportKind $kind
 * @property string|null $description
 * @property string|null $reporter_email
 * @property string $locale
 * @property bool $is_mailed
 * @property CarbonImmutable $created_at
 */
final class AbuseReport extends Model
{
    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'abuse_reports';

    /** @var list<string> */
    #[\Override]
    protected $guarded = ['*'];

    /** @var list<string> */
    #[\Override]
    protected $hidden = ['id', 'site_id'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'site_id' => 'integer',
            'kind' => AbuseReportKind::class,
            'is_mailed' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
