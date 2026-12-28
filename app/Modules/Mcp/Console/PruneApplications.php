<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Console;

use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deletes applications that registered and were never allowed anywhere: no connection, code or token. Anybody
 * may register one, so they pile up. The app's own database role may not delete them and sees no website's
 * connections, so this runs on the admin connection only, by hand (docs/runbooks/prod-deploy.md), never from
 * the scheduler.
 */
final class PruneApplications extends Command
{
    private const int CHUNK = 500;

    /** What an application that was used left behind. */
    private const array USED_IN = ['mcp_grants' => 'oauth_client_id', 'oauth_auth_codes' => 'client_id', 'oauth_access_tokens' => 'client_id'];

    #[\Override]
    protected $signature = 'mcp:prune-applications
        {--days=30 : Only applications registered longer ago than this}
        {--dry-run : Count, delete nothing}';

    #[\Override]
    protected $description = 'Delete MCP applications that registered but were never allowed into a website (admin database role only)';

    public function handle(): int
    {
        $days = Cast::int($this->option('days'));
        if ($days < 1) {
            $this->error('--days must be 1 or more: an application registers minutes before somebody allows it.');

            return self::FAILURE;
        }

        $db = DB::connection('pgsql_admin');
        // A role that row security filters would find no connection and take every application for unused.
        if ($db->scalar('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user') !== true) {
            $this->error('This database role cannot see every website\'s connections. Run it through the migrate container.');

            return self::FAILURE;
        }

        $before = now()->subDays($days);
        if ($this->option('dry-run') === true) {
            $this->info($this->unused($db)->where('created_at', '<', $before)->count().' unused applications would be deleted.');

            return self::SUCCESS;
        }

        $deleted = 0;
        $after = null;
        do {
            [$looked, $gone, $after] = $db->transaction(fn (): array => $this->chunk($db, $before->toIso8601String(), $after));
            $deleted += $gone;
        } while ($looked === self::CHUNK);

        $this->info("Deleted {$deleted} unused applications.");

        return self::SUCCESS;
    }

    /**
     * Locks some, then deletes in a second statement those still unused: it sees what was committed while the
     * first one ran, and nobody can allow a locked application until this ends. One statement for both could
     * wait for a connection being saved and then delete it along with its application. An application somebody
     * is allowing right now is skipped.
     *
     * @return array{int, int, string|null} how many were looked at, how many deleted, the last id
     */
    private function chunk(Connection $db, string $before, ?string $after): array
    {
        $ids = array_map(Cast::string(...), $this->unused($db)->where('created_at', '<', $before)
            ->when($after !== null, static fn (Builder $query): Builder => $query->where('id', '>', $after))
            ->orderBy('id')->limit(self::CHUNK)->lock('for update skip locked')->pluck('id')->all());
        if ($ids === []) {
            return [0, 0, $after];
        }

        return [count($ids), $this->unused($db)->whereIn('id', $ids)->delete(), end($ids)];
    }

    private function unused(Connection $db): Builder
    {
        $applications = $db->table('oauth_clients');
        foreach (self::USED_IN as $table => $column) {
            $applications->whereNotExists(static fn (Builder $used): Builder => $used->selectRaw('1')->from($table)->whereColumn("{$table}.{$column}", 'oauth_clients.id'));
        }

        return $applications;
    }
}
