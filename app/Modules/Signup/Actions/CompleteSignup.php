<?php

declare(strict_types=1);

namespace App\Modules\Signup\Actions;

use App\Modules\Provisioning\Actions\CreateSignupCustomer;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Step 3 of the sign-up: turns a sign-up whose email code was proved into an account, the customer it
 * owns and that customer's first website, queued.
 *
 * Exactly once per proved sign-up. The proof is claimed with one atomic add in the sign-up store under a
 * key of its token, so of two presses at once only the first goes on; the other waits a few seconds for
 * the first one's result and answers with it (read by token, like any later press). When the first
 * press's transaction fails (the database, not a taken email), the claim is released, so pressing again
 * finishes it; nothing was written.
 *
 * One transaction makes the account (the password hashed there, the one place it is hashed), the
 * customer it owns on the free trial plan, and that customer's history row (Provisioning's
 * CreateSignupCustomer). An email that got an account after its code was proved is refused before the
 * insert, and again by the unique key under it (another sign-up committing at the same moment). Either
 * way the proved sign-up is forgotten: it can make nothing.
 *
 * After the commit the website job is queued (ProvisionSignupWebsite), its progress set to queued, and
 * the proved sign-up forgotten. Finishes per network address are capped like starts (signup.per_ip_per_hour).
 */
final readonly class CompleteSignup
{
    /** How long the result of a finished sign-up is kept for a press that comes after it. */
    public const int RESULT_HOURS = 24;

    public function __construct(
        private PendingSignups $signups,
        private SignupProgress $progress,
        private CreateSignupCustomer $customers,
        /** How long a press that lost the claim waits for the winner's result. */
        private int $waitMilliseconds = 10_000,
    ) {}

    public function handle(string $token, SignupWebsite $website, string $ip): SignupCompletion
    {
        $key = hash('sha256', $token);
        $store = SignupStore::repository();

        $done = SignupCompletion::fromArray($store->get($this->resultKey($key)));
        if ($done !== null) {
            return $done;
        }

        $signup = $this->signups->proved($token);
        if ($signup === null) {
            return SignupCompletion::refused(SignupCompletion::GONE);
        }

        // one atomic claim: of two presses at once, only the first makes anything
        if (! $store->add($this->claimKey($key), 1, now()->addHours(self::RESULT_HOURS))) {
            return $this->awaitResult($key);
        }

        // counted (one atomic increment) before anything is written
        if (SignupStore::limiter()->hit('signup:complete-ip:'.$this->signups->network($ip), 3600) > max(1, Cast::int(config('signup.per_ip_per_hour'), 10))) {
            $store->forget($this->claimKey($key));

            return SignupCompletion::refused(SignupCompletion::IP_LIMIT);
        }

        try {
            $made = DB::transaction(fn (): ?array => $this->customers->handle(
                name: $signup->name,
                email: $signup->email,
                password: $signup->password(),
                phone: $signup->phone,
                termsVersion: $signup->termsVersion,
                marketingOptIn: $signup->marketingOptIn,
                at: CarbonImmutable::now(),
            ));
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'users_email_unique')) {
                $store->forget($this->claimKey($key));

                throw $e;
            }
            $made = null;
        } catch (Throwable $e) {
            // nothing was written: pressing again finishes the sign-up
            $store->forget($this->claimKey($key));

            throw $e;
        }

        if ($made === null) {
            return $this->finish($token, $key, SignupCompletion::refused(SignupCompletion::EMAIL_TAKEN));
        }

        ['user' => $user, 'customer' => $customer] = $made;
        $result = $this->finish($token, $key, SignupCompletion::made($customer, $user->id));

        $input = [
            'name' => trim($website->name),
            'hostname' => $website->hostname(),
            'type' => $website->siteType,
            'template' => $website->template,
            'locale' => app()->getLocale(),
            'user' => $user->id,
        ];
        $this->progress->queue($customer, $input);
        try {
            ProvisionSignupWebsite::dispatch($customer, $user->id, $input['name'], $input['hostname'], $input['locale']);
        } catch (Throwable $e) {
            // the account is kept; the website can be tried again from step 4
            report($e);
            $this->progress->failed($customer, 'error');
        }

        return $result;
    }

    /** Keeps the result for any later press, and forgets the proved sign-up: it can make nothing more. */
    private function finish(string $token, string $key, SignupCompletion $result): SignupCompletion
    {
        SignupStore::repository()->put($this->resultKey($key), $result->toArray(), now()->addHours(self::RESULT_HOURS));
        $this->signups->forget($token);

        return $result;
    }

    /** A press that lost the claim: the winner's result once it is there, or "busy" after the wait. */
    private function awaitResult(string $key): SignupCompletion
    {
        $until = microtime(true) + $this->waitMilliseconds / 1000;
        do {
            $done = SignupCompletion::fromArray(SignupStore::repository()->get($this->resultKey($key)));
            if ($done !== null) {
                return $done;
            }
            if (microtime(true) >= $until) {
                return SignupCompletion::refused(SignupCompletion::BUSY);
            }
            usleep(100_000);
        } while (true);
    }

    private function claimKey(string $key): string
    {
        return 'signup:completing:'.$key;
    }

    private function resultKey(string $key): string
    {
        return 'signup:completed:'.$key;
    }
}
