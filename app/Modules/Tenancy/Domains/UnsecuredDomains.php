<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\EnableHttps;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The verified names whose HTTPS is neither on nor on its way, asked for again with no step of the
 * owner's (design.md §28), on the same runs as the look at the waiting names:
 *
 *  - a verified name whose certificate was never requested (`ssl_status` NULL) — verified before
 *    requests followed verification, or its request had to wait (asked moments ago, or a failed
 *    job's hold on the name);
 *  - a `pending` name whose job is gone: requested longer ago than a job can take
 *    (STALE_AFTER_SECONDS) and no job in flight for it;
 *  - a `failed` name that HttpsRetries says is due: its hold has ended, enough time has passed
 *    since its failure or its last automatic retry, and a fresh look finds it pointing here.
 *
 * Each is requested through EnableHttps::automatically, the request a verification makes, so the
 * certificate authority's limits hold here too; a request that must wait is left for a later run.
 * One run requests at most PER_RUN names, oldest rows first (each spelling a request covered counts;
 * a row that only had to wait, was not due or broke does not), so a backlog — the first run after
 * this came in, a queue that was down — reaches the certificate authority a little at a time; the
 * rest wait for the next runs. A failing name is left alone (it does not point here), and is never
 * requested along with its twin; the owner's «Thử lại» stays for a `failed` one too. Only sites
 * that are served (status active), as for the waiting names.
 *
 * A run stops taking new names once its time budget is spent (BUDGET_SECONDS; the every-minute
 * run, which looks only at the names attached in the last hour, RECENT_BUDGET_SECONDS), so a slow
 * DNS look at failed names never makes it reach its schedule lock's end. A run that stopped — on
 * its budget or on PER_RUN — leaves its place, and the next one starts after the last row it reached
 * and wraps round to the start, as WaitingDomains does, so every name is reached however slow the
 * first ones are.
 *
 * `domains` is a GLOBAL table (D6): read with no tenant context; each request runs inside its
 * site's. One name failing to process never stops the rest.
 */
final readonly class UnsecuredDomains
{
    public const int CHUNK = 100;

    /** The most names one run requests a certificate for. */
    public const int PER_RUN = 25;

    /** A `pending` row this old, with no job in flight, lost its job: the retry window and a margin. */
    public const int STALE_AFTER_SECONDS = IssueDomainCertificate::SETTLES_WITHIN + 900;

    /**
     * The 15-minute run stops taking new names after this long: with the waiting names' own budget
     * and one last DNS look it ends well inside its 20-minute schedule lock.
     */
    public const int BUDGET_SECONDS = 240;

    /** The same for the every-minute run (its schedule lock is 5 minutes). */
    public const int RECENT_BUDGET_SECONDS = 10;

    /** Where the next 15-minute run starts: the id of the last row a run reached (0 = the start). */
    public const string RESUME_KEY = 'domains:https-unsecured:after';

    /** The same for the every-minute run. */
    public const string RECENT_RESUME_KEY = 'domains:https-unsecured:recent:after';

    public function __construct(
        private Tenancy $tenancy,
        private EnableHttps $https,
        private HttpsRetries $retries,
    ) {}

    /**
     * @param  bool  $recent  only the names attached in the last WaitingDomains::RECENT_MINUTES
     * @param  int|null  $budgetSeconds  stop taking new names after this long (BUDGET_SECONDS, or
     *                                   RECENT_BUDGET_SECONDS for `recent`, by default)
     * @return list<array{site_id: int, https: list<string>}> the requests made, one per pair
     */
    public function request(bool $recent = false, ?int $budgetSeconds = null): array
    {
        $since = $recent ? CarbonImmutable::now()->subMinutes(WaitingDomains::RECENT_MINUTES) : null;
        $budget = $budgetSeconds ?? ($recent ? self::RECENT_BUDGET_SECONDS : self::BUDGET_SECONDS);
        $deadline = CarbonImmutable::now()->addSeconds(max(0, $budget));
        $resumeKey = $recent ? self::RECENT_RESUME_KEY : self::RESUME_KEY;
        $after = $this->resumeAfter($resumeKey);
        /** @var array{requested: list<array{site_id: int, https: list<string>}>, seen: array<string, true>, handled: int, last: int, stopped: bool} $state */
        $state = ['requested' => [], 'seen' => [], 'handled' => 0, 'last' => $after, 'stopped' => false];

        $visit = function (Collection $chunk) use (&$state, $deadline): bool {
            foreach ($chunk as $row) {
                assert($row instanceof Domain);

                // One request may cover both spellings of a name: stop while two more still fit.
                if ($state['handled'] > self::PER_RUN - 2) {
                    $state['stopped'] = true;

                    return false;
                }

                $key = $row->site_id.'|'.DomainName::pairKey($row->hostname);

                // Both spellings are requested together. A spelling whose job is still running does
                // not stand for its pair: the other one is still looked at. Neither is worth the
                // next run starting there, so both are passed even after the budget ran out.
                if (isset($state['seen'][$key]) || ($row->ssl_status === 'pending' && IssueDomainCertificate::inFlight($row->site_id, $row->hostname))) {
                    $state['last'] = $row->id;

                    continue;
                }

                if (CarbonImmutable::now()->gte($deadline)) {
                    $state['stopped'] = true;

                    return false;
                }

                $state['last'] = $row->id;
                $state['seen'][$key] = true;
                $names = $this->requestOne($row);

                if ($names !== []) {
                    $state['requested'][] = ['site_id' => $row->site_id, 'https' => $names];
                    $state['handled'] += count($names);
                }
            }

            return true;
        };

        // From where the last run stopped to the end, then round from the start up to there.
        $this->unsecured($since)->where('id', '>', $after)->chunkById(self::CHUNK, $visit);

        if (! $state['stopped'] && $after > 0) {
            $this->unsecured($since)->where('id', '<=', $after)->chunkById(self::CHUNK, $visit);
        }

        $this->saveResume($resumeKey, $state['stopped'] ? $state['last'] : 0);

        return $state['requested'];
    }

    /**
     * Request one unsecured pair, when it may be requested now.
     *
     * @return list<string> the names whose certificate was requested now
     */
    private function requestOne(Domain $row): array
    {
        $failed = $row->ssl_status === 'failed';

        try {
            // A failed name is asked for again only when it is due (the pair is judged whole).
            if ($failed && ! $this->retries->due($row)) {
                return [];
            }

            $names = $this->tenancy->enter($row->site_id, fn (): array => $this->https->automatically($row->hostname));
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        if ($names !== [] && $failed) {
            $this->retries->retried($row->site_id, $row->hostname);
        }

        return $names;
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

    /** @return Builder<Domain> */
    private function unsecured(?CarbonImmutable $since): Builder
    {
        $stale = CarbonImmutable::now()->subSeconds(self::STALE_AFTER_SECONDS);

        return Domain::query()
            ->where('kind', 'custom')->whereNotNull('verified_at')->whereNull('failing_since')
            ->where(fn (Builder $query) => $query->whereNull('ssl_status')
                ->orWhere('ssl_status', 'failed')
                ->orWhere(fn (Builder $pending) => $pending->where('ssl_status', 'pending')->where('updated_at', '<', $stale)))
            ->when($since !== null, fn (Builder $query) => $query->where('created_at', '>=', $since))
            ->whereExists(fn (QueryBuilder $site) => $site->selectRaw('1')->from('sites')
                ->whereColumn('sites.id', 'domains.site_id')->where('sites.status', 'active'))
            ->select(['id', 'site_id', 'hostname', 'ssl_status', 'updated_at']);
    }
}
