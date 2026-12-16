<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Shared\Contracts\DomainProvisioner;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\HttpsRetries;
use App\Modules\Tenancy\Domains\UnsecuredDomains;
use App\Modules\Tenancy\Events\DomainMadePrimary;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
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
 *    more than 5 in an hour. The row stays `pending` meanwhile; only the last try marks it `failed`.
 *  - One job per site and name at a time (unique for the whole retry window): EnableHttps takes the
 *    job's hold itself before it marks the row `pending`, so a request the hold refuses never leaves
 *    a `pending` row without a job; inFlight() tells whether the hold is taken.
 *  - The certificate authority's limit is per name over an hour, across jobs: a job that ends
 *    without a certificate after trying holds the name until HOLD_SECONDS after its first try
 *    (heldUntil); EnableHttps asks for nothing new before then. The first try's time is a cache note
 *    written then; when the note is lost, the latest moment the first try can have been is used (the
 *    waits between the tries are minimums), so the hold is never shorter than it must be. A missing
 *    hold never blocks.
 *  - When this job turns a certificate on (`pending` → `active`, never a name already on),
 *    SetPrimaryDomain::overPlatformSubdomain decides whether it becomes the site's primary — only
 *    the spelling that runs, only while the site goes by its platform subdomain and has no other own
 *    domain; announced for the trail (DomainMadePrimary). For the spelling that runs, the site's
 *    managers hear once, in one notice, that HTTPS is on — and that the name became the primary when
 *    it did (DomainNeedsAttention `secured` / `secured_primary`).
 *  - When the request ends `failed` (the last try found no certificate, or broke), the managers hear
 *    once, for the spelling that runs, that HTTPS could not be turned on (`https_failed`): only the
 *    try that settled the row tells.
 *
 * `domains` is a GLOBAL table (D6): the outcome is written with no tenant context; the primary switch
 * runs inside the site's.
 */
final class IssueDomainCertificate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds to wait before each try after the first. */
    public const array BACKOFF = [120, 300, 600, 1200];

    /**
     * Seconds a job may take from its request to its last try: the waits (37 minutes) and five
     * tries of at most $timeout, with room for a busy queue. A `pending` row older than this whose
     * job is not in flight lost its job.
     */
    public const int SETTLES_WITHIN = 3600;

    /** Seconds from a failed job's first try during which nothing new is asked for the name. */
    public const int HOLD_SECONDS = 3600;

    /** The first try and one per wait. */
    public int $tries = 5;

    public int $timeout = 90;

    /**
     * Seconds the job's hold outlives the time after which a `pending` row with no job in flight is
     * taken as having lost it (UnsecuredDomains::STALE_AFTER_SECONDS): a job still waiting in a busy
     * queue then still holds its name, and no second job is queued for it.
     */
    public const int UNIQUE_MARGIN_SECONDS = 7200;

    /** Seconds the name stays held for this job; the hold ends as soon as the job ends. */
    public int $uniqueFor = UnsecuredDomains::STALE_AFTER_SECONDS + self::UNIQUE_MARGIN_SECONDS;

    public function __construct(public int $siteId, public string $host) {}

    public function uniqueId(): string
    {
        return $this->siteId.':'.$this->host;
    }

    /** A job for this site's $host is queued or running: its hold on the name is taken. */
    public static function inFlight(int $siteId, string $host): bool
    {
        $lock = Cache::lock(UniqueLock::getKey(new self($siteId, $host)), 1);

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }

    /** When the hold a failed job left on $host ends (a Unix time); null when nothing holds it. */
    public static function heldUntil(string $host): ?int
    {
        $until = self::quietly(fn (): mixed => Cache::get(self::holdKey($host)));

        return is_numeric($until) ? Cast::int($until) : null;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    public function handle(DomainProvisioner $provisioner, SiteResolver $sites, Tenancy $tenancy): void
    {
        if ($this->attempts() <= 1) {
            self::quietly(fn () => Cache::put($this->firstTryKey(), now()->getTimestamp(), self::HOLD_SECONDS));
        }

        // Removed, taken over or already settled since the request: nothing to do. The tries made
        // so far still count against the name.
        if (! $this->waiting()->exists()) {
            if ($this->attempts() > 1) {
                $this->holdName();
            }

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
        ]);

        $sites->forget($this->host);

        if ($problem !== null) {
            $this->holdName();

            if ($settled > 0) {
                $this->tellFailed();
            }

            return;
        }

        self::quietly(fn () => Cache::forget($this->firstTryKey()));
        app(HttpsRetries::class)->forget($this->siteId, $this->host);

        // Only the try that turned the certificate on (the row was still waiting for it).
        if ($settled > 0) {
            $this->secured($tenancy);
        }
    }

    /** A try that broke (a timeout, a lost connection) and has no try left fails the request like a refusal. */
    public function failed(?Throwable $e): void
    {
        $settled = $this->waiting()->update([
            'ssl_status' => 'failed',
            'failure_reason' => 'certificate_not_issued',
        ]);

        $this->holdName();

        if ($settled > 0) {
            app(SiteResolver::class)->forget($this->host);
            $this->tellFailed();
        }
    }

    /**
     * HTTPS could not be turned on: the managers hear it once, for the spelling that runs. A failure
     * of an automatic retry stays quiet (the screen still shows it), so a name that keeps failing does
     * not ring the bell every day.
     */
    private function tellFailed(): void
    {
        if ($this->runs() && app(HttpsRetries::class)->mark($this->siteId, $this->host)['count'] === 0) {
            event(new DomainNeedsAttention($this->siteId, 'https_failed', [$this->host]));
        }
    }

    /** The row is the spelling visitors use (not the one that only redirects). */
    private function runs(): bool
    {
        $row = Domain::query()->where('site_id', $this->siteId)->where('hostname', $this->host)->first(['is_redirect']);

        return $row !== null && ! $row->is_redirect;
    }

    /** Hold the name until HOLD_SECONDS after this job's first try. */
    private function holdName(): void
    {
        $now = now()->getTimestamp();
        $latestFirst = $now - array_sum(array_slice(self::BACKOFF, 0, max(0, $this->attempts() - 1)));
        $noted = self::quietly(fn (): mixed => Cache::pull($this->firstTryKey()));
        $first = is_numeric($noted) ? min(Cast::int($noted), $latestFirst) : $latestFirst;
        $until = $first + self::HOLD_SECONDS;

        if ($until > $now && $until > (self::heldUntil($this->host) ?? 0)) {
            self::quietly(fn () => Cache::put(self::holdKey($this->host), $until, $until - $now));
        }
    }

    /**
     * The certificate just came on. The site's only own name may replace its platform subdomain as
     * primary; for the spelling that runs, the managers hear about both in one notice.
     */
    private function secured(Tenancy $tenancy): void
    {
        $runs = $this->runs();
        $primary = null;

        try {
            $primary = $tenancy->enter($this->siteId, fn (): ?Domain => app(SetPrimaryDomain::class)->overPlatformSubdomain($this->host));
        } catch (Throwable $e) {
            // The certificate is recorded; the owner can still make the domain primary by hand.
            report($e);
        }

        if ($primary !== null) {
            event(new DomainMadePrimary($this->siteId, $primary->hostname));
        }

        if ($runs) {
            event(new DomainNeedsAttention($this->siteId, $primary !== null ? 'secured_primary' : 'secured', [$this->host]));
        }
    }

    private function firstTryKey(): string
    {
        return 'domain-https:first-try:'.$this->siteId.':'.$this->host;
    }

    private static function holdKey(string $host): string
    {
        return 'domain-https:hold:'.$host;
    }

    /**
     * A cache that fails costs the hold (a missing hold never blocks), never the certificate's outcome.
     *
     * @template T
     *
     * @param  callable(): T  $step
     * @return T|null
     */
    private static function quietly(callable $step): mixed
    {
        try {
            return $step();
        } catch (Throwable $e) {
            report($e);

            return null;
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
