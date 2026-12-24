<?php

declare(strict_types=1);

namespace App\Modules\Audit\Console;

use App\Modules\Audit\AuditService;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * For the release that brings the mark AuditService::BY_PLATFORM: rows the staff wrote on websites after
 * the migration marked the old ones and before the new code answered have no mark, so they would name the
 * person to the website. Run once after the workers are reloaded, from the time the release began; the
 * preview (--dry-run) must then say 0.
 *
 * --since is asked for, and at most MAX_DAYS back: a member who joined the staff later keeps their name
 * on the work they did before, and a mark cannot be taken off again.
 *
 * Runs on the privileged connection (the app may only add audit rows, never change one), which the web
 * container does not have: in production it goes through the service that runs the migrations.
 */
final class MarkStaffRows extends Command
{
    public const int MAX_DAYS = 7;

    #[\Override]
    protected $signature = 'audit:mark-staff-rows
        {--since= : When the release began, with its time zone (2026-12-24T09:00:00+07:00)}
        {--dry-run : Count the rows, change nothing}';

    #[\Override]
    protected $description = 'Mark the rows the platform staff wrote on websites while a release was under way.';

    public function handle(): int
    {
        $since = $this->option('since');
        // a time without its zone would be read as UTC and miss, or take in, seven hours
        if (! is_string($since) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:\d\d)$/', $since) !== 1) {
            $this->error('--since is needed: a date, a time and its zone, such as 2026-12-24T09:00:00+07:00.');

            return self::FAILURE;
        }

        try {
            $from = Carbon::parse($since)->utc();
        } catch (Throwable) {
            $this->error('--since is not a date and time.');

            return self::FAILURE;
        }
        if ($from->isFuture() || $from->isBefore(now()->subDays(self::MAX_DAYS))) {
            $this->error('--since must lie in the last '.self::MAX_DAYS.' days.');

            return self::FAILURE;
        }
        $rows = $this->unmarked($from);

        if ($this->option('dry-run')) {
            $this->info('Rows to mark:');
            $this->line((string) $rows->count());

            return self::SUCCESS;
        }

        // an empty detail is stored as a list ([]), which takes no key: it becomes an object
        $marked = $rows->update(['meta' => DB::raw(
            "CASE jsonb_typeof(meta) WHEN 'object' THEN meta ELSE '{}'::jsonb END || '{\"".AuditService::BY_PLATFORM."\": true}'::jsonb",
        )]);
        $this->info("Marked {$marked} row(s).");

        return self::SUCCESS;
    }

    private function unmarked(Carbon $since): Builder
    {
        return DB::connection('pgsql_admin')->table('audit_logs')
            ->where('created_at', '>=', $since)
            ->whereNotNull('site_id')
            ->whereNull('impersonator_id')
            ->where('action', 'not like', 'support.%')
            ->whereRaw("(meta->>'".AuditService::BY_PLATFORM."') IS DISTINCT FROM 'true'")
            ->whereIn('actor_id', fn (Builder $held) => $held->select('held.model_id')->from('model_has_roles', 'held')
                ->join('roles', 'roles.id', '=', 'held.role_id')->whereNull('roles.deleted_at')
                ->where('held.site_id', 0)->where('held.model_type', 'App\Modules\Identity\Models\User')
                ->whereIn('roles.name', ['super_admin', 'support', 'billing']));
    }
}
