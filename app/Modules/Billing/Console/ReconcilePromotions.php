<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\Catalog;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Re-count what every promotion of the platform has given (billing_promotions.used_count, used_vnd) from the
 * uses on record, and report each that differs, a warning in the log per promotion:
 *  - used_count: the uses recorded less those released (their order was cancelled);
 *  - used_vnd: the discounts of those uses less everything given back, released or taken back from a refund.
 * Scheduled nightly, reporting only: these numbers hold a promotion's limits, so a person sees a difference
 * before --fix writes the counted ones. Safe to re-run: a second --fix finds nothing. With the ulid of a
 * promotion, only that one is counted, and corrected.
 *
 * One statement finds the promotions that differ, locking nothing (an order writes its use and its count in
 * one transaction, so a statement sees both or neither). Each of these is then counted again, in a new
 * statement, with its row held FOR NO KEY UPDATE, the lock an order's own UPDATE of the counters takes: that
 * order either committed before, and both its use and its count are read here, or waits and moves the counters
 * this leaves. The mode does not wait on the FOR KEY SHARE an order holds from its use to its count, which
 * would make a circle with it. Nothing else is locked, and one promotion at a time.
 *
 * A promotion that gave more than its limits (its counters stood too low and orders were taken over them)
 * cannot have what was counted: the database refuses such counters. Each of the two is judged on its own, and
 * one above its limit is written at that limit. That closes the promotion only for now: a later take-back
 * lowers the money, and a cancellation both, from the limit and not from what was given, so new orders can take
 * the promotion again, and a further one of either can find too little counted and be refused. So staff stop
 * the promotion (its limits are fixed once it is approved) and --fix is run again after each such change, until
 * it is no longer reported. Uses above the limit whose orders are paid never come back: that promotion stays
 * reported. While a promotion is above a limit, --fix fails.
 *
 * Each promotion --fix changes gets one line of the audit trail, in the same transaction, with both counters
 * before and after.
 */
final class ReconcilePromotions extends Command
{
    /** The counted numbers of every promotion with a use (`n`, `vnd` by promotion_id); %1$s narrows both halves to one promotion. */
    private const string COUNTED = <<<'SQL'
        select u.promotion_id, u.n - coalesce(b.n, 0) as n, (u.vnd - coalesce(b.vnd, 0))::bigint as vnd
        from (
            select r.promotion_id, count(*) as n, sum(r.discount_vnd) as vnd
            from billing_promotion_redemptions r %1$s group by r.promotion_id
        ) u left join (
            select r.promotion_id, count(*) filter (where v.kind = 'released') as n, sum(v.discount_vnd) as vnd
            from billing_promotion_reversals v join billing_promotion_redemptions r on r.id = v.redemption_id %1$s group by r.promotion_id
        ) b on b.promotion_id = u.promotion_id
        SQL;

    /** Said of a promotion that gave more than its limits. */
    private const string OVER_LIMIT = ' (more than the promotion allows: --fix writes its limit, which a later take-back or cancellation opens again; stop the promotion, and run --fix again after each of these)';

    #[\Override]
    protected $signature = 'billing:reconcile-promotions
        {promotion? : The ulid of the only promotion to count (without it: every one)}
        {--fix : Write the counted numbers where they differ, at most a promotion\'s limits (without it: report only)}';

    #[\Override]
    protected $description = 'Re-count the uses and the money given by every platform promotion, report the ones that differ and, with --fix, correct them (safe to re-run)';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');
        $only = $this->argument('promotion');
        $ids = array_map(static fn (mixed $row): int => $row instanceof stdClass ? Cast::int($row->id) : 0, is_string($only)
            ? DB::select('select id from billing_promotions where ulid = ?', [$only])
            : DB::select('select p.id from billing_promotions p left join ('.sprintf(self::COUNTED, '').') c on c.promotion_id = p.id
                where (p.used_count, p.used_vnd) is distinct from (coalesce(c.n, 0), coalesce(c.vnd, 0)) order by p.id'));
        if (is_string($only) && $ids === []) {
            $this->error("There is no promotion {$only}.");

            return self::FAILURE;
        }

        $drifted = 0;
        $corrected = 0;
        foreach ($ids as $id) {
            $found = DB::transaction(static fn (): ?array => self::check($id, $fix));
            if ($found === null) {
                continue;
            }
            $drifted++;
            $corrected += $found['corrected'] ? 1 : 0;
            Log::warning('Promotion counters drifted', $found);
            $this->line("{$found['promotion']}: {$found['stored_uses']} → {$found['counted_uses']} use(s), {$found['stored_vnd']} → {$found['counted_vnd']} VND"
                .($found['over_limit'] ? self::OVER_LIMIT : ''));
        }

        if (! $fix) {
            $this->info("{$drifted} promotion(s) drifted (report only: nothing corrected).");

            return self::SUCCESS;
        }
        $this->info("Corrected {$corrected} promotion(s).");

        return $corrected === $drifted ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Counts one promotion with its row held, and writes the counted numbers when asked to, each at most its
     * limit; null when it agrees.
     *
     * @return array{promotion: string, stored_uses: int, counted_uses: int, stored_vnd: int, counted_vnd: int, over_limit: bool, corrected: bool}|null
     */
    private static function check(int $id, bool $fix): ?array
    {
        $row = DB::selectOne('select ulid, name, used_count, used_vnd, max_uses, budget_vnd from billing_promotions where id = ? for no key update', [$id]);
        // a new statement: its snapshot is taken once the row is held
        $counted = DB::selectOne(sprintf(self::COUNTED, 'where r.promotion_id = ?'), [$id, $id]);
        if (! $row instanceof stdClass) {
            return null;
        }
        [$uses, $vnd] = $counted instanceof stdClass ? [Cast::int($counted->n), Cast::int($counted->vnd)] : [0, 0];
        [$storedUses, $storedVnd] = [Cast::int($row->used_count), Cast::int($row->used_vnd)];
        if ($uses === $storedUses && $vnd === $storedVnd) {
            return null;
        }
        $mayUses = $row->max_uses === null ? $uses : min($uses, Cast::int($row->max_uses));
        $mayVnd = $row->budget_vnd === null ? $vnd : min($vnd, Cast::int($row->budget_vnd));
        $over = $mayUses !== $uses || $mayVnd !== $vnd;
        if ($fix && ($mayUses !== $storedUses || $mayVnd !== $storedVnd)) {
            // updated_at stays: it says when the terms or the list of customers last changed
            DB::update('update billing_promotions set used_count = ?, used_vnd = ? where id = ?', [$mayUses, $mayVnd, $id]);
            Catalog::audit(null, 'billing.promotion.recounted', [
                'promotion' => Cast::string($row->ulid), 'name' => Cast::string($row->name),
                'from' => ['used_count' => $storedUses, 'used_vnd' => $storedVnd], 'to' => ['used_count' => $mayUses, 'used_vnd' => $mayVnd],
            ]);
        }

        return [
            'promotion' => Cast::string($row->ulid), 'stored_uses' => $storedUses, 'counted_uses' => $uses, 'stored_vnd' => $storedVnd, 'counted_vnd' => $vnd,
            'over_limit' => $over, 'corrected' => $fix && ! $over,
        ];
    }
}
