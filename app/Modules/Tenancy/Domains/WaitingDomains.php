<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * The frequent look at the names still waiting (design.md §28), so a name pointed — or proved — and
 * never checked by hand still goes live, and gets HTTPS at once (CheckDomain requests it). A name
 * attached in the last hour is looked at every minute (`recent`: the owner is most likely pointing
 * it right now); every waiting name every 15 minutes. It is the owner's own check, run for them:
 *
 *  - only spellings that never went live: not verified and with no failing streak — a name still
 *    to be pointed, one another site holds that waits for its TXT proof, or the other spelling of
 *    a live name the owner has not pointed yet. Live, failing and stopped names are the daily
 *    sweep's (DomainHealth);
 *  - one check per pair and run: a waiting spelling is checked with its other spelling when that
 *    one waits too (CheckDomain checks both); a spelling whose other one is live is checked alone;
 *  - the DNS lookups (CheckDomain::probe) run before the site's transaction opens; only the write
 *    runs inside it, so no transaction stays open and no row stays locked while DNS answers;
 *  - read by keyset in chunks and stopped once the time budget is spent (a slow resolver never
 *    makes one run reach the next). The next run starts after the last row this one reached and
 *    wraps round to the start, so every waiting name is reached however slow the first ones are.
 *    The every-minute look keeps its own place and a budget that ends inside its minute
 *    (RECENT_BUDGET_SECONDS); with no name attached in the last hour it asks DNS nothing;
 *  - idempotent: a verified name leaves the set; a name still waiting is only looked at again.
 *
 * Without the target's own addresses nothing is checked (a resolver outage is not the customers'
 * fault). One name failing to process never stops the rest. `domains` is a GLOBAL table (D6): read
 * with no tenant context; each write runs inside its site's.
 *
 * Returns the names this run verified, for the caller to audit, each with the names whose HTTPS the
 * check requested (`https`, on the first name of the pair the check verified).
 */
final readonly class WaitingDomains
{
    public const int CHUNK = 100;

    /** Where the next run starts: the id of the last waiting row a run reached (0 = the start). */
    public const string RESUME_KEY = 'domains:recheck-waiting:after';

    /** The same for the every-minute look at the names attached in the last hour. */
    public const string RECENT_RESUME_KEY = 'domains:recheck-waiting:recent:after';

    /** A name attached this long ago or less is looked at every minute. */
    public const int RECENT_MINUTES = 60;

    /** The every-minute look stops taking new names after this long, so it ends within its minute. */
    public const int RECENT_BUDGET_SECONDS = 45;

    public function __construct(
        private Pointing $pointing,
        private Tenancy $tenancy,
        private CheckDomain $check,
    ) {}

    /**
     * @param  int|null  $budgetSeconds  stop taking new names after this long (config by default;
     *                                   for `recent`, no longer than RECENT_BUDGET_SECONDS)
     * @param  bool  $recent  only the names attached in the last RECENT_MINUTES
     * @return list<array{site_id: int, hostname: string, evicted: list<int>, https: list<string>}>
     */
    public function recheck(?int $budgetSeconds = null, bool $recent = false): array
    {
        $since = $recent ? CarbonImmutable::now()->subMinutes(self::RECENT_MINUTES) : null;

        // Every minute, most often for nothing: not even the target host is asked about then.
        if ($since !== null && ! $this->waiting($since)->exists()) {
            return [];
        }

        // The time spent looking up the target host counts too.
        $started = CarbonImmutable::now();

        if (! $this->pointing->targetResolves()) {
            report(new RuntimeException('domains:recheck-waiting skipped — the target host did not resolve.'));

            return [];
        }

        $budget = $budgetSeconds ?? Cast::int(config('tenancy.custom_domains.recheck_budget_seconds'), 600);
        if ($recent && $budgetSeconds === null) {
            $budget = min($budget, self::RECENT_BUDGET_SECONDS);
        }
        $deadline = $started->addSeconds(max(0, $budget));
        $resumeKey = $recent ? self::RECENT_RESUME_KEY : self::RESUME_KEY;
        $after = $this->resumeAfter($resumeKey);
        /** @var array{verified: list<array{site_id: int, hostname: string, evicted: list<int>, https: list<string>}>, seen: array<string, true>, last: int, stopped: bool} $state */
        $state = ['verified' => [], 'seen' => [], 'last' => $after, 'stopped' => false];

        $visit = function (Collection $chunk) use (&$state, $deadline): bool {
            foreach ($chunk as $row) {
                assert($row instanceof Domain);
                $key = $row->site_id.'|'.DomainName::pairKey($row->hostname);

                // Both spellings of a pair are checked together: the second one of the run is done,
                // and is passed even after the budget ran out, so the next run never starts there.
                if (isset($state['seen'][$key])) {
                    $state['last'] = $row->id;

                    continue;
                }

                if (CarbonImmutable::now()->gte($deadline)) {
                    $state['stopped'] = true;

                    return false;
                }

                $state['last'] = $row->id;
                $state['seen'][$key] = true;

                foreach ($this->checkOne($row) as $name) {
                    $state['verified'][] = $name;
                }
            }

            return true;
        };

        // From where the last run stopped to the end, then round from the start up to there.
        $this->waiting($since)->where('id', '>', $after)->chunkById(self::CHUNK, $visit);

        if (! $state['stopped'] && $after > 0) {
            $this->waiting($since)->where('id', '<=', $after)->chunkById(self::CHUNK, $visit);
        }

        $this->saveResume($resumeKey, $state['stopped'] ? $state['last'] : 0);

        return $state['verified'];
    }

    /** Where the last run stopped; the start when the cache cannot say (the run goes on regardless). */
    private function resumeAfter(string $key): int
    {
        try {
            return Cast::int(Cache::get($key), 0);
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** A cache that cannot keep the place costs the next run its head start, never this run's names. */
    private function saveResume(string $key, int $after): void
    {
        try {
            Cache::forever($key, $after);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  CarbonImmutable|null  $since  only the names attached since then
     * @return Builder<Domain>
     */
    private function waiting(?CarbonImmutable $since = null): Builder
    {
        return Domain::query()
            ->where('kind', 'custom')->whereNull('verified_at')->whereNull('failing_since')
            ->when($since !== null, fn (Builder $query) => $query->where('created_at', '>=', $since))
            // As a check by hand: a site that is not served (suspended, archived…) claims nothing.
            ->whereExists(fn (QueryBuilder $site) => $site->selectRaw('1')->from('sites')
                ->whereColumn('sites.id', 'domains.site_id')->where('sites.status', 'active'))
            ->select(['id', 'site_id', 'hostname']);
    }

    /**
     * Check one waiting spelling (and its other spelling with it) as its owner would.
     *
     * @return list<array{site_id: int, hostname: string, evicted: list<int>, https: list<string>}>
     */
    private function checkOne(Domain $row): array
    {
        try {
            $probe = $this->check->probe($row->hostname, $row->site_id);
            $result = $this->tenancy->enter($row->site_id, fn (): DomainCheck => $this->check->apply($probe));
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $verified = [];
        // The HTTPS request covers the pair: it rides on the first name verified.
        $https = $result->httpsRequested;

        if ($result->verified()) {
            $verified[] = ['site_id' => $row->site_id, 'hostname' => $row->hostname, 'evicted' => $result->evictedSiteIds, 'https' => $https];
            $https = [];
        }

        if ($result->twin?->verified() === true) {
            $verified[] = ['site_id' => $row->site_id, 'hostname' => DomainName::sibling($row->hostname), 'evicted' => $result->twin->evictedSiteIds, 'https' => $https];
        }

        return $verified;
    }
}
