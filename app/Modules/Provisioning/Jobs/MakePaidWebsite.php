<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\HostnameNotPlatformSubdomainException;
use App\Modules\Provisioning\Exceptions\HostnameOwnedByAnotherTenantException;
use App\Modules\Provisioning\Exceptions\HostnamePendingVerificationException;
use App\Modules\Provisioning\Exceptions\OwnerChangeRefusedException;
use App\Modules\Provisioning\Exceptions\SiteAwaitsPaymentException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Support\CopyWebsiteLook;
use App\Modules\Provisioning\Support\FirstOwner;
use App\Modules\Provisioning\Support\PaidWebsitePrice;
use App\Modules\Provisioning\Support\PaidWebsiteRuns;
use App\Modules\Provisioning\Support\PaidWebsites;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * Makes a further website of a customer and opens the order that pays for it (PaidWebsites queues it), outside
 * any request and its transaction:
 *
 *  1. asked again, before anything is made: the run is still the customer's current one, whoever pressed is
 *     still the account owner and may still pay for the website it was pressed on, checkout is on (for platform
 *     staff too, whom OpenCheckout lets past the switch), and the plan (a ready one, or the one
 *     the customer put together) is on sale for the amount shown;
 *  2. the website, on the free plan whatever plan the customer has and with the code the press chose, left at
 *     `provisioning` (ProvisionSite, which holds the customer's limit under its lock);
 *     then, when asked for, the look of another website of the customer (CopyWebsiteLook), onto a website
 *     that never opened. A website without the look asked for stops nothing: the run tells it;
 *  3. at once, whether it may be open before it is paid for, by the one rule every website not paid for
 *     follows (TrialSiteGuard): open as the free trial, else paused, which paying opens (ReopenPaidSites);
 *  4. the invoice details (SaveBillingAccount), then the order (OpenCheckout), at the amount shown or not at all.
 *
 * A new try, or a new run for the same address after a failure, goes on where the last one stopped: the
 * website is found by its code (one with another code at that address is never touched), one past step 2 is
 * not made or judged again, and an order already open is the answer. So there is never a second website,
 * address or order, and a run that ends without its order leaves a website that is open or paused. So does one
 * that may not go on (its record lost, or another run in its place): it settles the website with its own code,
 * if it made one, and does nothing else; not even that while the customer's current run is under way for the
 * same code, which would find its website paused in the middle of its setup.
 *
 * Asked for as the free trial (`trial`), it goes the same way without step 4: the trial is asked for (one per
 * person, TrialSiteGuard::askedFor()) before anything is made and again, for this very website, where it opens. The
 * free plan must be on offer both times, as the plan of a paid one is on sale. The run is done, with no order, only
 * once its website is open; one that is paused, by this run or since, ends it as failed with the reason and is not
 * opened here.
 *
 * What no new try can change ends the run as failed with its reason; anything else is thrown and tried again
 * (3 tries), and failed() ends the run once the tries are spent. The invoice details are personal data: the
 * job is encrypted on the queue, and a database error while they are saved is thrown on without its values.
 */
final class MakePaidWebsite implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** Seconds the one-run-per-customer lock lasts at most (a stuck run frees it). */
    public int $uniqueFor = 1800;

    /**
     * The plan the customer put together (feature item code → quantity), or [] with a ready plan. Not a
     * promoted parameter: a job queued before it existed is read back with this default.
     *
     * @var array<array-key, mixed>
     */
    public array $composition = [];

    /** The ulid of the website whose look the new one gets, or ''. Not promoted, for the same reason. */
    public string $lookFrom = '';

    /** It starts as the free trial, with no plan, price, invoice details or order. Not promoted, for the same reason. */
    public bool $trial = false;

    /**
     * @param  string  $planCode  '' with a composition or a trial
     * @param  array<string, mixed>  $buyer  as SaveBillingAccount takes it
     * @param  array<array-key, mixed>  $composition
     */
    public function __construct(
        public readonly string $run,
        /** The customer's ulid. */
        public readonly string $customer,
        /** The ulid of the website it was pressed on, where the right to pay is asked again. */
        public readonly string $from,
        public readonly int $userId,
        /** The ulid the new website gets. */
        public readonly string $site,
        public readonly string $name,
        public readonly string $hostname,
        public readonly string $siteLocale,
        public readonly string $planCode,
        public readonly string $cycle,
        public readonly int $shownVnd,
        #[SensitiveParameter]
        public readonly array $buyer,
        /** The language the order is written in (the one it was pressed in). */
        public readonly string $language = 'vi',
        array $composition = [],
        string $lookFrom = '',
        bool $trial = false,
    ) {
        $this->composition = $composition;
        $this->lookFrom = $lookFrom;
        $this->trial = $trial;
    }

    public function uniqueId(): string
    {
        return $this->customer;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(
        PaidWebsiteRuns $runs,
        PaidWebsitePrice $price,
        ProvisionSite $provision,
        TrialSiteGuard $guard,
        SaveBillingAccount $accounts,
        OpenCheckout $checkout,
    ): void {
        if (! $runs->goesOn($this->run)) {
            // ended, no longer kept, or another run of the customer took its place: nobody else is sure to come
            // back for a website this one made and left half way
            try {
                $this->settle($runs, $guard);
            } catch (PaidWebsiteRefused) {
                // the website at the address has another code: not this run's
            }

            return;
        }
        $runs->move($this->run, PaidWebsiteRun::MAKING);

        try {
            [$owner, $customer] = $this->starter($checkout);
            $made = $this->website();
            if ($this->trial && $made !== null && $made['whole'] && in_array($made['status'], ['active', 'paused'], true)) {
                $this->endTrial($runs, $made);

                return;
            }
            $order = $this->trial || $made === null || ! $made['whole'] ? null : $this->order($made['id'], $owner);
            if ($order !== null) {
                $this->copyLook($runs, $owner, $customer['id']);
                $runs->done($this->run, $order);

                return;
            }
            if ($made !== null && ! in_array($made['status'], PaidWebsites::PAYABLE, true)) {
                // staff stopped it since the press: paying would not open it, so nothing is ordered, as at the press
                throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_TAKEN);
            }
            if ($this->trial) {
                $price->assertTrialOffered();
                $refused = PaidWebsites::trialReason($guard->askedFor($customer['id'], $made['id'] ?? null));
                if ($refused !== null) {
                    throw new PaidWebsiteRefused($refused);
                }
            } else {
                $price->assertShown($this->planCode, $this->cycle, $this->shownVnd, $this->composition);
            }

            if ($made === null || ! $made['whole']) {
                if ($made !== null) {
                    // paused by a run that ended before its setup was done: ProvisionSite finishes only a
                    // website still being made
                    DB::update("update sites set status = 'provisioning' where id = ? and status = 'paused'", [$made['id']]);
                }
                $this->make($provision, $owner, $customer);
            }
            $runs->whole($this->run);
            $this->copyLook($runs, $owner, $customer['id']);
            if (! $this->settle($runs, $guard)) {
                return;   // the run in its place opens it and orders for it
            }
            if ($this->trial) {
                $this->endTrial($runs, $this->website());

                return;
            }

            $runs->move($this->run, PaidWebsiteRun::ORDERING);
            $this->saveBuyer($accounts, $owner);
            $admin = 'https://'.$this->hostname.'/admin';
            $opened = $this->composition === []
                ? $checkout->plan($owner, $this->site, $this->planCode, $this->cycle, $admin, $this->language, $this->shownVnd)
                : $checkout->composition($owner, $this->site, $this->composition, null, $this->cycle, $admin, $this->language, shownVnd: $this->shownVnd);
            $runs->done($this->run, $opened->ulid);
        } catch (PaidWebsiteRefused $e) {
            if ($e->reason === PaidWebsiteRefused::ERROR) {
                throw $e;
            }
            $this->end($runs, $guard, $e->reason);
        } catch (AuthorizationException) {
            $this->end($runs, $guard, PaidWebsiteRefused::NOT_ALLOWED);
        } catch (CheckoutRefused|QuoteRefused $e) {
            $reason = PaidWebsitePrice::reason($e, $this->composition !== []);
            if ($reason === PaidWebsiteRefused::ERROR) {
                throw $e;
            }
            $this->end($runs, $guard, $reason);
        }
    }

    /**
     * Ends a trial's run by what became of its website: done while that is open, else failed with why it is not.
     *
     * @param  array{id: int, status: string, whole: bool}|null  $made
     */
    private function endTrial(PaidWebsiteRuns $runs, ?array $made, string $reason = PaidWebsiteRefused::ERROR): void
    {
        if ($made !== null && $made['whole'] && $made['status'] === 'active') {
            $runs->done($this->run, null);

            return;
        }
        $runs->fail($this->run, $made !== null && $made['whole'] && $made['status'] === 'paused' ? self::whyPaused($made['id']) : $reason,
            unfinished: $made === null ? null : ! $made['whole']);
    }

    /** Why website $siteId is paused, by the last pause on record; any but a trial's refusal is a trial that was had. */
    private static function whyPaused(int $siteId): string
    {
        $pause = AuditLog::query()->where('site_id', $siteId)->where('action', TrialSiteGuard::AUDIT)
            ->orderByDesc('created_at')->orderByDesc('id')->first(['meta']);

        return match ($pause->meta['reason'] ?? null) {
            TrialSiteGuard::OVER_LIMIT => PaidWebsiteRefused::OVER_LIMIT,
            TrialSiteGuard::NOT_OFFERED => PaidWebsiteRefused::PLAN_NOT_ON_SALE,
            TrialSiteGuard::UNCHECKED, 'not_judged' => PaidWebsiteRefused::TRIAL_UNCHECKED,
            default => PaidWebsiteRefused::TRIAL_USED,
        };
    }

    /** Spent every try: ended with its order when one was opened after all. */
    public function failed(?Throwable $e): void
    {
        $this->end(app(PaidWebsiteRuns::class), app(TrialSiteGuard::class), PaidWebsiteRefused::ERROR);
    }

    /**
     * Ends the run without a further try: the website, if it was made, is left open or paused, never half
     * made; an order found open for it is what the run ends with, else $reason.
     */
    private function end(PaidWebsiteRuns $runs, TrialSiteGuard $guard, string $reason): void
    {
        $order = null;
        $made = null;
        try {
            try {
                $this->settle($runs, $guard);
            } catch (PaidWebsiteRefused $e) {
                throw $e;
            } catch (Throwable $e) {
                // it cannot be judged now (the claim keys are set wrong): paused, as one refused is
                report($e);
                $this->pauseUnjudged($guard);
            }
            $made = $this->website();
            if ($made !== null && $made['whole'] && $this->lookFrom !== '') {
                // it may end before it came to copying: what the website has is what is told
                rescue(fn () => $runs->look($this->run, ! app(CopyWebsiteLook::class)->hasOne($made['id'])));
            }
            $owner = $this->trial ? null : User::query()->find($this->userId);
            if ($made !== null && $made['whole'] && $owner instanceof User) {
                $order = $this->order($made['id'], $owner);
            }
        } catch (PaidWebsiteRefused|AuthorizationException) {
            // the address is another website's, or its owner may read its orders no more: nothing of this run's to tell
        } catch (Throwable $failure) {
            report($failure);
        }
        if (! $runs->goesOn($this->run)) {
            return;
        }
        if ($this->trial) {
            $this->endTrial($runs, $made, $reason);

            return;
        }
        $order === null ? $runs->fail($this->run, $reason, unfinished: $made !== null && $made['whole'] ? false : null) : $runs->done($this->run, $order);
    }

    /**
     * Whoever pressed, while still the customer's account owner and allowed to pay for the website it was
     * pressed on (which is still that customer's), with the customer's id and name.
     *
     * @return array{0: User, 1: array{id: int, name: string}}
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused checkout_off
     */
    private function starter(OpenCheckout $checkout): array
    {
        if (! CheckoutSwitch::enabled()) {
            throw new CheckoutRefused(CheckoutRefused::CHECKOUT_OFF);
        }
        $customer = DB::table('tenants')->where('ulid', $this->customer)->whereNull('deleted_at')->first(['id', 'name', 'owner_user_id']);
        $owner = User::query()->find($this->userId);
        if (! $customer instanceof stdClass || ! $owner instanceof User || Cast::int($customer->owner_user_id) !== $owner->id
            || $checkout->authorizedSite($owner, $this->from)['tenant'] !== Cast::int($customer->id)) {
            throw new AuthorizationException;
        }

        return [$owner, ['id' => Cast::int($customer->id), 'name' => Cast::string($customer->name)]];
    }

    /**
     * The website this run makes, when it is there: the one with its code, at its address; `whole` once its
     * setup is done (ProvisionSite gives it its owner in the one transaction that sets it up).
     *
     * @return array{id: int, status: string, whole: bool}|null
     *
     * @throws PaidWebsiteRefused address_taken: the address is another website's, or its own website is gone
     */
    private function website(): ?array
    {
        [$site, $hostname] = [$this->site, $this->hostname];
        $rows = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->leftJoin('domains as d', static fn (JoinClause $join): JoinClause => $join->on('d.site_id', '=', 's.id')->where('d.hostname', $hostname))
            // both by their unique index
            ->whereIn('s.id', DB::table('sites')->where('ulid', $site)->select('id')
                ->union(DB::table('domains')->where('hostname', $hostname)->select('site_id')))
            ->limit(2)->get(['s.id', 's.ulid', 's.status', 's.deleted_at', 't.ulid as customer', 'd.id as domain'])->all();
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        if (count($rows) > 1 || $row->ulid !== $this->site || $row->customer !== $this->customer || $row->domain === null || $row->deleted_at !== null) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_TAKEN);
        }

        $id = Cast::int($row->id);

        return ['id' => $id, 'status' => Cast::string($row->status),
            'whole' => app(Tenancy::class)->enter($id, static fn (): ?int => app(FirstOwner::class)->id()) !== null];
    }

    /**
     * The order opened for website $siteId's first plan, still to be paid or paid; its reference. The website
     * is this run's alone, so any such order is the one it was made for.
     */
    private function order(int $siteId, User $owner): ?string
    {
        $orders = app(Tenancy::class)->enter($siteId, static fn (): array => app(CustomerBilling::class)->orders($owner)['rows']);
        foreach ($orders as $order) {
            if ($order['purpose'] === 'new' && in_array($order['status'], ['open', 'paid'], true)) {
                return $order['ulid'];
            }
        }

        return null;
    }

    /**
     * @param  array{id: int, name: string}  $customer
     *
     * @throws PaidWebsiteRefused waiting · over_limit · address_invalid · address_taken
     */
    private function make(ProvisionSite $provision, User $owner, array $customer): void
    {
        try {
            $provision->handle(new ProvisionSiteData(
                tenantName: $customer['name'],
                siteName: $this->name,
                hostname: $this->hostname,
                ownerEmail: $owner->email,
                ownerName: $owner->name,
                defaultLocale: $this->siteLocale,
                locales: [$this->siteLocale],
                tenantId: $customer['id'],
                actorUserId: $owner->id,
                deferActivation: true,
                awaitsPayment: true,
                newSiteUlid: $this->site,
            ));
        } catch (SiteAwaitsPaymentException $e) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::WAITING, $e);
        } catch (SiteLimitReachedException $e) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::OVER_LIMIT, $e);
        } catch (HostnameNotPlatformSubdomainException $e) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_INVALID, $e);
        } catch (HostnameOwnedByAnotherTenantException|HostnamePendingVerificationException|OwnerChangeRefusedException $e) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_TAKEN, $e);
        }
    }

    /**
     * The look that was asked for, onto this run's website once it is set up, unless it has it. Whatever goes
     * wrong is kept with the run and the website goes on as it is; a later try or run copies what this one
     * could not, while the website never opened (CopyWebsiteLook asks that).
     */
    private function copyLook(PaidWebsiteRuns $runs, User $owner, int $customerId): void
    {
        if ($this->lookFrom === '' || $runs->takenOver($this->run, $this->customer, $this->site)) {
            return;
        }
        $made = $this->website();
        if ($made === null || ! $made['whole']) {
            return;
        }
        $looks = app(CopyWebsiteLook::class);
        $copied = false;
        try {
            // the look of another website it got before stands: nothing was missed
            $copied = $looks->hasOne($made['id']) || $looks->handle($this->lookFrom, $made['id'], $customerId, $this->siteLocale, $owner->id);
        } catch (Throwable $e) {
            // without the error itself: a database error names the values it was given
            report(new RuntimeException('The look of a website could not be copied ('.$e::class.($e instanceof PDOException ? ', SQLSTATE '.Cast::string($e->errorInfo[0] ?? $e->getCode()) : '').').'));
        }
        $runs->look($this->run, ! $copied);
    }

    /**
     * This run's website, while still at `provisioning`, is opened as a free trial when its setup is done and
     * TrialSiteGuard lets it be one, else paused; any other is left as it is. Judged and written in one
     * transaction, under the customer's lock. False, nothing done, when another run under way has taken the
     * website over (PaidWebsiteRuns::takenOver()).
     *
     * @throws PaidWebsiteRefused address_taken
     */
    private function settle(PaidWebsiteRuns $runs, TrialSiteGuard $guard): bool
    {
        if ($runs->takenOver($this->run, $this->customer, $this->site)) {
            return false;
        }
        $made = $this->website();
        if ($made === null || $made['status'] !== 'provisioning') {
            return true;
        }
        ['id' => $siteId, 'whole' => $whole] = $made;
        $asked = $this->trial;
        DB::transaction(static function () use ($guard, $siteId, $whole, $asked): void {
            $verdict = $whole ? $guard->judge($siteId, 'provisioning', $asked) : null;
            if ($verdict === null || $verdict['trial'] !== TrialSiteGuard::OPEN) {
                $guard->pause($siteId, $verdict['trial'] ?? 'not_judged', ['via' => PaidWebsites::PAUSED_VIA], 'provisioning');

                return;
            }
            if (DB::update("update sites set status = 'active' where id = ? and status = 'provisioning'", [$siteId]) === 1) {
                event(new PublicSiteChanged($siteId));
            }
        });

        return true;
    }

    private function pauseUnjudged(TrialSiteGuard $guard): void
    {
        $made = $this->website();
        if ($made !== null) {
            DB::transaction(static fn (): bool => $guard->pause($made['id'], 'not_judged', ['via' => PaidWebsites::PAUSED_VIA], 'provisioning'));
        }
    }

    /** @throws PaidWebsiteRefused buyer · unavailable */
    private function saveBuyer(SaveBillingAccount $accounts, User $owner): void
    {
        try {
            $accounts->forCustomer($owner, $this->site, $this->buyer);
        } catch (ValidationException) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::BUYER);
        } catch (BillingAccountRefused $e) {
            // without the error it carries: a database error names the values it refused
            throw new PaidWebsiteRefused(match ($e->reason) {
                BillingAccountRefused::GATEWAY_UNAVAILABLE => PaidWebsiteRefused::ERROR,
                BillingAccountRefused::INVALID => PaidWebsiteRefused::BUYER,
                default => PaidWebsiteRefused::UNAVAILABLE,
            });
        } catch (RuntimeException $e) {
            if (! $e instanceof PDOException) {
                throw $e;
            }

            throw new RuntimeException('The invoice details could not be saved (SQLSTATE '.Cast::string($e->errorInfo[0] ?? $e->getCode()).').');
        }
    }
}
