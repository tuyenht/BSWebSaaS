<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Support\SitesMadeToBePaid;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;

/**
 * Whether a website may be open as a free trial now, when it becomes one without a sign-up: it leaves its
 * plan subscription and falls back onto the free plan (fallBack(): its first plan expired unpaid,
 * ExpireBilling; its first plan's order cancelled by staff or withdrawn after the gateway refused it,
 * CheckoutCancellation; its paid plan stopped at its period end, RollPeriod, which CancelSubscription sets
 * up), its owner signs in to it paused (ResumeIdleSite), or staff open it again after a suspension in which its
 * plan ended (judgeSuspended(), SuspendSite). One customer, its trial websites under its limit; one trial per
 * person:
 *
 *  1. the customer's row is locked FOR NO KEY UPDATE first, so two judgements, a new website
 *     (ProvisionSite counts under the row FOR UPDATE), a staff plan change (FOR UPDATE) and a payment
 *     putting a plan on a website (SetSitePlan, FOR SHARE) of one customer never interleave; FOR KEY SHARE,
 *     which any insert naming the customer takes through its foreign key, does not wait on it (BillingLocks);
 *  2. the website is a trial only while it has the status asked for, is not in the trash, carries the free
 *     plan (TrialRules::ON_FREE_PLAN) and pays for no plan of its own (PaidSitePlans::PAID; a first plan
 *     waiting for its payment pays for nothing, so a paused website holding one is judged too); anything
 *     else is not judged (null): a paid plan, a website staff suspended, until they open it again;
 *  3. the limit: the customer's other websites still open and not paid up (SiteLimit, less the paused ones
 *     and the suspended ones that are judged themselves before they open, in one query; one waiting for a payment or past due takes a place) must leave room under
 *     `sites.max` (over_limit otherwise);
 *  4. the claim of the owner's email (TrialClaims), recorded in the same transaction: a verified claim made
 *     for a website of this customer lets it go on (held: the limit above holds its websites); any other
 *     verified claim, one naming no website included, refuses it (claimed); otherwise the claim is written
 *     for this website (verified as the owner's email is) and the customer's phone beside it, unverified
 *     (recorded). A customer with no owner has no one to claim for (no_owner), nor an email the claim rule
 *     refuses (unusable): the limit alone holds then.
 *
 * With no claim key set (TRIAL_CLAIM_KEY, which may be unset while sign-up is off): open on the limit
 * alone (no_key) while no verified claim is stored, since there is nothing to compare with; once one is,
 * it cannot be compared without its key, so the website is refused (unchecked) and paused, never given a
 * second trial unseen. A key set but refused (too short, APP_KEY, changed under its version) throws, and
 * the caller's transaction rolls back: the next pass tries again.
 *
 * A website its customer asks for as a trial (askedFor(), and judge() with $asked) is held to more than one that
 * falls back: the one trial of a person is this very website or it is refused (claimed). Any verified claim of the
 * owner's email refuses it, one made for this customer included, and so does another website of the customer,
 * not in the trash, that is on the free plan and not paid up, whatever its status. Where it opens, the free plan
 * must still be on offer too (not_offered), as the price list tells it (PublicPriceList::offersTrial()): only read,
 * so no lock is taken after the customer's.
 * Such a website is refused (claimed) while another website of the customer is open on the free plan, also later: once
 * it was paid for and is back on the free plan, and, paid for or not, whenever its owner signs in to it paused; one
 * staff suspended counts as open there, as it does for the limit, since they may open it at any time, unless its
 * plan ended meanwhile, so that it is judged itself before it opens (PaidSitePlans::judgedOnOpening()); the
 * limit is asked first then, as its answer names what is in the way. Every other website that falls back or is
 * signed in to is judged by the limit and the claim alone.
 *
 * pause() is what a refusal leads to for an open website, and for one staff end the suspension of: `paused`, audited (billing.site.paused_unpaid,
 * naming `system`) in the same transaction and announced to the storefront. A paused website opens again
 * through ResumeIdleSite (judged again here) or a paid plan put on it (ReopenPaidSites).
 */
final readonly class TrialSiteGuard
{
    public const string OPEN = 'open';

    public const string OVER_LIMIT = 'over_limit';

    public const string CLAIMED = 'claimed';

    public const string UNCHECKED = 'unchecked';

    public const string NOT_OFFERED = 'not_offered';

    public const string AUDIT = 'billing.site.paused_unpaid';

    public function __construct(private TrialClaims $claims, private SiteLimit $limit) {}

    /**
     * Every way a website leaves its plan subscription back onto the plan it falls to: inside the caller's
     * BillingLocks transaction, once the subscription is ended and its sets retired, the website's stage is
     * taken ($locks->site(), which moves the counters first), then the customer's row (before $land reads it:
     * SetSitePlan takes it FOR SHARE, never to be raised to a stronger lock later), then $land puts the
     * website on the plan it falls to (null: it keeps the one it has), then the website is judged as `active`;
     * refused, it is paused with $meta beside the reason. $land is told whether the website is past the
     * customer's limit (pastLimit(), as judge() then asks): it goes on the free plan then, whatever plan the
     * customer has (SetSitePlan::toFreePlan()), so it is judged as every website nobody pays for, never left
     * open past the limit on a plan its customer pays for others. The verdict, for the caller's audit line (null: no trial to judge).
     *
     * @param  array<string, mixed>  $meta
     * @param  (Closure(bool): mixed)|null  $land
     * @return array{trial: string, claim: string|null}|null
     */
    public function fallBack(BillingLocks $locks, int $siteId, array $meta, ?Closure $land = null): ?array
    {
        $locks->site($siteId);
        $customer = $this->lockCustomer($siteId);
        if ($land !== null) {
            $land($customer !== null && $this->pastLimit(Cast::int($customer->id), $siteId));
        }
        if ($customer === null) {
            return null;
        }
        $trial = $this->judge($siteId, 'active');
        if ($trial !== null && $trial['trial'] !== self::OPEN) {
            $this->pause($siteId, $trial['trial'], $meta);
        }

        return $trial;
    }

    /**
     * Whether customer $customerId may be given a website that starts as the free trial (see the class): OPEN, or
     * why not. Read only and without a lock: for a page and a press; judge() with $asked asks it again where the
     * website opens. $exceptSiteId: the website that is meant, when it is there already; the claim made for it is
     * its own. Whether the free plan is on offer is not asked here (the page tells it from the list it draws).
     *
     * @throws RuntimeException a claim key that is set but refused: nothing is known then
     */
    public function askedFor(int $customerId, ?int $exceptSiteId = null): string
    {
        if ($this->hasOtherTrial($customerId, $exceptSiteId)) {
            return self::CLAIMED;
        }
        $email = Cast::string(DB::table('tenants as t')->join('users as u', 'u.id', '=', 't.owner_user_id')->where('t.id', $customerId)->value('u.email'));
        if (! $this->claims->configured()) {
            if ($email !== '' && $this->claims->anyVerified()) {
                return self::UNCHECKED;
            }
        } elseif ($email !== '') {
            try {
                if ($this->claims->isClaimed(TrialClaimKind::Email, $email, record: false, exceptSiteId: $exceptSiteId)) {
                    return self::CLAIMED;
                }
            } catch (InvalidArgumentException) {
                // an address the claim rule refuses: the limit alone holds, as in claim()
            }
        }

        return $this->limit->counted($customerId, $exceptSiteId, openOnly: true) >= $this->limit->max($customerId) ? self::OVER_LIMIT : self::OPEN;
    }

    /**
     * Judges website $siteId, which has status $status, inside the caller's transaction (see the class). $asked:
     * its customer asked for it as a trial, so it opens only when the trial recorded is its own.
     *
     * @return array{trial: string, claim: string|null}|null null: no trial to judge
     *
     * @throws QuoteRefused catalog_changing, with $asked: whether the free plan is on offer cannot be told now
     */
    public function judge(int $siteId, string $status, bool $asked = false): ?array
    {
        $customer = $this->lockCustomer($siteId);
        if ($customer === null) {
            return null;
        }
        $customerId = Cast::int($customer->id);

        $trial = DB::selectOne(
            'select '.TrialRules::ON_FREE_PLAN.' as free from sites s where s.id = ? and s.status = ? and s.deleted_at is null and not '.PaidSitePlans::held('s', PaidSitePlans::PAID),
            [$siteId, $status],
        );
        if (! $trial instanceof stdClass || ! (bool) $trial->free) {
            return null;
        }

        if ($asked && $this->hasOtherTrial($customerId, $siteId)) {
            return ['trial' => self::CLAIMED, 'claim' => null];
        }
        if ($this->pastLimit($customerId, $siteId)) {
            return ['trial' => self::OVER_LIMIT, 'claim' => null];
        }
        // no claim may tell the trial of one that opens again (no key, an owner not verified): another one open does
        if (! $asked && SitesMadeToBePaid::askedAsTrial($siteId) && (in_array($status, ['paused', 'suspended'], true) || PaidSitePlans::everPaid($siteId))
            && $this->hasOtherTrial($customerId, $siteId, openOnly: true)) {
            return ['trial' => self::CLAIMED, 'claim' => null];
        }
        // before the claim, so none is written. The website is there all the same: paused, on the free plan, it counts
        // as its customer's trial (hasOtherTrial()) and opens when its owner signs in to it (ResumeIdleSite) and no
        // other one is open
        if ($asked && ! PublicPriceList::offersTrial()) {
            return ['trial' => self::NOT_OFFERED, 'claim' => null];
        }

        return $this->claim($siteId, $customer, $asked);
    }

    /**
     * Judges website $siteId that staff are about to open again after a suspension. fallBack() judges no
     * suspended website, so one whose plan ended meanwhile (PaidSitePlans::judgedOnOpening()) is judged here,
     * before it opens; every other one opens as it was (null). The customer's row is locked first, whatever the
     * answer.
     *
     * @return array{trial: string, claim: string|null}|null null: no trial to judge
     */
    public function judgeSuspended(int $siteId): ?array
    {
        if ($this->lockCustomer($siteId) === null) {
            return null;
        }

        return $this->judgesAny([$siteId]) ? $this->judge($siteId, 'suspended') : null;
    }

    /**
     * Whether opening any of the websites $siteIds after a suspension asks the trial's rules first (judgeSuspended()).
     * Read only, in one query: for a page that says so beforehand.
     *
     * @param  list<int>  $siteIds
     */
    public function judgesAny(array $siteIds): bool
    {
        return $siteIds !== [] && (bool) DB::scalar(
            'select exists (select 1 from sites s where s.id in ('.implode(', ', array_fill(0, count($siteIds), '?')).') and s.deleted_at is null and '.PaidSitePlans::judgedOnOpening().')',
            $siteIds,
        );
    }

    /**
     * Pauses open website $siteId after a refusal ($reason, one of judge()'s), audited with $meta beside
     * the reason; whether it was paused (a website no longer in status $from is left as it is). $from is
     * `active`, `provisioning` for a website made but never opened (the sign-up's first website, judged
     * before it opens), or `suspended` for one refused when staff end its suspension (SuspendSite).
     *
     * @param  array<string, mixed>  $meta
     */
    public function pause(int $siteId, string $reason, array $meta = [], string $from = 'active'): bool
    {
        if (! in_array($from, ['active', 'provisioning', 'suspended'], true)) {
            throw new InvalidArgumentException("A website is paused from active, provisioning or suspended, not {$from}.");
        }
        if (DB::update("update sites set status = 'paused' where id = ? and status = ?", [$siteId, $from]) !== 1) {
            return false;
        }
        Audit::recordOrFail(self::AUDIT, ['site_id' => $siteId, 'actor_label' => 'system', 'meta' => ['reason' => $reason, ...$meta]]);
        event(new PublicSiteChanged($siteId));

        return true;
    }

    /**
     * Whether the customer has no room under `sites.max` for website $siteId to be open: the one rule for
     * where a website lands (fallBack()) and whether it may be a trial (judge()). Its other websites still
     * open and not paid up take the places; a paused one takes none, nor one suspended that is judged itself
     * before it opens (PaidSitePlans::judgedOnOpening()).
     */
    private function pastLimit(int $customerId, int $siteId): bool
    {
        return $this->limit->counted($customerId, $siteId, openOnly: true) >= $this->limit->max($customerId);
    }

    /** Whether the customer has another website, not in the trash ($openOnly: open, or suspended by staff and opening without a judgement), that is on the free plan and not paid up. */
    private function hasOtherTrial(int $customerId, ?int $exceptSiteId, bool $openOnly = false): bool
    {
        return (bool) DB::scalar(
            'select exists (select 1 from sites s where s.tenant_id = ? and s.deleted_at is null'.($exceptSiteId === null ? '' : ' and s.id <> ?').($openOnly ? " and s.status in ('active', 'suspended') and not ".PaidSitePlans::judgedOnOpening() : '')
            .' and '.TrialRules::ON_FREE_PLAN.' and not '.PaidSitePlans::held('s', PaidSitePlans::OUTSIDE_TRIAL_GUARD).')',
            $exceptSiteId === null ? [$customerId] : [$customerId, $exceptSiteId],
        );
    }

    /** The customer of website $siteId (id, owner_user_id, contact_phone), its row locked FOR NO KEY UPDATE; null when there is none. */
    public function lockCustomer(int $siteId): ?stdClass
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A trial website is judged inside the transaction that opens or keeps it: call it inside one.');
        }
        $customer = DB::selectOne(
            'select t.id, t.owner_user_id, t.contact_phone from tenants t where t.id = (select s.tenant_id from sites s where s.id = ?) for no key update',
            [$siteId],
        );

        return $customer instanceof stdClass ? $customer : null;
    }

    /** @return array{trial: string, claim: string|null} */
    private function claim(int $siteId, stdClass $customer, bool $asked): array
    {
        $owner = $customer->owner_user_id === null ? null
            : User::query()->whereKey(Cast::int($customer->owner_user_id))->first(['id', 'email', 'email_verified_at']);
        if ($owner === null) {
            return ['trial' => self::OPEN, 'claim' => 'no_owner'];
        }
        if (! $this->claims->configured()) {
            return $this->claims->anyVerified()
                ? ['trial' => self::UNCHECKED, 'claim' => null]
                : ['trial' => self::OPEN, 'claim' => 'no_key'];
        }

        $email = Cast::string($owner->email);
        try {
            if (! $asked && $this->claims->heldBy(TrialClaimKind::Email, $email, Cast::int($customer->id))) {
                return ['trial' => self::OPEN, 'claim' => 'held'];
            }
            if ($this->claims->isClaimed(TrialClaimKind::Email, $email)
                || ! $this->claims->claim(TrialClaimKind::Email, $email, $siteId, $owner->email_verified_at !== null)) {
                return ['trial' => self::CLAIMED, 'claim' => null];
            }
        } catch (InvalidArgumentException) {
            return ['trial' => self::OPEN, 'claim' => 'unusable'];
        }

        $phone = Cast::string($customer->contact_phone ?? null);
        if ($phone !== '') {
            try {
                // unverified: it refuses nothing yet, and is there once phones are verified
                $this->claims->claim(TrialClaimKind::Phone, $phone, $siteId, false);
            } catch (InvalidArgumentException) {
                // a number the claim rule refuses: nothing to record
            }
        }

        return ['trial' => self::OPEN, 'claim' => 'recorded'];
    }
}
