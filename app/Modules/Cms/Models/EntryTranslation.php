<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Modules\Cms\Casts\SanitizedPageBody;
use App\Modules\Cms\Concerns\CountsInCategoryPublicTotals;
use App\Modules\Cms\Concerns\TracksContentChange;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\EntryFormPlacements;
use App\Modules\Cms\Support\EntrySearchWords;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Per-locale content. body = Page-JSON ({"blocks":[…]}) for a page or a post; a
 * formatted post body is a single `html` block, sanitized on every write. slug is
 * localized; the full resolved path lives in routes. author_name is who a post is by as readers see
 * it (a team or department, free text linked to no staff account; empty = the site's business). It
 * is not main content, so changing it alone never moves the content mark. cover_alt is this
 * language's words for the entry's featured image (null: the picture's own words, then the title).
 * focus_keyword is the words an editor wants this language found by («Từ khóa muốn lên top»): the
 * editor's own note, never shown on the website, and not main content either.
 *
 * @property int $site_id
 * @property int $entry_id
 * @property string $locale
 * @property string $title
 * @property string $slug
 * @property array<string, mixed> $body
 * @property string|null $excerpt
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property int|null $og_image_id
 * @property string $status
 * @property string|null $author_name
 * @property string|null $cover_alt
 * @property string|null $focus_keyword
 * @property Carbon|null $content_changed_at when the page's main content last changed (TracksContentChange)
 */
class EntryTranslation extends Model
{
    use BelongsToSite;
    use CountsInCategoryPublicTotals;
    use TracksContentChange;

    #[\Override]
    protected $guarded = [];

    /** The categories' public totals follow this row's language (CountsInCategoryPublicTotals). */
    public function categoryPivot(): string
    {
        return 'entry_taxonomies';
    }

    public function categoryItemColumn(): string
    {
        return 'entry_id';
    }

    /**
     * A post counts in a language only with its translation there published.
     *
     * @return list<string>
     */
    public function publicCountColumns(): array
    {
        return ['status'];
    }

    /**
     * A language added or removed, a changed title or excerpt, or a row moved to another language or
     * entry rewrites this language's storefront search words in the same transaction
     * (EntrySearchWords): from the values just saved when the model holds both, else from the saved
     * row read back; a moved row first takes its words off where it was. Other saves write nothing.
     *
     * The same way, a body saved, a language added with form blocks or removed, or a moved row brings
     * this language's rows of `form_placements` in line with its «Biểu mẫu» blocks (EntryFormPlacements,
     * which writes only what differs), so «Xem trang có biểu mẫu» never scans page bodies.
     */
    #[\Override]
    protected static function booted(): void
    {
        $sync = static function (self $row): void {
            $attributes = $row->getAttributes();
            if (array_key_exists('title', $attributes) && array_key_exists('excerpt', $attributes)) {
                EntrySearchWords::put($row->site_id, $row->entry_id, $row->locale, $row->title, $row->excerpt);
            } else {
                EntrySearchWords::putSaved($row->site_id, $row->id);
            }
        };
        // the forms this row's body shows: from the value just saved when the model holds it, else read back
        $forms = static function (self $row): array {
            $body = array_key_exists('body', $row->getAttributes())
                ? $row->body
                : self::query()->whereKey($row->id)->first(['id', 'body'])?->body;

            return EntryFormPlacements::keysIn($body);
        };
        static::created(static function (self $row) use ($sync, $forms): void {
            $sync($row);
            if (($keys = $forms($row)) !== []) {
                EntryFormPlacements::put($row->site_id, $row->entry_id, $row->locale, $keys);
            }
        });
        static::updated(static function (self $row) use ($sync, $forms): void {
            if ($row->wasChanged(['locale', 'entry_id'])) {
                EntrySearchWords::put($row->site_id, Cast::int($row->getOriginal('entry_id')), Cast::string($row->getOriginal('locale')), null, null);
                $sync($row);
                EntryFormPlacements::forget(Cast::int($row->getOriginal('entry_id')), Cast::string($row->getOriginal('locale')));
                if (($keys = $forms($row)) !== []) {
                    EntryFormPlacements::put($row->site_id, $row->entry_id, $row->locale, $keys);
                }

                return;
            }
            if ($row->wasChanged(['title', 'excerpt'])) {
                $sync($row);
            }
            if ($row->wasChanged('body')) {
                // whatever the body showed before: put() writes only what differs, so a row missed earlier heals here
                EntryFormPlacements::put($row->site_id, $row->entry_id, $row->locale, EntryFormPlacements::keysIn($row->body));
            }
        });
        static::deleted(static function (self $row): void {
            EntrySearchWords::put($row->site_id, $row->entry_id, $row->locale, null, null);
            EntryFormPlacements::forget($row->entry_id, $row->locale);
        });
    }

    /** The columns a post or page shows as its main content: heading, text, summary, Google's title and description. */
    public function contentFields(): array
    {
        return ['title', 'body', 'excerpt', 'seo_title', 'seo_description'];
    }

    /**
     * Whether a content field changed in this save. Block ids (BlockIds: `id`, `src`) are not what the
     * page shows: a body that only gained them (an older body saved again from the editor) has not
     * changed its content.
     */
    public function contentIsDirty(): bool
    {
        $fields = $this->contentFields();
        if ($this->isDirty(array_values(array_diff($fields, ['body'])))) {
            return true;
        }
        if (! $this->isDirty('body')) {
            return false;
        }
        $before = $this->getOriginal('body');
        $now = $this->getAttribute('body');

        return ! is_array($before) || ! is_array($now)
            || json_encode(self::sortedKeys(BlockIds::strip($before))) !== json_encode(self::sortedKeys(BlockIds::strip($now)));
    }

    /** $value with every object's keys in one order (PostgreSQL keeps its own order for jsonb). */
    private static function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortedKeys(...), $value);
    }

    /**
     * A JSON-path write (`body->blocks`) goes round the cast's set(), so the whole body is cleaned
     * again right after it (no such write exists; PageBodyWriteChokepointTest bans them too).
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return $this
     */
    #[\Override]
    public function fillJsonAttribute($key, $value)
    {
        parent::fillJsonAttribute($key, $value);
        if (explode('->', $key, 2)[0] === 'body') {
            $this->setAttribute('body', $this->getAttribute('body'));
        }

        return $this;
    }

    /**
     * body: every html prop is sanitized on every write (ADR-19, SanitizedPageBody).
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'body' => SanitizedPageBody::class,
        ];
    }
}
