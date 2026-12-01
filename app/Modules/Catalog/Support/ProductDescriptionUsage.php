<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Media\Support\MediaAddresses;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * The library's "in use" rows (`mediables`, owner `product`, collection `description`) of the pictures a
 * product's descriptions show by address: one row for each file, whatever the number of languages or
 * places it stands in. The admin library reads only these rows to say where such a picture is used and
 * whether someone may send it to the Trash (MediaUsageLocator).
 *
 * Written by the model events of ProductTranslation, so by every road that saves a
 * description (the product editor, the content pack, the promotion of old posts), in the transaction of
 * that save, and always from the descriptions of every language: saving one language never drops a
 * picture another one shows. The product row is locked first (ProductSearchWords::lock, the lock the
 * save already holds), and the descriptions are read by a statement of their own after it, so two saves
 * of one product write one after the other. The descriptions themselves are only read.
 *
 * Soft delete and restore leave the rows as they are, as they do the gallery's (a description saved in
 * the Trash still writes them), and the one road that deletes products for good drops them
 * (ForceDeleteProducts): the attachment is polymorphic, no foreign key does it. `catalog:description-usage` makes them for the descriptions
 * stored before they existed, and corrects what a write past the models left.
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
     * and the rows to drop, with what the addresses were. Reads only, the addresses of all of them in
     * one lookup.
     *
     * @param  list<int>  $productIds
     * @return array{add: list<array{0: int, 1: int}>, drop: list<int>, pictures: int, missing: array<string, string>, elsewhere: list<string>}
     */
    public static function changes(int $siteId, array $productIds): array
    {
        $ids = '{'.implode(',', $productIds).'}';
        $texts = [];
        $described = DB::select('select product_id, description from product_translations where site_id = ? and product_id = any (?::bigint[]) and description ilike ? order by product_id, locale',
            [$siteId, $ids, '%<img%']);
        foreach ($described as $row) {
            $row = (array) $row;
            $texts[Cast::int($row['product_id'] ?? 0)][] = Cast::string($row['description'] ?? '');
        }
        $addresses = array_map(MediaAddresses::in(...), $texts);
        $named = MediaAddresses::find($siteId, array_values(array_unique(array_merge(...array_values($addresses)))));

        $wanted = [];
        foreach ($addresses as $productId => $list) {
            foreach ($list as $address) {
                if (isset($named['found'][$address])) {
                    $wanted[$productId][$named['found'][$address]] = true;
                }
            }
        }
        $pictures = array_sum(array_map(count(...), $wanted));

        $drop = [];
        $stored = DB::select('select id, media_id, mediable_id from mediables where site_id = ? and mediable_type = ? and mediable_id = any (?::bigint[]) and collection = ? order by id',
            [$siteId, self::OWNER, $ids, self::COLLECTION]);
        foreach ($stored as $row) {
            $row = (array) $row;
            $productId = Cast::int($row['mediable_id'] ?? 0);
            $mediaId = Cast::int($row['media_id'] ?? 0);
            if (isset($wanted[$productId][$mediaId])) {
                unset($wanted[$productId][$mediaId]);
            } else {
                $drop[] = Cast::int($row['id'] ?? 0);
            }
        }

        $add = [];
        foreach ($wanted as $productId => $media) {
            foreach (array_keys($media) as $mediaId) {
                $add[] = [$productId, $mediaId];
            }
        }

        return ['add' => $add, 'drop' => $drop, 'pictures' => $pictures, 'missing' => $named['missing'], 'elsewhere' => $named['elsewhere']];
    }

    /**
     * Write what changes() found; nothing when nothing differs. The rows are added before the others are
     * dropped: adding takes each new file FOR KEY SHARE, in id order, so it waits for a delete for good
     * of that file before this save holds any row that delete wants, and finds it gone (no row) instead
     * of failing on the foreign key.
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
