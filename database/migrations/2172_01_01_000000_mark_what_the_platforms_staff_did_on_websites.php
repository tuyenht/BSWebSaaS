<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A row written from the console on a website says itself that the platform did it (meta `by_platform`).
 * Rows from before that mark are known only by their author being on the staff now, so they would name the
 * person to the website once that person leaves. Everyone who worked there is still on the staff at this
 * point (nothing took a person off it before), so the rows are marked here, once.
 *
 * An empty detail is stored as a list ([]), which takes no key: it becomes an object.
 *
 * Not marked: a support session's rows, which name the staff member as the website was told. Rows written
 * between this and the new code's first answer are marked by audit:mark-staff-rows, run after the reload.
 *
 * One statement over the whole log (kept 25 months); it holds up no new row. lock_timeout stops it from
 * waiting behind a month being added or removed: it fails after 5 s and is run again.
 *
 * Nothing to undo: the earlier code reads neither the key nor anything else differently.
 */
return new class extends Migration
{
    /** The privileged connection: the app may only add audit rows, never change one. */
    protected $connection = 'pgsql_admin';

    public function up(): void
    {
        DB::connection('pgsql_admin')->statement("SET LOCAL lock_timeout = '5s'");
        DB::connection('pgsql_admin')->statement(<<<'SQL'
            UPDATE audit_logs
            SET meta = CASE jsonb_typeof(meta) WHEN 'object' THEN meta ELSE '{}'::jsonb END || '{"by_platform": true}'::jsonb
            WHERE site_id IS NOT NULL
              AND impersonator_id IS NULL
              AND action NOT LIKE 'support.%'
              AND actor_id IN (
                  SELECT held.model_id
                  FROM model_has_roles held
                  JOIN roles ON roles.id = held.role_id AND roles.deleted_at IS NULL
                  WHERE held.site_id = 0 AND held.model_type = 'App\Modules\Identity\Models\User' AND roles.name IN ('super_admin', 'support', 'billing')
              )
            SQL);
    }

    public function down(): void {}
};
