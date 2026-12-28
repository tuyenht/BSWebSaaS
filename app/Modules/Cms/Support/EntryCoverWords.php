<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Shared\Support\StoredBytes;
use App\Modules\Tenancy\Services\RowBytes;
use Illuminate\Container\Container;

/**
 * The words an entry says of its cover (entry_translations.cover_alt), one per language, for a cover
 * every language shares.
 */
final class EntryCoverWords
{
    /**
     * The entry's cover became another picture: the other languages' words described the one it
     * replaced, so they go (their pages then say the picture's own words, else the title), in the
     * transaction of the save. One bulk write, past the model events, so what the words took of the
     * website's storage is taken off here; the rows are locked by the read, so it is what is cleared.
     */
    public static function clearOthers(Entry $entry, string $keptLocale): void
    {
        $rows = EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', '!=', $keptLocale)
            ->whereNotNull('cover_alt')->orderBy('id')->lockForUpdate()->toBase()->get(['id', 'cover_alt']);
        if ($rows->isEmpty()) {
            return;
        }

        EntryTranslation::query()->whereIn('id', $rows->pluck('id')->all())->update(['cover_alt' => null]);
        Container::getInstance()->make(RowBytes::class)
            ->add(EntryBytes::METRIC, $entry, -(int) $rows->sum(static fn (object $row): int => StoredBytes::text(get_object_vars($row)['cover_alt'] ?? null)));
    }
}
