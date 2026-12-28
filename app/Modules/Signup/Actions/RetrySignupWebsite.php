<?php

declare(strict_types=1);

namespace App\Modules\Signup\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupMade;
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
 *  - never while any website of the customer is in the trash;
 *  - while the customer has a website: when the run failed for a reason a new one may get past
 *    (SignupProgress::RETRYABLE), was lost on the way (below), or left no record any more. The website is
 *    finished under its own name and address, whatever the form now says, so a retry never makes a second
 *    one: with the kept input while that names the website's address, else with what the website itself
 *    says (SignupStage::halfMade);
 *  - while it has none: when the run failed (whatever the reason: an address taken meanwhile is tried
 *    with a new one), when the record is gone (it lapsed, or was never written), or when the run has been
 *    queued or running for SignupProgress::STALE_MINUTES (lost on the way). The input comes from the
 *    retry form (step 3's fields, which the page fills from the record), else from the record.
 *
 * All of it is read, and the new run recorded as queued, with the customer's row locked: the lock a run takes
 * to make its website and to open it, so neither happens between what is read here and what is decided.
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

    /**
     * @param  SignupWebsite|null  $website  the retry form's fields, already checked as step 3 checks them
     * @param  string|null  $stamp  how the account was entered when the asking browser was given it (SignupMade); null: no browser asks
     */
    public function handle(string $customer, int $userId, string $ip, ?SignupWebsite $website = null, ?string $stamp = null): string
    {
        // one retry at a time per customer: a second press at the same moment reads the state the
        // first one leaves
        $store = SignupStore::repository();
        $busy = 'signup:retrying:'.$customer;
        if (! $store->add($busy, 1, 30)) {
            return self::THROTTLED;
        }

        try {
            return $this->retry($customer, $userId, $ip, $website, $stamp);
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

    private function retry(string $customer, int $userId, string $ip, ?SignupWebsite $website, ?string $stamp): string
    {
        $next = DB::transaction(function () use ($customer, $userId, $ip, $website, $stamp): ProvisionSignupWebsite|string {
            $customerId = DB::table('tenants')->where('ulid', $customer)->where('owner_user_id', $userId)->whereNull('deleted_at')
                ->lock('for no key update')->value('id');
            if ($customerId === null) {
                return self::REFUSED;
            }
            // looked at again under the lock a return takes first (ReopenSignup): a browser whose account came
            // back to its holder in the meantime starts no run
            if ($stamp !== null) {
                $account = User::query()->find($userId);
                if (! $account instanceof User || ! hash_equals(SignupMade::stampOf($account), $stamp)) {
                    return self::REFUSED;
                }
            }
            $input = $this->input($customer, Cast::int($customerId), $userId, $website);
            if ($input === null) {
                return self::REFUSED;
            }

            $limiter = SignupStore::limiter();
            if ($limiter->hit('signup:retry:'.$customer, self::WINDOW) > self::PER_ACCOUNT
                || $limiter->hit('signup:retry-ip:'.$this->signups->network($ip), self::WINDOW) > self::PER_NETWORK) {
                return self::THROTTLED;
            }
            $this->progress->queue($customer, $input);

            return new ProvisionSignupWebsite($customer, $userId, $input['name'], $input['hostname'], $input['locale']);
        });
        if (is_string($next)) {
            return $next;
        }

        // the run failed or was lost, so none is in progress: a one-run lock it left behind (a worker
        // that died, the moment between its failure and its end) must not swallow this retry in silence
        (new UniqueLock(app(Cache::class)))->release($next);
        dispatch($next);

        return self::QUEUED;
    }

    /**
     * What the new run is asked for; null when there may be none. Called with the customer's row locked.
     *
     * @return array{name: string, slug: string, hostname: string, type: string, template: string|null, locale: string, user: int}|null
     */
    private function input(string $customer, int $customerId, int $userId, ?SignupWebsite $website): ?array
    {
        $record = $this->progress->get($customer);
        $kept = $this->progress->input($customer);
        $stale = $this->progress->stale($customer);
        $failed = $record !== null && $record['state'] === SignupProgress::FAILED;
        if (($kept !== null && $kept['user'] !== $userId) || ($record !== null && ! $failed && ! $stale)) {
            return null;
        }

        $websites = SignupStage::websites($customerId, $kept['hostname'] ?? '');
        if ($websites === SignupStage::TRASHED) {
            return null;
        }
        if ($websites !== SignupStage::NO_WEBSITE) {
            if ($failed && ! in_array($record['reason'], SignupProgress::RETRYABLE, true)) {
                return null;
            }

            return $websites === SignupStage::MADE ? $kept : SignupStage::halfMade($customerId, $userId);
        }

        // a run only thought lost may still be waiting in the queue: the new one makes the same
        // website, never a second one on another address
        return $stale && $kept !== null ? $kept : ($website?->input($userId, app()->getLocale()) ?? $kept);
    }
}
