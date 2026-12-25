<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DnsDeadline;
use App\Modules\Tenancy\Domains\DomainCheck;
use App\Modules\Tenancy\Domains\DomainHealth;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Domains\DomainProbe;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\Pointing;
use App\Modules\Tenancy\Domains\PrimaryDomain;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Models\Domain;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Check a domain attached to the current site and, when it points at the platform, verify it
 * (design.md §28). Verification is what lets the domain be served and issued a certificate.
 *
 *  - Pointing at the platform = every address the domain resolves to is an address of the target
 *    host. That alone verifies a domain nobody else claims.
 *  - A domain another site also claims — waiting there, or live there — is CONTESTED: pointing
 *    here is not enough, because the shared target cannot tell which site the owner meant. The
 *    site that publishes its own TXT record keeps the domain; every other site loses it. That
 *    proof always wins, so the real owner can take a domain back from whoever holds it.
 *  - A domain already verified on this site stays verified while it points here: a newcomer
 *    waiting for the same name does not push the holder back to proving.
 *
 * Both spellings of the name (with and without `www.`) are checked together: the one that runs and
 * the one that only redirects to it. The twin's outcome rides along; it may lag behind (the owner
 * has not created its record yet) without holding the name back.
 *
 * A name that goes live in a check gets HTTPS at once, for both spellings, with no step of the
 * owner's (EnableHttps::automatically, the same request as the HTTPS step by hand); the result lists
 * the names requested, for the caller's trail. A name that is not verified never gets one.
 *
 * A site that loses the name is announced (DomainNeedsAttention 'taken_over') once the change
 * commits; so is a check that starts or ends a live domain's failing streak ('failing' or its
 * variant for the reason / 'recovered'), since the daily sweep will then see nothing new.
 *
 * When DNS gives no answer (`dns_unknown`: a server silent, or the check's time spent) nothing is
 * concluded: the name is not verified and its row keeps its state — no streak starts or ends. A
 * waiting name records the time of the look; a live name's `checked_at` stays the time of its last
 * definite answer (DomainHealth counts the looks without an answer since it). The caller says DNS
 * could not be asked.
 *
 * Returns the outcome instead of throwing for DNS states — those are ordinary, the caller shows
 * them. Who may manage a site's domains is the caller's check. The DNS lookups (probe) come first,
 * outside any lock and within DNS_BUDGET_SECONDS for all of them; the writes (apply) run inside
 * the tenant context.
 */
final readonly class CheckDomain
{
    /**
     * Seconds every DNS lookup of one check shares (both spellings: addresses, the target's, the
     * TXT proof), so the job behind a check by hand (ProbeDomain) ends well inside its own limit.
     */
    public const float DNS_BUDGET_SECONDS = 20.0;

    public function __construct(
        private CurrentSite $current,
        private Pointing $pointing,
        private OwnershipProof $proof,
        private SiteResolver $sites,
        private EnableHttps $https,
        private DnsDeadline $deadline,
    ) {}

    /**
     * Check the name for the current site: probe() then apply(), for a caller already inside the
     * site's context (no row is locked while DNS answers).
     *
     * @throws DomainChangeRejectedException invalid · not_found
     */
    public function handle(string $input): DomainCheck
    {
        return $this->apply($this->probe($input, $this->current->id()));
    }

    /**
     * Ask DNS about the name — and its other spelling when apply() may check it too. Opens no
     * transaction and needs no tenant context (`domains` and `sites` are global, D6, and every read
     * names the site), so a caller that enters the site itself runs this first: nothing stays open
     * or locked while a slow nameserver answers.
     *
     * @throws DomainChangeRejectedException invalid · not_found
     */
    public function probe(string $input, int $siteId): DomainProbe
    {
        $host = DomainName::parse($input);
        $twin = DomainName::sibling($host);
        $rows = Domain::query()
            ->where('site_id', $siteId)->where('kind', 'custom')->whereIn('hostname', [$host, $twin])
            ->get(['id', 'hostname', 'verified_at', 'failing_since', 'checked_at']);
        $mine = $rows->firstWhere('hostname', $host);

        if ($mine === null) {
            throw new DomainChangeRejectedException('not_found');
        }

        // One time limit for every lookup below: what is not answered within it is unknown.
        return $this->deadline->within(self::DNS_BUDGET_SECONDS, function () use ($mine, $rows, $twin, $siteId): DomainProbe {
            $probe = $this->ask($mine, $siteId);
            $other = $rows->firstWhere('hostname', $twin);

            // apply() checks the other spelling while it waits, and when this check starts or ends
            // the name's failing streak — look it up in those cases (a lost name may look it up for
            // nothing). An unknown answer moves no streak.
            $streakMayChange = match ($probe->pointing) {
                'dns_unknown' => false,
                null => $mine->failing_since !== null,
                default => $mine->verified_at !== null && $mine->failing_since === null,
            };

            return $other !== null && ($other->verified_at === null || $streakMayChange)
                ? $probe->withTwin($this->ask($other, $siteId))
                : $probe;
        });
    }

    /**
     * Write what probe() found, inside the site's context. Each spelling is written in its own
     * DB::transaction, which is a savepoint inside the site's transaction (Tenancy::enter, or the
     * request's on the site admin): the rows it locks stay locked until that outer transaction
     * commits. The DNS lookups ran before, in probe(), outside it.
     *
     * A row someone else checked after probe() read it (the owner pressed "Kiểm tra", the daily
     * sweep ran) keeps their answer: a negative result from here is not written over it, so a
     * name that just went live never starts a failing streak from an older lookup.
     *
     * $waited says the answers waited between two requests (a check by hand, up to two minutes)
     * instead of being written at once. The same comparison — which row it was and how it stood when
     * it was looked up, against the row as it is now, under its lock — then guards the good answers
     * as well: on a spelling changed since the look, or removed and added again, they write nothing.
     * One that is live and well by now answers `verified`; any other is neither verified nor brought
     * back by the older look, it answers `dns_unknown` and the next look settles it. A row removed
     * since is `not_found`, and another site's claim made since is read under the lock.
     *
     * @throws DomainChangeRejectedException not_found
     */
    public function apply(DomainProbe $probe, bool $waited = false): DomainCheck
    {
        $siteId = $this->current->id();

        if ($probe->siteId !== $siteId) {
            throw new RuntimeException("A domain check gathered for site {$probe->siteId} cannot be written in site {$siteId}.");
        }

        $host = $probe->host;
        $twin = DomainName::sibling($host);

        // Held before any domain row is, for both spellings: this site, and with its proof published
        // the sites the name may be taken from, since the primary of each may change.
        $holders = $probe->proved || $probe->twin?->proved === true
            ? Domain::query()->whereIn('hostname', [$host, $twin])->where('kind', 'custom')->distinct()->pluck('site_id')->all()
            : [];
        PrimaryDomain::hold([$siteId, ...array_values(array_map(static fn (mixed $id): int => Cast::int($id), $holders))]);

        $check = $this->write($probe, waited: $waited) ?? throw new DomainChangeRejectedException('not_found');

        // The other spelling is checked too while it waits — and when this check found the name
        // failing or back, so both spellings move (and are announced) together. Whether it still
        // waits is read under its lock, in write().
        $twinCheck = $probe->twin !== null ? $this->write($probe->twin, twin: true, streakMoved: $check->streak !== null, waited: $waited) : null;
        if ($twinCheck !== null) {
            $check = $check->withTwin($twinCheck);
        }

        // Pointed and verified is enough: the certificate is asked for in this same transaction, and
        // the job that gets it is queued once it commits.
        if ($check->wentLive()) {
            $check = $check->withHttpsRequested($this->https->automatically($host));
        }

        $this->announceTakeovers($check, $host, $twin);
        $this->announceStreaks($siteId, $check, $host, $twin);

        return $check;
    }

    /** The news the daily sweep would have given, had nobody checked first: one notice per change. */
    private function announceStreaks(int $siteId, DomainCheck $check, string $host, string $twin): void
    {
        // A streak that starts is told with what to fix for its reason (DomainHealth::failingNotice).
        /** @var array<'failing'|'failing_lame'|'failing_unknown'|'recovered', list<string>> $changed */
        $changed = [];
        foreach ([[$check, $host], [$check->twin, $twin]] as [$result, $hostname]) {
            if ($result !== null && $result->streak !== null) {
                $changed[$result->streak === 'started' ? DomainHealth::failingNotice($result->status) : 'recovered'][] = $hostname;
            }
        }

        foreach ($changed as $variant => $hostnames) {
            event(new DomainNeedsAttention(
                $siteId,
                $variant,
                $hostnames,
                $variant !== 'recovered' ? CarbonImmutable::now()->addDays(DomainHealth::LOST_AFTER_DAYS) : null,
            ));
        }
    }

    /** Each site that lost the name hears it once, for both spellings it lost. */
    private function announceTakeovers(DomainCheck $check, string $host, string $twin): void
    {
        $lost = [];
        foreach ($check->evictedSiteIds as $siteId) {
            $lost[$siteId][] = $host;
        }
        foreach ($check->twin->evictedSiteIds ?? [] as $siteId) {
            $lost[$siteId][] = $twin;
        }

        foreach ($lost as $siteId => $hostnames) {
            event(new DomainNeedsAttention($siteId, 'taken_over', $hostnames));
        }
    }

    /** One spelling's DNS answers: does it point here, and is this site's TXT record published? */
    private function ask(Domain $row, int $siteId): DomainProbe
    {
        $host = $row->hostname;
        $pointing = $this->pointing->problem($host);

        return new DomainProbe(
            $siteId,
            $host,
            $this->proof->recordName($host),
            $this->proof->recordValue($siteId, $host),
            $pointing,
            $pointing === null && $this->proof->published($siteId, $host),
            self::stateOf($row),
        );
    }

    /**
     * How a row stands for a check: which row it is, verified, failing, last checked (every check
     * writes the last). The row's own id is part of it: a name removed and added again looks as
     * untouched as before, yet the answers were about a row that no longer exists.
     */
    private static function stateOf(Domain $row): string
    {
        return implode('|', [$row->id, ...array_map(
            static fn (?DateTimeInterface $at): string => $at?->format('Y-m-d H:i:s.uP') ?? '-',
            [$row->verified_at, $row->failing_since, $row->checked_at],
        )]);
    }

    /**
     * Write one spelling's result under the lock of every site's row for it. The other spelling
     * (`twin`) is written only while it waits, or when the name's failing streak moved, and is
     * skipped (null) when its row is gone or live.
     *
     * @throws DomainChangeRejectedException not_found
     */
    private function write(DomainProbe $probe, bool $twin = false, bool $streakMoved = false, bool $waited = false): ?DomainCheck
    {
        $host = $probe->host;
        $siteId = $probe->siteId;
        $txtName = $probe->txtName;
        $txtValue = $probe->txtValue;
        $pointing = $probe->pointing;
        $proved = $probe->proved;
        $seen = $probe->seen;

        $check = DB::transaction(function () use ($host, $siteId, $txtName, $txtValue, $pointing, $proved, $seen, $twin, $streakMoved, $waited): ?DomainCheck {
            // Every site's row for this name, locked: two sites checking at once must not both win.
            $rows = Domain::query()->where('hostname', $host)->where('kind', 'custom')->lockForUpdate()->get();
            $mine = $rows->firstWhere('site_id', $siteId);

            if ($mine === null) {
                if ($twin) {
                    return null;
                }

                throw new DomainChangeRejectedException('not_found');
            }

            if ($twin && $mine->verified_at !== null && ! $streakMoved) {
                return null;
            }

            // Checked by someone else since the probe read it (their answer stands over a negative
            // one), or another row than the one the probe read (added again since).
            $changed = self::stateOf($mine) !== $seen;

            // DNS gave no answer: never verified on it, and the row's state stays as it was (no
            // streak starts or ends). A waiting name records the look; a live one keeps the time of
            // its last definite answer, since which the daily sweep counts its looks without an answer.
            if ($pointing === 'dns_unknown') {
                if (! $changed && $mine->verified_at === null) {
                    $mine->forceFill(['checked_at' => now()])->save();
                }

                return new DomainCheck('dns_unknown', $txtName, $txtValue);
            }

            if ($pointing !== null) {
                if ($changed) {
                    return new DomainCheck($pointing, $txtName, $txtValue);
                }

                // A live domain starts its failing streak here; a lost one keeps the streak that
                // marks it as once live (so the daily sweep never drops it as a never-pointed one).
                $starts = $mine->verified_at !== null && $mine->failing_since === null;
                $mine->forceFill([
                    'checked_at' => now(),
                    'failure_reason' => $pointing,
                    'failing_since' => $starts ? now() : $mine->failing_since,
                ])->save();

                return new DomainCheck($pointing, $txtName, $txtValue, streak: $starts ? 'started' : null);
            }

            // Points here, says an answer that waited while the row changed: nothing is written. The
            // row does not tell which look began first, so the one that changed it may be the older
            // one; and a look without an answer counts as a change too (it writes `checked_at` on a
            // waiting name). A right answer is therefore refused at times. That is the safe side:
            // the next automatic look, or the next press, settles the name.
            if ($waited && $changed) {
                $well = $mine->verified_at !== null && $mine->failing_since === null;

                return new DomainCheck($well ? 'verified' : 'dns_unknown', $txtName, $txtValue);
            }

            $others = $rows->where('site_id', '!==', $siteId);

            if ($mine->verified_at === null && $others->isNotEmpty() && ! $proved) {
                if (! $changed) {
                    $mine->forceFill(['checked_at' => now(), 'failure_reason' => 'needs_proof'])->save();
                }

                return new DomainCheck('needs_proof', $txtName, $txtValue);
            }

            $evicted = [];
            $ends = $mine->failing_since !== null;
            $newly = $mine->verified_at === null;

            if ($mine->verified_at === null) {
                foreach ($others as $other) {
                    $other->delete();
                    PrimaryDomain::fallBackToSubdomain($other->site_id);
                    $evicted[] = $other->site_id;
                }
            }

            $mine->forceFill([
                'verified_at' => $mine->verified_at ?? now(),
                'checked_at' => now(),
                'failure_reason' => null,
                'failing_since' => null,
            ])->save();

            return new DomainCheck('verified', $txtName, $txtValue, array_values(array_unique($evicted)), streak: $ends ? 'ended' : null, newlyVerified: $newly);
        });

        if ($check === null) {
            return null;
        }

        $this->sites->forget($host);

        // A site that lost the domain fell back to another primary: its other hosts must learn it.
        foreach ($check->evictedSiteIds as $evicted) {
            $this->sites->forgetSite($evicted);
        }

        return $check;
    }
}
