<?php

declare(strict_types=1);

namespace App\Modules\Forms\Models;

use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One file a visitor sent with a lead («Tệp đính kèm»). Tenant table (site_id + RLS). Written only
 * by StoreLeadFile; a `stored` row's object sits on the private lead-files disk under storage_key
 * (LeadFileStorage), a `rejected` row has none. A file leaves its lead (form_submission_id turns NULL)
 * when the lead goes (ON DELETE SET NULL), when its own keeping period has ended (forms:sweep-files) or
 * when a member deletes it alone (DeleteLeadFile); forms:sweep-files then deletes the object, then the
 * row. From the moment `delete_after` is reached a member no longer sees or takes the file, swept or not:
 * every read for a screen goes through FormSubmission::files() or unexpired(). Addressed outside by its
 * ulid only (D2). A refused CV has a period like a kept one: its row holds its sender's file name.
 *
 * @property int $id
 * @property int $site_id
 * @property string $ulid
 * @property int|null $form_submission_id null once it has left its lead: waiting for the sweeper
 * @property string $field_key
 * @property string $original_name
 * @property string|null $mime
 * @property int $size_bytes
 * @property string|null $storage_key
 * @property string $status
 * @property int|null $keep_months the keeping period, never longer than its sender was told (a CV only), with delete_after; never changed
 * @property Carbon|null $delete_after when that period ends; null: kept as long as its lead
 */
final class FormSubmissionFile extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

    public const string STORED = 'stored';

    public const string REJECTED = 'rejected';

    #[\Override]
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'form_submission_id' => 'integer',
            'keep_months' => 'integer',
            'delete_after' => 'datetime',
        ];
    }

    /**
     * Files whose keeping period has not ended (or that have none and stay as long as their lead).
     *
     * @param  Builder<FormSubmissionFile>  $query
     */
    public function scopeUnexpired(Builder $query, ?DateTimeInterface $at = null): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('delete_after')->orWhere('delete_after', '>', $at ?? now()));
    }

    /** @return BelongsTo<FormSubmission, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(FormSubmission::class, 'form_submission_id');
    }
}
