<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Models\EditSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Delete the rows of people who left an editor without saying so (a closed laptop, a lost connection):
 * not renewed for KEEP_DAYS. Nobody sees them by then (EditPresence::LIVE_SECONDS); they go so that who
 * worked on what is not kept.
 *
 * Website by website inside Tenancy::enter, in chunks of CHUNK rows, each in its own transaction. A row
 * somebody is renewing at that moment is skipped, never waited for. A website that fails is reported
 * and left for the next night; the others are still purged, and the command then exits non-zero so the
 * scheduler's failure hooks see it. Scheduled daily.
 */
final class PurgeEditSessions extends Command
{
    public const int KEEP_DAYS = 1;

    private const int CHUNK = 1000;

    #[\Override]
    protected $signature = 'presence:purge';

    #[\Override]
    protected $description = 'Delete what people who left an editor without closing it left behind';

    public function handle(Tenancy $tenancy): int
    {
        $cutoff = CarbonImmutable::now()->subDays(self::KEEP_DAYS);
        $purged = 0;
        $failed = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            try {
                do {
                    $done = $tenancy->enter($siteId, fn (): int => $this->purgeChunk($cutoff));
                    $purged += $done;
                } while ($done === self::CHUNK);
            } catch (Throwable $e) {
                report($e);
                $this->error("Site {$siteId}: its rows are left for the next run.");
                $failed++;
            }
        }

        $this->info("Purged {$purged} editor row(s) not renewed for ".self::KEEP_DAYS." day(s), {$failed} site(s) failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function purgeChunk(CarbonImmutable $cutoff): int
    {
        $ids = EditSession::query()->where('seen_at', '<', $cutoff)
            ->orderBy('id')->limit(self::CHUNK)
            ->lock('for update skip locked')
            ->pluck('id')->all();

        return $ids === [] ? 0 : Cast::int(EditSession::query()->whereKey($ids)->delete());
    }
}
