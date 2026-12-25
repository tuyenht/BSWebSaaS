<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Import\Models\ImportItem;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Query\JoinClause;

/**
 * Where the pictures of an old text are in the current website's library, once ImportImages brought them
 * in. The address given back is the one EntryProseBody finds a library picture by. Asked inside the
 * website's context; one query for any number of addresses. Holds no state.
 */
final readonly class LocalPictures
{
    public function __construct(private MediaUrlResolver $urls) {}

    /** Whether an address already names a file the way this library does; whose file it is, is not asked. */
    public function names(string $address): bool
    {
        return $this->urls->keyFromUrl($address) !== null;
    }

    /**
     * The library's address of each old one, whatever size it names, by the same keys. One that was not
     * brought in, or whose file is in the Trash or deleted, is left out.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $addresses
     * @return array<TKey, string>
     */
    public function of(array $addresses): array
    {
        $pictures = array_filter(array_map(WpPicture::of(...), $addresses));
        $keys = [];
        foreach ($pictures as $picture) {
            foreach ($picture->candidates as $candidate) {
                $keys[$candidate['key']] = ImportLedger::bytes($candidate['key']);
            }
        }
        if ($keys === []) {
            return [];
        }

        $files = [];
        $rows = ImportItem::query()
            ->join('media', static fn (JoinClause $join): JoinClause => $join->on('media.site_id', '=', 'import_items.site_id')->on('media.id', '=', 'import_items.media_id'))
            ->where('import_items.item_kind', 'media')->where('import_items.locale', '')->whereIn('import_items.source_key', array_values($keys))
            ->where('import_items.status', 'created')->whereNull('media.deleted_at')
            ->select('media.storage_key')->selectRaw("encode(import_items.source_key, 'hex') as key_hex")
            ->toBase()->get();
        foreach ($rows as $row) {
            $files[Cast::string($row->key_hex)] = Cast::string($row->storage_key);
        }

        $found = [];
        foreach ($pictures as $index => $picture) {
            foreach ($picture->candidates as $candidate) {
                if (isset($files[$candidate['key']])) {
                    $found[$index] = $this->urls->fileUrl($files[$candidate['key']]);

                    break;
                }
            }
        }

        return $found;
    }
}
