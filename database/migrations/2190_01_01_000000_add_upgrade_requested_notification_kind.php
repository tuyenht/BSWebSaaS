<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `member.upgrade_requested`, listed in NotificationKinds: a member asks the people who handle the
 * website's plan for a feature the plan does not have.
 *
 * The kind CHECK (D13) is dropped and added again with the new kind in the list. It all runs in the
 * migration's one transaction, so the table stays locked until the scan that validates the CHECK is
 * over: adding it NOT VALID first shortens nothing here, it only keeps the steps of the earlier
 * kinds' migrations. The scan reads the 90 days of rows site_notifications keeps. The 5s limit is on
 * the wait for the lock, not on the scan. Re-runnable after a mid-run failure (DROP IF EXISTS). No
 * row is rewritten.
 *
 * down() refuses while notices of this kind exist (it says how many): they would break the old
 * CHECK, and they are deleted on purpose before a rollback, never by the rollback itself.
 */
return new class extends Migration
{
    private const array KINDS = [
        'workflow.assigned', 'workflow.returned', 'workflow.published', 'workflow.pending_review',
        'lead.new', 'security.new_device_login', 'security.two_factor_disabled', 'system.storage_near_limit',
        'security.support_sign_in', 'security.domain_taken_over', 'system.domain_problem',
        'member.access_requested', 'member.role_changed', 'workflow.scheduled',
    ];

    private const array ADDED = ['member.upgrade_requested'];

    public function up(): void
    {
        $this->listKinds([...self::KINDS, ...self::ADDED]);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $left = DB::table('site_notifications')->whereIn('kind', self::ADDED)->count();
        if ($left > 0) {
            throw new RuntimeException("{$left} notices of the kinds ".implode(', ', self::ADDED)
                .' still exist: delete them on purpose first, then roll back.');
        }
        $this->listKinds(self::KINDS);
    }

    /** @param list<string> $kinds */
    private function listKinds(array $kinds): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $list = implode(', ', array_map(fn (string $kind): string => "'{$kind}'", $kinds));

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE site_notifications DROP CONSTRAINT IF EXISTS site_notifications_kind_check');
        DB::statement("ALTER TABLE site_notifications ADD CONSTRAINT site_notifications_kind_check CHECK (kind IN ({$list})) NOT VALID");
        DB::statement('ALTER TABLE site_notifications VALIDATE CONSTRAINT site_notifications_kind_check');
    }
};
