<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the business says about its address and its numbers beside the address and the number themselves:
 *
 *   site_profile_translations.address_label — the name of the head office's address in one language
 *                                             («Cửa hàng Hà Nội»); NULL: none was given, and the pages say
 *                                             «Trụ sở chính» in their language.
 *   site_profile_translations.phone_label   — the name before the main number in one language; NULL: none.
 *   site_profiles.more_phones               — the numbers beside the main one, in order, each with a fixed
 *                                             key, the number and its name per language:
 *                                             [{"key": "a1b2", "number": "0901 234 567", "label": {"vi": "Kho"}}].
 *   site_profiles.app_store_url, google_play_url — the links to the business's own app.
 *
 * The main number stays `phone` / `hotline`, the address stays `address_line` + ward + province: one place of
 * entry each. more_phones is always read whole with the row and never filtered or sorted by, so it is a list
 * in the row, not a table.
 *
 * Expand-only: nullable columns, and one with a constant default, so Postgres changes the catalog and rewrites
 * no row; the CHECK reads the table once, one row per website. The ALTERs give up after 5 s rather than queue
 * the pages' reads behind them. No index: nothing filters or sorts by these. app_user may already write every
 * column of both tables, and their row-level security is by site_id, unchanged. New columns leave PgBouncer
 * holding plans of `select *`: restart it after this runs (docs/runbooks/prod-deploy.md).
 *
 * down() drops the columns, and refuses while a website has written something in one of them, naming how many:
 * what a customer typed is never dropped by going back.
 */
return new class extends Migration
{
    /** What counts as written, per table and column. */
    private const array WRITTEN = [
        'site_profile_translations' => ['address_label' => 'address_label IS NOT NULL', 'phone_label' => 'phone_label IS NOT NULL'],
        'site_profiles' => ['more_phones' => "more_phones <> '[]'::jsonb", 'app_store_url' => 'app_store_url IS NOT NULL', 'google_play_url' => 'google_play_url IS NOT NULL'],
    ];

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        // Both tables in the order every page reads them (SiteIdentity): taken the other way round, a page opened
        // between the two ALTERs would wait for this one while this one waits for it, and the page would fail.
        DB::statement('LOCK TABLE public.site_profiles, public.site_profile_translations IN ACCESS EXCLUSIVE MODE');
        DB::statement('ALTER TABLE public.site_profile_translations
            ADD COLUMN IF NOT EXISTS address_label varchar(255) NULL,
            ADD COLUMN IF NOT EXISTS phone_label varchar(255) NULL');
        DB::statement("ALTER TABLE public.site_profiles
            ADD COLUMN IF NOT EXISTS more_phones jsonb NOT NULL DEFAULT '[]'::jsonb
                CONSTRAINT site_profiles_more_phones_check CHECK (jsonb_typeof(more_phones) = 'array'),
            ADD COLUMN IF NOT EXISTS app_store_url varchar(255) NULL,
            ADD COLUMN IF NOT EXISTS google_play_url varchar(255) NULL");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        // Both tables are held, so nothing is written between the look and the drop; the look covers every
        // website: migrations run on the privileged connection, which row-level security does not limit.
        DB::statement('LOCK TABLE public.site_profiles, public.site_profile_translations IN ACCESS EXCLUSIVE MODE');
        $held = [];
        foreach (self::WRITTEN as $table => $columns) {
            foreach ($columns as $column => $written) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }
                $count = DB::table($table)->whereRaw($written)->count();
                if ($count > 0) {
                    $held[] = "{$count} row(s) of {$table}.{$column}";
                }
            }
        }
        if ($held !== []) {
            throw new RuntimeException('Refused: '.implode(', ', $held).' hold what a customer wrote. Keep a copy and clear them on purpose first, then roll back.');
        }
        foreach (self::WRITTEN as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                DB::statement("ALTER TABLE public.{$table} DROP COLUMN IF EXISTS {$column}");
            }
        }
    }
};
