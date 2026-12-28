<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\OrderStanding;
use App\Modules\Billing\Support\PaidSitePlans;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\Seller;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteEnd;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Sites\PaymentRequest;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Domains\HostnameRegistry;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Support\CustomerWebsites;
use App\Modules\Tenancy\Support\SitesMadeToBePaid;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * PaidWebsiteStarter: the press that starts a further, paid website, and the reader of its run.
 *
 * The press runs inside the current website's request, so inside its transaction, where neither a website nor
 * an order can be made: it only reads, writes the run record and queues MakePaidWebsite once the transaction
 * commits (a rollback takes the record back). The customer is the current website's, never the caller's word,
 * and the one who presses holds `billing.manage` here AND is the customer's account owner: the new website is
 * the owner's, and only the owner may change who the invoices are made out to (SaveBillingAccount). The
 * support session is refused here because the job has none to read. Everything the job can be refused for is
 * asked here first, and all of it again by the job.
 *
 * Presses of one customer go one at a time (a cache lock). The same press again (everything asked the same,
 * the invoice details included, compared by a keyed digest) gets the same run while it is under way, and once
 * done as long as its order is open or paid. Any other press for the address of a website made this way and
 * never paid for (its run failed, was lost, is no longer kept, or its order ran out or was cancelled) goes on
 * with that website: it is known by what is stored (the customer's history says it was made to be paid for,
 * Billing that nobody paid), not by the run. It only gets a new order, once none is open and while its plan
 * leaves the time to pay one (PaidWebsiteRefused::LAST_DAYS): it is not opened, and
 * its free time does not start again. The look an earlier run of that website was asked for is still asked for
 * then, unless the press names another: it is no new ask, and is not refused when its source is gone since (the
 * run tells it). Any other website at that address is refused, the customer's own too.
 *
 * A press may ask for the free trial instead (PaidWebsite::$trial): the same gates, no price, no invoice details, no
 * order. Its website is made as one still to be paid for, so it is on the free plan whatever its customer pays for
 * elsewhere and a later press with a plan goes on with it; but it needs a real place under the limit, and its owner
 * and customer have one trial (TrialSiteGuard::askedFor(), asked again where the website opens); and the free plan is
 * on offer, as a paid one is on sale. A website that is there already is gone on with only when it was asked for as
 * a trial and is half made, which is read from the website itself (leftByTrial()), or a run lost before it was told as
 * done opened it, and the new run then ends with it as done. Never one that is paused once made, which its owner opens by signing in to it
 * (ResumeIdleSite). A page is told the same for the address typed (trialRefusal()).
 */
final readonly class PaidWebsites implements PaidWebsiteStarter
{
    private const int NAME_MAX = 255;

    /** `via` of the audit row of a pause that kept a website made here from ever opening (MakePaidWebsite). */
    public const string PAUSED_VIA = 'paid_website';

    /** The states of a website that a payment still opens or keeps open; staff stopped any other. */
    public const array PAYABLE = SitesMadeToBePaid::PAYABLE;

    public function __construct(
        private CurrentSite $current,
        private SupportSession $support,
        private PaidWebsiteRuns $runs,
        private PaidWebsitePrice $price,
        private SiteLimit $limit,
        private CustomerBilling $billing,
        private TrialSiteGuard $guard,
    ) {}

    public function start(Authenticatable $actor, PaidWebsite $website): PaidWebsiteRun
    {
        [$actor, $customer] = $this->mayOrder($actor);
        $name = Str::squish($website->name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX || ! in_array($website->locale, Cast::arr(config('locales.content')), true)) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::DETAILS);
        }
        $names = ! in_array($website->lookFrom, ['', PaidWebsite::NO_LOOK], true);
        $look = $names ? CustomerWebsites::find($customer['id'], $website->lookFrom) : null;
        if ($names && $look === null) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::DETAILS);
        }
        $hostname = self::hostname($website->hostname);
        if (! $website->trial) {
            $this->price->assertShown($website->planCode, $website->cycle, $website->shownVnd, $website->composition);
            SaveBillingAccount::buyer($customer['ulid'], $website->buyer);
        }

        $lock = Cache::lock('paid-website:press:'.$customer['ulid'], 15);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::RUNNING);
        }
        try {
            return $this->press($actor, $customer, $website, $name, $hostname, $look['name'] ?? null);
        } finally {
            $lock->release();
        }
    }

    public function orderRefusal(Authenticatable $actor): ?string
    {
        try {
            [$actor, $customer] = $this->mayOrder($actor);
        } catch (PaidWebsiteRefused $e) {
            return $e->reason;
        }
        $before = $this->runs->current($customer['ulid']);

        return match (true) {
            $before !== null && PaidWebsiteRuns::underWay($before) => PaidWebsiteRefused::RUNNING,
            ($held = $this->heldBy($actor, $customer['id'], null)) !== null => $held,
            ! $this->limit->roomForAwaiting($customer['id']) => PaidWebsiteRefused::OVER_LIMIT,
            default => null,
        };
    }

    /**
     * Who presses, when that member may order a website for the current website's customer, and that customer.
     *
     * @return array{0: User, 1: array{id: int, ulid: string, owner: int|null, site: string}}
     *
     * @throws PaidWebsiteRefused support_session · not_allowed · checkout_off · no_owner · owner_only
     */
    private function mayOrder(Authenticatable $actor): array
    {
        if ($this->support->active()) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::SUPPORT_SESSION);
        }
        if (! $actor instanceof User || ! $this->current->hasId() || ! Gate::forUser($actor)->allows('pay', CustomerBilling::class)) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::NOT_ALLOWED);
        }
        if (! CheckoutSwitch::enabled()) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::CHECKOUT_OFF);
        }
        $customer = $this->customer();
        if ($customer['owner'] === null) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::NO_OWNER);
        }
        if ($customer['owner'] !== Cast::int($actor->getKey())) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::OWNER_ONLY);
        }

        return [$actor, $customer];
    }

    /**
     * Why an order that waits keeps the customer from one for its website $site (null: one at a new address), or null:
     * one open order at a time, and only the website whose order ran out gets another, until its plan leaves too little
     * time to pay one (`ending`); a trial there ($trial) orders nothing, so that does not hold it. An order still to
     * be paid is told as one waiting (WAITING), then too; one past its time then is over, though the hourly pass has not
     * marked it.
     */
    private function heldBy(User $actor, int $customerId, ?string $site, bool $trial = false): ?string
    {
        if (! $this->limit->hasAwaiting($customerId)) {
            return null;
        }
        if ($site === null) {
            return $this->billing->waitingEnds($actor) !== null ? PaidWebsiteRefused::LAST_DAYS : PaidWebsiteRefused::WAITING;
        }
        $waiting = $this->billing->waitingOrder($actor);
        $over = $waiting !== null && (! self::isOpen($waiting) || ($waiting['ending'] && ! $waiting['order']['expires_at']->isFuture()));
        $itsOwn = $over && $waiting['site']['ulid'] === $site;

        return match (true) {
            $itsOwn && ($trial || ! $waiting['ending']) => null,
            $over && $waiting['ending'] => PaidWebsiteRefused::LAST_DAYS,
            default => PaidWebsiteRefused::WAITING,
        };
    }

    public function run(Authenticatable $actor, string $run): ?PaidWebsiteRun
    {
        if (! $this->current->hasId() || ! Gate::forUser($actor)->allows('view', CustomerBilling::class)) {
            return null;
        }
        $record = $this->runs->find($run);
        if ($record === null) {
            return null;
        }
        try {
            $customer = $this->customer();
        } catch (PaidWebsiteRefused) {
            return null;
        }
        if ($record['customer'] !== $customer['ulid']) {
            return null;
        }
        $owns = $customer['owner'] !== null && $customer['owner'] === Cast::int($actor->getAuthIdentifier());
        $told = PaidWebsiteRuns::told($record, $owns);
        if (! $record['trial'] || $told->state !== PaidWebsiteRun::DONE) {
            return $told;
        }
        $site = DB::table('sites')->where('ulid', $record['site'])->where('tenant_id', $customer['id'])->whereNull('deleted_at')->where('status', 'active')->first(['name']);
        if (! $site instanceof stdClass) {
            return null;
        }

        return new PaidWebsiteRun($told->ulid, $told->state, lookMissed: $told->lookMissed,
            name: $owns ? Cast::string($site->name) : null, address: $owns ? $record['hostname'] : null);
    }

    public function trialRefusal(Authenticatable $actor, string $hostname): ?string
    {
        if (! $actor instanceof User || ! $this->current->hasId() || ! Gate::forUser($actor)->allows('pay', CustomerBilling::class)) {
            return PaidWebsiteRefused::NOT_ALLOWED;
        }
        $customer = $this->customer();
        if ($customer['owner'] !== Cast::int($actor->getKey())) {
            return PaidWebsiteRefused::OWNER_ONLY;
        }
        try {
            $site = $this->unpaid($customer['id'], self::hostname($hostname));
        } catch (PaidWebsiteRefused) {
            $site = null;   // no address: the step that asks for it tells that
        }

        return $this->noTrialAt($customer['id'], $site, $this->leftByTrial($site, $site === null ? null : $this->runs->ofSite($site)));
    }

    /** The reason a website is told not to be a trial for, from the guard's verdict on it (null: it may be one). */
    public static function trialReason(string $verdict): ?string
    {
        return match ($verdict) {
            TrialSiteGuard::OPEN => null,
            TrialSiteGuard::CLAIMED => PaidWebsiteRefused::TRIAL_USED,
            TrialSiteGuard::OVER_LIMIT => PaidWebsiteRefused::OVER_LIMIT,
            TrialSiteGuard::NOT_OFFERED => PaidWebsiteRefused::PLAN_NOT_ON_SALE,
            default => PaidWebsiteRefused::TRIAL_UNCHECKED,
        };
    }

    public function waiting(Authenticatable $actor, ?string $order = null): ?PaidWebsiteOrder
    {
        if (! $actor instanceof User) {
            return null;
        }
        try {
            $waiting = $this->billing->waitingOrder($actor, $order);
        } catch (AuthorizationException) {
            return null;
        }
        if ($waiting === null) {
            return null;
        }
        ['site' => $site, 'order' => $o, 'payment' => $payment] = $waiting;
        $transfer = $payment['transfer'] ?? null;
        $run = $this->runs->ofSite($site['ulid']);
        // no way to pay it: a transfer is never asked for, whatever changed between the two reads
        $standing = $payment === null && $o['standing']->asksTransfer() ? OrderStanding::Expired : $o['standing'];
        // what a press for its address asks (press()): ordering is on, and the website was made to be paid for, never was,
        // and is not stopped by staff; asked only of an order open no more, or one whose plan leaves no time for a new one
        $orders = (! self::isOpen($waiting) || $waiting['ending']) && CheckoutSwitch::enabled() && $site['address'] !== null
            && DomainName::isPlatformSubdomain($site['address']) && $this->unpaid($this->customer()['id'], $site['address']) === $site['ulid'];

        return new PaidWebsiteOrder(
            website: $site['ulid'], name: $site['name'], address: $site['address'],
            order: $o['ulid'], code: $o['code'], cycle: $o['cycle'], labels: array_map(self::label(...), $waiting['lines']),
            netVnd: $o['net_vnd'], vatVnd: $o['vat_vnd'], amountVnd: $o['amount_vnd'],
            expiresAt: $o['expires_at'], late: $o['expires_at']->isPast(),
            websiteOpen: $site['status'] === 'active', standing: $standing->value, lateUntil: $o['late_until'],
            renewable: $orders && ! $waiting['ending'],
            title: $o['title'],
            transfer: $transfer['to'] ?? null, qrText: $transfer['qr_text'] ?? null, qrSvg: $transfer['qr_svg'] ?? null,
            lookMissed: $run !== null && $run['look_missed'] ? $run['look'] : null,
            request: $standing->asksTransfer() && $transfer !== null ? $this->request($actor, $o['created_at'], $waiting['lines']) : null,
            againAfter: $orders ? $o['again_after'] : null,
        );
    }

    /** @param  array{label: string, quantity: int, ...}  $line  a line of an order, without the detail of its label */
    private static function label(array $line): string
    {
        return QuoteCatalog::short($line['label']).($line['quantity'] > 1 ? ' × '.$line['quantity'] : '');
    }

    /**
     * What the payment request of an order says besides, from the order's own lines, to the $actor who may read that
     * order; null while no seller is set.
     *
     * @param  list<array{label: string, quantity: int, net_vnd: int, promotion_vnd: int, vat_rate_bp: int, ...}>  $lines
     */
    private function request(User $actor, CarbonImmutable $madeAt, array $lines): ?PaymentRequest
    {
        $seller = Seller::current();
        if ($seller === null) {
            return null;
        }
        $rates = array_unique(array_column($lines, 'vat_rate_bp'));

        return new PaymentRequest(
            sellerName: $seller->name, sellerTaxCode: $seller->taxCode, sellerAddress: $seller->address, madeAt: $madeAt,
            // a promotion is told on a line of its own, so each line is given before it
            lines: array_map(static fn (array $line): array => ['label' => self::label($line), 'amount' => $line['net_vnd'] + $line['promotion_vnd']], $lines),
            promotionVnd: array_sum(array_column($lines, 'promotion_vnd')),
            vatRateBp: count($rates) === 1 ? $rates[0] : null,
            buyer: $this->buyer($actor),
        );
    }

    /**
     * Who the e-invoice would be made out to if the payment came now: the customer's invoice details, put in the
     * spelling an invoice keeps. Null when there are none, or none an invoice can be made of; a failed read is null
     * too, in a savepoint, so that the request's transaction goes on and the order is still told.
     *
     * @return array{name: string, tax_code: string|null, address: string|null}|null
     */
    private function buyer(User $actor): ?array
    {
        try {
            $kept = DB::transaction(fn (): ?array => $this->billing->buyer($actor));
            if ($kept === null) {
                return null;
            }
            // the customer's reference is the gateway's alone: any will do to read the details
            $buyer = new BillingCustomer(str_repeat('0', 26), BuyerKind::from($kept['buyer_kind']), $kept['buyer_name'], $kept['tax_code'], $kept['address'], $kept['invoice_email']);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return ['name' => $buyer->buyerName, 'tax_code' => $buyer->taxCode, 'address' => $buyer->address];
    }

    public function ended(Authenticatable $actor, string $order): ?PaidWebsiteEnd
    {
        if (! $actor instanceof User) {
            return null;
        }
        try {
            $ended = $this->billing->endedOrder($actor, $order);
        } catch (AuthorizationException) {
            return null;
        }

        return $ended === null ? null : new PaidWebsiteEnd($ended['paid'] ? PaidWebsiteEnd::PAID : PaidWebsiteEnd::CANCELLED,
            $ended['name'], $ended['address'], $ended['status'] === 'active', $ended['status'] === 'paused');
    }

    /** @param  array{id: int, ulid: string, owner: int|null, site: string}  $customer */
    private function press(User $actor, array $customer, PaidWebsite $website, string $name, string $hostname, ?string $look): PaidWebsiteRun
    {
        $site = $this->unpaid($customer['id'], $hostname);
        $earlier = $site === null ? null : $this->runs->ofSite($site);
        $lookFrom = $website->lookFrom === PaidWebsite::NO_LOOK ? '' : $website->lookFrom;
        if ($website->lookFrom === '' && $earlier !== null) {
            [$lookFrom, $look] = [$earlier['look_from'], $earlier['look']];
        }
        // a keyed digest: the invoice details never reach the record, and cannot be guessed from it
        $digest = static fn (string $lookFrom): string => hash_hmac('sha256', json_encode([$actor->getKey(), $name, $hostname, $website->locale, $website->planCode, $website->cycle,
            $website->shownVnd, $website->buyer, ...($website->composition === [] ? [] : [$website->composition]), ...($lookFrom === '' ? [] : [$lookFrom]), ...($website->trial ? ['trial'] : [])], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), Cast::string(config('app.key')));

        $before = $this->runs->current($customer['ulid']);
        if ($before !== null) {
            // once paid, no earlier run is gone on with: the one done says itself which look it was asked for
            $same = hash_equals($before['asked'], $digest($website->lookFrom === '' && $before['state'] === PaidWebsiteRun::DONE ? $before['look_from'] : $lookFrom));
            if (PaidWebsiteRuns::underWay($before)) {
                return $same ? PaidWebsiteRuns::told($before) : throw new PaidWebsiteRefused(PaidWebsiteRefused::RUNNING);
            }
            // done, and its order stands: open, or paid; a trial, while its website is open
            if ($same && $before['state'] === PaidWebsiteRun::DONE && $website->trial) {
                if (DB::table('sites')->where('ulid', $before['site'])->whereNull('deleted_at')->value('status') === 'active') {
                    return PaidWebsiteRuns::told($before);
                }
            } elseif ($same && $before['state'] === PaidWebsiteRun::DONE
                && (self::isOpen($this->billing->waitingOrder($actor, $before['order'])) || self::paid($before['site']))) {
                return PaidWebsiteRuns::told($before);
            }
        }
        $held = $this->heldBy($actor, $customer['id'], $site, $website->trial);
        if ($held !== null) {
            throw new PaidWebsiteRefused($held);
        }

        if ($website->trial) {
            $left = $this->leftByTrial($site, $earlier);
            $refused = $this->noTrialAt($customer['id'], $site, $left);
            if ($refused !== null) {
                throw new PaidWebsiteRefused($refused);
            }
            if (! self::isOpened($left)) {
                $this->price->assertTrialOffered();
            }
        }

        if ($site === null) {
            if (HostnameRegistry::isTaken($hostname)) {
                throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_TAKEN);
            }
            // the job counts again under the customer's lock (ProvisionSite)
            if (! $this->limit->roomForAwaiting($customer['id'])) {
                throw new PaidWebsiteRefused(PaidWebsiteRefused::OVER_LIMIT);
            }
            // a run for this address that made nothing yet keeps its code: were it only late, it would make this one
            $site = $before !== null && $before['state'] !== PaidWebsiteRun::DONE && $before['hostname'] === $hostname
                ? $before['site'] : (string) Str::ulid();
        }

        $run = (string) Str::ulid();
        $job = new MakePaidWebsite(
            run: $run,
            customer: $customer['ulid'],
            from: $customer['site'],
            userId: Cast::int($actor->getKey()),
            site: $site,
            name: $name,
            hostname: $hostname,
            siteLocale: $website->locale,
            planCode: $website->planCode,
            cycle: $website->cycle,
            shownVnd: $website->shownVnd,
            buyer: $website->buyer,
            language: app()->getLocale(),
            composition: $website->composition,
            lookFrom: $lookFrom,
            trial: $website->trial,
        );
        $ofSite = $this->runs->ofSite($site)['run'] ?? null;
        $this->runs->start($run, $customer['ulid'], $site, $hostname, $digest($lookFrom), $lookFrom, $look, $earlier !== null && $earlier['look_from'] === $lookFrom && $earlier['look_missed'], $website->trial);
        DB::afterRollBack(fn () => $this->runs->undo($customer['ulid'], $site, $run, $before['run'] ?? null, $ofSite));
        DB::afterCommit(function () use ($job): void {
            try {
                // none is under way (asked above): a one-run lock left by a run that was lost must not
                // swallow this one in silence
                (new UniqueLock(app(Repository::class)))->release($job);
                dispatch($job);
            } catch (Throwable $e) {
                report($e);
                $this->runs->fail($job->run, PaidWebsiteRefused::ERROR);
            }
        });

        return new PaidWebsiteRun($run, PaidWebsiteRun::WAITING);
    }

    /**
     * Why customer $customerId cannot ask for a trial at the address where its website $site stands (null: none that a
     * press goes on with, so a new one, which needs a place), or null: the one answer of the page and of the press. $left: that website, when a trial left
     * it (leftByTrial()).
     *
     * @param  array{id: int, status: string}|null  $left
     */
    private function noTrialAt(int $customerId, ?string $site, ?array $left): ?string
    {
        $refused = $this->noTrial($customerId, $left['id'] ?? null);
        if ($refused === PaidWebsiteRefused::OVER_LIMIT && self::isOpened($left)) {
            $refused = null;   // it is open: it has its place
        }

        return $refused ?? match (true) {
            $site === null => $this->limit->roomForAwaiting($customerId) ? null : PaidWebsiteRefused::OVER_LIMIT,
            $left === null => PaidWebsiteRefused::ADDRESS_TAKEN,
            default => null,
        };
    }

    /** @param  array{id: int, status: string}|null  $left  a leftByTrial() */
    private static function isOpened(?array $left): bool
    {
        return $left !== null && $left['status'] === 'active';
    }

    /**
     * Why a website of customer $customerId cannot be asked for as a trial now, or null: what cannot be read (a claim
     * key set wrong) is no yes. In a savepoint: a failed read leaves the request's transaction usable.
     */
    private function noTrial(int $customerId, ?int $exceptSiteId): ?string
    {
        try {
            return self::trialReason(DB::transaction(fn (): string => $this->guard->askedFor($customerId, $exceptSiteId)));
        } catch (Throwable $e) {
            report($e);

            return PaidWebsiteRefused::TRIAL_UNCHECKED;
        }
    }

    /**
     * The website with code $site (one unpaid() gave) when it was asked for as the trial and never was one its owner
     * could open: its id and status. Still being made, or paused before its setup was done, by whichever run that was
     * and however long ago: read from the website itself, never from a run's record. Or opened just before $earlier,
     * its last run, was lost: that record alone tells such a trial from one that was told as done.
     *
     * @param  array{trial: bool, state: string, ...}|null  $earlier
     * @return array{id: int, status: string}|null
     */
    private function leftByTrial(?string $site, ?array $earlier): ?array
    {
        $row = $site === null ? null : DB::table('sites')->where('ulid', $site)->first(['id', 'status']);
        if (! $row instanceof stdClass) {
            return null;
        }
        [$id, $status] = [Cast::int($row->id), Cast::string($row->status)];
        $left = match ($status) {
            'provisioning' => true,
            // its setup gives it its owner; read without entering it, for this request is another website's
            'paused' => CopyWebsiteLook::neverOpened($id, $status) && app(FirstOwner::class)->of($id) === null,
            default => $earlier !== null && $earlier['trial'] && $earlier['state'] !== PaidWebsiteRun::DONE,
        };

        return $left && SitesMadeToBePaid::askedAsTrial($id) ? ['id' => $id, 'status' => $status] : null;
    }

    /**
     * The website at $hostname (its ulid) when it is this customer's, was made to be paid for, and never was;
     * null for any other, one in the trash, stopped by staff or put back on the customer's plan included.
     */
    private function unpaid(int $customerId, string $hostname): ?string
    {
        $siteId = HostnameRegistry::verifiedSiteId($hostname);
        $ulid = $siteId === null ? null : DB::table('sites')->where('id', $siteId)->where('tenant_id', $customerId)
            ->whereNull('deleted_at')->whereIn('status', self::PAYABLE)->value('ulid');
        if ($siteId === null || ! is_string($ulid) || PaidSitePlans::everPaid($siteId)) {
            return null;
        }
        $made = DB::scalar('select exists (select 1 from ('.SitesMadeToBePaid::ulids('?').') m (site) where m.site = ?)', [$customerId, $ulid]);

        return Cast::bool($made) ? $ulid : null;
    }

    private static function paid(string $site): bool
    {
        $id = DB::table('sites')->where('ulid', $site)->value('id');

        return $id !== null && PaidSitePlans::everPaid(Cast::int($id));
    }

    /** @param  array{order: array{status: string, ...}, ...}|null  $waiting  a CustomerBilling::waitingOrder() */
    private static function isOpen(?array $waiting): bool
    {
        return $waiting !== null && $waiting['order']['status'] === 'open';
    }

    /** @throws PaidWebsiteRefused address_invalid */
    private static function hostname(string $typed): string
    {
        try {
            $hostname = DomainName::parse($typed);
        } catch (DomainChangeRejectedException) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_INVALID);
        }
        if (! DomainName::isPlatformSubdomain($hostname)) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_INVALID);
        }

        return $hostname;
    }

    /**
     * The current website's customer.
     *
     * @return array{id: int, ulid: string, owner: int|null, site: string}
     *
     * @throws PaidWebsiteRefused not_allowed (the website or its customer is in the trash)
     */
    private function customer(): array
    {
        $row = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->where('s.id', $this->current->id())
            ->whereNull('s.deleted_at')->whereNull('t.deleted_at')->first(['t.id', 't.ulid', 't.owner_user_id', 's.ulid as site']);
        if (! $row instanceof stdClass) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::NOT_ALLOWED);
        }

        return ['id' => Cast::int($row->id), 'ulid' => Cast::string($row->ulid),
            'owner' => $row->owner_user_id === null ? null : Cast::int($row->owner_user_id), 'site' => Cast::string($row->site)];
    }
}
