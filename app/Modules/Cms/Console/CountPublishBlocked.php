<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/**
 * Read-only: counts, site by site, the live posts and pages whose content would not pass the check before
 * publishing (a template's sample text still word for word, a placeholder, a reference that leads nowhere).
 * Nothing is taken down: their next «Cập nhật» is refused until the content is fixed. Run it before a
 * deploy that turns the check on, to know how many pages that is. Nothing is written.
 */
final class CountPublishBlocked extends Command
{
    #[\Override]
    protected $signature = 'cms:count-publish-blocked {--list : print each page with its first error}';

    #[\Override]
    protected $description = 'Count the live posts and pages whose next update the check before publishing would refuse (changes nothing)';

    public function handle(Tenancy $tenancy, PublishChecklist $checklist): int
    {
        $total = ['post' => 0, 'page' => 0, 'live' => 0];
        $failed = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            try {
                $found = $tenancy->enter($siteId, fn (): array => $this->countSite($checklist, $siteId));
            } catch (Throwable $e) {
                $failed++;
                $this->error("Site {$siteId}: {$e->getMessage()}");

                continue;
            }
            foreach ($found as $kind => $count) {
                $total[$kind] += $count;
            }
            if ($found['post'] + $found['page'] > 0) {
                $this->line("Site {$siteId}: {$found['post']} post(s), {$found['page']} page(s) of {$found['live']} live.");
            }
        }

        $this->info("Refused at their next update: {$total['post']} post(s), {$total['page']} page(s) of {$total['live']} live. Nothing was changed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{post: int, page: int, live: int} */
    private function countSite(PublishChecklist $checklist, int $siteId): array
    {
        $found = ['post' => 0, 'page' => 0, 'live' => 0];
        Entry::query()->where('status', EntryStatus::Published->value)->whereIn('type', ['post', 'page'])
            ->select(['id', 'site_id', 'ulid', 'type', 'status'])
            ->chunkById(200, function ($entries) use ($checklist, $siteId, &$found): void {
                foreach ($entries as $entry) {
                    $found['live']++;
                    $errors = $checklist->errors(PublishChecklist::bodiesOf($entry, going: []));
                    if ($errors === []) {
                        continue;
                    }
                    $found[$entry->type === 'page' ? 'page' : 'post']++;
                    if ($this->option('list') === true) {
                        $this->line("  site {$siteId} {$entry->type} {$entry->ulid}: ".count($errors)." error(s) · {$errors[0]['locale']} · {$errors[0]['text']}");
                    }
                }
            });

        return $found;
    }
}
