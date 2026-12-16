<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Tenancy\Actions\EnableHttps;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 * rest wait for the next runs. A failing name is left alone (it does not point here); the owner's
 * «Thử lại» stays for a `failed` one too. Only sites that are served (status active), as for the
 * waiting names.
 * The every-minute run looks only at the names attached in the last hour.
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

    public function __construct(
        private Tenancy $tenancy,
        private EnableHttps $https,
        private HttpsRetries $retries,
    ) {}

    /**
     * @param  bool  $recent  only the names attached in the last WaitingDomains::RECENT_MINUTES
     * @return list<array{site_id: int, https: list<string>}> the requests made, one per pair
     */
    public function request(bool $recent = false): array
    {
        $since = $recent ? CarbonImmutable::now()->subMinutes(WaitingDomains::RECENT_MINUTES) : null;
        $requested = [];
        $seen = [];
        $handled = 0;

        $this->unsecured($since)->chunkById(self::CHUNK, function (Collection $chunk) use (&$requested, &$seen, &$handled): bool {
            foreach ($chunk as $row) {
                // One request may cover both spellings of a name: stop while two more still fit.
                if ($handled > self::PER_RUN - 2) {
                    return false;
                }

                $key = $row->site_id.'|'.DomainName::pairKey($row->hostname);

                // Both spellings are requested together. A spelling whose job is still running does
                // not stand for its pair: the other one is still looked at.
                if (isset($seen[$key])) {
                    continue;
                }

                if ($row->ssl_status === 'pending' && IssueDomainCertificate::inFlight($row->site_id, $row->hostname)) {
                    continue;
                }

                $seen[$key] = true;
                $failed = $row->ssl_status === 'failed';

                try {
                    // A failed name is asked for again only when it is due (the pair is judged whole).
                    if ($failed && ! $this->retries->due($row)) {
                        continue;
                    }

                    $names = $this->tenancy->enter($row->site_id, fn (): array => $this->https->automatically($row->hostname));
                } catch (Throwable $e) {
                    report($e);

                    continue;
                }

                if ($names !== []) {
                    $requested[] = ['site_id' => $row->site_id, 'https' => $names];
                    $handled += count($names);

                    if ($failed) {
                        $this->retries->retried($row->site_id, $row->hostname);
                    }
                }
            }

            return true;
        });

        return $requested;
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
