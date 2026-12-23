<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends one Cloudflare purge call for what waits in EdgePurgeLine: the hosts of as many websites as
 * fit in 100 names (a website with more gets calls of its own), at the pace of EdgePurgePace. One
 * queued job for the whole platform; the lock goes as processing starts, so a write made while it
 * runs can queue the next. While something still waits it queues itself again.
 *
 * Members leave the line only after their call was accepted. A refusal or network fault keeps them,
 * purges the home pages of their hosts by URL (once for each change) and tries again after a wait
 * that grows by a minute up to five. It never gives up: a member waiting too long raises the alarm
 * (EdgePurgeAlarm) until it goes through.
 *
 * Only hosts inside the platform's zone go (PurgeSiteEdgeCache::inZone); a member with none leaves
 * the line without a call.
 */
final class PurgeEdgeLine implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** The most host names one purge call takes, and so the most members one job looks at. */
    private const int PER_CALL = 100;

    /** Longer than the longest wait a queued job is delayed by. */
    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return 'platform';
    }

    public function handle(EdgePurgeLine $line, EdgePurgePace $pace, EdgeCache $edge, SiteDirectory $sites, EdgePurgeAlarm $alarm): void
    {
        $line->started();
        $alarm->check();

        $hold = $line->holdMs();
        if ($hold > 0) {
            $this->later($hold);

            return;
        }

        $taken = $line->take(self::PER_CALL);
        if ($taken === []) {
            return;
        }

        ['batch' => $batch, 'hosts' => $hosts, 'idle' => $idle] = $this->fill($taken, $sites);
        $line->done($idle);

        if ($hosts !== []) {
            $wait = $pace->take((int) ceil(count($hosts) / self::PER_CALL));
            if ($wait > 0) {
                $this->later($wait);

                return;
            }

            $names = array_values(array_unique(array_merge(...array_values($hosts))));
            if (! $edge->purgeHosts($names)) {
                $this->refused($line, $edge, $batch, $hosts);

                return;
            }
            $line->done($batch);
            $line->succeeded();
        }

        if ($line->waiting()) {
            self::dispatch();
        }
    }

    /**
     * The members that go in this call, in the order they have waited, and those with nothing to purge.
     *
     * @param  array<string, string>  $taken
     * @return array{batch: array<string, string>, hosts: array<string, list<string>>, idle: array<string, string>}
     */
    private function fill(array $taken, SiteDirectory $sites): array
    {
        $members = EdgePurgeLine::split(array_keys($taken));
        $ofSites = $sites->hostsOfMany(array_values($members['sites']));

        $batch = $hosts = $idle = [];
        $names = [];
        foreach ($taken as $member => $version) {
            $own = isset($members['sites'][$member]) ? ($ofSites[$members['sites'][$member]] ?? []) : [$members['hosts'][$member]];
            $own = PurgeSiteEdgeCache::inZone($own);
            if ($own === []) {
                $idle[$member] = $version;

                continue;
            }
            $with = $names + array_fill_keys($own, true);
            // a website's hosts stay in one call; one with more than a call takes goes alone
            if (count($with) > self::PER_CALL && $batch !== []) {
                continue;
            }
            $names = $with;
            $batch[$member] = $version;
            $hosts[$member] = $own;
        }

        return ['batch' => $batch, 'hosts' => $hosts, 'idle' => $idle];
    }

    /**
     * @param  array<string, string>  $batch
     * @param  array<string, list<string>>  $hosts  member => its hosts
     */
    private function refused(EdgePurgeLine $line, EdgeCache $edge, array $batch, array $hosts): void
    {
        ['wait' => $wait, 'homes' => $members] = $line->refused($batch);

        $homes = [];
        foreach ($members as $member) {
            foreach ($hosts[$member] ?? [] as $host) {
                $homes['https://'.$host.'/'] = true;
            }
        }
        if ($homes !== []) {
            $edge->purgeUrls(array_keys($homes));
        }

        $this->later($wait);
    }

    /**
     * Queue the next run after a wait. A synchronous queue cannot hold a job back (it would run at
     * once, over and over), so there the next write or the scheduled run takes the line up again.
     */
    private function later(int $milliseconds): void
    {
        if ($this->job?->getConnectionName() !== 'sync') {
            self::dispatch()->delay((int) ceil($milliseconds / 1000));
        }
    }
}
