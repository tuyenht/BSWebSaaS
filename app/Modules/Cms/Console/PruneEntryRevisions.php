<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for revision history (config cms.revisions): per (entry, language) the newest `keep`
 * revisions always stay; an older one goes only once it is ALSO older than `days` days. The newest
 * revision is never removed (`keep` is at least 1). Scheduled daily (routes/console.php).
 *
 * Site by site inside each site's tenant context; ranked deletes walking the (site_id, entry_id,
 * locale, created_at DESC, id DESC) index in its own order, --batch rows per statement until none is
 * left. A site is one transaction: a failure (a lock conflict with an editor, say) puts all its batches
 * back, the sweep goes on to the next site, and the next daily run tries that site again.
 */
final class PruneEntryRevisions extends Command
{
    #[\Override]
    protected $signature = 'cms:prune-revisions
        {--keep= : Newest revisions always kept per entry and language (default: cms.revisions.keep)}
        {--days= : Only revisions older than this many days may go (default: cms.revisions.days)}
        {--batch=5000 : Rows removed per statement}';

    #[\Override]
    protected $description = 'Remove revisions beyond the newest N per entry and language once they are older than the retention period, on every site.';

    public function handle(Tenancy $tenancy): int
    {
        $keep = max(1, $this->setting('keep', 20));
        $days = max(1, $this->setting('days', 90));
        $cutoff = now()->subDays($days);
        $batch = max(1, is_numeric($this->option('batch')) ? (int) $this->option('batch') : 5000);
        $deleted = 0;
        $sites = 0;
        $failure = null;

        $prune = static function (int $siteId) use ($keep, $cutoff, $batch): int {
            $ranked = DB::table('entry_revisions')
                ->select(['id', 'created_at'])
                ->selectRaw('row_number() over (partition by entry_id, locale order by created_at desc, id desc) as recency')
                ->where('site_id', $siteId);

            $expired = DB::query()
                ->fromSub($ranked, 'ranked')
                ->select('id')
                ->where('recency', '>', $keep)
                ->where('created_at', '<', $cutoff)
                ->limit($batch);

            // Bounded batches until none is left. Deleting rows ranked past `keep` never changes
            // the rank of the newest `keep`, so re-ranking each round keeps the same rule.
            $gone = 0;
            do {
                $removed = EntryRevision::query()->whereIn('id', $expired)->delete();
                $removed = is_int($removed) ? $removed : 0;
                $gone += $removed;
            } while ($removed > 0);

            return $gone;
        };

        try {
            $tenancy->eachSite($prune, kept: static function (int $gone) use (&$deleted, &$sites): void {
                $deleted += $gone;
                $sites++;
            });
        } catch (SitesFailed $failure) {
            // told below, after what was removed
        }

        $failed = $failure === null ? 0 : count($failure->siteIds);
        $this->info("Removed {$deleted} revision(s) beyond the newest {$keep} and older than {$days} days on {$sites} site(s), {$failed} failed.");

        if ($failure !== null) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** An option when given, else the config value, else the default. */
    private function setting(string $key, int $default): int
    {
        $value = $this->option($key) ?? config("cms.revisions.{$key}");

        return is_numeric($value) ? (int) $value : $default;
    }
}
