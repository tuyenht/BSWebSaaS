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
 * publishing (a template's sample text still word for word, a placeholder, a reference that leads nowhere)
 * in one of their live languages. Nothing is taken down: the next «Cập nhật» of that language is refused until
 * it is fixed. Run it before a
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
        /** @var list<string> $unread */
        $unread = [];
        $listFailed = null;
        $lastRead = null;

        try {
            // the list of websites is read lazily, while the loop runs
            foreach ($tenancy->siteIds() as $siteId) {
                $lastRead = $siteId;
                try {
                    $found = $tenancy->enter($siteId, fn (): array => $this->countSite($checklist, $siteId));
                } catch (Throwable $e) {
                    $this->logQuietly($e);
                    $unread[] = "Site {$siteId}: could not be read (".$e::class.').';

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
            $this->logQuietly($e);
            $listFailed = $e::class;
        }

        // a count with a gap says so on its own line, so a reader of that line alone is not misled
        $incomplete = $unread !== [] || $listFailed !== null;
        $this->info(($incomplete ? 'INCOMPLETE: ' : '')."Refused at their next update: {$total['post']} post(s), {$total['page']} page(s) of {$total['live']} live. Nothing was changed.");
        foreach ($unread as $line) {
            $this->warn($line);
        }
        if ($unread !== []) {
            $this->warn(count($unread).' site(s) could not be read and are not in the count.');
        }
        if ($listFailed !== null) {
            $this->warn("The list of websites could not be read ({$listFailed}): ".($lastRead === null ? 'no website was counted.' : "websites after site {$lastRead} are not in the count."));
        }

        // a count, never a gate: a release that prints it goes on whatever it finds
        return self::SUCCESS;
    }

    /**
     * The details go to the log, never to the output (a database error quotes SQL and its values). A log
     * that cannot be written does not stop the count either.
     */
    private function logQuietly(Throwable $e): void
    {
        rescue(static fn () => report($e), report: false);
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
                    $errors = $checklist->errors(PublishChecklist::bodiesOf($entry, going: [], keepsLive: false));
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
