<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Whether a website may be open as a free trial now, when it becomes one without a sign-up: its first plan
 * expired unpaid (ExpireBilling) and it falls back onto the free plan it had, or its owner signs in to it
 * paused (ResumeIdleSite). One customer, one open trial website, one trial per person:
 *
 *  1. the customer's row is locked FOR UPDATE first (the lock ProvisionSite counts the customer's websites
 *     under, and a staff plan change takes), so two judgements, a new website and a plan change of one
 *     customer never interleave;
 *  2. the website is a trial only while it has the status asked for, is not in the trash, carries the free
 *     plan (TrialRules::ON_FREE_PLAN) and holds no plan subscription that has not ended; anything else is
 *     not judged (null): a paid plan, a website staff suspended, one waiting for its first payment;
 *  3. the limit: the customer's other trial websites still open (not in the trash, not paused, holding no
 *     plan subscription that has not ended, as SiteLimit counts them less the paused ones) must leave room
 *     under `sites.max` (over_limit otherwise);
 *  4. the claim of the owner's email (TrialClaims), recorded in the same transaction: a verified claim this
 *     website holds already lets it go on (held); a verified claim of another website refuses it
 *     (claimed); otherwise the claim is written for this website (verified as the owner's email is) and the
 *     customer's phone beside it, unverified (recorded). A customer with no owner has no one to claim for
 *     (no_owner), nor an email the claim rule refuses (unusable): the limit alone holds then.
 *
 * With no claim key set (TRIAL_CLAIM_KEY, which may be unset while sign-up is off): open on the limit
 * alone (no_key) while no verified claim is stored, since there is nothing to compare with; once one is,
 * it cannot be compared without its key, so the website is refused (unchecked) and paused, never given a
 * second trial unseen. A key set but refused (too short, APP_KEY, changed under its version) throws, and
 * the caller's transaction rolls back: the next pass tries again.
 *
 * pause() is what a refusal leads to for an open website: `paused`, audited (billing.site.paused_unpaid,
 * naming `system`) in the same transaction and announced to the storefront. A paused website opens again
 * through ResumeIdleSite (judged again here) or a paid plan put on it (ReopenPaidSites).
 */
final readonly class TrialSiteGuard
{
    public const string OPEN = 'open';

    public const string OVER_LIMIT = 'over_limit';

    public const string CLAIMED = 'claimed';

    public const string UNCHECKED = 'unchecked';

    public const string AUDIT = 'billing.site.paused_unpaid';

    /** The plan subscriptions that have not ended, on a `subscriptions` row named `x` for a `sites` row `s`. */
    private const string SUBSCRIBED = "exists (select 1 from subscriptions x where x.site_id = s.id and x.kind = 'plan' and x.status in ('pending', 'active', 'past_due'))";

    public function __construct(private TrialClaims $claims, private SiteLimit $limit) {}

    /**
     * Judges website $siteId, which has status $status, inside the caller's transaction (see the class).
     *
     * @return array{trial: string, claim: string|null}|null null: no trial to judge
     */
    public function judge(int $siteId, string $status): ?array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A trial website is judged inside the transaction that opens or keeps it: call judge() inside it.');
        }

        $customer = DB::selectOne(
            'select t.id, t.owner_user_id, t.contact_phone from tenants t where t.id = (select s.tenant_id from sites s where s.id = ?) for update',
            [$siteId],
        );
        if (! $customer instanceof stdClass) {
            return null;
        }
        $customerId = Cast::int($customer->id);

        $trial = DB::selectOne(
            'select '.TrialRules::ON_FREE_PLAN.' as free from sites s where s.id = ? and s.status = ? and s.deleted_at is null and not '.self::SUBSCRIBED,
            [$siteId, $status],
        );
        if (! $trial instanceof stdClass || ! (bool) $trial->free) {
            return null;
        }

        $others = Cast::int(DB::scalar(
            "select count(*) from sites s where s.tenant_id = ? and s.id <> ? and s.deleted_at is null and s.status <> 'paused' and not ".self::SUBSCRIBED,
            [$customerId, $siteId],
        ));
        if ($others >= $this->limit->max($customerId)) {
            return ['trial' => self::OVER_LIMIT, 'claim' => null];
        }

        return $this->claim($siteId, $customer);
    }

    /**
     * Pauses open website $siteId after a refusal ($reason, one of judge()'s), audited with $meta beside
     * the reason; whether it was paused (a website no longer open is left as it is).
     *
     * @param  array<string, mixed>  $meta
     */
    public function pause(int $siteId, string $reason, array $meta = []): bool
    {
        if (DB::update("update sites set status = 'paused' where id = ? and status = 'active'", [$siteId]) !== 1) {
            return false;
        }
        Audit::recordOrFail(self::AUDIT, ['site_id' => $siteId, 'actor_label' => 'system', 'meta' => ['reason' => $reason, ...$meta]]);
        event(new PublicSiteChanged($siteId));

        return true;
    }

    /** @return array{trial: string, claim: string|null} */
    private function claim(int $siteId, stdClass $customer): array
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
            if ($this->claims->heldBy(TrialClaimKind::Email, $email, $siteId)) {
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
