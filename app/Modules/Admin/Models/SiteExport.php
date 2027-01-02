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
 * One time a website takes its own data out («Xuất dữ liệu»): its content, its library of pictures, or both.
 * Tenant table (site_id + RLS). queued → running → ready → expired, or failed from any of the first two; one
 * with pictures may be several files, and goes back to queued after each but the last. At most one a website a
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
 * @property string|null $storage_key of its first file (SiteExportStorage::ofFile() names the others), written
 *                                    before the upload, so a failed row may still name an object
 * @property int|null $bytes of all its files together
 * @property array<string, int>|null $counts items by kind
 * @property int|null $next_media_id the last picture already packed, the next file begins after it
 * @property int|null $last_media_id the last picture the library held when the first file was begun
 * @property list<array{bytes: int, pictures: int}>|null $files its finished files in order; null for one of the content
 * @property int $attempt which try of the file after those it waits for, or is at
 * @property int $unanswered pictures in a row, up to the last one packed, the store gave no answer for
 * @property string|null $error_code why it failed: a code the screen has a sentence for
 * @property Carbon $requested_at
 * @property Carbon|null $started_at
 * @property Carbon|null $worked_at the last sign of work
 * @property Carbon|null $finished_at
 * @property Carbon|null $expires_at when the file stops being offered
 */
final class SiteExport extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

    /** Pages, posts, products and categories. */
    public const string CONTENT = 'content';

    /** The library of pictures only. */
    public const string MEDIA = 'media';

    /** The content and the library. */
    public const string SITE = 'site';

    /** @var list<string> */
    public const array SCOPES = [self::CONTENT, self::MEDIA, self::SITE];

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
            'next_media_id' => 'integer',
            'last_media_id' => 'integer',
            'files' => 'array',
            'attempt' => 'integer',
            'unanswered' => 'integer',
            'requested_at' => 'datetime',
            'started_at' => 'datetime',
            'worked_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** Whether it still waits for its job or is being written. */
    public function isActive(): bool
    {
        return $this->status === self::QUEUED || $this->status === self::RUNNING;
    }

    /** How many of its files are finished, as `files` says (none for one of the content). */
    public function finishedFiles(): int
    {
        return count($this->files ?? []);
    }

    /** Whether it stands at try $attempt of file $file: nothing later was made or queued of it. */
    public function isAt(int $file, int $attempt): bool
    {
        return $this->finishedFiles() === $file - 1 && $this->attempt === $attempt;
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
