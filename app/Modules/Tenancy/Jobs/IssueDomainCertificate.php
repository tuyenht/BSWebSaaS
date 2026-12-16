<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Shared\Contracts\DomainProvisioner;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\DomainMadePrimary;
use App\Modules\Tenancy\Models\Domain;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Gets the certificate for a domain whose HTTPS was requested (EnableHttps), off the request:
 * issuing one can take most of a minute. Writes the outcome on the row — `active`, or `failed`
 * with a reason the screens translate — and nothing else changes: a failure never touches the
 * site, which keeps answering on its other domains.
 *
 *  - A probe that finds no certificate yet is tried again after 30 s, 1, 2, 5 and 10 minutes: the
 *    web server may still be getting it from the certificate authority. The row stays `pending`
 *    meanwhile; only the last try marks it `failed` (the owner's HTTPS step is the retry after that).
 *  - When the certificate is on for the spelling that runs and the site still goes by its platform
 *    subdomain, that domain becomes the site's primary (SetPrimaryDomain::overPlatformSubdomain),
 *    announced for the trail (DomainMadePrimary). A primary of the owner's own choice stays.
 *
 * `domains` is a GLOBAL table (D6): the outcome is written with no tenant context; the primary switch
 * runs inside the site's.
 */
final class IssueDomainCertificate implements ShouldQueue
{
    use Queueable;

    /** Seconds to wait before each try after the first. */
    public const array BACKOFF = [30, 60, 120, 300, 600];

    /** The first try and one per wait. */
    public int $tries = 6;

    public int $timeout = 90;

    public function __construct(public int $siteId, public string $host) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    public function handle(DomainProvisioner $provisioner, SiteResolver $sites, Tenancy $tenancy): void
    {
        // Removed, taken over or already settled since the request: nothing to do.
        if (! $this->waiting()->exists()) {
            return;
        }

        $problem = $provisioner->ensureCertificate($this->host);

        if ($problem !== null && $this->attempts() < $this->tries) {
            $this->release(self::BACKOFF[min($this->attempts(), count(self::BACKOFF)) - 1]);

            return;
        }

        $this->waiting()->update([
            'ssl_status' => $problem === null ? 'active' : 'failed',
            'failure_reason' => $problem,
            'checked_at' => now(),
        ]);

        $sites->forget($this->host);

        if ($problem === null) {
            $this->makePrimary($tenancy);
        }
    }

    /** A try that broke (a timeout, a lost connection) and has no try left fails the request like a refusal. */
    public function failed(?Throwable $e): void
    {
        $settled = $this->waiting()->update([
            'ssl_status' => 'failed',
            'failure_reason' => 'certificate_not_issued',
            'checked_at' => now(),
        ]);

        if ($settled > 0) {
            app(SiteResolver::class)->forget($this->host);
        }
    }

    /** The certificate is on: the site's first own name replaces its platform subdomain as primary. */
    private function makePrimary(Tenancy $tenancy): void
    {
        try {
            $primary = $tenancy->enter($this->siteId, fn (): ?Domain => app(SetPrimaryDomain::class)->overPlatformSubdomain($this->host));
        } catch (Throwable $e) {
            // The certificate is recorded; the owner can still make the domain primary by hand.
            report($e);

            return;
        }

        if ($primary !== null) {
            event(new DomainMadePrimary($this->siteId, $primary->hostname));
        }
    }

    /** @return Builder<Domain> */
    private function waiting(): Builder
    {
        return Domain::query()
            ->where('site_id', $this->siteId)
            ->where('hostname', $this->host)
            ->whereNotNull('verified_at')
            ->where('ssl_status', 'pending');
    }
}
