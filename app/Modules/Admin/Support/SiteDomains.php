<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Notifications\DomainHelpRequestNotification;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Actions\ChoosePointingMethod;
use App\Modules\Tenancy\Actions\ChooseRunningSpelling;
use App\Modules\Tenancy\Actions\EnableHttps;
use App\Modules\Tenancy\Actions\RemoveDomain;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainCheck;
use App\Modules\Tenancy\Domains\DomainGroups;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Domains\DomainProbe;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\PointingMethod;
use App\Modules\Tenancy\Domains\PointingRecords;
use App\Modules\Tenancy\Domains\ProbeResults;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Jobs\ProbeDomain;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Site;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Who may change a site's own domains, and the trail each change leaves (design.md §28) — the one
 * entry point for the site's Domains screen and for the platform console.
 *
 *  - On the site's admin ($site omitted): the member holds `domains.manage` in the current site.
 *    Staff signed in for support can look but never change a domain (design.md v2.33).
 *  - On the platform console ($site given): the staff member holds `platform.sites.manage`.
 *
 * The rules of a domain change itself (names, plan limit, proof of a contested domain, HTTPS
 * before primary) live in the Tenancy actions this calls; a refused change throws their
 * DomainChangeRejectedException and leaves no trail.
 */
final readonly class SiteDomains
{
    public function __construct(
        private Tenancy $tenancy,
        private CurrentSite $current,
        private PlatformAccess $platform,
        private SupportSession $support,
    ) {}

    /**
     * @param  PointingMethod|null  $pointing  how the owner pointed it; null when they have not said yet
     * @param  bool  $useWww  run the `www.` spelling; by default the one without `www.` runs
     * @return list<Domain> the rows created — the spelling that runs first
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · reserved · already_attached · limit_reached
     */
    public function attach(User $actor, string $domain, ?PointingMethod $pointing = PointingMethod::Alias, bool $useWww = false, ?Site $site = null): array
    {
        return $this->within($actor, $site, function (int $siteId) use ($actor, $domain, $pointing, $useWww): array {
            $created = app(AttachDomain::class)->handle($domain, $pointing, $useWww);

            $this->audit($actor, $siteId, 'tenancy.domain.attached', [
                'hostnames' => array_map(fn (Domain $row): string => $row->hostname, $created),
                'runs' => $created[0]->hostname,
                'pointing' => $pointing?->value,
            ]);

            return $created;
        });
    }

    /**
     * Does the domain point here? Asks DNS on the queue (ProbeDomain) once this request commits, and
     * writes nothing: finishCheck(), in a later request of the same member, does. A queue that takes
     * no job is told there as "could not be asked".
     *
     * @return string the token finishCheck() takes the answers with
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found
     */
    public function startCheck(User $actor, string $domain, ?Site $site = null): string
    {
        $siteId = $this->allowed($actor, $site);
        $host = DomainName::parse($domain);

        if (! Domain::query()->where('site_id', $siteId)->where('kind', 'custom')->where('hostname', $host)->exists()) {
            throw new DomainChangeRejectedException('not_found');
        }

        $token = ProbeResults::token();
        $pressedAt = now()->getTimestamp();

        // Handed over HERE, not from the queue's own after-commit hook, so a failure is caught.
        DB::afterCommit(static function () use ($siteId, $host, $token, $pressedAt): void {
            try {
                Bus::dispatch(new ProbeDomain($siteId, $host, $token, $pressedAt));
            } catch (Throwable $e) {
                report($e);
                rescue(fn () => app(ProbeResults::class)->keepFailure($token, $siteId, $host));
            }
        });

        return $token;
    }

    /**
     * Write what the check startCheck() began found: verifies the domain when it points here. The
     * actor is authorized again, as at the start. A site that loses a contested domain gets its own
     * trail entry. Null while the answers are not in; `dns_unknown`, with nothing written, when DNS
     * could not be asked.
     *
     * The answers are written once. Asked again with the same token (the reply never reached the
     * screen), it says the same outcome — the statuses only — and writes nothing. That outcome is
     * kept once the write commits, so a write that was rolled back is never told as done.
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found
     */
    public function finishCheck(User $actor, string $domain, string $token, ?Site $site = null): ?DomainCheck
    {
        $siteId = $this->allowed($actor, $site);
        $host = DomainName::parse($domain);
        $results = app(ProbeResults::class);
        $settled = $results->settled($token, $siteId, $host);

        if ($settled !== null) {
            $check = $this->told($siteId, $host, $settled['status']);

            return $settled['twin'] !== null ? $check->withTwin($this->told($siteId, DomainName::sibling($host), $settled['twin'])) : $check;
        }

        $probe = $results->take($token, $siteId, $host);

        if ($probe === null) {
            return null;
        }

        $check = $probe === false ? $this->told($siteId, $host, 'dns_unknown') : $this->writeCheck($actor, $host, $probe, $site, $siteId);

        DB::afterCommit(static function () use ($results, $token, $siteId, $host, $check): void {
            rescue(fn () => $results->settle($token, $siteId, $host, $check));
        });

        return $check;
    }

    /**
     * An outcome with nothing behind it but its status.
     *
     * @param  'verified'|'not_pointing'|'points_elsewhere'|'dns_lame'|'dns_unknown'|'needs_proof'  $status
     */
    private function told(int $siteId, string $host, string $status): DomainCheck
    {
        $proof = app(OwnershipProof::class);

        return new DomainCheck($status, $proof->recordName($host), $proof->recordValue($siteId, $host));
    }

    /**
     * Write a check's answers in the site, and the trail they leave.
     *
     * @throws DomainChangeRejectedException not_found
     */
    private function writeCheck(User $actor, string $domain, DomainProbe $probe, ?Site $site, int $siteId): DomainCheck
    {
        return $this->inSite($site, $siteId, function (int $siteId) use ($actor, $domain, $probe): DomainCheck {
            $check = app(CheckDomain::class)->apply($probe, waited: true);

            if ($check->twin?->verified() === true) {
                $this->audit($actor, $siteId, 'tenancy.domain.verified', ['hostname' => DomainName::sibling(DomainName::parse($domain)), 'took_over_from' => count($check->twin->evictedSiteIds)]);

                foreach ($check->twin->evictedSiteIds as $evicted) {
                    $this->audit($actor, $evicted, 'tenancy.domain.taken_over', ['hostname' => DomainName::sibling(DomainName::parse($domain))]);
                }
            }

            if ($check->verified()) {
                $host = DomainName::parse($domain);

                $this->audit($actor, $siteId, 'tenancy.domain.verified', [
                    'hostname' => $host,
                    'took_over_from' => count($check->evictedSiteIds),
                ]);

                foreach ($check->evictedSiteIds as $evicted) {
                    $this->audit($actor, $evicted, 'tenancy.domain.taken_over', ['hostname' => $host]);
                }
            }

            // The name went live: its HTTPS was requested with it, the same entry as the step by hand.
            if ($check->httpsRequested !== []) {
                $this->audit($actor, $siteId, 'tenancy.domain.https_requested', ['hostnames' => $check->httpsRequested]);
            }

            return $check;
        });
    }

    /**
     * @return list<string> the names whose certificate was requested now
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found · not_verified · in_progress · too_many_attempts
     */
    public function enableHttps(User $actor, string $domain, ?Site $site = null): array
    {
        return $this->within($actor, $site, function (int $siteId) use ($actor, $domain): array {
            $requested = app(EnableHttps::class)->handle($domain);

            if ($requested !== []) {
                $this->audit($actor, $siteId, 'tenancy.domain.https_requested', ['hostnames' => $requested]);
            }

            return $requested;
        });
    }

    /**
     * Minutes before HTTPS on $host may be asked for again (0 = now): the spacing between requests,
     * or a failed request's hold on the name — so the screen states the real wait, even after a
     * reload. A cache read; changes nothing.
     */
    public static function httpsWaitMinutes(string $host): int
    {
        return (int) ceil(EnableHttps::waitSeconds($host) / 60);
    }

    /**
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found · not_verified · redirect_only · https_not_on
     */
    public function makePrimary(User $actor, string $domain, ?Site $site = null): Domain
    {
        return $this->within($actor, $site, function (int $siteId) use ($actor, $domain): Domain {
            $row = app(SetPrimaryDomain::class)->handle($domain);

            $this->audit($actor, $siteId, 'tenancy.domain.primary_changed', ['hostname' => $row->hostname]);

            return $row;
        });
    }

    /**
     * Run this spelling of the name (with or without `www.`); the other one redirects to it.
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found · not_verified · https_not_on
     */
    public function chooseRunningSpelling(User $actor, string $domain, ?Site $site = null): Domain
    {
        return $this->within($actor, $site, function (int $siteId) use ($actor, $domain): Domain {
            $row = app(ChooseRunningSpelling::class)->handle($domain);

            $this->audit($actor, $siteId, 'tenancy.domain.spelling_changed', ['runs' => $row->hostname]);

            return $row;
        });
    }

    /**
     * How the owner points `@`: by name, or by the server's address (the names to warn before the
     * server moves). Only a real change leaves a trail.
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found
     */
    public function choosePointing(User $actor, string $domain, PointingMethod $method, ?Site $site = null): void
    {
        $this->within($actor, $site, function (int $siteId) use ($actor, $domain, $method): void {
            if (app(ChoosePointingMethod::class)->handle($domain, $method)) {
                $this->audit($actor, $siteId, 'tenancy.domain.pointing_changed', [
                    'hostname' => DomainName::pairKey(DomainName::parse($domain)),
                    'pointing' => $method->value,
                ]);
            }
        });
    }

    /**
     * @return list<string> the hostnames removed
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found · platform_subdomain
     */
    public function remove(User $actor, string $domain, ?Site $site = null): array
    {
        return $this->within($actor, $site, function (int $siteId) use ($actor, $domain): array {
            $removed = app(RemoveDomain::class)->handle($domain);

            $this->audit($actor, $siteId, 'tenancy.domain.removed', ['hostnames' => $removed]);

            return $removed;
        });
    }

    /**
     * Ask the support team to point a domain for the site ("Nhờ hỗ trợ trỏ giúp"): a mail to the
     * support mailbox with the rows to add, and a line in the site's trail. A few requests an hour
     * per site; the support team answers by mail.
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException invalid · not_found · too_many_attempts
     */
    public function requestHelp(User $actor, string $domain, ?Site $site = null): void
    {
        $this->within($actor, $site, function (int $siteId) use ($actor, $domain): void {
            $host = DomainName::parse($domain);
            $group = app(DomainGroups::class)->forSite($siteId)->find(DomainName::pairKey($host));

            if ($group === null || $group->platform) {
                throw new DomainChangeRejectedException('not_found');
            }

            $limit = Cast::int(config('support.help_requests_per_hour'), 3);
            if (! RateLimiter::attempt('domain-help:'.$siteId, $limit, fn (): bool => true, 3600)) {
                throw new DomainChangeRejectedException('too_many_attempts');
            }

            $records = array_map(
                fn (array $record): array => ['label' => $record['label'], 'kind' => $record['kind'] === 'ip' ? 'A' : 'CNAME', 'target' => $record['target']],
                // The rows the owner sees: `@` by the server's address when they chose to point it so.
                PointingRecords::for($group->runs, $group->alt, $group->byNumber ? PointingRecords::serverIp() : null),
            );
            $mailbox = app(PlatformBrand::class)->helpMailbox();

            Notification::route('mail', $mailbox)->notify(new DomainHelpRequestNotification(
                Cast::string(Site::query()->whereKey($siteId)->value('name')),
                DomainName::display(DomainName::pairKey($host)),
                Cast::string($actor->name),
                Cast::string($actor->email),
                $records,
            ));

            $this->audit($actor, $siteId, 'tenancy.domain.help_requested', ['hostname' => DomainName::pairKey($host)]);
        });
    }

    /**
     * Authorize, then run the change in the site it is about.
     *
     * @template TReturn
     *
     * @param  Closure(int): TReturn  $change  receives the site id
     * @return TReturn
     *
     * @throws AuthorizationException
     * @throws DomainChangeRejectedException whatever the change itself refuses
     */
    private function within(User $actor, ?Site $site, Closure $change): mixed
    {
        return $this->inSite($site, $this->allowed($actor, $site), $change);
    }

    /**
     * May the actor change this site's domains? Returns the site's id.
     *
     * @throws AuthorizationException
     */
    private function allowed(User $actor, ?Site $site): int
    {
        if ($site === null) {
            // Never on someone's behalf: a domain decides where the whole website lives.
            $this->support->forbid();
            Gate::forUser($actor)->authorize('domains.manage');

            return $this->current->id();
        }

        if (! $this->platform->isSuperAdmin($actor) && ! $this->platform->can($actor, 'platform.sites.manage')) {
            throw new AuthorizationException;
        }

        return Cast::int($site->getKey());
    }

    /**
     * Run $change in the site: the request's own context on the site's admin, the site's entered
     * context on the console.
     *
     * @template TReturn
     *
     * @param  Closure(int): TReturn  $change
     * @return TReturn
     */
    private function inSite(?Site $site, int $siteId, Closure $change): mixed
    {
        return $site === null ? $change($siteId) : $this->tenancy->enter($siteId, fn () => $change($siteId));
    }

    /** @param  array<string, mixed>  $meta */
    private function audit(User $actor, int $siteId, string $action, array $meta): void
    {
        Audit::record($action, [
            'site_id' => $siteId,
            'actor_id' => Cast::int($actor->getKey()),
            'actor_label' => $actor->email,
            'meta' => $meta,
        ]);
    }
}
