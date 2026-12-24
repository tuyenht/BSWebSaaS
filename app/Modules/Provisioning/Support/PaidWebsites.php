<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Models\Domain;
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
 * the invoice details included, compared by a keyed digest) gets the same run while it is under way or done.
 * After a failure, or a run lost on the way, a press for the same address goes on with the website that run
 * was making, known by its code; any other website at that address is someone's, and refused.
 */
final readonly class PaidWebsites implements PaidWebsiteStarter
{
    private const int NAME_MAX = 255;

    public function __construct(
        private CurrentSite $current,
        private SupportSession $support,
        private PaidWebsiteRuns $runs,
        private PaidWebsitePrice $price,
        private SiteLimit $limit,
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
        $hostname = self::hostname($website->hostname);
        $this->price->assertShown($website->planCode, $website->cycle, $website->shownVnd);
        SaveBillingAccount::buyer($customer['ulid'], $website->buyer);

        $lock = Cache::lock('paid-website:press:'.$customer['ulid'], 15);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::RUNNING);
        }
        try {
            return $this->press($actor, $customer, $website, $name, $hostname);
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

    /** @param  array{id: int, ulid: string, owner: int|null, site: string}  $customer */
    private function press(User $actor, array $customer, PaidWebsite $website, string $name, string $hostname): PaidWebsiteRun
    {
        // a keyed digest: the invoice details never reach the record, and cannot be guessed from it
        $asked = hash_hmac('sha256', json_encode([$actor->getKey(), $name, $hostname, $website->locale, $website->planCode, $website->cycle,
            $website->shownVnd, $website->buyer], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), Cast::string(config('app.key')));

        $before = $this->runs->current($customer['ulid']);
        if ($before !== null && ($before['state'] === PaidWebsiteRun::DONE || PaidWebsiteRuns::underWay($before)) && hash_equals($before['asked'], $asked)) {
            return PaidWebsiteRuns::told($before);
        }
        if ($before !== null && PaidWebsiteRuns::underWay($before)) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::RUNNING);
        }
        if ($this->limit->hasAwaiting($customer['id'])) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::WAITING);
        }

        // only a run that did not end well is gone on with, and only at its own address
        $again = $before !== null && $before['state'] !== PaidWebsiteRun::DONE && $before['hostname'] === $hostname ? $before['site'] : null;
        $domain = Domain::query()->where('hostname', $hostname)->with('site:id,ulid')->first(['id', 'site_id']);
        if ($domain === null) {
            // the job counts again under the customer's lock (ProvisionSite)
            if (! $this->limit->roomForAwaiting($customer['id'])) {
                throw new PaidWebsiteRefused(PaidWebsiteRefused::OVER_LIMIT);
            }
        } elseif ($again === null || $domain->site?->ulid !== $again) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_TAKEN);
        }

        $run = (string) Str::ulid();
        $job = new MakePaidWebsite(
            run: $run,
            customer: $customer['ulid'],
            from: $customer['site'],
            userId: Cast::int($actor->getKey()),
            site: $again ?? (string) Str::ulid(),
            name: $name,
            hostname: $hostname,
            siteLocale: $website->locale,
            planCode: $website->planCode,
            cycle: $website->cycle,
            shownVnd: $website->shownVnd,
            buyer: $website->buyer,
            language: app()->getLocale(),
        );
        $this->runs->start($run, $customer['ulid'], $job->site, $hostname, $asked);
        DB::afterRollBack(fn () => $this->runs->undo($customer['ulid'], $run, $before['run'] ?? null));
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
