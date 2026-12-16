<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Shared\Contracts\DomainProvisioner;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\DomainMadePrimary;
use App\Modules\Tenancy\Models\Domain;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Gets the certificate for a domain whose HTTPS was requested (EnableHttps), off the request:
 * issuing one can take most of a minute. Writes the outcome on the row — `active`, or `failed`
 * with a reason the screens translate — and nothing else changes: a failure never touches the
 * site, which keeps answering on its other domains.
 *
 *  - Five tries in all: a probe that finds no certificate yet is tried again after 2, 5, 10 and 20
 *    minutes (tries at 0, 2, 7, 17 and 37 minutes) — the web server may still be getting it, and
 *    the certificate authority allows 5 failed validations per name an hour, so this never makes
 *    more than 5 in an hour. The row stays `pending` meanwhile; only the last try marks it `failed`
 *    (the owner's HTTPS step is the retry after that).
 *  - One job per name at a time (unique per hostname for the whole retry window): a second request
 *    while one is queued or running adds nothing; EnableHttps asks inFlight() first.
 *  - When this job turns the running spelling's certificate on (`pending` → `active`, never a name
 *    already on), SetPrimaryDomain::overPlatformSubdomain decides whether it becomes the site's
 *    primary — only while the site goes by its platform subdomain and has no other own domain;
 *    announced for the trail (DomainMadePrimary).
 *
 * `domains` is a GLOBAL table (D6): the outcome is written with no tenant context; the primary switch
 * runs inside the site's.
 */
final class IssueDomainCertificate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds to wait before each try after the first. */
    public const array BACKOFF = [120, 300, 600, 1200];

    /** The first try and one per wait. */
    public int $tries = 5;

    public int $timeout = 90;

    /**
     * Seconds the name stays held for this job: the waits (37 minutes) and five tries of at most
     * $timeout, with room for a busy queue. The hold ends as soon as the job ends.
     */
    public int $uniqueFor = 3600;

    public function __construct(public int $siteId, public string $host) {}

    public function uniqueId(): string
    {
        return $this->host;
    }

    /** A job for $host is queued or running: its hold on the name is taken. */
    public static function inFlight(int $siteId, string $host): bool
    {
        $lock = Cache::lock(UniqueLock::getKey(new self($siteId, $host)), 1);

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }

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

        $settled = $this->waiting()->update([
            'ssl_status' => $problem === null ? 'active' : 'failed',
            'failure_reason' => $problem,
            'checked_at' => now(),
        ]);

        $sites->forget($this->host);

        // Only the try that turned the certificate on (the row was still waiting for it).
        if ($problem === null && $settled > 0) {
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

    /** The certificate just came on: the site's only own name may replace its platform subdomain as primary. */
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
