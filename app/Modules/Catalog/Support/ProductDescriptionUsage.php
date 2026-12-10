<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Media\Support\MediaAddresses;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The library's "in use" rows (`mediables`, owner `product`, collection `description`) of the pictures a
 * product's descriptions show by address: one row for each file, whatever the number of languages or
 * places it stands in. The admin library reads only these rows to say where such a picture is used and
 * whether someone may send it to the Trash (MediaUsageLocator).
 *
 * Written by the model events of ProductTranslation, so by every road that saves a
 * description (the product editor, the content pack, the promotion of old posts), in the transaction of
 * that save, and always from the descriptions of every language: saving one language never drops a
 * picture another one shows. A language's draft waiting for «Đăng» (ProductTranslationDraft, whose
 * events write them too) counts like a visible version: a picture placed only in a draft is in use. The product row is locked first (ProductSearchWords::lock, the lock the
 * save already holds), and the descriptions are read by a statement of their own after it, so two saves
 * of one product write one after the other. The descriptions themselves are only read.
 *
 * Soft delete and restore leave the rows as they are, as they do the gallery's (a description saved in
 * the Trash still writes them), and the one road that deletes products for good drops them
 * (ForceDeleteProducts): the attachment is polymorphic, no foreign key does it.
 *
 * A row says what an address named when the description was last saved. That depends on more than the
 * text (MediaAddresses): on the website's media rows, on its verified domains and on the configured
 * media base. Run `catalog:description-usage` (dry run first, then --apply; nothing runs it by itself)
 * after
 * - the release that brought these rows: descriptions stored before have none;
 * - a change of the media base, or a domain of a website verified, renamed or removed;
 * - files restored, imported or moved to other keys after the descriptions that show them were stored,
 *   or while the command ran;
 * - descriptions or products written past the models (a raw import or delete).
 * Until then the library may call a file unused that a description shows, or the reverse.
 */
final class ProductDescriptionUsage
{
    public const string COLLECTION = 'description';

    /** The morph alias of a product. */
    public const string OWNER = 'product';

    /** Make the rows of one product again from its stored descriptions, in the caller's transaction. */
    public static function sync(int $siteId, int $productId): void
    {
        if (! ProductSearchWords::lock($siteId, $productId)) {
            self::forget($siteId, [$productId]);

            return;
        }

        self::write($siteId, self::changes($siteId, [$productId]));
    }

    /**
     * Drop the rows of products that are gone, in one statement.
     *
     * @param  list<int>  $productIds
     */
    public static function forget(int $siteId, array $productIds): void
    {
        DB::delete('delete from mediables where site_id = ? and mediable_type = ? and mediable_id = any (?::bigint[]) and collection = ?',
            [$siteId, self::OWNER, '{'.implode(',', $productIds).'}', self::COLLECTION]);
    }

    /**
     * What these products' rows need to agree with their descriptions: the rows to add (product, file)
     * and the rows to drop, with what the addresses were and the products whose pictures are more than
     * one read takes (`cut`). Reads only, the addresses of all of them in one lookup (one for every
     * MediaAddresses::MAX).
     *
     * No row is dropped on an incomplete reading: not of a `cut` product, whose other pictures were not
     * looked at, and not of a file that was moved away from an address the description still shows,
     * which a list of old keys ($moved, MediaAddresses::movedKeys()) read before that move cannot say.
     *
     * @param  list<int>  $productIds
     * @param  array<array-key, int>|null  $moved  old key => media id
     * @return array{add: list<array{0: int, 1: int}>, drop: list<int>, pictures: int, missing: array<string, string>, elsewhere: list<string>, cut: list<int>}
     */
    public static function changes(int $siteId, array $productIds, ?array $moved = null): array
    {
        $ids = '{'.implode(',', $productIds).'}';
        $texts = [];
        // the visible versions and the drafts waiting for «Đăng» alike
        $described = DB::select('select product_id, locale, description from product_translations where site_id = ? and product_id = any (?::bigint[]) and description ilike ?'
            .' union all select product_id, locale, description from product_translation_drafts where site_id = ? and product_id = any (?::bigint[]) and description ilike ?'
            .' order by product_id, locale',
            [$siteId, $ids, '%<img%', $siteId, $ids, '%<img%']);
        foreach ($described as $row) {
            $row = (array) $row;
            $texts[Cast::int($row['product_id'] ?? 0)][] = Cast::string($row['description'] ?? '');
        }
        $shown = array_map(MediaAddresses::in(...), $texts);
        $named = MediaAddresses::find($siteId, array_values(array_unique(array_merge(...array_column($shown, 'addresses')))), $moved);

        $wanted = [];
        $unknown = [];
        $cut = [];
        foreach ($shown as $productId => $pictures) {
            foreach ($pictures['addresses'] as $address) {
                if (isset($named['found'][$address])) {
                    $wanted[$productId][$named['found'][$address]] = true;
                } elseif (isset($named['missing'][$address])) {
                    $unknown[$productId][$named['missing'][$address]] = true;
                }
            }
            if ($pictures['cut']) {
                $cut[] = $productId;
                Log::warning('The descriptions of a product show more pictures than are read; its "in use" rows are only added to', ['site_id' => $siteId, 'product_id' => $productId]);
            }
        }
        $pictures = array_sum(array_map(count(...), $wanted));

        $drop = [];
        // only a list of old keys can be out of date: without one the lookup has just read them
        $oldKey = $moved === null ? 'null' : "(select m.meta->>'moved_from' from media m where m.id = r.media_id and m.site_id = r.site_id)";
        $stored = DB::select("select r.id, r.media_id, r.mediable_id, {$oldKey} as old_key from mediables r where r.site_id = ? and r.mediable_type = ? and r.mediable_id = any (?::bigint[]) and r.collection = ? order by r.id",
            [$siteId, self::OWNER, $ids, self::COLLECTION]);
        foreach ($stored as $row) {
            $row = (array) $row;
            $productId = Cast::int($row['mediable_id'] ?? 0);
            $mediaId = Cast::int($row['media_id'] ?? 0);
            if (isset($wanted[$productId][$mediaId])) {
                unset($wanted[$productId][$mediaId]);
            } elseif (! in_array($productId, $cut, true) && ! isset($unknown[$productId][Cast::string($row['old_key'] ?? '')])) {
                $drop[] = Cast::int($row['id'] ?? 0);
            }
        }

        $add = [];
        foreach ($wanted as $productId => $media) {
            foreach (array_keys($media) as $mediaId) {
                $add[] = [$productId, $mediaId];
            }
        }

        return ['add' => $add, 'drop' => $drop, 'pictures' => $pictures, 'missing' => $named['missing'], 'elsewhere' => $named['elsewhere'], 'cut' => $cut];
    }

    /**
     * Write what changes() found; nothing when nothing differs. Adding takes each new file FOR KEY
     * SHARE, in id order: two writers of these rows ask for the files they share in the same order, and
     * a file being deleted for good is waited for and then gets no row, instead of failing the save on
     * the foreign key. The rows are added before others are dropped, so one call waits for no file while
     * it holds a row it dropped. A transaction that purges or saves several times holds what its earlier
     * steps took, so it and another one can still wait for each other; PostgreSQL then ends one of them.
     *
     * @param  array{add: list<array{0: int, 1: int}>, drop: list<int>, ...}  $changes
     */
    public static function write(int $siteId, array $changes): void
    {
        if ($changes['add'] !== []) {
            DB::insert(<<<'SQL'
                insert into mediables (media_id, mediable_type, mediable_id, site_id, collection, sort_order, created_at, updated_at)
                select m.id, ?, w.product_id, m.site_id, ?, 0, now(), now()
                from unnest(?::bigint[], ?::bigint[]) as w(product_id, media_id)
                join media m on m.id = w.media_id
                where m.site_id = ?
                order by m.id, w.product_id
                for key share of m
                on conflict do nothing
                SQL, [
                self::OWNER, self::COLLECTION,
                '{'.implode(',', array_column($changes['add'], 0)).'}', '{'.implode(',', array_column($changes['add'], 1)).'}',
                $siteId,
            ]);
        }
        if ($changes['drop'] !== []) {
            DB::delete('delete from mediables where site_id = ? and id = any (?::bigint[])', [$siteId, '{'.implode(',', $changes['drop']).'}']);
        }
    }
}
