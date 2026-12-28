<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The kinds of the two notices about a customer's request for more AI words or images:
 * `system.ai_topup_done` on the website (NotificationKinds) and `ai.topup_requested` on the platform's console
 * (PlatformNotificationKinds).
 *
 * Each kind CHECK (D13) is dropped and added again with the new kind in the list, both in the migration's one
 * transaction: each table is locked from its first statement until the commit. The scan reads the 90 days of
 * rows each table keeps, and the 5 s limit is on the wait for the lock, not on the scan. Apart from the
 * migration that creates the table of requests, whose foreign keys hold sites, tenants and users until it
 * commits. Re-runnable after a mid-run failure (DROP IF EXISTS). No row is rewritten.
 *
 * A LATER MIGRATION THAT LISTS THE KINDS OF site_notifications OR platform_notifications MUST CARRY THESE TWO
 * AS WELL: each such migration writes the whole list, so a kind it leaves out is refused.
 *
 * down() refuses while notices of these kinds exist (it says how many): they are deleted on purpose before a
 * rollback, never by the rollback itself.
 */
return new class extends Migration
{
    private const array SITE_KINDS = [
        'workflow.assigned', 'workflow.returned', 'workflow.published', 'workflow.pending_review',
        'lead.new', 'security.new_device_login', 'security.two_factor_disabled', 'system.storage_near_limit',
        'security.support_sign_in', 'security.domain_taken_over', 'system.domain_problem',
        'member.access_requested', 'member.role_changed', 'workflow.scheduled', 'member.upgrade_requested',
    ];

    private const string SITE_ADDED = 'system.ai_topup_done';

    private const array PLATFORM_KINDS = ['promotion.submitted', 'promotion.approved', 'promotion.rejected'];

    private const string PLATFORM_ADDED = 'ai.topup_requested';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        $this->listKinds('site_notifications', [...self::SITE_KINDS, self::SITE_ADDED]);
        $this->listKinds('platform_notifications', [...self::PLATFORM_KINDS, self::PLATFORM_ADDED]);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        foreach (['site_notifications' => self::SITE_ADDED, 'platform_notifications' => self::PLATFORM_ADDED] as $table => $kind) {
            $left = DB::table($table)->where('kind', $kind)->count();
            if ($left > 0) {
                throw new RuntimeException("{$left} notices of the kind {$kind} still exist: delete them on purpose first, then roll back.");
            }
        }
        $this->listKinds('site_notifications', self::SITE_KINDS);
        $this->listKinds('platform_notifications', self::PLATFORM_KINDS);
    }

    /** @param list<string> $kinds */
    private function listKinds(string $table, array $kinds): void
    {
        $list = implode(', ', array_map(static fn (string $kind): string => "'{$kind}'", $kinds));

        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_kind_check");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_kind_check CHECK (kind IN ({$list})) NOT VALID");
        DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$table}_kind_check");
    }
};
