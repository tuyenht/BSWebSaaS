<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\OrderStanding;
use App\Modules\Billing\Support\PaidSitePlans;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteEnd;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Domains\HostnameRegistry;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Support\CustomerWebsites;
use App\Modules\Tenancy\Support\SitesMadeToBePaid;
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
 * Billing that nobody paid), not by the run. It only gets a new order, once none is open: it is not opened, and
 * its free time does not start again. The look an earlier run of that website was asked for is still asked for
 * then, unless the press names another: it is no new ask, and is not refused when its source is gone since (the
 * run tells it). Any other website at that address is refused, the customer's own too.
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
    ) {}

    public function start(Authenticatable $actor, PaidWebsite $website): PaidWebsiteRun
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

        $name = Str::squish($website->name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX || ! in_array($website->locale, Cast::arr(config('locales.content')), true)) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::DETAILS);
        }
        $look = $website->lookFrom === '' ? null : CustomerWebsites::find($customer['id'], $website->lookFrom);
        if ($website->lookFrom !== '' && $look === null) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::DETAILS);
        }
        $hostname = self::hostname($website->hostname);
        $this->price->assertShown($website->planCode, $website->cycle, $website->shownVnd, $website->composition);
        SaveBillingAccount::buyer($customer['ulid'], $website->buyer);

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
            return $record['customer'] === $this->customer()['ulid'] ? PaidWebsiteRuns::told($record) : null;
        } catch (PaidWebsiteRefused) {
            return null;
        }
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

        return new PaidWebsiteOrder(
            website: $site['ulid'], name: $site['name'], address: $site['address'],
            order: $o['ulid'], code: $o['code'], cycle: $o['cycle'], labels: array_map(static fn (array $line): string => QuoteCatalog::short($line['label']).($line['quantity'] > 1 ? ' × '.$line['quantity'] : ''), $waiting['lines']),
            netVnd: $o['net_vnd'], vatVnd: $o['vat_vnd'], amountVnd: $o['amount_vnd'],
            expiresAt: $o['expires_at'], late: $o['expires_at']->isPast(),
            websiteOpen: $site['status'] === 'active', standing: $standing->value, lateUntil: $o['late_until'],
            // what a press for its address asks (press()): ordering is on, the order is open no more, and the
            // website was made to be paid for, never was, and is not stopped by staff
            renewable: ! self::isOpen($waiting) && CheckoutSwitch::enabled() && $site['address'] !== null
                && DomainName::isPlatformSubdomain($site['address']) && $this->unpaid($this->customer()['id'], $site['address']) === $site['ulid'],
            title: $o['title'],
            transfer: $transfer['to'] ?? null, qrText: $transfer['qr_text'] ?? null, qrSvg: $transfer['qr_svg'] ?? null,
            lookMissed: $run !== null && $run['look_missed'] ? $run['look'] : null,
        );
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
        $lookFrom = $website->lookFrom;
        if ($lookFrom === '' && $earlier !== null) {
            [$lookFrom, $look] = [$earlier['look_from'], $earlier['look']];
        }
        // a keyed digest: the invoice details never reach the record, and cannot be guessed from it
        $digest = static fn (string $lookFrom): string => hash_hmac('sha256', json_encode([$actor->getKey(), $name, $hostname, $website->locale, $website->planCode, $website->cycle,
            $website->shownVnd, $website->buyer, ...($website->composition === [] ? [] : [$website->composition]), ...($lookFrom === '' ? [] : [$lookFrom])], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), Cast::string(config('app.key')));

        $before = $this->runs->current($customer['ulid']);
        if ($before !== null) {
            // once paid, no earlier run is gone on with: the one done says itself which look it was asked for
            $same = hash_equals($before['asked'], $digest($website->lookFrom === '' && $before['state'] === PaidWebsiteRun::DONE ? $before['look_from'] : $lookFrom));
            if (PaidWebsiteRuns::underWay($before)) {
                return $same ? PaidWebsiteRuns::told($before) : throw new PaidWebsiteRefused(PaidWebsiteRefused::RUNNING);
            }
            // done, and its order stands: open, or paid
            if ($same && $before['state'] === PaidWebsiteRun::DONE
                && (self::isOpen($this->billing->waitingOrder($actor, $before['order'])) || self::paid($before['site']))) {
                return PaidWebsiteRuns::told($before);
            }
        }
        if ($this->limit->hasAwaiting($customer['id'])) {
            // one open order at a time: only the website at this address, its order run out, gets another
            $waiting = $this->billing->waitingOrder($actor);
            if ($waiting === null || self::isOpen($waiting) || $waiting['site']['ulid'] !== $site) {
                throw new PaidWebsiteRefused(PaidWebsiteRefused::WAITING);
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
        );
        $ofSite = $this->runs->ofSite($site)['run'] ?? null;
        $this->runs->start($run, $customer['ulid'], $site, $hostname, $digest($lookFrom), $lookFrom, $look, $earlier !== null && $earlier['look_from'] === $lookFrom && $earlier['look_missed']);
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
