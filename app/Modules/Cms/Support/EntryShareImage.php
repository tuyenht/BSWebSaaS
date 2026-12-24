<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * The share picture an editor picked for a page or post (entry_translations.og_image_id): the storage key of
 * a live file of the current website, else null (none picked, or every one is trashed, purged or another
 * website's), and the reader then falls back to the cover.
 *
 * The editor sets it once for every language, on the website's default language, and drops what the other
 * versions hold (clearOthers). The default language can change, so every reader takes the pictures of the
 * versions in one order (order()): the language's own, the default language's, the one that was the
 * default most recently, then the earliest version.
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
     * scopes add site_id = ? and deleted_at IS NULL; the versions are the same entry's on the same website.
     *
     * @return Builder<Media>
     */
    public static function keySubquery(): Builder
    {
        return self::versions()
            ->select('media.storage_key')
            ->whereColumn('versions.site_id', 'entry_translations.site_id')
            ->whereColumn('versions.entry_id', 'entry_translations.entry_id')
            ->whereColumn('media.site_id', 'entry_translations.site_id')
            ->orderByRaw(self::order('entry_translations.locale'), [app(SiteLocale::class)->default()])
            ->limit(1);
    }

    /**
     * The id of the live picture a language without one of its own shows: another version's, in the readers'
     * order. Null when none holds one; a website with one language has no other version and reads nothing.
     */
    public static function inheritedId(Entry $entry, string $locale): ?int
    {
        if (! self::severalLanguages()) {
            return null;
        }
        $id = self::versions()
            ->where('versions.site_id', $entry->site_id)
            ->where('versions.entry_id', $entry->id)
            ->where('versions.locale', '!=', $locale)
            ->orderByRaw(self::order('?'), [$locale, app(SiteLocale::class)->default()])
            ->value('media.id');

        return is_int($id) ? $id : null;
    }

    /**
     * The language whose picture a pending change writes when applied; null when it writes none. The change
     * names it (share_from). One that names none writes the default language's, as long as the default has
     * not changed since the change was made; after that whose picture it holds cannot be told, and the
     * website's stays. The one answer for applying, comparing and the form.
     */
    public static function setBy(EntryDraft $change): ?string
    {
        $named = $change->content['shared']['share_from'] ?? null;
        if (is_string($named)) {
            return $named;
        }
        $locales = app(SiteLocale::class);
        $moved = $locales->defaultChangedAt();

        return $moved === null || ($change->created_at !== null && $moved->lessThan($change->created_at)) ? $locales->default() : null;
    }

    /**
     * The picture $locale shows once the change is applied: the one the change writes (setBy), when it names
     * its language or differs from that language's live one, else the language's live one.
     */
    public static function heldBy(EntryDraft $change, Entry $entry, string $locale): ?int
    {
        $from = self::setBy($change);
        $text = $from !== null ? ($change->content['locales'][$from] ?? null) : null;
        if (is_array($text) && array_key_exists('og_image_id', $text)) {
            $picked = MediaRefs::id($text['og_image_id']);
            if (is_string($change->content['shared']['share_from'] ?? null) || $picked !== MediaRefs::id($entry->translationFor((string) $from)?->og_image_id)) {
                return $picked;
            }
        }

        return MediaRefs::id($entry->translationFor($locale)?->og_image_id);
    }

    /** Whether a language other than $locale holds a picture of its own (no read with one language). */
    public static function othersHold(Entry $entry, string $locale): bool
    {
        return self::severalLanguages() && self::others($entry, $locale)->exists();
    }

    /**
     * The picture was set or removed in $keptLocale: the other versions drop their own, in the transaction of
     * that save, so one picture stays every language's. Returns whether any had one (no read with one language).
     */
    public static function clearOthers(Entry $entry, string $keptLocale): bool
    {
        if (! self::severalLanguages()) {
            return false;
        }
        $rows = self::others($entry, $keptLocale)->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $row->setAttribute('og_image_id', null);
            $row->save();
        }

        return $rows->isNotEmpty();
    }

    /**
     * The ORDER BY over the versions (entry_translations as `versions`), for the language $own names (a column
     * or `?`); one binding after it, the website's default language. The former defaults are the ones a change
     * of default records (site_settings, the most recent first); a website with one language has none, and
     * its pages read nothing for them.
     *
     * @param  literal-string  $own
     * @return literal-string
     */
    public static function order(string $own): string
    {
        if (! self::severalLanguages()) {
            return "(versions.locale = {$own}) desc, (versions.locale = ?) desc, versions.id";
        }
        $group = SiteLocale::FORMER_GROUP;
        $key = SiteLocale::FORMER_KEY;

        return "(versions.locale = {$own}) desc, (versions.locale = ?) desc, "
            ."(select former.rank from site_settings as recorded, jsonb_array_elements_text(case when jsonb_typeof(recorded.value->'codes') = 'array' "
            ."then recorded.value->'codes' else '[]'::jsonb end) with ordinality as former(code, rank) "
            ."where recorded.site_id = versions.site_id and recorded.group_name = '{$group}' and recorded.key = '{$key}' "
            .'and former.code = versions.locale order by former.rank limit 1) asc nulls last, versions.id';
    }

    /** Whether the website has more than one language, whatever their state: only then can another version hold a picture. */
    private static function severalLanguages(): bool
    {
        return count(app(SiteLocale::class)->codes()) > 1;
    }

    /**
     * The website's live files joined to the versions that name them.
     *
     * @return Builder<Media>
     */
    private static function versions(): Builder
    {
        return Media::query()->join('entry_translations as versions', static fn (JoinClause $join) => $join
            ->on('versions.og_image_id', '=', 'media.id')
            ->on('versions.site_id', '=', 'media.site_id'));
    }

    /** @return Builder<EntryTranslation> */
    private static function others(Entry $entry, string $locale): Builder
    {
        return EntryTranslation::query()->where('site_id', $entry->site_id)->where('entry_id', $entry->id)
            ->where('locale', '!=', $locale)->whereNotNull('og_image_id');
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
     * A translation read without the subselect: a stored one takes the same subselect (one read) where the
     * website has several languages; with one language, and for one that lives only in memory (a preview of a
     * language not written yet), there is only the id it carries, and no read when it carries none.
     */
    private static function lookUp(EntryTranslation $translation): ?string
    {
        if ($translation->exists && self::severalLanguages()) {
            $found = EntryTranslation::query()->whereKey($translation->getKey())
                ->addSelect([self::KEY => self::keySubquery()])->value(self::KEY);
        } else {
            $id = $translation->getAttribute('og_image_id');
            $found = is_int($id) ? Media::query()->whereKey($id)->value('storage_key') : null;
        }

        return is_string($found) && $found !== '' ? $found : null;
    }
}
