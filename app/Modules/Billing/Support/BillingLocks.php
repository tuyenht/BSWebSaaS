<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;
use Throwable;

/**
 * The one way a billing writer takes its locks and runs its transaction, so two writers never wait on
 * each other in a circle:
 *
 *   items (ascending id, FOR KEY SHARE or FOR UPDATE) → subscription FOR UPDATE → checkout FOR UPDATE →
 *   the bank reference (pg_advisory_xact_lock on 'billing_reference:' || gateway || ':' || reference, one
 *   per transaction) → the custom plan's sets and their lines (written) → the item counters (ascending
 *   item id, FOR UPDATE) → the promotions used or given back (ascending id, one UPDATE each) → the
 *   website's plan and feature values (the customer row, then each feature's lock: SetSitePlan,
 *   OverrideSiteFeature) → invoice.
 *
 * The catalog's writers lock an item and then its prices (CancelScheduledPrice), and the database guards
 * of a subscription or checkout line lock the item and then the price too: items first keeps all of them
 * in one order. The sets and lines of a custom plan are written once their subscription and checkout are
 * locked (nobody else locks them; their guards take the subscription FOR SHARE, the feature FOR KEY SHARE
 * and the price FOR SHARE, in this order). A stage taken after a later one is a programming error
 * (LogicException).
 *
 * The counters (ItemCounters): a writer names each subscription it is about to change (counted(), once the
 * subscription is locked, before the change); counters() then moves the counters by what those
 * subscriptions hold after the change less what they held before. run() calls counters() when the work
 * returns, so no change of what a subscription holds commits without its counters; a writer with a later
 * stage to take calls it first.
 *
 * run() opens the transaction itself (never inside another one: the gateway is called after it commits),
 * checks it is READ COMMITTED (the guards re-read rows other transactions committed after a lock; at
 * REPEATABLE READ they would not see them), and runs the whole closure again when PostgreSQL broke a
 * deadlock by failing it (40P01), a few times, after a short random pause. Each run gets a fresh instance:
 * no lock state outlives its transaction (Octane workers keep no request state). A writer that changes a
 * website's own rows opens the transaction as that website's tenancy (Tenancy::enter, the outermost
 * transaction: a statement that fails anywhere in it rolls back everything). Tenancy::enter rolls back
 * quietly and returns the work's result when a failed statement was caught and swallowed inside it, so
 * run() counts the work done only once the transaction has committed (BillingRolledBack otherwise). Once it
 * has committed the work is done, whatever fails after the commit (a listener of an after-commit event, the
 * queue down): that failure is reported and run() returns the work's result.
 *
 * The websites' stage takes one website after another in ascending id (site()), as the customer's plan
 * change and the resync of websites' plans take them.
 *
 * The customer row (tenants) belongs to the websites' stage, after the counters, and a billing writer
 * takes it only as FOR SHARE (SetSitePlan) or FOR NO KEY UPDATE (TrialSiteGuard), never FOR UPDATE: an
 * insert naming the customer (a subscription, a checkout) takes FOR KEY SHARE on that row through its
 * foreign key well before the counters, which those two modes do not wait on, so a writer holding the
 * counters never waits on one that holds the customer row and waits on the counters. A writer that takes
 * the row FOR SHARE and then judges the trial takes it FOR NO KEY UPDATE first (TrialSiteGuard::fallBack()),
 * so two such writers never both hold it shared and wait to raise it.
 *
 * The platform's promotions (billing_promotions) are counted late, so an order holds one, which every order
 * with its code waits on, only from there to its commit: a writer names each use it recorded, gave back or took
 * back (promotionUsed(), promotionReleased(), promotionTakenBack()), and promotions() writes the net change of
 * each promotion, several in ascending id, in one UPDATE that asks again for its state, dates and limits
 * (PromotionUses::count()). As the counters, run(), site() and invoice() call it. The use itself, written with the order, holds the promotion
 * FOR KEY SHARE from then on, on which that UPDATE does not wait. The promotions' staff Actions take the
 * promotion FOR UPDATE first, and only while it is not yet approved (draft, waiting or rejected) then the items
 * it names FOR SHARE. The two directions make no circle while both of these hold: nothing locks an item, a
 * subscription or a checkout after an approved promotion, and an order asks only for an approved one (its
 * UPDATE and the guard of a use name the state; what an order gives back, or a refund takes back, was approved
 * once and never goes back to a draft), so it never waits on one of those.
 */
final class BillingLocks
{
    /** How many times run() tries a closure PostgreSQL failed on a deadlock. */
    public const int ATTEMPTS = 3;

    private const array STAGES = ['items' => 1, 'subscription' => 2, 'checkout' => 3, 'reference' => 4, 'sets' => 5,
        'counters' => 6, 'promotions' => 7, 'site' => 8, 'invoice' => 9];

    private int $stage = 0;

    /** @var array<int, array<int, int>> subscription id => what it held when named (item id => 1) */
    private array $before = [];

    /** @var array<int, array{count: int, vnd: int, uses: list<array{tenant: int, checkout: int}>}> promotion id => its net change */
    private array $promotions = [];

    private int $lastItem = 0;

    private int $lastSite = 0;

    private function __construct() {}

    /**
     * @template T
     *
     * @param  Closure(self): T  $work
     * @param  (Closure(Closure(): T): T)|null  $open  opens the outermost transaction and runs the body in it
     *                                                 (DB::transaction when null; Tenancy::enter for a website's own rows)
     * @return T the work's result, once its transaction has committed (BillingRolledBack when the transaction
     *           ended without committing, though nothing was thrown)
     */
    public static function run(Closure $work, int $attempts = self::ATTEMPTS, ?Closure $open = null): mixed
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('A billing write opens its own transaction: call it outside any database transaction.');
        }
        $open ??= static function (Closure $body): mixed {
            /** @var Closure(): mixed $body */
            return DB::transaction($body);
        };

        for ($attempt = 1; ; $attempt++) {
            $committed = false;
            $finished = false;
            $transaction = null;
            $result = null;
            try {
                $result = $open(static function () use ($work, &$committed, &$finished, &$transaction, &$result): mixed {
                    if (DB::transactionLevel() !== 1) {
                        throw new LogicException('A billing write runs in the one transaction its opener opened.');
                    }
                    // the first of the transaction's own after-commit work: what is registered later and fails
                    // cannot hide the commit
                    DB::afterCommit(static function () use (&$committed): void {
                        $committed = true;
                    });
                    $transaction = self::begin();
                    $locks = new self;
                    $result = $work($locks);
                    $locks->promotions();
                    $finished = true;

                    return $result;
                });
            } catch (Throwable $e) {
                if ($finished && ($committed || self::committed($transaction))) {
                    // the transaction committed and work hung on its commit failed (a listener, the queue down):
                    // the writes stand, so the work is done; the failure is reported, never shown as the result
                    report($e);

                    return $result;
                }
                if ($attempt >= $attempts || ! BillingRefusal::deadlock($e)) {
                    throw $e;
                }
                usleep(random_int(5_000, 20_000) * $attempt);

                continue;
            }
            if (! $committed) {
                throw new BillingRolledBack;
            }

            return $result;
        }
    }

    /** Refuses a transaction that is not READ COMMITTED. */
    public static function assertReadCommitted(): void
    {
        self::readCommitted(Cast::string(DB::scalar("select current_setting('transaction_isolation')")));
    }

    /**
     * The start of run()'s transaction, in one round trip: READ COMMITTED asserted, and the transaction's id
     * (taken now), by which committed() asks PostgreSQL whether it committed.
     */
    private static function begin(): string
    {
        $row = DB::selectOne("select current_setting('transaction_isolation') as isolation, pg_current_xact_id()::text as xact");
        if (! $row instanceof stdClass) {
            throw new LogicException('PostgreSQL answers what a transaction is.');
        }
        self::readCommitted(Cast::string($row->isolation));

        return Cast::string($row->xact);
    }

    private static function readCommitted(string $isolation): void
    {
        if ($isolation !== 'read committed') {
            throw new LogicException("Billing writes run at READ COMMITTED, not {$isolation}.");
        }
    }

    /**
     * Whether the transaction $transaction committed, as PostgreSQL knows it: for a failure thrown after the
     * work returned, by the commit or by what runs after it (a savepoint's after-commit work runs before the
     * transaction's own, so the flag alone can miss a commit). False when it cannot be told.
     */
    private static function committed(?string $transaction): bool
    {
        if ($transaction === null) {
            return false;
        }
        try {
            return DB::scalar('select pg_xact_status(?::xid8)', [$transaction]) === 'committed';
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Locks the items $ids, in ascending id order: FOR KEY SHARE (their prices stay as they are: a price is
     * scheduled or cancelled under the item's FOR UPDATE), or FOR UPDATE. A second call locks only ids above
     * the first's.
     *
     * @param  list<int>  $ids
     */
    public function items(array $ids, bool $forUpdate = false): void
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        if ($ids === []) {
            return;
        }
        $this->enter('items');
        if ($ids[0] <= $this->lastItem) {
            throw new LogicException('Items are locked in ascending id order, once each.');
        }
        $this->lastItem = $ids[count($ids) - 1];

        $mode = $forUpdate ? 'FOR UPDATE' : 'FOR KEY SHARE';
        $found = DB::select(
            'select id from billing_items where id in ('.implode(',', array_fill(0, count($ids), '?')).") order by id {$mode}",
            $ids,
        );
        if (count($found) !== count($ids)) {
            throw new LogicException('An item to lock does not exist.');
        }
    }

    /**
     * Locks the items named $codes (compared without case), as items() does, before anything is read from
     * them; a code no item has locks nothing (the quote that follows refuses it).
     *
     * @param  list<string>  $codes
     * @return list<int> the ids locked, ascending
     */
    public function itemsByCode(array $codes, bool $forUpdate = false): array
    {
        if ($codes === []) {
            return [];
        }
        $ids = array_values(array_map(
            static fn (mixed $id): int => Cast::int($id),
            DB::table('billing_items')->whereIn('code', $codes)->orderBy('id')->pluck('id')->all(), // citext
        ));
        $this->items($ids, $forUpdate);
        sort($ids);

        return $ids;
    }

    /** The website's plan subscription that has not ended, locked FOR UPDATE; null when it has none. */
    public function sitePlanSubscription(int $siteId): ?stdClass
    {
        $this->enter('subscription');
        $row = DB::selectOne(<<<'SQL'
            select id, ulid, tenant_id, site_id, item_id, price_id, cycle, status, commitment_months, created_at
            from subscriptions
            where site_id = ? and kind = 'plan' and status in ('pending', 'active', 'past_due')
            for update
            SQL, [$siteId]);

        return $row instanceof stdClass ? $row : null;
    }

    /** A subscription by its id or reference, locked FOR UPDATE; null when there is none. */
    public function subscription(int|string $idOrUlid): ?stdClass
    {
        $this->enter('subscription');
        $row = DB::selectOne(sprintf(<<<'SQL'
            select id, ulid, tenant_id, site_id, item_id, kind, price_id, cycle, status, commitment_months
            from subscriptions where %s = ?
            for update
            SQL, is_int($idOrUlid) ? 'id' : 'ulid'), [$idOrUlid]);

        return $row instanceof stdClass ? $row : null;
    }

    /** A checkout by its id or reference, locked FOR UPDATE; null when there is none. */
    public function checkout(int|string $idOrUlid): ?stdClass
    {
        $this->enter('checkout');
        $row = DB::selectOne(sprintf(<<<'SQL'
            select id, ulid, code, tenant_id, site_id, subscription_id, purpose, status, gateway, amount_vnd
            from billing_checkouts where %s = ?
            for update
            SQL, is_int($idOrUlid) ? 'id' : 'ulid'), [$idOrUlid]);

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * The checkouts of a subscription still waiting for payment, locked FOR UPDATE in id order: the open
     * one, and every expired one (unpaid by its status, and still payable: a late transfer may pay it until
     * it is cancelled).
     *
     * @return list<stdClass>
     */
    public function waitingCheckoutsOf(int $subscriptionId): array
    {
        $this->enter('checkout');
        $rows = DB::select(<<<'SQL'
            select id, ulid, code, purpose, status, amount_vnd, expires_at from billing_checkouts
            where subscription_id = ? and status in ('open', 'expired')
            order by id
            for update
            SQL, [$subscriptionId]);

        return array_values(array_filter($rows, static fn (mixed $row): bool => $row instanceof stdClass));
    }

    /**
     * The bank reference lock the checkout and attention-item guards take too, so a payment and a transfer
     * item with one reference run one after the other. One reference per transaction.
     */
    public function reference(string $gateway, string $reference): void
    {
        if ($this->stage === self::STAGES['reference']) {
            throw new LogicException('A billing write takes one bank reference per transaction.');
        }
        $this->enter('reference');
        DB::select("select pg_advisory_xact_lock(hashtextextended('billing_reference:' || ? || ':' || ?, 0))", [$gateway, $reference]);
    }

    /**
     * Marks that the custom plan's sets and their lines are written from here: no item, subscription,
     * checkout or bank reference is locked after them.
     */
    public function sets(): void
    {
        $this->enter('sets');
    }

    /**
     * Names the subscription $subscriptionId, locked FOR UPDATE by this transaction, as about to change what
     * it holds: what it holds now is read once, the first time, so a second call changes nothing. $created:
     * this transaction has just written it, so it held nothing before (a ready plan's subscription holds its
     * plan from the start). Before counters().
     */
    public function counted(int $subscriptionId, bool $created = false): void
    {
        if ($this->stage >= self::STAGES['counters']) {
            throw new LogicException('A subscription is named before its counters are moved.');
        }
        if (! array_key_exists($subscriptionId, $this->before)) {
            $this->before[$subscriptionId] = $created ? [] : ItemCounters::held([$subscriptionId]);
        }
    }

    /**
     * Moves the counters of what the subscriptions named since the last call hold now, against what they
     * held when named, in one pass (ItemCounters::apply, ascending item id). Nothing to move takes no lock.
     */
    public function counters(): void
    {
        if ($this->before === []) {
            return;
        }
        $this->enter('counters');
        $delta = [];
        foreach ($this->before as $held) {
            foreach ($held as $itemId => $n) {
                $delta[$itemId] = ($delta[$itemId] ?? 0) - $n;
            }
        }
        foreach (ItemCounters::held(array_keys($this->before)) as $itemId => $n) {
            $delta[$itemId] = ($delta[$itemId] ?? 0) + $n;
        }
        $this->before = [];
        ItemCounters::apply($delta);
    }

    /**
     * Names a use of promotion $promotionId this transaction recorded: customer $tenantId's checkout
     * $checkoutId, $discountVnd off it. Before promotions().
     */
    public function promotionUsed(int $promotionId, int $tenantId, int $checkoutId, int $discountVnd): void
    {
        $this->promotion($promotionId, 1, $discountVnd, ['tenant' => $tenantId, 'checkout' => $checkoutId]);
    }

    /** Names a use of promotion $promotionId this transaction gave back, $discountVnd with it. Before promotions(). */
    public function promotionReleased(int $promotionId, int $discountVnd): void
    {
        $this->promotion($promotionId, -1, -$discountVnd, null);
    }

    /**
     * Names $discountVnd of a use of promotion $promotionId this transaction took back, its paid order refunded:
     * the money leaves what the promotion spent, the use stays counted. Before promotions().
     */
    public function promotionTakenBack(int $promotionId, int $discountVnd): void
    {
        $this->promotion($promotionId, 0, -$discountVnd, null);
    }

    /** @param array{tenant: int, checkout: int}|null $use */
    private function promotion(int $promotionId, int $count, int $vnd, ?array $use): void
    {
        if ($this->stage >= self::STAGES['promotions']) {
            throw new LogicException('A promotion is named before the promotions are counted.');
        }
        $change = $this->promotions[$promotionId] ?? ['count' => 0, 'vnd' => 0, 'uses' => []];
        $this->promotions[$promotionId] = [
            'count' => $change['count'] + $count, 'vnd' => $change['vnd'] + $vnd,
            'uses' => $use === null ? $change['uses'] : [...$change['uses'], $use],
        ];
    }

    /**
     * Moves the counters of the promotions named since the start by their net change, in ascending id: one given
     * back and used again by the order that replaces another counts once, whatever its limits. The items'
     * counters are moved first. Nothing named takes no lock and runs no query.
     *
     * @throws CheckoutRefused the promotion does not take the use (PromotionUses::count())
     */
    public function promotions(): void
    {
        $this->counters();
        if ($this->promotions === []) {
            return;
        }
        $this->enter('promotions');
        $changes = $this->promotions;
        $this->promotions = [];
        ksort($changes);
        foreach ($changes as $id => $change) {
            PromotionUses::count($id, $change['count'], $change['vnd'], $change['uses']);
        }
    }

    /**
     * Marks that website $siteId's plan or feature values are written from here (SetSitePlan, OverrideSiteFeature
     * through SiteComposition): the counters and the promotions are moved first, and no billing row is locked
     * after them. Several websites are taken in ascending id (the same website again is fine).
     */
    public function site(int $siteId): void
    {
        if ($siteId < $this->lastSite) {
            throw new LogicException('Websites are taken in ascending id order.');
        }
        $this->promotions();
        $this->enter('site');
        $this->lastSite = $siteId;
    }

    /**
     * Marks that a checkout's invoice (or what stands in for it while the buyer's details cannot be read) is
     * written from here, the last stage: the counters and the promotions are moved first.
     */
    public function invoice(): void
    {
        $this->promotions();
        $this->enter('invoice');
    }

    private function enter(string $stage): void
    {
        $order = self::STAGES[$stage];
        if ($order < $this->stage) {
            throw new LogicException("Billing locks are taken items → subscription → checkout → reference → sets → counters → promotions → site → invoice: {$stage} came too late.");
        }
        $this->stage = $order;
    }
}
