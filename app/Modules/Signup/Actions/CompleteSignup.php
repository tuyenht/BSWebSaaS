<?php

declare(strict_types=1);

namespace App\Modules\Signup\Actions;

use App\Modules\Provisioning\Actions\CreateSignupCustomer;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Notifications\SignupWelcomeNotification;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Step 3 of the sign-up: turns a sign-up whose email code was proved into an account, the customer it
 * owns and that customer's first website, queued.
 *
 * Exactly once per proved sign-up. The proof is claimed with one atomic add in the sign-up store under a
 * key of its token, held CLAIM_SECONDS at most (a press that dies mid-way blocks the next one no longer),
 * so of two presses at once only the first goes on; the other waits about a second for the first one's
 * result and answers with it (read by token, like any later press), or with "busy". When the first
 * press's transaction fails (the database, not a taken email), the claim is released, so pressing again
 * finishes it; nothing was written.
 *
 * One transaction makes the account (the password hashed there, the one place it is hashed, or the link to
 * the Google account the sign-up was made with), the
 * customer it owns on the free trial plan, and that customer's history row (Provisioning's
 * CreateSignupCustomer). The email counts as verified from when it was proved, not from this press; a proof
 * nobody can date any more makes nothing. An email, or a Google account, that got an account after it was
 * proved is refused before the insert, and again by the unique key under each (another sign-up committing at
 * the same moment). Either way the proved sign-up is forgotten: it can make nothing.
 *
 * The result (for any later press) and the queued progress are written inside that transaction, last, and
 * forgotten when it rolls back: once it commits both are there whatever happens next, and a press after a
 * rollback finds neither. The result says how the account is entered and when it was made, as written there:
 * a later press answers the same (SignupMade::keep()). After the commit the proved sign-up is forgotten, the
 * welcome mail (SignupWelcomeNotification) and then the website job (ProvisionSignupWebsite) are queued; a run lost on
 * the way is tried again from step 4 (RetrySignupWebsite), which mails no second welcome.
 * Finishes per network address are capped like starts (signup.per_ip_per_hour).
 */
final readonly class CompleteSignup
{
    /** How long the result of a finished sign-up is kept for a press that comes after it. */
    public const int RESULT_HOURS = 24;

    /** How long a press holds its claim at most. */
    public const int CLAIM_SECONDS = 60;

    public function __construct(
        private PendingSignups $signups,
        private SignupProgress $progress,
        private CreateSignupCustomer $customers,
        /** How long a press that lost the claim waits for the winner's result. */
        private int $waitMilliseconds = 1_000,
    ) {}

    public function handle(string $token, SignupWebsite $website, string $ip): SignupCompletion
    {
        $key = hash('sha256', $token);
        $store = SignupStore::repository();

        $done = SignupCompletion::fromArray($store->get($this->resultKey($key)));
        if ($done !== null && $done->ok() && ! $store->has($this->claimKey($key))
            && ! DB::table('tenants')->where('ulid', $done->customer)->exists()) {
            // written just before a commit that never came (the process was killed), or by a press whose
            // transaction is still open past its claim: only the lock that press holds tells them apart
            $customer = (string) $done->customer;
            /** @var array{0: string, 1: SignupCompletion|null} $judged */
            $judged = DB::transaction(function () use ($key, $customer, $store): array {
                if (! $this->lockPress($key, wait: false)) {
                    return ['busy', null];
                }
                // read again under the lock: another press may have forgotten it, or put its own since
                $now = SignupCompletion::fromArray($store->get($this->resultKey($key)));
                if ($now !== null && $now->customer !== $customer) {
                    return ['newer', $now];
                }
                // committed between the first look and the lock: the kept result stands
                if ($now !== null && DB::table('tenants')->where('ulid', $customer)->exists()) {
                    return ['made', $now];
                }
                // forgotten while the lock is held, and only the result that named this customer
                $store->forget($this->resultKey($key));
                $this->progress->forget($customer);

                return ['gone', null];
            });
            [$state, $now] = $judged;
            if ($state === 'busy') {
                return SignupCompletion::refused(SignupCompletion::BUSY);
            }
            $done = $now;
        }
        if ($done !== null) {
            return $done;
        }

        $signup = $this->signups->proved($token);
        if ($signup === null) {
            return SignupCompletion::refused(SignupCompletion::GONE);
        }
        // read before the claim, as the sign-up is: a press that finishes meanwhile forgets both
        $provedAt = $this->signups->provedAt($token);

        // one atomic claim: of two presses at once, only the first makes anything
        if (! $store->add($this->claimKey($key), 1, self::CLAIM_SECONDS)) {
            return $this->awaitResult($key);
        }
        if ($provedAt === null) {
            $store->forget($this->claimKey($key));

            return SignupCompletion::refused(SignupCompletion::GONE);
        }

        // counted (one atomic increment) before anything is written
        if (SignupStore::limiter()->hit('signup:complete-ip:'.$this->signups->network($ip), 3600) > max(1, Cast::int(config('signup.per_ip_per_hour'), 10))) {
            $store->forget($this->claimKey($key));

            return SignupCompletion::refused(SignupCompletion::IP_LIMIT);
        }

        $locale = app()->getLocale();
        /** @var ArrayObject<string, string> $written what the transaction wrote to the sign-up store */
        $written = new ArrayObject;
        try {
            $made = DB::transaction(function () use ($signup, $provedAt, $website, $key, $locale, $written): ?array {
                // held until this transaction ends, however long it runs: a later press reads it to know
                // whether a result kept for this sign-up is still being committed
                $this->lockPress($key, wait: true);
                $at = CarbonImmutable::now();
                $made = $this->customers->handle(
                    name: $signup->name,
                    email: $signup->email,
                    password: $signup->password(),
                    phone: $signup->phone,
                    termsVersion: $signup->termsVersion,
                    marketingOptIn: $signup->marketingOptIn,
                    at: $at,
                    provedAt: $at->setTimestamp($provedAt),
                    social: $signup->google === null ? null
                        : ['provider' => 'google', 'sub' => $signup->google->sub, 'email' => $signup->google->email],
                );
                if ($made === null) {
                    return null;
                }

                // last in the transaction, and forgotten below should it roll back
                $written['customer'] = $made['customer'];
                $result = SignupCompletion::made($made['customer'], $made['user']->id, SignupMade::stampOf($made['user']), $at->getTimestamp());
                SignupStore::repository()->put($this->resultKey($key), $result->toArray(), now()->addHours(self::RESULT_HOURS));
                $this->progress->queue($made['customer'], $website->input($made['user']->id, $locale));

                return $made + ['result' => $result];
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->rolledBack($key, $written);
            if (preg_match('/users_email_unique|social_identities_provider_sub_unique/', $e->getMessage()) !== 1) {
                $store->forget($this->claimKey($key));

                throw $e;
            }
            $made = null;
        } catch (Throwable $e) {
            // nothing was kept: pressing again finishes the sign-up
            $this->rolledBack($key, $written);
            $store->forget($this->claimKey($key));

            throw $e;
        }

        if ($made === null) {
            return $this->refuse($token, $key, SignupCompletion::refused(SignupCompletion::EMAIL_TAKEN));
        }

        ['user' => $user, 'customer' => $customer, 'result' => $result] = $made;
        // it can make nothing more
        $this->signups->forget($token);
        // only this press made the account, and it is committed: the one welcome mail, queued ahead of
        // the website (whose own mail follows)
        try {
            $user->notify((new SignupWelcomeNotification($user->name))->locale($locale));
        } catch (Throwable $e) {
            // a mail never fails the sign-up
            report($e);
        }
        try {
            ProvisionSignupWebsite::dispatch($customer, $user->id, trim($website->name), $website->hostname(), $locale);
        } catch (Throwable $e) {
            // the account is kept; the website can be tried again from step 4
            report($e);
            $this->progress->failed($customer, 'error');
        }

        return $result;
    }

    /**
     * The account a press of this sign-up made and committed, as kept for any later press; null when there
     * is none (none made, refused, or not committed). A press that read its session before another press
     * of step 3 saved the account there finds the sign-up already forgotten: this is its answer.
     */
    public function made(string $token): ?SignupCompletion
    {
        $done = SignupCompletion::fromArray(SignupStore::repository()->get($this->resultKey(hash('sha256', $token))));

        return $done !== null && $done->ok() && DB::table('tenants')->where('ulid', $done->customer)->exists() ? $done : null;
    }

    /**
     * Keeps a refusal for any later press (never over a result already kept), and forgets the proved
     * sign-up: it can make nothing more.
     */
    private function refuse(string $token, string $key, SignupCompletion $result): SignupCompletion
    {
        $store = SignupStore::repository();
        if (! $store->add($this->resultKey($key), $result->toArray(), now()->addHours(self::RESULT_HOURS))) {
            $result = SignupCompletion::fromArray($store->get($this->resultKey($key))) ?? $result;
        }
        $this->signups->forget($token);

        return $result;
    }

    /**
     * The press's transaction-scoped advisory lock on this sign-up: taken (waiting) by the press that makes
     * the account, tried (never waiting) by a later press; true when it is held.
     */
    private function lockPress(string $key, bool $wait): bool
    {
        if ($wait) {
            DB::select("select pg_advisory_xact_lock(hashtext('signup-complete'), hashtext(?))", [$key]);

            return true;
        }

        return (bool) DB::scalar("select pg_try_advisory_xact_lock(hashtext('signup-complete'), hashtext(?))", [$key]);
    }

    /**
     * The transaction rolled back: what it wrote to the sign-up store goes too. Only what this press
     * wrote: a press that lost on the unique key wrote nothing, and the result kept there is another's.
     *
     * @param  ArrayObject<string, string>  $written
     */
    private function rolledBack(string $key, ArrayObject $written): void
    {
        if (isset($written['customer'])) {
            SignupStore::repository()->forget($this->resultKey($key));
            $this->progress->forget($written['customer']);
        }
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
