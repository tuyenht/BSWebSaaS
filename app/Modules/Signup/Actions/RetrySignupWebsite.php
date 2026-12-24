<?php

declare(strict_types=1);

namespace App\Modules\Signup\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStage;
use App\Modules\Signup\Support\SignupStore;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;

/**
 * «Thử lại» on step 4c, «Tạo lại website» on 4f and the form 4g leads to: queues the first website of a
 * customer made at sign-up again.
 *
 * Only for the account that owns the customer (the caller passes the pair its session made; the ownership
 * is read again here), and then:
 *
 *  - while the customer has a website (the run made it, then failed): only for a reason a new run may get
 *    past (SignupProgress::RETRYABLE), and with what step 3 asked for, kept in the progress record: the
 *    website keeps its address, whatever the form now says, so a retry never makes a second one. Once the
 *    record is gone, a website left half made is finished under its own name and address
 *    (SignupStage::halfMade);
 *  - while it has none: when the run failed (whatever the reason: an address taken meanwhile is tried
 *    with a new one), when the record is gone (it lapsed, or was never written), or when the run has been
 *    queued or running for SignupProgress::STALE_MINUTES (lost on the way). The input comes from the
 *    retry form (step 3's fields, which the page fills from the record), else from the record.
 *
 * Throttled in the sign-up store, each count
 * taken before it is checked (one atomic increment): PER_ACCOUNT retries per customer and PER_NETWORK
 * per network address (PendingSignups::network) in WINDOW seconds. One retry runs at a time per
 * customer (an atomic add), and it clears a one-run lock the failed run may have left behind.
 */
final readonly class RetrySignupWebsite
{
    public const string QUEUED = 'queued';

    public const string THROTTLED = 'throttled';

    public const string REFUSED = 'refused';

    public const int PER_ACCOUNT = 3;

    public const int PER_NETWORK = 10;

    public const int WINDOW = 600;

    public function __construct(private SignupProgress $progress, private PendingSignups $signups) {}

    /** @param  SignupWebsite|null  $website  the retry form's fields, already checked as step 3 checks them */
    public function handle(string $customer, int $userId, string $ip, ?SignupWebsite $website = null): string
    {
        // one retry at a time per customer: a second press at the same moment reads the state the
        // first one leaves
        $store = SignupStore::repository();
        $busy = 'signup:retrying:'.$customer;
        if (! $store->add($busy, 1, 30)) {
            return self::THROTTLED;
        }

        try {
            return $this->retry($customer, $userId, $ip, $website);
        } finally {
            $store->forget($busy);
        }
    }

    /** Whether $hostname is the address of a website $customer holds (any status). */
    public function holds(string $customer, string $hostname): bool
    {
        return DB::table('domains')
            ->join('sites', 'sites.id', '=', 'domains.site_id')
            ->join('tenants', 'tenants.id', '=', 'sites.tenant_id')
            ->where('domains.hostname', $hostname)
            ->where('tenants.ulid', $customer)
            ->whereNull('sites.deleted_at')
            ->exists();
    }

    private function retry(string $customer, int $userId, string $ip, ?SignupWebsite $website): string
    {
        $customerId = DB::table('tenants')->where('ulid', $customer)->where('owner_user_id', $userId)->whereNull('deleted_at')->value('id');
        $record = $this->progress->get($customer);
        $kept = $this->progress->input($customer);
        if ($customerId === null || ($kept !== null && $kept['user'] !== $userId)) {
            return self::REFUSED;
        }

        if (DB::table('sites')->where('tenant_id', $customerId)->whereNull('deleted_at')->exists()) {
            $input = $record === null ? SignupStage::halfMade(Cast::int($customerId), $userId) : $kept;
            if ($input === null || ($record !== null && ($record['state'] !== SignupProgress::FAILED
                || ! in_array($record['reason'], SignupProgress::RETRYABLE, true)))) {
                return self::REFUSED;
            }
        } else {
            $stale = $this->progress->stale($customer);
            if ($record !== null && $record['state'] !== SignupProgress::FAILED && ! $stale) {
                return self::REFUSED;
            }
            // a run only thought lost may still be waiting in the queue: the new one makes the same
            // website, never a second one on another address
            $input = $stale && $kept !== null ? $kept : ($website?->input($userId, app()->getLocale()) ?? $kept);
            if ($input === null) {
                return self::REFUSED;
            }
        }

        $limiter = SignupStore::limiter();
        if ($limiter->hit('signup:retry:'.$customer, self::WINDOW) > self::PER_ACCOUNT
            || $limiter->hit('signup:retry-ip:'.$this->signups->network($ip), self::WINDOW) > self::PER_NETWORK) {
            return self::THROTTLED;
        }

        $job = new ProvisionSignupWebsite($customer, $userId, $input['name'], $input['hostname'], $input['locale']);
        // the run failed or was lost, so none is in progress: a one-run lock it left behind (a worker
        // that died, the moment between its failure and its end) must not swallow this retry in silence
        (new UniqueLock(app(Cache::class)))->release($job);
        $this->progress->queue($customer, $input);
        dispatch($job);

        return self::QUEUED;
    }
}
