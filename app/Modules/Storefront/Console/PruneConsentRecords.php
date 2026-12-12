<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Console;

use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Retention of visitors' consent: a record is kept 36 months (12 valid + 24 kept as proof), then
 * removed; so is a banner text past 36 months that no record points at any more and that is no
 * longer its language's current one: a newer notice of its language exists, and for a text the
 * website published itself (ConsentNotices), a newer one it published (its pages lay the newest
 * own words over the defaults, however many platform versions came after). Scheduled daily
 * (routes/console.php).
 *
 * Website by website, as the app's role, inside each website's tenant context (RLS): the RESTRICTIVE
 * delete policy of the two tables still decides what may go, so this command cannot remove a live
 * row even if its query were wrong. A website's expired records go BATCH rows per transaction — for
 * each of its few notices, one range of the (site_id, notice_id, created_at) index — so a website
 * with years of records never holds one long transaction, and a website with nothing to remove costs
 * one short transaction of index probes. Its old notices go in the same transaction as its last
 * batch. A website that fails is reported and the sweep moves on.
 */
final class PruneConsentRecords extends Command
{
    /** Kept, as the two tables' delete policy says it. */
    public const string RETENTION = '36 months';

    private const string EXPIRED_RECORDS = <<<'SQL'
        delete from consent_records
        where site_id = ?
          and id = any(array(
              select old.id
              from consent_notices n
              cross join lateral (
                  select r.id from consent_records r
                  where r.site_id = n.site_id and r.notice_id = n.id and r.created_at < now() - interval '36 months'
                  limit ?
              ) old
              where n.site_id = ?
              limit ?
          ))
        SQL;

    private const string UNUSED_NOTICES = <<<'SQL'
        delete from consent_notices n
        where n.site_id = ?
          and n.created_at < now() - interval '36 months'
          and not exists (select 1 from consent_records r where r.site_id = n.site_id and r.notice_id = n.id)
          and exists (
              select 1 from consent_notices newer
              where newer.site_id = n.site_id and newer.locale = n.locale and newer.id > n.id
                and (n.version like 'default-%' or newer.version not like 'default-%')
          )
        SQL;

    #[\Override]
    protected $signature = 'consent:prune {--batch=2000 : Records removed per transaction}';

    #[\Override]
    protected $description = 'Remove visitors\' consent records and unused banner texts older than 36 months, on every site.';

    public function handle(Tenancy $tenancy): int
    {
        $batch = max(1, is_numeric($this->option('batch')) ? (int) $this->option('batch') : 2000);
        $records = 0;
        $notices = 0;
        $sites = 0;
        $failed = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            try {
                do {
                    /** @var array{0: int, 1: int} $removed */
                    $removed = $tenancy->enter($siteId, function () use ($siteId, $batch): array {
                        $gone = DB::delete(self::EXPIRED_RECORDS, [$siteId, $batch, $siteId, $batch]);

                        return [$gone, $gone < $batch ? DB::delete(self::UNUSED_NOTICES, [$siteId]) : 0];
                    });
                    $records += $removed[0];
                    $notices += $removed[1];
                } while ($removed[0] === $batch);
                $sites++;
            } catch (Throwable $e) {
                report($e);
                $this->error("Site {$siteId}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->info("Removed {$records} consent record(s) and {$notices} unused notice(s) older than ".self::RETENTION." on {$sites} site(s), {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
