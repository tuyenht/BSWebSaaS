<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Models\Domain;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Turn HTTPS on for one of the current site's own domains (design.md §28). It follows verification
 * on its own (automatically(), called by CheckDomain the moment a name goes live); handle() is the
 * same request by hand — the owner's retry after a failure. A payment gate, if one comes, sits right
 * before automatically():
 *
 *  - only a VERIFIED domain may have HTTPS: the certificate gate refuses any other, and asking the
 *    certificate authority for a name that does not point here would only burn its failure quota;
 *  - the row goes to `pending` — from then on the certificate gate lets the web server request the
 *    certificate — and a queued job makes the first HTTPS request and records `active`, or `failed`
 *    once its last try found no certificate;
 *  - one attempt per domain every 5 minutes: the certificate authority allows 5 failures an hour;
 *  - one certificate job per name at a time: while a request is `pending` and its job is queued or
 *    running (IssueDomainCertificate::inFlight), nothing is requested again — by hand that answers
 *    `in_progress`. A `pending` row whose job is gone may be requested again;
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
    ) {}

    /**
     * The name's other spelling (with or without `www.`) gets HTTPS too once it is verified: it
     * needs a certificate to redirect `https://` visitors. It follows quietly — a twin that is not
     * pointed yet, or asked moments ago, never fails the request for the name itself.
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
            ->whereNotNull('verified_at')
            ->lockForUpdate()->first();

        $requested = [];

        if ($domain->ssl_status !== 'active') {
            if (self::inProgress($siteId, $domain)) {
                throw new DomainChangeRejectedException('in_progress');
            }

            if (! $this->request($siteId, $domain)) {
                throw new DomainChangeRejectedException('too_many_attempts');
            }

            $requested[] = $domain->hostname;
        }

        if ($twin !== null && $twin->ssl_status !== 'active' && ! self::inProgress($siteId, $twin) && $this->request($siteId, $twin)) {
            $requested[] = $twin->hostname;
        }

        return $requested;
    }

    /**
     * HTTPS for a name that just went live, with no step of the owner's: every VERIFIED spelling of
     * the pair whose certificate is neither on (`active`) nor on its way (`pending` with its job in
     * flight) is requested, exactly as handle() requests it. Nothing here throws for the name's state — a spelling not
     * verified is never asked for (the certificate gate would refuse it anyway, and the certificate
     * authority would count a failure), and one asked for moments ago keeps its earlier request.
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
            ->whereNotNull('verified_at')
            ->orderBy('is_redirect')->orderBy('id')
            ->lockForUpdate()->get();

        $requested = [];

        foreach ($rows as $row) {
            if ($row->ssl_status !== 'active' && ! self::inProgress($siteId, $row) && $this->request($siteId, $row)) {
                $requested[] = $row->hostname;
            }
        }

        return $requested;
    }

    /** The certificate is on its way: requested, and its job still queued or running. */
    private static function inProgress(int $siteId, Domain $domain): bool
    {
        return $domain->ssl_status === 'pending' && IssueDomainCertificate::inFlight($siteId, $domain->hostname);
    }

    /** The certificate was asked for this name moments ago: the next try must wait (a cache read, no query). */
    public static function mustWait(string $host): bool
    {
        return RateLimiter::tooManyAttempts(self::limiterKey($host), 1);
    }

    private static function limiterKey(string $host): string
    {
        return 'domain-https:'.$host;
    }

    /** Ask for the certificate, unless it was asked for moments ago. */
    private function request(int $siteId, Domain $domain): bool
    {
        if (! RateLimiter::attempt(self::limiterKey($domain->hostname), 1, fn (): bool => true, self::RETRY_AFTER_SECONDS)) {
            return false;
        }

        $domain->forceFill(['ssl_status' => 'pending', 'failure_reason' => null])->save();

        // The certificate gate reads the resolver: it must see HTTPS on before the job asks.
        $this->sites->forget($domain->hostname);

        IssueDomainCertificate::dispatch($siteId, $domain->hostname)->afterCommit();

        return true;
    }
}
