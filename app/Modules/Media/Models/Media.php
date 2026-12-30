<?php

namespace App\Modules\Media\Models;

use App\Modules\Media\Services\PdfPages;
use App\Modules\Media\Support\SvgIconCheck;
use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * A media master (design.md §16 / ADR-17). Tenant table (site_id + RLS); BelongsToSite auto-scopes
 * + stamps site_id. storage_key (content-hash) is the source of truth — the public URL is derived
 * by MediaUrlResolver, never stored. alt/title are per-locale JSONB. Soft-deleted (Thùng rác).
 *
 * @property int $site_id
 * @property string $ulid
 * @property string $collection
 * @property string|null $slug
 * @property string $hash
 * @property string $storage_key
 * @property string $disk
 * @property string $mime
 * @property int $size
 * @property int|null $width
 * @property int|null $height
 * @property string|null $original_filename
 * @property int|null $folder_id
 * @property int|null $created_by
 * @property int|null $deleted_by
 * @property int $position
 * @property array<string, string> $alt
 * @property array<string, string> $title
 * @property array<array-key, mixed> $meta
 */
final class Media extends Model
{
    use BelongsToSite;
    use HasUlidColumn;
    use SoftDeletes;

    /**
     * The longest alt text (one locale) an admin may save: the design's SEO hard cap for alt,
     * BSSEO.hardCap('alt') = round(150 × 1.25) — 150 is the recommended length, 25% over it the
     * point where screen readers and search snippets cut it off.
     */
    public const int ALT_MAX_LENGTH = 188;

    /**
     * The recommended alt length the cap above is built from: past it the drawer's «n/188» counter
     * turns to the warning colour (design board 12 draws the warning above 150).
     */
    public const int ALT_RECOMMENDED_LENGTH = 150;

    /** The longest picture title (one locale) an admin may save (design board 12 «Tiêu đề ảnh»). */
    public const int TITLE_MAX_LENGTH = 120;

    /** Sniffed mime → the extension label the library groups/badges by ("Định dạng" filter). */
    public const array MIME_EXT_LABELS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'audio/mpeg' => 'mp3',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];

    /** Explicit so the irregular plural of "Media" never surprises the table name. */
    #[\Override]
    protected $table = 'media';

    #[\Override]
    protected $guarded = [];

    /**
     * Set by TrashMedia and PurgeMedia on a row their own look (taken under its row lock) found not to
     * be a brand image (nor, on its way to the Trash, a published document's file), so MediaObserver's
     * last check does not ask again for each file. Never stored; the observer uses it once (BrandMediaIds,
     * PublishedFiles).
     */
    private bool $brandImageCleared = false;

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'alt' => 'array',
            'title' => 'array',
            'meta' => 'array',
        ];
    }

    /**
     * Sends the file to the Trash and records who did, in the same UPDATE as deleted_at (the
     * framework's soft delete writes only its timestamps): someone allowed to delete only their
     * own uploads takes back out only what they put in. No signed-in user (a queued job, the
     * console) records no one.
     */
    protected function runSoftDelete(): void
    {
        $query = $this->setKeysForSaveQuery($this->newModelQuery());
        $time = $this->freshTimestamp();
        $by = Auth::id();
        $deletedAt = (string) $this->getDeletedAtColumn();
        $columns = [$deletedAt => $this->fromDateTime($time), 'deleted_by' => $by];
        $this->{$deletedAt} = $time;
        $this->deleted_by = is_int($by) ? $by : null;
        $updatedAt = $this->getUpdatedAtColumn();
        if ($this->usesTimestamps() && $updatedAt !== null) {
            $this->{$updatedAt} = $time;
            $columns[$updatedAt] = $this->fromDateTime($time);
        }
        $query->update($columns);
        $this->syncOriginalAttributes(array_keys($columns));
        $this->fireModelEvent('trashed', false);
    }

    #[\Override]
    protected static function booted(): void
    {
        // back out of the Trash: no one deleted it any more
        self::restoring(function (Media $media): void {
            $media->deleted_by = null;
        });
    }

    /** Marks this row as looked at and found not to be one of the website's brand images. */
    public function clearAsNotBrandImage(): void
    {
        $this->brandImageCleared = true;
    }

    /** Whether a chokepoint cleared this row (clearAsNotBrandImage), forgetting it: one delete per mark. */
    public function takeBrandImageClearance(): bool
    {
        $cleared = $this->brandImageCleared;
        $this->brandImageCleared = false;

        return $cleared;
    }

    /**
     * The pictures any screen may use: every image but an SVG. An SVG enters the library only as the
     * icon of a contact channel, which its own screen uploads and names; a share image, an email's
     * logo or a cover needs a picture every reader can draw.
     *
     * @param  Builder<Media>  $query
     */
    public function scopePictures(Builder $query): void
    {
        $query->where('mime', 'like', 'image/%')->where('mime', '<>', SvgIconCheck::MIME);
    }

    /**
     * Every file but an SVG icon: what the shared picker of the other screens lists and takes.
     *
     * @param  Builder<Media>  $query
     */
    public function scopeChoosable(Builder $query): void
    {
        $query->where('mime', '<>', SvgIconCheck::MIME);
    }

    /**
     * Every soft attachment of this master (a mediable points back via media_id).
     *
     * @return HasMany<Mediable, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Mediable::class);
    }

    /**
     * The library folder this master lives in (null = the root "Tất cả ảnh" view).
     *
     * @return BelongsTo<MediaFolder, $this>
     */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(MediaFolder::class, 'folder_id');
    }

    /**
     * A PDF's page count (meta.pages, filled by a queued count after upload), or null for anything
     * else, a PDF not counted (yet), or a stored value that is not a sensible count.
     */
    public function pageCount(): ?int
    {
        if ($this->mime !== PdfPages::MIME) {
            return null;
        }

        return PdfPages::valid($this->meta['pages'] ?? null);
    }

    /** Extension badge for this master ("jpg", "pdf"…) — unmapped mimes fall back to the subtype. */
    public function extLabel(): string
    {
        return self::MIME_EXT_LABELS[$this->mime] ?? Str::after($this->mime, '/');
    }

    /** The name a download of this file is saved under: the uploaded name, else its slug (or ulid) and type. */
    public function downloadName(): string
    {
        $name = $this->original_filename;
        if ($name !== null && $name !== '') {
            return $name;
        }

        return ($this->slug !== null && $this->slug !== '' ? $this->slug : $this->ulid).'.'.$this->extLabel();
    }

    /**
     * A file's type and size the way a visitor reads them: "PDF · 9,0 MB", "DOCX · 120 KB". The unit
     * follows the rounded KB, so a file just under 1 MB reads "1,0 MB", never "1.024 KB"; an
     * unmapped type shows its mime subtype ("ZIP").
     */
    public static function typeAndSize(string $mime, int $bytes): string
    {
        $size = self::sizeLabel($bytes);
        $type = strtoupper(self::MIME_EXT_LABELS[$mime] ?? Str::after($mime, '/'));

        return $type === '' ? $size : $type.' · '.$size;
    }

    /** The size alone, as typeAndSize() writes it: "9,0 MB", "120 KB". */
    public static function sizeLabel(int $bytes): string
    {
        $kb = max(1, (int) round($bytes / 1024));

        return $kb >= 1024
            ? number_format($bytes / 1_048_576, 1, ',', '.').' MB'
            : number_format($kb, 0, ',', '.').' KB';
    }
}
