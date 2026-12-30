<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Domains\DomainInService;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Models\Domain;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The ONE place a hostname becomes a site (design.md §5 layer #1, §28). Every caller that used to
 * read `domains` by hostname — the tenancy middleware, the Livewire endpoint, the OAuth callback,
 * the certificate gate, operator commands — asks here, so they all share one rule:
 *
 *   only a VERIFIED domain resolves. A platform subdomain is verified from birth; a customer's own
 *   domain once it points at the platform. A name that is merely waiting on a site resolves to
 *   nothing, exactly like a name nobody attached.
 *
 * The answer is cached in the shared cache (never in the worker: Octane keeps workers alive and
 * one worker could not invalidate another). A hit lives 5 minutes; a miss 60 seconds, so a flood
 * of unknown hosts costs one query per host per minute. Whoever writes `domains` calls forget()
 * for the hosts it touched — the TTL is only the backstop — and forgetSite() when the site's
 * primary domain may have changed, since every host of the site remembers it. A host that is not even shaped like a
 * hostname is refused without touching the cache or the database, so junk Host headers cannot
 * fill the cache. If the cache is down the database answers: resolution must not depend on it.
 */
final readonly class SiteResolver
{
    /** Bump when the SHAPE of the cached value changes — the old value outlives the deploy. */
    private const string KEY = 'tenancy:host:v3:';

    private const int HIT_TTL = 300;

    private const int MISS_TTL = 60;

    private const string HOSTS_KEY = 'tenancy:site-hosts:v1:';

    /** Short on purpose: no write path has to forget it, a change shows within a minute. */
    private const int HOSTS_TTL = 60;

    private const string SUBDOMAIN_KEY = 'tenancy:subdomain:v1:';

    public function __construct(private Cache $cache) {}

    public function resolve(string $host): ?ResolvedHost
    {
        $host = self::normalize($host);

        if ($host === null) {
            return null;
        }

        $cached = $this->read($host);

        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $domain = Domain::query()
            ->select(['site_id', 'kind', 'ssl_status', 'is_primary', 'is_redirect'])
            ->where('hostname', $host)
            ->whereNotNull('verified_at')
            ->first();

        $resolved = $domain === null ? null : new ResolvedHost(
            siteId: $domain->site_id,
            isPlatformSubdomain: $domain->kind === 'subdomain',
            httpsOn: $domain->ssl_status !== null,
            primaryHost: $domain->is_primary ? $host : $this->primaryOf($domain->site_id, $host),
            redirectTo: $domain->is_redirect ? $this->runningSpellingOf($domain->site_id, $host) : null,
        );

        $this->write($host, $resolved);

        return $resolved;
    }

    /**
     * The address a site's public pages are served on right now: the primary host its platform
     * subdomain resolves to (the address ServeOnPrimaryDomain sends every other host to) — through
     * resolve(), so it follows the same rule and cache. Null while the site has no verified host.
     */
    public function primaryHostFor(int $siteId): ?string
    {
        $host = Domain::query()
            ->where('site_id', $siteId)
            ->whereNotNull('verified_at')
            ->orderByRaw("case when kind = 'subdomain' then 0 else 1 end")
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->value('hostname');

        $resolved = is_string($host) ? $this->resolve($host) : null;

        return $resolved !== null && $resolved->siteId === $siteId ? $resolved->primaryHost : null;
    }

    /**
     * The site's platform subdomain: the one address of the site that the platform owns (made with
     * the site, verified from birth, never pointed by the customer's DNS). A link that carries a
     * secret for the shared sign-in account is built here, never on a customer's own domain, whose
     * owner could point it at another server and read the secret when the member clicks. Null when
     * the site has none that is verified.
     */
    public function platformSubdomainFor(int $siteId): ?string
    {
        // Remembered a while (one invite run asks it per address): the subdomain is made with the
        // site and cannot be removed or renamed; forgetSite() drops it too.
        $known = $this->cache->get(self::SUBDOMAIN_KEY.$siteId);
        if (is_string($known) && $known !== '') {
            return $known;
        }

        $host = Domain::query()
            ->where('site_id', $siteId)
            ->where('kind', 'subdomain')
            ->whereNotNull('verified_at')
            ->orderBy('id')
            ->value('hostname');

        if (! is_string($host) || $host === '') {
            return null;
        }
        $this->cache->put(self::SUBDOMAIN_KEY.$siteId, $host, self::HIT_TTL);

        return $host;
    }

    /**
     * Every verified host name of the site (platform subdomain, custom domains, spellings that
     * only redirect), lower-case, remembered in the shared cache for a minute: one lookup per
     * request however many links a page holds.
     *
     * @return list<string>
     */
    public function verifiedHostsFor(int $siteId): array
    {
        $known = $this->cache->get(self::HOSTS_KEY.$siteId);
        if (is_array($known)) {
            return Cast::strings($known);
        }

        $hosts = array_values(array_unique(array_map(
            strtolower(...),
            Cast::strings(Domain::query()->where('site_id', $siteId)->whereNotNull('verified_at')->orderBy('id')->pluck('hostname')->all()),
        )));
        $this->cache->put(self::HOSTS_KEY.$siteId, $hosts, self::HOSTS_TTL);

        return $hosts;
    }

    /** Drop what is remembered about these hosts — call after any write to `domains`. */
    public function forget(string ...$hosts): void
    {
        $keys = [];

        foreach ($hosts as $host) {
            $host = self::normalize($host);

            if ($host !== null) {
                $keys[] = self::KEY.$host;
            }
        }

        // Only once the write is committed (at once when no transaction is open). Every request
        // and command runs in one transaction; forgetting earlier would let a concurrent request
        // read the row as it still was and remember that stale answer for the full five minutes.
        DB::afterCommit(function () use ($keys): void {
            foreach ($keys as $key) {
                try {
                    $this->cache->forget($key);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /**
     * Drop every host of the site — call when its primary domain may have changed (a new primary,
     * or a domain removed, lost or taken over, after which the site falls back to another one).
     */
    public function forgetSite(int $siteId): void
    {
        $this->cache->forget(self::SUBDOMAIN_KEY.$siteId);
        $this->cache->forget(self::HOSTS_KEY.$siteId);
        $this->forget(...Cast::strings(Domain::query()->where('site_id', $siteId)->pluck('hostname')->all()));
    }

    /**
     * Lower-case, without a trailing dot; null when it cannot be a public hostname (empty, too
     * long, an IP, a single label, characters outside letters/digits/hyphen). Punycode labels
     * (xn--…) pass, in the name and in the top-level label.
     */
    public static function normalize(string $host): ?string
    {
        $host = rtrim(strtolower(trim($host)), '.');

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) !== 1) {
            return null;
        }

        return $host;
    }

    /**
     * The site's primary domain — the host itself while the site has none that is verified, or
     * while its primary is marked failing by the daily re-check: nobody is sent to an address that
     * stopped pointing here, the site stays readable on the hosts that still work.
     */
    private function primaryOf(int $siteId, string $host): string
    {
        $primary = Domain::query()
            ->where('site_id', $siteId)
            ->where('is_primary', true)
            ->tap(static fn (Builder $query): QueryBuilder => DomainInService::pointsHere($query->getQuery()))
            ->value('hostname');

        return is_string($primary) && $primary !== '' ? $primary : $host;
    }

    /**
     * The spelling that runs for a spelling that only redirects — null while that one cannot
     * answer (not verified, or marked failing), so the redirecting spelling serves rather than
     * sending visitors to a dead name.
     */
    private function runningSpellingOf(int $siteId, string $host): ?string
    {
        $running = Domain::query()
            ->where('site_id', $siteId)
            ->where('hostname', DomainName::sibling($host))
            ->where('is_redirect', false)
            ->tap(static fn (Builder $query): QueryBuilder => DomainInService::pointsHere($query->getQuery()))
            ->value('hostname');

        return is_string($running) && $running !== '' ? $running : null;
    }

    /** A resolved host, false for a remembered miss, null when nothing is remembered. */
    private function read(string $host): ResolvedHost|false|null
    {
        try {
            $value = $this->cache->get(self::KEY.$host);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! is_array($value)) {
            return null;
        }

        $siteId = Cast::int($value['site_id'] ?? null);

        if ($siteId === 0) {
            return false;
        }

        $primary = $value['primary'] ?? null;
        $redirect = $value['redirect'] ?? null;

        return new ResolvedHost(
            siteId: $siteId,
            isPlatformSubdomain: ($value['subdomain'] ?? null) === true,
            httpsOn: ($value['https'] ?? null) === true,
            primaryHost: is_string($primary) && $primary !== '' ? $primary : $host,
            redirectTo: is_string($redirect) && $redirect !== '' ? $redirect : null,
        );
    }

    private function write(string $host, ?ResolvedHost $resolved): void
    {
        try {
            if ($resolved === null) {
                $this->cache->put(self::KEY.$host, ['site_id' => 0], self::MISS_TTL);

                return;
            }

            $this->cache->put(self::KEY.$host, [
                'site_id' => $resolved->siteId,
                'subdomain' => $resolved->isPlatformSubdomain,
                'https' => $resolved->httpsOn,
                'primary' => $resolved->primaryHost,
                'redirect' => $resolved->redirectTo,
            ], self::HIT_TTL);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
