<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The daily look at every customer's own domain (design.md §28). Domains expire and get pointed
 * elsewhere without telling anyone:
 *
 *  - a verified domain that no longer points at the platform is marked failing (since when, and
 *    why); when it points here again the mark is cleared. Nothing is removed for failing;
 *  - after 30 days of failing it stops being verified: it no longer resolves or renews its
 *    certificate, and if it was the primary the platform subdomain takes over. The row stays, so
 *    the owner sees what happened and can check it again;
 *  - a domain that was attached but never pointed here is dropped after 7 days of waiting, unless
 *    the other spelling of its name (with or without `www.`) is live on the same site.
 *
 * A week before a failing domain would stop being served it says so once more ('expiring').
 *
 * DNS that gives no answer (`dns_unknown`) proves nothing either way, so one look without an answer
 * changes nothing. The looks without an answer in a row are counted per name, in a cache mark keyed
 * on the name's last definite answer (`checked_at`, which only definite answers write on a live
 * name), so any definite answer starts the count again. From the UNKNOWN_LOOKS-th on, the name
 * counts as failing: a domain whose servers are gone must not stay served for ever; its
 * `checked_at` keeps the time of the last answer. A lost mark only starts the count again: it delays
 * a streak, never starts one. When more than half of the names asked in one sweep get no answer
 * (GUARD_MIN_NAMES asked at least), the fault is more likely the platform's own (its way out to DNS
 * blocked): that sweep counts no look without an answer, and says so in the log.
 *
 * Returns what changed, for the caller to audit, and announces it (DomainNeedsAttention) for the
 * site's managers — once per site and name, both spellings together; a failing streak is told with
 * what to look at for its reason (failingNotice). `domains` is a GLOBAL table (D6): no tenant
 * context. One domain failing to process never stops the rest.
 */
final readonly class DomainHealth
{
    public const int WAIT_DAYS = 7;

    public const int LOST_AFTER_DAYS = 30;

    public const int WARN_DAYS_BEFORE_LOST = 7;

    /** Daily looks without a DNS answer in a row after which a live name counts as failing. */
    public const int UNKNOWN_LOOKS = 3;

    /** Days a count of looks without an answer is kept after its last look. */
    public const int UNKNOWN_MARK_DAYS = 10;

    /** The fewest names a sweep must ask before "most got no answer" points at the platform. */
    public const int GUARD_MIN_NAMES = 5;

    public function __construct(
        private Pointing $pointing,
        private SiteResolver $sites,
    ) {}

    /**
     * The notice for a failing streak that starts for $reason: what the owner must look at differs
     * when the name's DNS service gives no answer, or answers without serving the name.
     *
     * @return 'failing'|'failing_lame'|'failing_unknown'
     */
    public static function failingNotice(?string $reason): string
    {
        return match ($reason) {
            'dns_unknown' => 'failing_unknown',
            'dns_lame' => 'failing_lame',
            default => 'failing',
        };
    }

    /**
     * @return list<array{site_id: int, hostname: string, event: 'failing'|'expiring'|'recovered'|'lost'|'wait_expired'}>
     */
    public function sweep(): array
    {
        $events = [];

        // Without the target's own addresses every domain would look as if it pointed elsewhere:
        // a resolver outage must not mark the whole platform's domains as failing.
        if (! $this->pointing->targetResolves()) {
            report(new RuntimeException('domains:recheck skipped — the target host did not resolve.'));

            return [];
        }

        $asked = 0;
        /** @var array<int, string> $silent id => the name's last definite answer, as its look saw it */
        $silent = [];

        // Announced chunk by chunk: a sweep that dies half-way has already told about what it changed.
        Domain::query()->where('kind', 'custom')->chunkById(200, function (Collection $chunk) use (&$events, &$asked, &$silent): void {
            $outcomes = [];

            foreach ($chunk as $domain) {
                $asked += $domain->verified_at !== null ? 1 : 0;

                try {
                    $event = $this->look($domain);
                } catch (Throwable $e) {
                    report($e);

                    continue;
                }

                if ($event === 'silent') {
                    $silent[$domain->id] = self::lastAnswer($domain);
                } elseif ($event !== null) {
                    $outcomes[] = [$domain, $event];
                }
            }

            $this->announce($outcomes, $events);
        });

        if ($silent === []) {
            return $events;
        }

        if ($asked >= self::GUARD_MIN_NAMES && count($silent) * 2 > $asked) {
            Log::warning('domains:recheck: most names got no DNS answer; no look without an answer was counted this time.', [
                'asked' => $asked,
                'unknown' => count($silent),
            ]);

            return $events;
        }

        foreach (array_chunk($silent, 200, true) as $batch) {
            $outcomes = [];

            foreach (Domain::query()->whereIn('id', array_keys($batch))->orderBy('id')->get() as $domain) {
                try {
                    $event = $this->stillSilent($domain, $batch[$domain->id]);
                } catch (Throwable $e) {
                    report($e);

                    continue;
                }

                if ($event !== null) {
                    $outcomes[] = [$domain, $event];
                }
            }

            $this->announce($outcomes, $events);
        }

        return $events;
    }

    /**
     * Tell each site what changed — one notice per site, name and news — and add it to $events.
     *
     * @param  list<array{0: Domain, 1: 'failing'|'expiring'|'recovered'|'lost'|'wait_expired'}>  $outcomes
     * @param  list<array{site_id: int, hostname: string, event: 'failing'|'expiring'|'recovered'|'lost'|'wait_expired'}>  $events
     */
    private function announce(array $outcomes, array &$events): void
    {
        $notices = [];
        $warned = [];

        foreach ($outcomes as [$domain, $event]) {
            $events[] = ['site_id' => $domain->site_id, 'hostname' => $domain->hostname, 'event' => $event];

            if ($event === 'expiring') {
                $warned[] = self::warningKey($domain);
            }

            $variant = $event === 'failing' ? self::failingNotice($domain->failure_reason) : $event;

            // Both spellings of a name usually change together: one notice for the pair.
            $key = $domain->site_id.'|'.DomainName::pairKey($domain->hostname).'|'.$variant;
            $notices[$key] ??= [
                'site_id' => $domain->site_id,
                'variant' => $variant,
                'hostnames' => [],
                'until' => in_array($event, ['failing', 'expiring'], true) && $domain->failing_since !== null
                    ? CarbonImmutable::instance($domain->failing_since)->addDays(self::LOST_AFTER_DAYS)
                    : null,
            ];
            $notices[$key]['hostnames'][] = $domain->hostname;
        }

        foreach ($notices as $notice) {
            event(new DomainNeedsAttention($notice['site_id'], $notice['variant'], $notice['hostnames'], $notice['until']));
        }

        // The reminder counts as given only once it went out.
        foreach ($warned as $key) {
            Cache::put($key, true, now()->addDays(self::WARN_DAYS_BEFORE_LOST + 1));
        }
    }

    /** One reminder per failing streak: a later streak warns again. */
    private static function warningKey(Domain $domain): string
    {
        return "tenancy:domain-expiring:{$domain->id}:".($domain->failing_since?->getTimestamp() ?? 0);
    }

    /** When a live name last got a definite DNS answer (its `checked_at`, else when it was verified). */
    private static function lastAnswer(Domain $domain): string
    {
        $at = $domain->checked_at ?? $domain->verified_at;

        return $at !== null ? $at->format('U.u') : '-';
    }

    /** The count of looks without an answer since the name's last definite answer. */
    private static function silenceKey(Domain $domain, string $lastAnswer): string
    {
        return "tenancy:domain-dns-silent:{$domain->id}:{$lastAnswer}";
    }

    /**
     * What one look changed; 'silent' when DNS gave no answer, counted once the whole sweep is seen.
     *
     * @return 'failing'|'expiring'|'recovered'|'lost'|'wait_expired'|'silent'|null
     */
    private function look(Domain $domain): ?string
    {
        if ($domain->verified_at === null) {
            // A domain that was live and then lost stays, with its reason, for the owner to see
            // and check again; only a domain that never pointed here expires — and not while the
            // other spelling of its name is live on the same site: pointing it later is enough.
            if ($domain->failing_since === null && $domain->created_at !== null && $domain->created_at->lt(now()->subDays(self::WAIT_DAYS))
                && ! $this->twinIsLive($domain)) {
                return $this->dropsWaiting($domain) ? 'wait_expired' : null;
            }

            return null;
        }

        $problem = $this->pointing->problem($domain->hostname);

        if ($problem === 'dns_unknown') {
            return 'silent';
        }

        if ($problem === null) {
            $recovered = $domain->failing_since !== null;
            if (! $this->note($domain, ['checked_at' => now(), 'failing_since' => null, 'failure_reason' => null])) {
                return null;
            }

            if ($recovered && $domain->is_primary) {
                $this->sites->forgetSite($domain->site_id);   // the site's other hosts send visitors here again
            }

            return $recovered ? 'recovered' : null;
        }

        return $this->fails($domain, $problem, answered: true);
    }

    /** Drop a name that waited too long, unless it went live, was removed, or its other spelling went live since the sweep read it. */
    private function dropsWaiting(Domain $domain): bool
    {
        return DB::transaction(function () use ($domain): bool {
            PrimaryDomain::hold([$domain->site_id]);
            $row = Domain::query()->whereKey($domain->id)->lockForUpdate()->first();

            if ($row === null || $row->verified_at !== null || $row->failing_since !== null || $this->twinIsLive($row)) {
                return false;
            }

            return (bool) $row->delete();
        });
    }

    /**
     * One more look without an answer for a name the sweep found silent. Nothing changes before the
     * UNKNOWN_LOOKS-th in a row, nor when the row changed since its look (no longer live, or answered).
     *
     * @return 'failing'|'expiring'|'lost'|null
     */
    private function stillSilent(Domain $domain, string $lastAnswer): ?string
    {
        if ($domain->verified_at === null || self::lastAnswer($domain) !== $lastAnswer) {
            return null;
        }

        $key = self::silenceKey($domain, $lastAnswer);
        $looks = Cast::int(Cache::get($key)) + 1;
        Cache::put($key, $looks, now()->addDays(self::UNKNOWN_MARK_DAYS));

        return $looks >= self::UNKNOWN_LOOKS ? $this->fails($domain, 'dns_unknown', answered: false) : null;
    }

    /**
     * A live name that does not point here: start or keep its failing streak, remind a week before
     * its end, and stop serving it once the streak is LOST_AFTER_DAYS old.
     *
     * @return 'failing'|'expiring'|'lost'|null
     */
    private function fails(Domain $domain, string $problem, bool $answered): ?string
    {
        $since = $domain->failing_since ?? now();
        $checkedAt = $answered ? now() : $domain->checked_at;
        // A streak that DNS silence keeps going keeps the reason it started with.
        $reason = $answered || $domain->failing_since === null ? $problem : $domain->failure_reason;

        if ($since->lt(now()->subDays(self::LOST_AFTER_DAYS))) {
            $lost = DB::transaction(function () use ($domain, $since, $checkedAt, $reason): bool {
                PrimaryDomain::hold([$domain->site_id]);
                $row = Domain::query()->whereKey($domain->id)->lockForUpdate()->first();

                // Removed, or back since the sweep read it: what was settled meanwhile stands.
                if ($row?->verified_at === null || $row->failing_since === null || ! $row->failing_since->eq($since)) {
                    return false;
                }

                $row->forceFill([
                    'verified_at' => null, 'ssl_status' => null, 'is_primary' => false,
                    'checked_at' => $checkedAt, 'failure_reason' => $reason,
                ])->save();
                PrimaryDomain::fallBackToSubdomain($row->site_id);

                return true;
            });

            if (! $lost) {
                return null;
            }

            $this->sites->forget($domain->hostname);
            $this->sites->forgetSite($domain->site_id);

            return 'lost';
        }

        $first = $domain->failing_since === null;
        if (! $this->note($domain, ['checked_at' => $checkedAt, 'failing_since' => $since, 'failure_reason' => $reason])) {
            return null;
        }

        if ($first && $domain->is_primary) {
            $this->sites->forgetSite($domain->site_id);   // the site's other hosts stop sending visitors here
        }

        if ($first) {
            return 'failing';
        }

        // Once, a week before the end (the sweep marks it given after telling).
        $warnFrom = now()->subDays(self::LOST_AFTER_DAYS - self::WARN_DAYS_BEFORE_LOST);

        return $since->lte($warnFrom) && ! Cache::has(self::warningKey($domain)) ? 'expiring' : null;
    }

    /**
     * Write what a look at a live name found. False, with nothing to tell, when the name was removed
     * or stopped being live since the sweep read it.
     *
     * @param  array<string, mixed>  $found
     */
    private function note(Domain $domain, array $found): bool
    {
        $domain->forceFill($found);

        return Domain::query()->whereKey($domain->id)->whereNotNull('verified_at')->update($domain->getDirty()) === 1;
    }

    private function twinIsLive(Domain $domain): bool
    {
        return Domain::query()
            ->where('site_id', $domain->site_id)
            ->where('hostname', DomainName::sibling($domain->hostname))
            ->whereNotNull('verified_at')
            ->exists();
    }
}
