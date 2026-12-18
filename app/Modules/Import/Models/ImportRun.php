<?php

declare(strict_types=1);

namespace App\Modules\Import\Models;

use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One import call into a website: where the items came from (a WordPress REST API, a WXR file, a list
 * typed by hand), through which channel (MCP, the command line), who started it and what it did. The
 * ulid is its public reference; the bigint id never leaves the server. No updated_at: the counts and
 * finished_at are written once, when the run ends. site_id → RLS.
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property int|null $started_by_id
 * @property string $source_kind wp_rest | wxr | manual
 * @property string $channel mcp | cli
 * @property string|null $source_host
 * @property int $created_count
 * @property int $skipped_count
 * @property int $failed_count
 * @property Carbon|null $created_at
 * @property Carbon|null $finished_at
 */
final class ImportRun extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'import_runs';

    #[\Override]
    protected $guarded = ['id', 'site_id'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'started_by_id' => 'integer',
            'created_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
            'finished_at' => 'datetime',
        ];
    }
}
