<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Actions\EnableHttps;
use App\Modules\Tenancy\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * When a verified name whose HTTPS ended `failed` is asked for again with no step of the owner's
 * (design.md §28; UnsecuredDomains makes the request). The certificate authority counts every
 * failed validation against the name, so a name that would only fail again is never asked for:
 *
 *  - the hold a failed job left on the name has ended (EnableHttps::waitSeconds), for every failed
 *    spelling of the pair;
 *  - spacing: FIRST_AFTER_SECONDS since the failure before the first automatic retry, then
 *    NEXT_AFTER_SECONDS since the last automatic retry before each one after;
 *  - a fresh DNS look, within CheckDomain::DNS_BUDGET_SECONDS, finds every failed spelling pointing
 *    here (Pointing: every address is the target's, so a name behind a proxy does not). Any other
 *    answer, and the name waits for a later run. No answer at all, and the pair is not looked at
 *    again for UNKNOWN_BACKOFF_SECONDS (a cache mark), so a name whose servers stay silent does
 *    not spend every run's time; a lost mark only means one more look;
 *  - a spelling that is failing (it stopped pointing here) is no part of the pair's retry: it is
 *    never requested (EnableHttps::automatically), so it is neither looked at nor waited for.
 *
 * The automatic retries of a pair (both spellings together, one request covers both) are counted
 * in a cache mark: how many, and when the last one went out, kept MARK_DAYS after it. Without the
 * mark the row's last change (its failure) stands for the last retry and it counts as the first:
 * a lost mark allows one retry, then the mark is written again — never a burst.
 *
 * `domains` is a GLOBAL table (D6): read with no tenant context.
 */
final readonly class HttpsRetries
{
    /** Seconds after the failure before the first automatic retry. */
    public const int FIRST_AFTER_SECONDS = 6 * 3600;

    /** Seconds after an automatic retry before the next one. */
    public const int NEXT_AFTER_SECONDS = 24 * 3600;

    /** Days the count of automatic retries is kept after the last one. */
    public const int MARK_DAYS = 30;

    /** Seconds a pair whose fresh look got no DNS answer is not looked at again. */
    public const int UNKNOWN_BACKOFF_SECONDS = 6 * 3600;

    public function __construct(
        private Pointing $pointing,
        private DnsDeadline $deadline,
    ) {}

    /** May the failed $row (with the other spelling of its pair) be asked for again now? */
    public function due(Domain $row): bool
    {
        $mark = $this->mark($row->site_id, $row->hostname);
        $last = $mark['at'] ?? $row->updated_at?->getTimestamp() ?? 0;
        $spacing = $mark['count'] > 0 ? self::NEXT_AFTER_SECONDS : self::FIRST_AFTER_SECONDS;

        if (CarbonImmutable::now()->getTimestamp() - $last < $spacing) {
            return false;
        }

        // Both spellings are requested together: each failed one must be free and point here.
        $failed = Domain::query()
            ->where('site_id', $row->site_id)->where('kind', 'custom')
            ->whereIn('hostname', [$row->hostname, DomainName::sibling($row->hostname)])
            ->whereNotNull('verified_at')->whereNull('failing_since')->where('ssl_status', 'failed')
            ->get(['hostname'])->map(fn (Domain $domain): string => $domain->hostname)->all();

        foreach ($failed as $host) {
            if (EnableHttps::waitSeconds($host) > 0) {
                return false;
            }
        }

        if ($this->backingOff($row->site_id, $row->hostname)) {
            return false;
        }

        $problem = $this->deadline->within(CheckDomain::DNS_BUDGET_SECONDS, function () use ($failed): ?string {
            foreach ($failed as $host) {
                $problem = $this->pointing->problem($host);

                if ($problem !== null) {
                    return $problem;
                }
            }

            return null;
        });

        if ($problem === 'dns_unknown') {
            $this->backOff($row->site_id, $row->hostname);
        }

        return $problem === null;
    }

    /** An automatic retry of the pair went out now. */
    public function retried(int $siteId, string $host): void
    {
        $count = $this->mark($siteId, $host)['count'];

        try {
            Cache::put(self::key($siteId, $host), ['count' => $count + 1, 'at' => CarbonImmutable::now()->getTimestamp()], CarbonImmutable::now()->addDays(self::MARK_DAYS));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** HTTPS came on: the next failure of the pair starts again from the first spacing, and is told. */
    public function forget(int $siteId, string $host): void
    {
        try {
            Cache::forget(self::key($siteId, $host));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * How many automatic retries the pair had, and when the last one went out (null: none known).
     * A mark the cache lost, or cannot read, counts as none.
     *
     * @return array{count: int, at: int|null}
     */
    public function mark(int $siteId, string $host): array
    {
        try {
            $mark = Cache::get(self::key($siteId, $host));
        } catch (Throwable $e) {
            report($e);
            $mark = null;
        }

        if (! is_array($mark) || ! is_numeric($mark['count'] ?? null) || ! is_numeric($mark['at'] ?? null)) {
            return ['count' => 0, 'at' => null];
        }

        return ['count' => max(0, Cast::int($mark['count'])), 'at' => Cast::int($mark['at'])];
    }

    private static function key(int $siteId, string $host): string
    {
        return 'domain-https:auto-retry:'.$siteId.':'.DomainName::pairKey($host);
    }

    /** The pair's last look got no DNS answer, less than UNKNOWN_BACKOFF_SECONDS ago. */
    private function backingOff(int $siteId, string $host): bool
    {
        try {
            return Cache::has(self::unknownKey($siteId, $host));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function backOff(int $siteId, string $host): void
    {
        try {
            Cache::put(self::unknownKey($siteId, $host), true, self::UNKNOWN_BACKOFF_SECONDS);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function unknownKey(int $siteId, string $host): string
    {
        return 'domain-https:auto-retry-unknown:'.$siteId.':'.DomainName::pairKey($host);
    }
}
