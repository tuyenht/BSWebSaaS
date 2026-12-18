<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Support\EntrySearchWords;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The facts of an official document a post of the «Văn bản» section carries (legal_document_details,
 * one row per post): number, day issued, day in force, issuer and whether it is still in force. Written
 * only through SaveLegalDocument, which locks the post first and takes site_id from it. The number, the
 * day issued and the issuer are null while a draft is not finished.
 *
 * Its number is part of the post's search words in every language (EntrySearchWords): a row created,
 * a number changed or a row deleted writes them again in the same transaction. A post purged from the
 * Trash takes its row along (CASCADE), and its words with it.
 *
 * @property int $entry_id
 * @property int $site_id
 * @property string|null $doc_number
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $effective_on
 * @property string|null $issuer
 * @property LegalDocumentValidity $validity
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class LegalDocumentDetail extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'legal_document_details';

    #[\Override]
    protected $primaryKey = 'entry_id';

    #[\Override]
    public $incrementing = false;

    /** site_id is not mass-assignable: the writer sets it from the locked post. */
    #[\Override]
    protected $fillable = ['entry_id', 'doc_number', 'issued_on', 'effective_on', 'issuer', 'validity'];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'issued_on' => 'immutable_date',
            'effective_on' => 'immutable_date',
            'validity' => LegalDocumentValidity::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    #[\Override]
    protected static function booted(): void
    {
        static::saved(static function (self $row): void {
            if ($row->wasRecentlyCreated || $row->wasChanged('doc_number')) {
                EntrySearchWords::sync($row->site_id, $row->entry_id);
            }
        });
        static::deleted(static function (self $row): void {
            EntrySearchWords::sync($row->site_id, $row->entry_id);
        });
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    /** The year the document was issued (the year of the duplicate key); null while the day is not set. */
    public function year(): ?int
    {
        return $this->issued_on === null ? null : (int) $this->issued_on->format('Y');
    }

    /**
     * «Chưa có hiệu lực»: the day the document takes effect is still to come, in the website's time zone.
     * Worked out when it is read, never stored, so it ends by itself at midnight there.
     */
    public function notYetInForce(): bool
    {
        return $this->effective_on !== null && $this->effective_on->toDateString() > app(SiteTime::class)->now()->toDateString();
    }

    /** The day the document takes effect: the one set, else the day it was issued (null: neither is set). */
    public function inForceFrom(): ?CarbonImmutable
    {
        return $this->effective_on ?? $this->issued_on;
    }
}
