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
 * One file a website takes its own content out with («Xuất dữ liệu»). Tenant table (site_id + RLS).
 * queued → running → ready → expired, or failed from any of the first two. At most one a website a
 * calendar day (its own time zone) that has not failed: the unique index holds it. Addressed outside
 * by its ulid only (D2); `storage_key` never leaves the server.
 *
 * @property int $id
 * @property int $site_id
 * @property string $ulid
 * @property string $scope
 * @property string $format
 * @property string $status
 * @property int|null $requested_by null once the asker's account is gone
 * @property string $locale the language of the README and of the mail
 * @property string $day the calendar day of the press, in the website's time zone (Y-m-d)
 * @property string|null $storage_key written before the upload, so a failed row may still name an object
 * @property int|null $bytes
 * @property array<string, int>|null $counts items by kind
 * @property string|null $error_code why it failed: a code the screen has a sentence for
 * @property Carbon $requested_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $expires_at when the file stops being offered
 */
final class SiteExport extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

    public const string CONTENT = 'content';

    /** Tables, the long text of every item as HTML files, and the list of picture addresses. */
    public const string ARCHIVE = 'archive';

    /** The tables only. */
    public const string CSV = 'csv';

    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    public const string EXPIRED = 'expired';

    #[\Override]
    protected $guarded = [];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'requested_by' => 'integer',
            'bytes' => 'integer',
            'counts' => 'array',
            'requested_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** Whether it still waits for its job or is being written. */
    public function isActive(): bool
    {
        return $this->status === self::QUEUED || $this->status === self::RUNNING;
    }

    /** Whether its file is offered now: ready, and its time not over, swept or not. */
    public function isDownloadable(): bool
    {
        return $this->status === self::READY && $this->storage_key !== null && $this->expires_at?->isFuture() === true;
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
