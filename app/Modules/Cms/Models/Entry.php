<?php

namespace App\Modules\Cms\Models;

use App\Modules\Audit\Support\DateChangeAudit;
use App\Modules\Cms\Concerns\HasCategoryTaxonomies;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Support\DisplayDate;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Content entry (design.md §8). type ∈ {page, post}; the display layout/body lives
 * per-locale in entry_translations. Soft-deletable (Trash). RLS isolates by site;
 * deleted_at is an app-layer scope so Trash can withTrashed.
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property string $type
 * @property string $status
 * @property string|null $template_override
 * @property PageKind|null $page_kind what a page is («Loại trang»; pages only, null = a plain page): its layout follows it
 * @property int|null $cover_media_id
 * @property int|null $author_id
 * @property Carbon|null $published_at
 * @property Carbon|null $expires_at when it leaves the website by itself («Gỡ khỏi website lúc»); null = it stays
 * @property int $position
 * @property int $view_count
 * @property string|null $workflow_state the stage of the section's approval workflow, null until it joins one
 * @property int|null $assigned_to
 * @property int|null $scheduled_by who approved it, under an approval workflow, for its scheduled time (set only while status is `scheduled`)
 * @property array<string, mixed> $meta
 */
class Entry extends Model
{
    use BelongsToSite;
    use HasCategoryTaxonomies;
    use HasUlidColumn;
    use SoftDeletes;

    /** The audit action of a change to one of the dates a reader sees or that decide when it is public (DateChangeAudit). */
    public const string DATES_CHANGED = 'cms.entry.dates_changed';

    #[\Override]
    protected $guarded = [];

    /** Only posts count in their main category's total: the post list is where it is read. */
    public function countsInCategoryTotals(): bool
    {
        return $this->type === 'post';
    }

    #[\Override]
    protected static function booted(): void
    {
        // The cover photo (cover_media_id, or a glyph or address in `meta`) is the one part of `meta` the page
        // shows (the picture at the top, the share image, the Article image): a new one changes every
        // language's content. Nothing else in `meta` does. getOriginal() still holds the stored value at `saved`.
        static::saved(static function (Entry $entry): void {
            if (($entry->wasChanged('meta') || $entry->wasChanged('cover_media_id'))
                && ! EntryCover::same($entry->getOriginal('cover_media_id'), $entry->getOriginal('meta'), $entry->cover_media_id, $entry->meta)) {
                self::markContentChanged([$entry->id]);
            }
        });

        // The publish time, the end time and the day shown as published: each change leaves its
        // audit row in the same transaction, whichever road made it (DateChangeAudit).
        static::updated(static function (Entry $entry): void {
            $changes = [];
            foreach (['published_at', 'expires_at'] as $field) {
                if ($entry->wasChanged($field)) {
                    $changes[$field] = [$entry->getOriginal($field), $entry->getAttribute($field)];
                }
            }
            if ($entry->wasChanged('meta')) {
                $changes[DisplayDate::KEY] = [DisplayDate::of($entry->getOriginal('meta')), DisplayDate::of($entry->meta)];
            }
            if ($changes !== []) {
                app(DateChangeAudit::class)->record($entry, self::DATES_CHANGED, $changes, $entry->ulid);
            }
        });
    }

    /**
     * Mark that the main content of these entries changed, in every language (TracksContentChange),
     * in one statement in the caller's transaction. The site scope and RLS keep it to this site.
     *
     * @param  list<int>  $ids
     */
    public static function markContentChanged(array $ids): void
    {
        if ($ids !== []) {
            EntryTranslation::query()->whereIn('entry_id', $ids)->update(['content_changed_at' => now()]);
        }
    }

    /**
     * @return HasMany<EntryTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(EntryTranslation::class);
    }

    /**
     * Revision history, every locale (design.md §8). Read it through Cms\Queries\EntryRevisions,
     * which pages by keyset and never loads the snapshot column into a list.
     *
     * @return HasMany<EntryRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(EntryRevision::class);
    }

    /**
     * The pending change to this entry's live content, if one is open (at most one per entry).
     *
     * @return HasOne<EntryDraft, $this>
     */
    public function draft(): HasOne
    {
        return $this->hasOne(EntryDraft::class);
    }

    /**
     * The facts of the official document this post carries (a post of the «Văn bản» section), if any:
     * number, day issued, day in force, issuer, status. Written through SaveLegalDocument.
     *
     * @return HasOne<LegalDocumentDetail, $this>
     */
    public function legalDocument(): HasOne
    {
        return $this->hasOne(LegalDocumentDetail::class, 'entry_id');
    }

    /**
     * The user who created the entry (the list's "Người tạo" column). A soft reference —
     * author_id is nullable (SET NULL if the user is removed), so this can be null.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * The parent page (self-referential; null at the top level). Drives a page's nested URL
     * path and the parent/child grouping in the admin list.
     *
     * @return BelongsTo<Entry, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'parent_id');
    }

    /**
     * Canonical routes (one per locale). Lets callers link an entry without recomposing
     * its path (the post-list components read the stored path).
     *
     * @return HasMany<SiteRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(SiteRoute::class);
    }

    /**
     * @return BelongsToMany<Taxonomy, $this>
     */
    public function taxonomies(): BelongsToMany
    {
        return $this->belongsToMany(Taxonomy::class, 'entry_taxonomies')
            ->withPivot('position')
            ->orderByPivot('position');
    }

    /**
     * The entry's sector terms only (the `sector` vocabulary) — eager-loadable for a card
     * badge without pulling every category. A project carries one; ordered by pivot position.
     *
     * @return BelongsToMany<Taxonomy, $this>
     */
    public function sectors(): BelongsToMany
    {
        return $this->belongsToMany(Taxonomy::class, 'entry_taxonomies')
            ->where('taxonomies.vocabulary', 'sector')
            ->withPivot('position')
            ->orderByPivot('position');
    }

    /**
     * Approved under an approval workflow to go live at published_at (ApproveEntryForLater): it goes live
     * as it was approved, so nothing writes to it until «Hủy hẹn giờ» puts it back to waiting. What a write asks
     * is SaveEntryDraft::scheduleLock(), which covers a post scheduled without an approval too.
     */
    public function approvedForLater(): bool
    {
        return $this->status === 'scheduled' && $this->scheduled_by !== null;
    }

    public function translationFor(string $locale): ?EntryTranslation
    {
        // Use the eager-loaded relation when present (avoids an N+1 in any caller that
        // already loaded translations); otherwise query the single locale.
        if ($this->relationLoaded('translations')) {
            return $this->translations->firstWhere('locale', $locale);
        }

        return $this->translations()->where('locale', $locale)->first();
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
            'position' => 'integer',
            'author_id' => 'integer',
            'scheduled_by' => 'integer',
            'view_count' => 'integer',
            'meta' => 'array',
            'page_kind' => PageKind::class,
        ];
    }
}
