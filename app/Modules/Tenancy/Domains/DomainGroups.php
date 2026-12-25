<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Reads one site's names for its Domains screen (design.md §28) from the columns the domain engine
 * keeps — nothing is stored for the screen:
 *
 *  - stopped (`lost`): not verified, with a failing streak (the daily sweep keeps the streak
 *    when it stops serving a name after a month);
 *  - waiting: not verified, no streak — unless the name is contested: a check found another site
 *    claiming it (`needs_proof`), or another site already serves it. Only that it is held
 *    elsewhere is known here; never which site holds it;
 *  - verified names read their HTTPS state, or their failing streak and the days it has left. A
 *    request whose job is gone (`pending` past UnsecuredDomains::STALE_AFTER_SECONDS, no job in
 *    flight) reads as not turned on (`https_err`, reason `stalled`), so the owner can try again.
 *
 * `domains` is a GLOBAL table with no row-level security: every read names the site. A site has a
 * handful of names (the plan's limit bounds them), so one capped query reads them all.
 */
final readonly class DomainGroups
{
    /** Far above any plan's limit: the screen never pages, and never reads without bound. */
    public const int MAX_ROWS = 200;

    private const array COLUMNS = [
        'id', 'site_id', 'hostname', 'kind', 'is_primary', 'ssl_status', 'verified_at', 'failing_since',
        'failure_reason', 'pointing_method', 'is_redirect', 'created_at', 'updated_at',
    ];

    public function __construct(private SiteTime $time) {}

    public function forSite(int $siteId): DomainOverview
    {
        /** @var Collection<int, Domain> $rows */
        $rows = Domain::query()->where('site_id', $siteId)->orderBy('id')->limit(self::MAX_ROWS)->get(self::COLUMNS);

        $platform = $rows->where('kind', '!=', 'custom');
        $pairs = $rows->where('kind', 'custom')->groupBy(fn (Domain $row): string => DomainName::pairKey($row->hostname));
        $heldElsewhere = $this->heldElsewhere($siteId, $pairs);
        $now = CarbonImmutable::now();

        $groups = [];
        foreach ($platform as $row) {
            $groups[] = new DomainGroup($row->hostname, true, 'active', $row->hostname, null, $row->is_primary);
        }
        foreach ($pairs as $name => $pair) {
            $groups[] = $this->group((string) $name, $pair, $heldElsewhere, $now);
        }

        $primary = $rows->firstWhere('is_primary', true);

        return new DomainOverview(
            $groups,
            DomainAllowance::of($rows->where('kind', 'custom')->pluck('is_primary', 'hostname')->all()),
            count(array_filter($groups, fn (DomainGroup $group): bool => $group->state === 'lost')),
            $primary?->hostname,
        );
    }

    /**
     * How many of the plan's `custom_domains.max` the site uses, whatever the state of its names and however
     * many there are: DomainAllowance's rule, by which AttachDomain refuses one more.
     */
    public function used(int $siteId): int
    {
        return Cast::int(Domain::query()->where('site_id', $siteId)->where('kind', 'custom')
            ->selectRaw(DomainAllowance::usedSql('hostname', 'is_primary').' as used')->value('used'));
    }

    /**
     * @param  Collection<int, Domain>  $pair
     * @param  array<string, true>  $heldElsewhere
     */
    private function group(string $name, Collection $pair, array $heldElsewhere, CarbonImmutable $now): DomainGroup
    {
        $runs = $pair->firstWhere('is_redirect', false) ?? $pair->first();
        assert($runs instanceof Domain);
        $alt = $pair->first(fn (Domain $row): bool => $row->hostname !== $runs->hostname);

        $until = $runs->failing_since !== null
            ? $this->time->forDisplay(CarbonImmutable::instance($runs->failing_since)->addDays(DomainHealth::LOST_AFTER_DAYS))
            : null;
        $daysLeft = $until !== null ? max(0, (int) ceil($now->diffInSeconds($until, false) / 86400)) : null;
        $state = $this->state($runs, $heldElsewhere, $daysLeft);

        return new DomainGroup(
            name: $name,
            platform: false,
            state: $state,
            runs: $runs->hostname,
            alt: $alt?->hostname,
            primary: $runs->is_primary,
            altOptional: $runs->verified_at !== null && $alt !== null && $alt->verified_at === null,
            daysLeft: in_array($state, ['failing', 'expiring'], true) ? $daysLeft : null,
            removeOn: $state === 'wait' && $runs->created_at !== null
                ? $this->time->forDisplay(CarbonImmutable::instance($runs->created_at)->addDays(DomainHealth::WAIT_DAYS))
                : null,
            until: in_array($state, ['failing', 'expiring'], true) ? $until : null,
            httpsError: $state === 'https_err' ? self::httpsError($runs) : null,
            byNumber: $runs->pointing_method === PointingMethod::ARecord->value,
            byName: $runs->pointing_method === PointingMethod::Alias->value,
            altVerified: $alt?->verified_at !== null,
            altHttps: $alt?->verified_at !== null && $alt->ssl_status === 'active',
            altClaim: $alt !== null && self::contested($alt, $heldElsewhere),
            failingWhy: $state === 'failing' ? self::failingWhy($runs->failure_reason) : null,
        );
    }

    /** @param  array<string, true>  $heldElsewhere */
    private function state(Domain $runs, array $heldElsewhere, ?int $daysLeft): string
    {
        if ($runs->verified_at === null) {
            if ($runs->failing_since !== null) {
                return 'lost';
            }

            return self::contested($runs, $heldElsewhere) ? 'claim' : 'wait';
        }

        if ($runs->failing_since !== null) {
            return $daysLeft !== null && $daysLeft <= DomainHealth::WARN_DAYS_BEFORE_LOST ? 'expiring' : 'failing';
        }

        return match ($runs->ssl_status) {
            'pending' => self::stalled($runs) ? 'https_err' : 'issuing',
            'failed' => 'https_err',
            'active' => 'active',
            default => 'verified',
        };
    }

    /**
     * A spelling that never went live here, and another site holds: a check found it claimed
     * elsewhere, or another site serves it.
     *
     * @param  array<string, true>  $heldElsewhere
     */
    private static function contested(Domain $row, array $heldElsewhere): bool
    {
        return $row->verified_at === null && $row->failing_since === null
            && ($row->failure_reason === 'needs_proof' || isset($heldElsewhere[$row->hostname]));
    }

    /**
     * The waiting spellings of this site another site already serves — both spellings of each
     * name, read as a yes or no per hostname in one query, through the index on verified hostnames.
     *
     * @param  Collection<string, Collection<int, Domain>>  $pairs
     * @return array<string, true>
     */
    private function heldElsewhere(int $siteId, Collection $pairs): array
    {
        $waiting = [];
        foreach ($pairs as $rows) {
            foreach ($rows as $row) {
                if ($row->verified_at === null && $row->failing_since === null && $row->failure_reason !== 'needs_proof') {
                    $waiting[] = $row->hostname;
                }
            }
        }

        if ($waiting === []) {
            return [];
        }

        $held = Domain::query()
            ->whereIn('hostname', $waiting)->whereNotNull('verified_at')->where('site_id', '!=', $siteId)
            ->pluck('hostname')->all();

        return array_fill_keys(Cast::strings($held), true);
    }

    /** A `pending` request whose job is gone: older than any job takes, and none in flight. */
    private static function stalled(Domain $row): bool
    {
        return $row->updated_at !== null
            && $row->updated_at->lt(CarbonImmutable::now()->subSeconds(UnsecuredDomains::STALE_AFTER_SECONDS))
            && ! IssueDomainCertificate::inFlight($row->site_id, $row->hostname);
    }

    /** Why a live name fails, when it is its DNS service rather than its records. */
    private static function failingWhy(?string $reason): ?string
    {
        return match ($reason) {
            'dns_unknown' => 'unknown',
            'dns_lame' => 'lame',
            default => null,
        };
    }

    /**
     * What the certificate step's failure means for the owner. Only a look that found the name not
     * pointing reads as not pointed: the certificate authority refusing a name just verified
     * (`certificate_not_issued`), or a reason this does not name, reads as not issued this time.
     */
    private static function httpsError(Domain $row): string
    {
        if ($row->ssl_status === 'pending') {
            return 'stalled';
        }

        return match ($row->failure_reason) {
            'not_pointing' => 'notpointed',
            'points_elsewhere' => 'elsewhere',
            'proxy' => 'proxy',
            'caa' => 'caa',
            default => 'notissued',
        };
    }
}
