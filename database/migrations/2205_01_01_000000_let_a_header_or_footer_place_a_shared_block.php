<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `block_usages` also says which shared blocks the rows of a website's header or footer show. The owner
 * is the settings row that holds them (`storefront.header`, `storefront.footer`: site_setting_id, as for
 * the website's default slots), `slot` is `header` or `footer`, and `locale` is null: the rows are one
 * list for every language, and so is the block chosen in them.
 *
 * Three CHECKs change, no column does (PgBouncer's plans stay right):
 *  - slot_check: `header` and `footer` besides LayoutSlots::SLOTS;
 *  - chrome_owner_check (new): those two belong to a settings row, never to a category;
 *  - locale_check: null for a menu item, as before, and for those two. coalesce(), because slot is null
 *    for a page or a menu item and a CHECK that comes out null passes.
 *
 * They only widen, so every row there and every write of the code before this one still pass. NOT VALID: the
 * swap holds its lock for an instant and reads no row; the next migration validates. Runs again safely.
 * down() deletes the rows of headers and footers, which the older CHECKs refuse (blocks:reconcile-usage
 * makes them again), and puts those CHECKs back.
 */
return new class extends Migration
{
    /** LayoutSlots::SLOTS */
    private const string SLOTS = "'post_aside', 'before_list', 'after_list', 'after_post', 'after_product', 'product_before_action', 'product_after_action', 'product_tabs'";

    public function up(): void
    {
        $slots = self::SLOTS;
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<SQL
            ALTER TABLE block_usages
                DROP CONSTRAINT IF EXISTS block_usages_slot_check,
                DROP CONSTRAINT IF EXISTS block_usages_chrome_owner_check,
                DROP CONSTRAINT IF EXISTS block_usages_locale_check,
                ADD CONSTRAINT block_usages_slot_check CHECK (slot IS NULL OR slot IN ({$slots}, 'header', 'footer')) NOT VALID,
                ADD CONSTRAINT block_usages_chrome_owner_check CHECK (slot NOT IN ('header', 'footer') OR site_setting_id IS NOT NULL) NOT VALID,
                ADD CONSTRAINT block_usages_locale_check CHECK (
                    (locale IS NULL) = (menu_item_id IS NOT NULL OR coalesce(slot IN ('header', 'footer'), false))
                ) NOT VALID
            SQL);
    }

    public function down(): void
    {
        $slots = self::SLOTS;
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement("DELETE FROM block_usages WHERE slot IN ('header', 'footer')");
        DB::statement(<<<SQL
            ALTER TABLE block_usages
                DROP CONSTRAINT IF EXISTS block_usages_slot_check,
                DROP CONSTRAINT IF EXISTS block_usages_chrome_owner_check,
                DROP CONSTRAINT IF EXISTS block_usages_locale_check,
                ADD CONSTRAINT block_usages_slot_check CHECK (slot IS NULL OR slot IN ({$slots})),
                ADD CONSTRAINT block_usages_locale_check CHECK ((menu_item_id IS NULL) = (locale IS NOT NULL))
            SQL);
    }
};
