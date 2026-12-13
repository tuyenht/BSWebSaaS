<?php

declare(strict_types=1);

namespace App\Modules\Signup\Actions;

use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;

/**
 * «Thử lại» on step 4c: queues the first website of a customer made at sign-up again, with what step 3
 * asked for (kept in its progress record).
 *
 * Only when the progress says the run failed for a reason a new run may get past
 * (SignupProgress::RETRYABLE), and only for the account that owns the customer (the caller passes the
 * pair its session made; the ownership is read again here). Throttled in the sign-up store, each count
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

    public function handle(string $customer, int $userId, string $ip): string
    {
        // one retry at a time per customer: a second press at the same moment reads the state the
        // first one leaves
        $store = SignupStore::repository();
        $busy = 'signup:retrying:'.$customer;
        if (! $store->add($busy, 1, 30)) {
            return self::THROTTLED;
        }

        try {
            return $this->retry($customer, $userId, $ip);
        } finally {
            $store->forget($busy);
        }
    }

    private function retry(string $customer, int $userId, string $ip): string
    {
        $record = $this->progress->get($customer);
        $input = $this->progress->input($customer);
        if ($record === null || $input === null || $record['state'] !== SignupProgress::FAILED
            || ! in_array($record['reason'], SignupProgress::RETRYABLE, true)
            || $input['user'] !== $userId
            || ! DB::table('tenants')->where('ulid', $customer)->where('owner_user_id', $userId)->whereNull('deleted_at')->exists()) {
            return self::REFUSED;
        }

        $limiter = SignupStore::limiter();
        if ($limiter->hit('signup:retry:'.$customer, self::WINDOW) > self::PER_ACCOUNT
            || $limiter->hit('signup:retry-ip:'.$this->signups->network($ip), self::WINDOW) > self::PER_NETWORK) {
            return self::THROTTLED;
        }

        $job = new ProvisionSignupWebsite($customer, $userId, $input['name'], $input['hostname'], $input['locale']);
        // the run failed, so none is in progress: a one-run lock it left behind (a worker that died,
        // the moment between its failure and its end) must not swallow this retry in silence
        (new UniqueLock(app(Cache::class)))->release($job);
        $this->progress->queue($customer, $input);
        dispatch($job);

        return self::QUEUED;
    }
}
