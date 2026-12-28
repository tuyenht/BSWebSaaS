<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The kind of the notice that ends the learning of a website's manner of writing: `system.ai_voice_learned`
 * (NotificationKinds). Only the website's notices have it; the list of the platform's own stays as it is.
 *
 * The kind CHECK (D13) is dropped and added again with the new kind in the list, both in the migration's one
 * transaction: the table is locked from the first statement until the commit. The scan reads the 90 days of rows
 * the table keeps, and the 5 s limit is on the wait for the lock, not on the scan. Re-runnable after a mid-run
 * failure (DROP IF EXISTS). No row is rewritten.
 *
 * A LATER MIGRATION THAT LISTS THE KINDS OF site_notifications MUST CARRY THIS ONE AS WELL: each such migration
 * writes the whole list, so a kind it leaves out is refused.
 *
 * down() refuses while notices of the kind exist (it says how many): they are deleted on purpose before a
 * rollback, never by the rollback itself.
 */
return new class extends Migration
{
    private const array KINDS = [
        'workflow.assigned', 'workflow.returned', 'workflow.published', 'workflow.pending_review',
        'lead.new', 'security.new_device_login', 'security.two_factor_disabled', 'system.storage_near_limit',
        'security.support_sign_in', 'security.domain_taken_over', 'system.domain_problem',
        'member.access_requested', 'member.role_changed', 'workflow.scheduled', 'member.upgrade_requested',
        'system.ai_topup_done',
    ];

    private const string ADDED = 'system.ai_voice_learned';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        $this->listKinds([...self::KINDS, self::ADDED]);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        $left = DB::table('site_notifications')->where('kind', self::ADDED)->count();
        if ($left > 0) {
            throw new RuntimeException("{$left} notices of the kind ".self::ADDED.' still exist: delete them on purpose first, then roll back.');
        }
        $this->listKinds(self::KINDS);
    }

    /** @param list<string> $kinds */
    private function listKinds(array $kinds): void
    {
        $list = implode(', ', array_map(static fn (string $kind): string => "'{$kind}'", $kinds));

        DB::statement('ALTER TABLE site_notifications DROP CONSTRAINT IF EXISTS site_notifications_kind_check');
        DB::statement("ALTER TABLE site_notifications ADD CONSTRAINT site_notifications_kind_check CHECK (kind IN ({$list})) NOT VALID");
        DB::statement('ALTER TABLE site_notifications VALIDATE CONSTRAINT site_notifications_kind_check');
    }
};
