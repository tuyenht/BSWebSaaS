<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SyncSiteFeatures;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;
use Throwable;

/**
 * What a website's custom plan gives it, written as the website's own feature values inside the website's
 * tenancy (Tenancy\Actions\SyncSiteFeatures → OverrideSiteFeature: the one write path, a history row for
 * each change).
 * The source is the plan subscription's set in force (state `current`) while the subscription runs (active
 * or past due; one waiting for its first payment gives nothing yet): each feature's grants × its quantity
 * (limits add, switches are on when any grants them) and, as every plan has them, the features included
 * everywhere that are not coming soon (once, when no line holds them already).
 *
 * Only what one website holds is written (FeatureRegistry scope `site`): a customer-wide or pooled value
 * (how many websites, the AI words and images) is the customer's plan's or the set's AI allowance's, and a
 * value only the catalog writes is never a website's own. A value bought on top (`*.extra`: the languages
 * bought for one website) stays such a value, so it adds to what the website's plan gives and to what staff
 * gave for free (`*.gift`; Entitlement::localeLimitOf) and never replaces either.
 *
 * Whose values it writes (SyncSiteFeatures): its own (REASON, no person) and a value a release step kept
 * while the customer had no plan. A value staff or an operator command gave the website by hand, or one
 * kept because the website used it, stays: the result names those keys (`kept`). A bought key (`*.extra`)
 * holds only what is paid: a value of it written any other way fails the whole run (FeatureChangeRejectedException
 * bought_foreign, nothing written; billing:move-gift-languages moves such a value to its gift key). A gift
 * key is never written here (values() leaves it, as SaveItem refuses to grant it), so a gift stays when
 * the plan stops. A value it wrote that the set no longer
 * gives (or every one of them, once the subscription stops running) is taken away, so the website's plan
 * decides again.
 *
 * Locks: the subscription FOR UPDATE before anything of it is read (run(), or the caller of apply() or
 * applyInTenancy()), the counters moved first (BillingLocks::site()), then, inside the website's tenancy, the
 * customer row and each feature's lock in key order (SyncSiteFeatures). apply() enters the tenancy inside the
 * caller's transaction; a payment (ConfirmPayment) opens its transaction as the tenancy and calls
 * applyInTenancy().
 */
final readonly class SiteComposition
{
    /** The reason kept with a value the website's plan subscription gives it. */
    public const string REASON = 'Gói website khách đã mua';

    public function __construct(
        private Tenancy $tenancy,
        private CurrentSite $current,
        private SyncSiteFeatures $sync,
    ) {}

    /**
     * In its own transaction (BillingLocks), the subscription $subscriptionId locked FOR UPDATE first.
     *
     * @return array{written: list<string>, cleared: list<string>, kept: list<string>}
     */
    public function run(int $subscriptionId): array
    {
        return BillingLocks::run(function (BillingLocks $locks) use ($subscriptionId): array {
            $subscription = $locks->subscription($subscriptionId) ?? throw new LogicException('The subscription to apply does not exist.');

            return $this->apply($locks, $subscription);
        });
    }

    /**
     * Inside a BillingLocks transaction that holds the plan subscription $subscription (id, site_id, kind,
     * status) FOR UPDATE. The website's tenancy is entered inside it; the database session is left in the
     * context it had before. Which keys were written, which taken away, and which a value given by hand kept.
     *
     * @return array{written: list<string>, cleared: list<string>, kept: list<string>}
     */
    public function apply(BillingLocks $locks, stdClass $subscription): array
    {
        [$siteId, $values] = $this->prepare($locks, $subscription);

        $before = $this->current->hasId() ? $this->current->id() : null;
        $setting = Cast::string(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"));
        try {
            $result = $this->tenancy->enter($siteId, fn (): array => $this->sync->handle($values, self::REASON));
        } catch (Throwable $e) {
            try {
                $this->leave($setting, $before);
            } catch (Throwable) {
                // the transaction was aborted or its connection lost: it rolls back whole, the setting
                // with it, and the first error is the one to report
            }

            throw $e;
        }
        $this->leave($setting, $before);

        return $result;
    }

    /**
     * As apply(), inside a BillingLocks transaction opened as the website's own tenancy (Tenancy::enter is the
     * outermost transaction: BillingLocks::run with that opener), so nothing is entered a second time and a
     * failure anywhere rolls back the whole transaction, the payment with it.
     *
     * @return array{written: list<string>, cleared: list<string>, kept: list<string>}
     */
    public function applyInTenancy(BillingLocks $locks, stdClass $subscription): array
    {
        [$siteId, $values] = $this->prepare($locks, $subscription);
        if (! $this->current->hasId() || $this->current->id() !== $siteId) {
            throw new LogicException('The website\'s plan is applied inside the tenancy of that website.');
        }

        return $this->sync->handle($values, self::REASON);
    }

    /**
     * The website and what the set in force gives it, once the website's stage is entered.
     *
     * @return array{int, array<string, bool|int>}
     */
    private function prepare(BillingLocks $locks, stdClass $subscription): array
    {
        if ($subscription->kind !== 'plan' || $subscription->site_id === null) {
            throw new LogicException('Only a website\'s plan subscription gives it feature values.');
        }
        $siteId = Cast::int($subscription->site_id);
        $values = in_array($subscription->status, ['active', 'past_due'], true) ? self::values(Cast::int($subscription->id)) : [];
        $locks->site($siteId);

        return [$siteId, $values];
    }

    /**
     * What the set in force of the subscription $subscriptionId gives one website, sorted by key; empty when
     * it has none.
     *
     * @return array<string, bool|int>
     */
    public static function values(int $subscriptionId): array
    {
        $setId = DB::table('subscription_item_sets')->where('subscription_id', $subscriptionId)->where('state', 'current')->value('id');
        if ($setId === null) {
            return [];
        }

        /** @var list<object{feature_key: string, value: string, qty: int|string}> $rows */
        $rows = DB::select(
            "select g.feature_key, g.value::text as value, l.qty
            from subscription_items l join billing_item_grants g on g.item_id = l.feature_item_id
            where l.set_id = ?
            union all
            select g.feature_key, g.value::text, 1
            from billing_items f join billing_item_grants g on g.item_id = f.id
            where f.kind = 'feature' and f.is_included_everywhere and not f.is_coming_soon
                and not exists (select 1 from subscription_items l where l.set_id = ? and l.feature_item_id = f.id)",
            [Cast::int($setId), Cast::int($setId)],
        );

        $values = [];
        foreach ($rows as $row) {
            $key = Cast::string($row->feature_key);
            $feature = FeatureRegistry::all()[$key] ?? null;
            if ($feature === null || ! self::ofOneWebsite($key)) {
                continue;
            }
            $value = json_decode(Cast::string($row->value), false, 4, JSON_THROW_ON_ERROR);
            $have = $values[$key] ?? null;
            if (is_bool($value) && ! is_int($have)) {
                $values[$key] = ($have ?? false) || $value;
            } elseif (is_int($value) && ! is_bool($have)) {
                $values[$key] = min(($have ?? 0) + $value * Cast::int($row->qty, 1), FeatureRegistry::LIMIT_MAX);
            }
        }
        // a value of the wrong kind for its key is no website's: the override would refuse it
        $values = array_filter($values, static fn (bool|int $value, string $key): bool => FeatureRegistry::refusal($key, $value) === null, ARRAY_FILTER_USE_BOTH);
        ksort($values);

        return $values;
    }

    /**
     * Whether one website holds $key by its own composition: a key gone from the registry, a customer's or the
     * catalog's own is none, and neither is a gift key, which staff alone set (a grant of it from before SaveItem
     * refused one).
     */
    public static function ofOneWebsite(string $key): bool
    {
        return (FeatureRegistry::all()[$key]['scope'] ?? null) === 'site' && ! FeatureRegistry::internal($key)
            && FeatureRegistry::pooled($key) === null && ! FeatureRegistry::isGift($key);
    }

    /** Back to the context the caller had: the website was entered inside the caller's transaction, where its setting outlives the call. */
    private function leave(string $setting, ?int $siteId): void
    {
        if ($siteId !== null) {
            $this->current->setId($siteId);
        }
        DB::select('select set_config(?, ?, true)', ['app.current_site_id', $setting]);
    }
}
