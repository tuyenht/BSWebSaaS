<?php

declare(strict_types=1);

namespace App\Modules\Import\Models;

use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One item of an old website (a page, a post, a file, a redirect) in one language, kept across imports:
 * what it became here (an entry, a file), the run that first brought it and the last one that looked
 * at it, and why it was skipped or failed. (site_id, item_kind, locale, source_key) is unique, so the
 * same item is never imported twice.
 *
 * source_key (SHA-256 of the normalised source address) and source_text_hash are bytea, which PDO
 * hands back as a stream: both stay hidden; write them with decode(?, 'hex') and compare them in SQL.
 * site_id → RLS.
 *
 * @property int $id
 * @property int $site_id
 * @property int|null $first_run_id
 * @property int|null $last_run_id
 * @property string $ulid
 * @property string $item_kind page | post | media | redirect
 * @property string $locale '' for a file: a file has no language
 * @property string $source_url
 * @property Carbon|null $source_published_at
 * @property int|null $entry_id
 * @property int|null $media_id
 * @property string $status created | skipped | failed
 * @property string|null $problem
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ImportItem extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

    #[\Override]
    protected $table = 'import_items';

    #[\Override]
    protected $guarded = ['id', 'site_id'];

    /** @var list<string> */
    #[\Override]
    protected $hidden = ['source_key', 'source_text_hash'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'first_run_id' => 'integer',
            'last_run_id' => 'integer',
            'entry_id' => 'integer',
            'media_id' => 'integer',
            'source_published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ImportRun, $this> */
    public function firstRun(): BelongsTo
    {
        return $this->belongsTo(ImportRun::class, 'first_run_id');
    }

    /** @return BelongsTo<ImportRun, $this> */
    public function lastRun(): BelongsTo
    {
        return $this->belongsTo(ImportRun::class, 'last_run_id');
    }
}
