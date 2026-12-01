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
    protected $signature = 'cms:count-publish-blocked {--list : print the slug of each page counted}';

    #[\Override]
    protected $description = 'Count the live posts and pages whose next update the check before publishing would refuse (reads only; prints counts and slugs, never the content; always exits 0)';

    public function handle(Tenancy $tenancy, PublishChecklist $checklist): int
    {
        $total = ['post' => 0, 'page' => 0, 'live' => 0];
        $failed = 0;

        try {
            // the list of websites is read lazily, while the loop runs
            foreach ($tenancy->siteIds() as $siteId) {
                try {
                    $found = $tenancy->enter($siteId, fn (): array => $this->countSite($checklist, $siteId));
                } catch (Throwable $e) {
                    // the class only: a message may quote what the site holds (the details go to the log)
                    report($e);
                    $failed++;
                    $this->warn("Site {$siteId} could not be read (".$e::class.').');

                    continue;
                }
                foreach ($found as $kind => $count) {
                    $total[$kind] += $count;
                }
                if ($found['post'] + $found['page'] > 0) {
                    $this->line("Site {$siteId}: {$found['post']} post(s), {$found['page']} page(s) of {$found['live']} live.");
                }
            }
        } catch (Throwable $e) {
            report($e);
            $this->warn('The list of websites could not be read (only part was counted): '.$e::class.'.');
        }

        $this->info("Refused at their next update: {$total['post']} post(s), {$total['page']} page(s) of {$total['live']} live. Nothing was changed.");

        if ($failed > 0) {
            $this->warn("{$failed} site(s) could not be read and are not in the count.");
        }

        // a count, never a gate: a release that prints it goes on whatever it finds
        return self::SUCCESS;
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
                        // slugs and counts only: a page's own text stays off the release log
                        $locales = array_values(array_unique(array_map(static fn (array $error): string => $error['locale'], $errors)));
                        $slugs = array_map(static fn (string $locale): string => $locale.':'.($entry->translationFor($locale)->slug ?? '-'), $locales);
                        $this->line("  site {$siteId} {$entry->type} ".implode(' ', $slugs).' · '.count($errors).' error(s)');
                    }
                }
            });

        return $found;
    }
}
