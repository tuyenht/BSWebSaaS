<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Models\Domain;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Turn HTTPS on for one of the current site's own domains (design.md §28). It follows verification
 * on its own (automatically(), called by CheckDomain the moment a name goes live, and by the waiting
 * sweep for a verified name whose request never went out or lost its job, or that failed and is due
 * again — UnsecuredDomains, HttpsRetries); handle() is the same request by hand — the owner's retry
 * after a failure. A payment gate, if one comes, sits right before automatically():
 *
 *  - only a VERIFIED domain may have HTTPS: the certificate gate refuses any other, and asking the
 *    certificate authority for a name that does not point here would only burn its failure quota;
 *  - the row goes to `pending` — from then on the certificate gate lets the web server request the
 *    certificate — and a queued job makes the first HTTPS request and records `active`, or `failed`
 *    once its last try found no certificate;
 *  - the certificate authority allows 5 failures per name an hour: one attempt per name every
 *    5 minutes, and none at all while a failed job's hold on the name lasts (an hour from that
 *    job's last try, IssueDomainCertificate::heldUntil) — waitSeconds() says how long is left;
 *  - a spelling that is failing (it stopped pointing here) is never requested by the automatic
 *    path, nor along with its twin;
 *  - one certificate job per site and name at a time: the job's hold is taken here, before the row
 *    is marked `pending`. While it is taken nothing is requested again — by hand that answers
 *    `in_progress` — so a `pending` row always has its job, or had one that is gone;
 *  - a domain whose HTTPS is already on is left alone;
 *  - both spellings of a name (with and without `www.`) get HTTPS from one request.
 *
 * Who may manage a site's domains is the caller's check. Runs inside the tenant context.
 */
final readonly class EnableHttps
{
    private const int RETRY_AFTER_SECONDS = 300;

    public function __construct(
        private CurrentSite $current,
        private SiteResolver $sites,
        private Cache $cache,
    ) {}

    /**
     * The name's other spelling (with or without `www.`) gets HTTPS too once it is verified and
     * not failing: it needs a certificate to redirect `https://` visitors. It follows quietly — a
     * twin that is not pointed yet, has stopped pointing here, or was asked moments ago, never fails
     * the request for the name itself.
     *
     * @return list<string> the names whose certificate was requested now — empty when HTTPS was
     *                      already on for both spellings
     *
     * @throws DomainChangeRejectedException invalid · not_found · not_verified · in_progress · too_many_attempts
     */
    public function handle(string $input): array
    {
        $host = DomainName::parse($input);
        $siteId = $this->current->id();

        $domain = Domain::query()->where('site_id', $siteId)->where('hostname', $host)->where('kind', 'custom')->lockForUpdate()->first();

        if ($domain === null) {
            throw new DomainChangeRejectedException('not_found');
        }

        if ($domain->verified_at === null) {
            throw new DomainChangeRejectedException('not_verified');
        }

        $twin = Domain::query()
            ->where('site_id', $siteId)->where('hostname', DomainName::sibling($host))->where('kind', 'custom')
            ->whereNotNull('verified_at')->whereNull('failing_since')
            ->lockForUpdate()->first();

        $requested = [];

        if ($domain->ssl_status !== 'active') {
            $outcome = $this->request($siteId, $domain);

            if ($outcome === 'busy') {
                throw new DomainChangeRejectedException('in_progress');
            }

            if ($outcome === 'wait') {
                throw new DomainChangeRejectedException('too_many_attempts');
            }

            $requested[] = $domain->hostname;
        }

        if ($twin !== null && $twin->ssl_status !== 'active' && $this->request($siteId, $twin) === 'requested') {
            $requested[] = $twin->hostname;
        }

        return $requested;
    }

    /**
     * HTTPS for a verified name, with no step of the owner's: every VERIFIED spelling of the pair
     * that is not failing and whose certificate is neither on (`active`) nor on its way (its job in
     * flight) is requested, exactly as handle() requests it. Nothing here throws for the name's
     * state — a spelling not verified, or failing (it no longer points here), is never asked for,
     * not even through its healthy twin (the certificate authority would count a failure), and one
     * asked for moments ago, or held, keeps waiting.
     *
     * @return list<string> the names whose certificate was requested now, the running spelling first
     *
     * @throws DomainChangeRejectedException invalid
     */
    public function automatically(string $input): array
    {
        $host = DomainName::parse($input);
        $siteId = $this->current->id();

        $rows = Domain::query()
            ->where('site_id', $siteId)->where('kind', 'custom')->whereIn('hostname', [$host, DomainName::sibling($host)])
            ->whereNotNull('verified_at')->whereNull('failing_since')
            ->orderBy('is_redirect')->orderBy('id')
            ->lockForUpdate()->get();

        $requested = [];

        foreach ($rows as $row) {
            if ($row->ssl_status !== 'active' && $this->request($siteId, $row) === 'requested') {
                $requested[] = $row->hostname;
            }
        }

        return $requested;
    }

    /**
     * Seconds before the certificate for $host may be asked for again: the 5-minute spacing, or
     * what is left of a failed job's hold, whichever ends later. 0 when it may be asked now.
     */
    public static function waitSeconds(string $host): int
    {
        $spacing = RateLimiter::tooManyAttempts(self::limiterKey($host), 1) ? RateLimiter::availableIn(self::limiterKey($host)) : 0;
        $until = IssueDomainCertificate::heldUntil($host);
        $hold = $until !== null ? $until - now()->getTimestamp() : 0;

        return max(0, $spacing, $hold);
    }

    private static function limiterKey(string $host): string
    {
        return 'domain-https:'.$host;
    }

    /**
     * Ask for the certificate: `requested`; `wait` when it was asked for moments ago or a failed
     * job holds the name; `busy` when this site's job for the name is still queued or running.
     *
     * The job's hold is taken first, here: a request it refuses changes nothing, so no row is ever
     * left `pending` without a job. The job is pushed once the transaction commits; a rollback
     * gives the hold back (the queue's after-commit handling of a unique job).
     *
     * @return 'requested'|'wait'|'busy'
     */
    private function request(int $siteId, Domain $domain): string
    {
        $host = $domain->hostname;

        if (IssueDomainCertificate::inFlight($siteId, $host)) {
            return 'busy';
        }

        if (self::waitSeconds($host) > 0) {
            return 'wait';
        }

        $job = (new IssueDomainCertificate($siteId, $host))->afterCommit();

        $hold = new UniqueLock($this->cache);

        if (! $hold->acquire($job)) {
            return 'busy';
        }

        // Anything that breaks before the job is handed to the queue gives the hold back: otherwise
        // the name would wait out the whole hold with no job behind it.
        try {
            RateLimiter::hit(self::limiterKey($host), self::RETRY_AFTER_SECONDS);

            $domain->forceFill(['ssl_status' => 'pending', 'failure_reason' => null])->save();

            // The certificate gate reads the resolver: it must see HTTPS on before the job asks.
            $this->sites->forget($host);

            Bus::dispatch($job);
        } catch (Throwable $e) {
            $hold->release($job);

            throw $e;
        }

        return 'requested';
    }
}
