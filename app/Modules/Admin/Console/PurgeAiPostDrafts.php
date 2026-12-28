<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Delete the posts AI wrote that nobody changed for AiPostDraft::KEEP_DAYS days (`expires_at`), and with
 * them the customers' texts they were written from; and the runs over a text (AiTextRun), by the same rule.
 * The posts themselves are never touched.
 *
 * Website by website inside Tenancy::enter, in chunks of CHUNK rows, each in its own transaction. A row
 * somebody is changing at that moment is skipped, never waited for. A website that fails is reported and
 * left for the next night; the command then exits non-zero so the scheduler's failure hooks see it.
 */
final class PurgeAiPostDrafts extends Command
{
    private const int CHUNK = 200;

    #[\Override]
    protected $signature = 'ai:purge-drafts';

    #[\Override]
    protected $description = 'Delete the posts AI drafted that nobody changed for seven days';

    public function handle(Tenancy $tenancy): int
    {
        $now = CarbonImmutable::now();
        $purged = [AiPostDraft::class => 0, AiTextRun::class => 0];
        $failed = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            try {
                foreach (array_keys($purged) as $model) {
                    do {
                        $done = $tenancy->enter($siteId, fn (): int => $this->purgeChunk($model, $now));
                        $purged[$model] += $done;
                    } while ($done === self::CHUNK);
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("Site {$siteId}: its drafts are left for the next run.");
                $failed++;
            }
        }

        $this->info("Purged {$purged[AiPostDraft::class]} AI post draft(s), {$failed} site(s) failed; {$purged[AiTextRun::class]} run(s) over a text.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param  class-string<AiPostDraft|AiTextRun>  $model */
    private function purgeChunk(string $model, CarbonImmutable $now): int
    {
        $ids = $model::query()->where('expires_at', '<', $now)
            ->orderBy('expires_at')->limit(self::CHUNK)
            ->lock('for update skip locked')
            ->pluck('id')->all();

        return $ids === [] ? 0 : Cast::int($model::query()->whereKey($ids)->delete());
    }
}
