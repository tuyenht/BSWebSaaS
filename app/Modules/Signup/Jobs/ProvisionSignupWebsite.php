<?php

declare(strict_types=1);

namespace App\Modules\Signup\Jobs;

use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\HostnameNotPlatformSubdomainException;
use App\Modules\Provisioning\Exceptions\HostnameOwnedByAnotherTenantException;
use App\Modules\Provisioning\Exceptions\HostnamePendingVerificationException;
use App\Modules\Provisioning\Exceptions\OwnerChangeRefusedException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Exceptions\TenantSelectionException;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Notifications\WebsiteReadyNotification;
use App\Modules\Signup\Support\SignupProgress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The first website of a customer made at sign-up (CompleteSignup queues it; a retry queues it again).
 *
 * - ProvisionSite makes it for the customer (by id) with the account made at sign-up as its owner (found
 *   by its email): no password is passed and none is hashed. A re-run finishes the same website (its
 *   hostname anchors it), so a retry or a second try of this job is safe.
 * - Once ProvisionSite has committed, the trial guard judges the open website in one transaction
 *   (TrialSiteGuard::judge: the customer's row locked, the website limit, then the owner's email claim
 *   and the customer's phone beside it recorded for this website). Only a claim recorded now, or held
 *   already by this customer (a re-run), lets it stay open; any other verdict pauses it
 *   (TrialSiteGuard::pause, audited) and fails the run: trial_used when the email's trial was taken
 *   meanwhile (the code step refused a used trial, so only a race gets here), over_limit, or unchecked
 *   (no claim key, an email the claim rule refuses). Never a second trial.
 * - Refusals no new try can change end the run as failed with their reason (address, over_limit,
 *   account_gone); anything else is thrown and tried again (3 tries, backoff), and failed() records
 *   `error` once the tries are spent.
 * - Ready: the progress names the website and its address, and the owner is mailed the guide.
 *
 * One run per customer at a time (ShouldBeUnique on the customer's ulid). Holds no request state.
 */
final class ProvisionSignupWebsite implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** Seconds the one-run-per-customer lock lasts at most (a stuck run frees it). */
    public int $uniqueFor = 1800;

    public function __construct(
        /** The customer's ulid. */
        public readonly string $customer,
        public readonly int $userId,
        public readonly string $siteName,
        public readonly string $hostname,
        /** The language the guide mail is written in (the sign-up page's). */
        public readonly string $locale = 'vi',
    ) {}

    public function uniqueId(): string
    {
        return $this->customer;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(ProvisionSite $provision, TrialSiteGuard $guard, SignupProgress $progress): void
    {
        $progress->running($this->customer);

        $customer = DB::table('tenants')->where('ulid', $this->customer)->whereNull('deleted_at')->first(['id', 'name', 'owner_user_id']);
        $owner = User::query()->find($this->userId, ['id', 'name', 'email']);
        // only the account the customer was made for: never another one found or made by its email
        if ($customer === null || ! $owner instanceof User || Cast::int($customer->owner_user_id) !== $owner->id) {
            $progress->failed($this->customer, 'account_gone');

            return;
        }

        try {
            $site = $provision->handle(new ProvisionSiteData(
                tenantName: Cast::string($customer->name),
                siteName: $this->siteName,
                hostname: $this->hostname,
                ownerEmail: $owner->email,
                ownerName: $owner->name,
                tenantId: Cast::int($customer->id),
                actorUserId: $owner->id,
            ));
        } catch (SiteLimitReachedException) {
            $progress->failed($this->customer, 'over_limit');

            return;
        } catch (HostnameNotPlatformSubdomainException|HostnamePendingVerificationException|HostnameOwnedByAnotherTenantException|OwnerChangeRefusedException|TenantSelectionException) {
            // a reserved label too (HostnameReservedLabelException extends the first)
            $progress->failed($this->customer, 'address');

            return;
        }

        $refusal = DB::transaction(fn (): ?string => $this->judgeTrial($guard, $site->id));
        if ($refusal !== null) {
            $progress->failed($this->customer, $refusal);

            return;
        }

        $progress->ready($this->customer, $site->ulid, $this->hostname);
        $owner->notify((new WebsiteReadyNotification($owner->name, $this->siteName, $this->hostname))->locale($this->locale));
    }

    /** Spent every try: the account stays, and step 4 offers «Thử lại». */
    public function failed(?Throwable $e): void
    {
        app(SignupProgress::class)->failed($this->customer, 'error');
    }

    /** Inside the transaction: null when the website may stay open as a trial, else why it was paused. */
    private function judgeTrial(TrialSiteGuard $guard, int $siteId): ?string
    {
        $verdict = $guard->judge($siteId, 'active');
        if ($verdict !== null && $verdict['trial'] === TrialSiteGuard::OPEN && in_array($verdict['claim'], ['held', 'recorded'], true)) {
            return null;
        }

        $why = $verdict === null ? 'not_judged' : ($verdict['trial'] === TrialSiteGuard::OPEN ? (string) $verdict['claim'] : $verdict['trial']);
        $guard->pause($siteId, $why, ['via' => 'signup']);

        return match ($verdict['trial'] ?? null) {
            TrialSiteGuard::CLAIMED => 'trial_used',
            TrialSiteGuard::OVER_LIMIT => 'over_limit',
            default => 'unchecked',
        };
    }
}
