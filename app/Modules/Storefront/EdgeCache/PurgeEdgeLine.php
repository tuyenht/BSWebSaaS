<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Support\EdgePurgeAnswer;
use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends one Cloudflare purge call for what waits in EdgePurgeLine: the hosts of as many websites as
 * fit in 100 names, at the pace of EdgePurgePace. One run is one call and one token; while something
 * still waits it queues itself again. A website with more names than a call takes goes in calls of
 * its own, one a run, and is done after the last.
 *
 * One queued job for the whole platform. Its lock goes as processing starts, so a write made while it
 * runs can queue the next; the line's lease keeps that one from sending the same call, and it comes
 * back two seconds later.
 *
 * Members leave the line only after their call was accepted. When the edge could not take a call, the
 * home pages of its hosts go by URL (once for each change) and the whole line waits, a minute longer
 * each time up to five. When the edge refused a call for what it names, the others go on at once and
 * the members of that call go apart until the refused name stands alone (EdgePurgeLine). It never
 * gives up: a member waiting too long raises the alarm (EdgePurgeAlarm) until it goes through.
 *
 * Only hosts inside the platform's zone go (PurgeSiteEdgeCache::inZone); a member with none leaves
 * the line without a call.
 */
final class PurgeEdgeLine implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Milliseconds before a job that found another run at work comes back. */
    private const int BUSY_MS = 2000;

    /** A minute more than the longest delay it is queued with, so a job lost in the queue holds the next back no longer than that. */
    public int $uniqueFor = 360;

    public function uniqueId(): string
    {
        return 'platform';
    }

    public function handle(EdgePurgeLine $line, EdgePurgePace $pace, EdgeCache $edge, SiteDirectory $sites): void
    {
        $lease = $line->lease();
        if ($lease === null) {
            $this->again(self::BUSY_MS);

            return;
        }

        try {
            $next = $this->run($line, $pace, $edge, $sites);
        } finally {
            $line->release($lease);
        }

        if ($next !== null) {
            $this->again($next);
        }
    }

    /**
     * One call, when something may go.
     *
     * @return int|null milliseconds until the next run; null when none is to be queued here
     */
    private function run(EdgePurgeLine $line, EdgePurgePace $pace, EdgeCache $edge, SiteDirectory $sites): ?int
    {
        $line->started();

        $hold = $line->holdMs();
        if ($hold > 0) {
            return $hold;
        }

        $taken = $line->take();
        if ($taken['members'] === []) {
            return null; // what still waits is not ready: the scheduled run looks again each minute
        }

        ['batch' => $batch, 'hosts' => $hosts, 'sent' => $sent, 'idle' => $idle] = $this->fill($taken['members'], $taken['sent'], $sites);
        $line->done($idle);

        if ($hosts !== []) {
            $apart = $taken['turn'] === 'apart';
            $wait = $pace->take($apart ? EdgePurgePace::LEAVE : 0);
            if ($wait > 0) {
                // a job queued for what goes apart would hold back the next edit's job, so the scheduled run takes it up
                return $apart ? null : $wait;
            }
            if ($taken['turn'] === 'late') {
                $line->lateTurnTaken();
            }

            $names = array_values(array_unique(array_merge(...array_values($hosts))));
            $answer = $edge->purgeHosts($names);
            if ($answer === EdgePurgeAnswer::NotNow) {
                return $this->postpone($line, $edge, $batch, $hosts);
            }
            $line->answered();

            if ($answer === EdgePurgeAnswer::Refused) {
                $line->refused(array_keys($batch));
                if (count($batch) === 1 && count($names) > 1) {
                    $line->addRefused($names); // the names of one website: the good ones must not wait for the bad one
                }
            } elseif ($sent === null) {
                $line->done($batch);
            }
            if ($sent !== null) {
                foreach ($batch as $member => $version) { // the one member of the call
                    $line->partSent($member, $version, $sent);
                }
            }
        }

        return $line->waiting() ? 0 : null;
    }

    /**
     * What goes in this call, in the order it has waited, and the members with nothing (left) to purge.
     *
     * @param  non-empty-array<string, string>  $taken
     * @param  array<string, int>  $alreadySent  member => how many of its names went in earlier calls
     * @return array{batch: array<string, string>, hosts: array<string, list<string>>, sent: int|null, idle: array<string, string>} hosts: member => its names in this call; sent: when the call holds only a part of its one member's names, how many have gone after it
     */
    private function fill(array $taken, array $alreadySent, SiteDirectory $sites): array
    {
        $members = EdgePurgeLine::split(array_keys($taken));
        $ofSites = $sites->hostsOfMany(array_values($members['sites']));

        $batch = $hosts = $idle = $names = [];
        foreach ($taken as $member => $version) {
            $before = $alreadySent[$member] ?? 0;
            $own = isset($members['sites'][$member]) ? ($ofSites[$members['sites'][$member]] ?? []) : [$members['hosts'][$member]];
            $own = array_slice(PurgeSiteEdgeCache::inZone($own), $before);
            if ($own === []) {
                $idle[$member] = $version;

                continue;
            }
            if ($batch === [] && count($own) > EdgePurgeLine::PER_CALL) {
                return ['batch' => [$member => $version], 'hosts' => [$member => array_slice($own, 0, EdgePurgeLine::PER_CALL)], 'sent' => $before + EdgePurgeLine::PER_CALL, 'idle' => $idle];
            }
            $with = $names + array_fill_keys($own, true);
            if (count($with) > EdgePurgeLine::PER_CALL) {
                continue; // a website's hosts stay in one call
            }
            $names = $with;
            $batch[$member] = $version;
            $hosts[$member] = $own;
        }

        return ['batch' => $batch, 'hosts' => $hosts, 'sent' => null, 'idle' => $idle];
    }

    /**
     * The edge could not take the call: the home pages go by URL, once for each change, and the line waits.
     *
     * @param  array<string, string>  $batch
     * @param  array<string, list<string>>  $hosts  member => its names in the call
     */
    private function postpone(EdgePurgeLine $line, EdgeCache $edge, array $batch, array $hosts): int
    {
        ['wait' => $wait, 'homes' => $members] = $line->postponed($batch);

        $homes = [];
        foreach ($members as $member) {
            foreach ($hosts[$member] ?? [] as $host) {
                $homes['https://'.$host.'/'] = true;
            }
        }
        if ($homes !== []) {
            $edge->purgeUrls(array_keys($homes));
        }

        return $wait;
    }

    /**
     * Queue the next run, after a wait when there is one. A synchronous queue cannot hold a job back
     * (it would run at once, over and over), so there the next write or the scheduled run takes the
     * line up again.
     */
    private function again(int $milliseconds): void
    {
        if ($milliseconds === 0) {
            self::dispatch();
        } elseif ($this->job?->getConnectionName() !== 'sync') {
            self::dispatch()->delay((int) ceil($milliseconds / 1000));
        }
    }
}
