<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;

/**
 * The share picture an editor picked for a page or post (entry_translations.og_image_id): the storage key of
 * the live file of the current website it names, else null (none picked, or the file is trashed, purged or
 * another website's), and the reader then falls back to the cover.
 *
 * The editor sets it once for every language, on the website's default language: a language that names
 * none of its own (or names one that is gone) takes the default language's. A language's own picture wins.
 *
 * Read the way the cover is: a correlated subselect (keySubquery) rides the reader's own read of the
 * translations, so a page costs no extra query; a translation read without it is looked up once (key()).
 *
 * Stateless, so it is Octane-safe.
 */
final class EntryShareImage
{
    /** The column the subselect adds: the storage key the translation's og_image_id names. */
    public const string KEY = 'og_key';

    /**
     * For addSelect([EntryShareImage::KEY => EntryShareImage::keySubquery()]) on entry_translations. The Media
     * scopes add site_id = ? and deleted_at IS NULL; the lookup is the media primary key: this language's
     * picture, else the default language's (the same entry, the same website), this language's first.
     *
     * @return Builder<Media>
     */
    public static function keySubquery(): Builder
    {
        return Media::query()
            ->select('media.storage_key')
            ->whereColumn('media.site_id', 'entry_translations.site_id')
            ->where(static fn (Builder $pick) => $pick->whereColumn('media.id', 'entry_translations.og_image_id')
                ->orWhereRaw('media.id = (select shared.og_image_id from entry_translations as shared where shared.site_id = entry_translations.site_id'
                    .' and shared.entry_id = entry_translations.entry_id and shared.locale = ?)', [app(SiteLocale::class)->default()]))
            ->orderByRaw('coalesce(media.id = entry_translations.og_image_id, false) desc')
            ->limit(1);
    }

    /** The picked share picture's storage key, or null. */
    public static function key(EntryTranslation $translation): ?string
    {
        if (! array_key_exists(self::KEY, $translation->getAttributes())) {
            return self::lookUp($translation);
        }
        $key = $translation->getAttribute(self::KEY);

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * A translation read without the subselect: its own picture by id (one read, as before), and only another
     * language than the default asks for the default language's too (the same subselect, one read).
     */
    private static function lookUp(EntryTranslation $translation): ?string
    {
        $id = $translation->getAttribute('og_image_id');
        $shared = $translation->exists && $translation->getAttribute('locale') !== app(SiteLocale::class)->default();
        if (is_int($id) && ! $shared) {
            $found = Media::query()->whereKey($id)->value('storage_key');

            return is_string($found) && $found !== '' ? $found : null;
        }
        if (! $shared) {
            return null;
        }
        $found = EntryTranslation::query()->whereKey($translation->getKey())
            ->addSelect([self::KEY => self::keySubquery()])->value(self::KEY);

        return is_string($found) && $found !== '' ? $found : null;
    }
}
