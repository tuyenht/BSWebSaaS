<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pauses every free-trial website left idle (customer sign-up, decision H): status `active`, not in
 * the trash, on the free plan (plans.is_free of the plan it carries, else its customer's — what
 * TrialRules::isTrial() reads for one website), paying for no plan of its own (SitePlanHolder: a plan
 * subscription active or past due), and no member has opened its admin for `trial.idle_pause_days`
 * days (sites.last_admin_seen_at, else its creation). Its owner or an admin signing in opens it again
 * (ResumeIdleSite); staff suspension (`suspended`) is another status and never touched here.
 *
 * Websites in batches of BATCH ids, walked by id (keyset, no OFFSET, no count of the whole table); each
 * batch its own short transaction:
 *  1. the batch's websites are locked in id order (FOR NO KEY UPDATE), so a payment putting a plan on
 *     one (SetSitePlan, which locks the website) either committed before — the batch then reads it as
 *     paying — or waits for the batch;
 *  2. the paying websites of the batch's id range are read and left out;
 *  3. one UPDATE pauses the rest, with every condition checked again on the locked rows (a member who
 *     came back, or a plan change, since the batch was picked keeps the website open);
 *  4. each pause is audited in the same transaction (billing.site.paused_idle), so none goes unrecorded,
 *     and the storefront is told its pages changed (PublicSiteChanged, after the commit).
 *
 * Safe to re-run: a paused website is no longer `active`. Returns how many websites were paused.
 */
final readonly class PauseIdleTrialSites
{
    public const string AUDIT = 'billing.site.paused_idle';

    public const int BATCH = 500;

    public function __construct(private SitePlanHolder $paid) {}

    public function handle(?CarbonImmutable $now = null): int
    {
        $days = Cast::int(config('trial.idle_pause_days'));
        if ($days < 1) {
            return 0;
        }
        $cutoff = ($now ?? CarbonImmutable::now())->subDays($days);

        $paused = 0;
        $after = 0;
        while (($ids = $this->candidates($after, $cutoff)) !== []) {
            $after = $ids[count($ids) - 1];
            $paused += $this->pauseBatch($ids, $cutoff, $days);
            if (count($ids) < self::BATCH) {
                break;
            }
        }

        return $paused;
    }

    /**
     * The next BATCH idle free-trial website ids after $after, ascending.
     *
     * @return list<int>
     */
    private function candidates(int $after, CarbonImmutable $cutoff): array
    {
        /** @var list<object{id: int|string}> $rows */
        $rows = DB::select(
            'select s.id from sites s
             join tenants t on t.id = s.tenant_id
             join plans p on p.id = coalesce(s.plan_id, t.plan_id)
             where s.id > ? and s.status = ? and s.deleted_at is null and p.is_free
               and coalesce(s.last_admin_seen_at, s.created_at) < ?::timestamptz
             order by s.id
             limit ?',
            [$after, 'active', self::moment($cutoff), self::BATCH],
        );

        return array_map(static fn (object $row): int => Cast::int($row->id), $rows);
    }

    /** A moment as SQL reads it whatever the session's time zone: UTC, with its offset. */
    private static function moment(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }

    /** @param non-empty-list<int> $ids */
    private function pauseBatch(array $ids, CarbonImmutable $cutoff, int $days): int
    {
        return DB::transaction(function () use ($ids, $cutoff, $days): int {
            // Lock the batch and re-check every condition under the lock: a visit, a plan change or a
            // payment that landed since the candidates were read takes the website out of the batch.
            /** @var list<object{id: int|string, idle_since: string}> $locked */
            $locked = DB::select(
                'select s.id, coalesce(s.last_admin_seen_at, s.created_at) as idle_since from sites s
                 join tenants t on t.id = s.tenant_id
                 join plans p on p.id = coalesce(s.plan_id, t.plan_id)
                 where s.id = any(?::bigint[]) and s.status = ? and s.deleted_at is null and p.is_free
                   and coalesce(s.last_admin_seen_at, s.created_at) < ?::timestamptz
                 order by s.id
                 for no key update of s',
                ['{'.implode(',', $ids).'}', 'active', self::moment($cutoff)],
            );
            $paying = array_flip($this->paid->paidSiteIdsBetween($ids[0], $ids[count($ids) - 1]));
            /** @var array<int, string> $idleSince website id => the moment it has been idle since */
            $idleSince = [];
            foreach ($locked as $row) {
                $siteId = Cast::int($row->id);
                if (! isset($paying[$siteId])) {
                    $idleSince[$siteId] = $row->idle_since;
                }
            }
            if ($idleSince === []) {
                return 0;
            }

            // The rows are locked and checked: the write names only them, and only what it changed is
            // put on record.
            /** @var list<object{id: int|string}> $paused */
            $paused = DB::select(
                "update sites set status = 'paused' where id = any(?::bigint[]) and status = 'active' returning id",
                ['{'.implode(',', array_keys($idleSince)).'}'],
            );

            foreach ($paused as $row) {
                $siteId = Cast::int($row->id);
                Audit::recordOrFail(self::AUDIT, [
                    'site_id' => $siteId,
                    'actor_label' => 'console',
                    'meta' => ['idle_since' => CarbonImmutable::parse($idleSince[$siteId])->utc()->toIso8601String(), 'days' => $days],
                ]);
                event(new PublicSiteChanged($siteId));
            }

            return count($paused);
        });
    }
}
