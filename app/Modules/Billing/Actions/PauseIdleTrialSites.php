<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Events\IdleSitesPaused;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pauses every free-trial website left idle (customer sign-up, decision H): status `active`, not in
 * the trash, on the free plan (TrialRules::ON_FREE_PLAN, the condition TrialRules::isTrial() reads for
 * one website), holding no subscription that is running (active or past due) of any kind — a plan, or a
 * service bought for the website even while it stays on the free plan — and no member has opened its
 * admin for `trial.idle_pause_days` days (sites.last_admin_seen_at, else its creation). Its owner or an
 * admin signing in opens it again, or platform staff from the console (ResumeIdleSite), and so does a paid plan put on it (ReopenPaidSites);
 * staff suspension (`suspended`) is another status and never touched here.
 *
 * Off unless `trial.idle_pause_enabled` (TRIAL_IDLE_PAUSE_ENABLED): handle() then pauses nothing.
 * count() says how many websites a run would pause now, switch or not, and changes nothing (the release
 * check before the switch is turned on).
 *
 * Websites in batches of BATCH ids, walked by id (keyset, no OFFSET, no count of the whole table); each
 * batch its own short transaction:
 *  1. the batch's websites are locked in id order (FOR NO KEY UPDATE) and every condition is read again
 *     on the locked rows, so a payment putting a plan on one (SetSitePlan, which locks the website) either
 *     committed before — the batch then reads it as paying — or waits for the batch and then opens the
 *     website again itself (PausedSiteReopener); a member who came back meanwhile keeps it open too;
 *  2. one UPDATE pauses the rows that passed;
 *  3. each pause is audited in the same transaction (billing.site.paused_idle), so none goes unrecorded,
 *     and the storefront is told its pages changed (PublicSiteChanged, after the commit);
 *  4. after the commit, the websites it paused are announced together (IdleSitesPaused: their owners
 *     are written to). A failure there is reported and undoes nothing.
 *
 * Safe to re-run: a paused website is no longer `active`. Returns how many websites were paused.
 */
final readonly class PauseIdleTrialSites
{
    public const string AUDIT = 'billing.site.paused_idle';

    public const int BATCH = 500;

    /**
     * A free trial that pays for nothing, on a `sites` row named `s`. A subscription names its website for
     * a plan, and may for a service; an AI pack is the account's.
     */
    private const string UNPAID_TRIAL = TrialRules::ON_FREE_PLAN."
        and not exists (select 1 from subscriptions x where x.site_id = s.id and x.status in ('active', 'past_due'))";

    /** Every condition for pausing, on a `sites` row named `s`; the one binding is the cut-off moment. */
    private const string IDLE_TRIAL = "s.status = 'active' and s.deleted_at is null
        and coalesce(s.last_admin_seen_at, s.created_at) < ?::timestamptz
        and ".self::UNPAID_TRIAL;

    /** Whether the nightly pass may pause anything (TRIAL_IDLE_PAUSE_ENABLED, off by default). */
    public static function enabled(): bool
    {
        return (bool) config('trial.idle_pause_enabled');
    }

    public function handle(?CarbonImmutable $now = null): int
    {
        $cutoff = $this->cutoff($now);
        if ($cutoff === null || ! self::enabled()) {
            return 0;
        }

        $paused = 0;
        $after = 0;
        while (($ids = $this->candidates($after, $cutoff)) !== []) {
            $after = $ids[count($ids) - 1];
            $paused += $this->pauseBatch($ids, $cutoff, $paused);
            if (count($ids) < self::BATCH) {
                break;
            }
        }

        return $paused;
    }

    /** How many websites handle() would pause now, with the switch on; reads only, the same batches. */
    public function count(?CarbonImmutable $now = null): int
    {
        $cutoff = $this->cutoff($now);
        if ($cutoff === null) {
            return 0;
        }

        $count = 0;
        $after = 0;
        while (($ids = $this->candidates($after, $cutoff)) !== []) {
            $after = $ids[count($ids) - 1];
            $count += count($ids);
            if (count($ids) < self::BATCH) {
                break;
            }
        }

        return $count;
    }

    /**
     * After how many days without a visit website $siteId, once open, is paused by this pass: null while the
     * pass is off, or when the website is no free trial it may pause. One query.
     */
    public function daysFor(int $siteId): ?int
    {
        $days = Cast::int(config('trial.idle_pause_days'));
        if ($days < 1 || ! self::enabled()) {
            return null;
        }

        return DB::scalar('select exists (select 1 from sites s where s.id = ? and s.deleted_at is null and '.self::UNPAID_TRIAL.')', [$siteId]) === true ? $days : null;
    }

    /** The moment before which a trial counts as idle, or null when the rule is off (days < 1). */
    private function cutoff(?CarbonImmutable $now): ?CarbonImmutable
    {
        $days = Cast::int(config('trial.idle_pause_days'));

        return $days < 1 ? null : ($now ?? CarbonImmutable::now())->subDays($days);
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
            'select s.id from sites s where s.id > ? and '.self::IDLE_TRIAL.' order by s.id limit ?',
            [$after, self::moment($cutoff), self::BATCH],
        );

        return array_map(static fn (object $row): int => Cast::int($row->id), $rows);
    }

    /** A moment as SQL reads it whatever the session's time zone: UTC, with its offset. */
    private static function moment(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }

    /** @param non-empty-list<int> $ids */
    private function pauseBatch(array $ids, CarbonImmutable $cutoff, int $before): int
    {
        $days = Cast::int(config('trial.idle_pause_days'));

        return DB::transaction(function () use ($ids, $cutoff, $days, $before): int {
            // Lock the batch and re-check every condition under the lock: a visit, a plan change or a
            // payment that landed since the candidates were read takes the website out of the batch.
            /** @var list<object{id: int|string, idle_since: string}> $locked */
            $locked = DB::select(
                'select s.id, coalesce(s.last_admin_seen_at, s.created_at) as idle_since from sites s
                 where s.id = any(?::bigint[]) and '.self::IDLE_TRIAL.'
                 order by s.id
                 for no key update of s',
                ['{'.implode(',', $ids).'}', self::moment($cutoff)],
            );
            /** @var array<int, string> $idleSince website id => the moment it has been idle since */
            $idleSince = [];
            foreach ($locked as $row) {
                $idleSince[Cast::int($row->id)] = $row->idle_since;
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

            $pausedIds = array_map(static fn (object $row): int => Cast::int($row->id), $paused);
            if ($pausedIds !== []) {
                DB::afterCommit(fn () => $this->announce($pausedIds, $days, $before));
            }

            return count($paused);
        });
    }

    /**
     * Never stops the run: the websites are already paused.
     *
     * @param  non-empty-list<int>  $siteIds
     */
    private function announce(array $siteIds, int $days, int $before): void
    {
        try {
            event(new IdleSitesPaused($siteIds, CarbonImmutable::now(), $days, $before));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
