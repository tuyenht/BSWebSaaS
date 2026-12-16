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
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The first website of a customer made at sign-up (CompleteSignup queues it; a retry queues it again).
 *
 * - ProvisionSite makes it for the customer (by id) with the account made at sign-up as its owner (found
 *   by its email): no password is passed and none is hashed. A re-run finishes the same website (its
 *   hostname anchors it), so a retry or a second try of this job is safe. It never opens the website
 *   (deferActivation): a new one is left at `provisioning`, an existing one keeps its status.
 * - Then one transaction judges the trial and opens the website (TrialSiteGuard::judge: the customer's
 *   row locked, the website limit, then the owner's email claim and the customer's phone beside it
 *   recorded for this website). Only a claim recorded now, or held already by this customer (a re-run),
 *   opens it (or keeps it open); any other verdict pauses it (TrialSiteGuard::pause, audited) and fails
 *   the run: trial_used when the email's trial was taken meanwhile (the code step refused a used trial,
 *   so only a race gets here), over_limit, or unchecked (no claim key, an email the claim rule refuses).
 *   Never a second trial, and the website is never public before it is judged.
 * - A website a refusal (or staff) closed is never opened again by a re-run: the run fails as `paused`.
 *   A paused website opens again only the ways every paused website does (its owner signing in to it,
 *   a paid plan).
 * - Should the judgement throw, the transaction leaves a website not opened yet as it was; one already
 *   open (a re-run) is paused in a transaction of its own before the error goes on, so it is never left
 *   open unjudged.
 * - Refusals no new try can change end the run as failed with their reason (address, over_limit,
 *   account_gone, paused); anything else is thrown and tried again (3 tries, backoff), and failed()
 *   records `error` once the tries are spent.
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
                deferActivation: true,
            ));
        } catch (SiteLimitReachedException) {
            $progress->failed($this->customer, 'over_limit');

            return;
        } catch (HostnameNotPlatformSubdomainException|HostnamePendingVerificationException|HostnameOwnedByAnotherTenantException|OwnerChangeRefusedException|TenantSelectionException) {
            // a reserved label too (HostnameReservedLabelException extends the first)
            $progress->failed($this->customer, 'address');

            return;
        }

        try {
            $refusal = DB::transaction(fn (): ?string => $this->judgeAndOpen($guard, $site->id));
        } catch (Throwable $e) {
            if ($this->closeUnjudged($guard, $site->id)) {
                // the website this run found open is closed now: never left reported ready, and never
                // offered a retry (a new run finds it paused); a store failure never hides the error
                try {
                    $progress->failed($this->customer, 'paused', overReady: true);
                } catch (Throwable $store) {
                    report($store);
                }
            }

            throw $e;
        }
        if ($refusal !== null) {
            // the website is closed (paused now, or found closed): the record says so even over ready
            $progress->failed($this->customer, $refusal, overReady: true);

            return;
        }

        $progress->ready($this->customer, $site->ulid, $this->hostname);
        $owner->notify((new WebsiteReadyNotification($owner->name, $this->siteName, $this->hostname))->locale($this->locale));
    }

    /** Spent every try: the account stays, and step 4 offers «Thử lại». */
    public function failed(?Throwable $e): void
    {
        $progress = app(SignupProgress::class);
        $record = $progress->get($this->customer);
        // a run that already ended on a reason no retry can change (its website paused) keeps it
        if ($record !== null && $record['state'] === SignupProgress::FAILED
            && ! in_array($record['reason'], SignupProgress::RETRYABLE, true)) {
            return;
        }
        $progress->failed($this->customer, 'error');
    }

    /**
     * Inside the transaction: null when the website is open as a trial (opened now, or kept open), else
     * why the run fails (the website paused, or left closed).
     */
    private function judgeAndOpen(TrialSiteGuard $guard, int $siteId): ?string
    {
        $status = Cast::string(DB::table('sites')->where('id', $siteId)->value('status'));
        if ($status !== 'provisioning' && $status !== 'active') {
            // closed by a refusal or by staff: a re-run never opens it again
            return 'paused';
        }

        $verdict = $guard->judge($siteId, $status);
        if ($verdict !== null && $verdict['trial'] === TrialSiteGuard::OPEN && in_array($verdict['claim'], ['held', 'recorded'], true)) {
            if ($status === 'provisioning') {
                // judged under the customer's lock just now: only a website still waiting opens
                if (DB::update("update sites set status = 'active' where id = ? and status = 'provisioning'", [$siteId]) !== 1) {
                    throw new RuntimeException('The website changed while it was being opened.');
                }
                event(new PublicSiteChanged($siteId));
            }

            return null;
        }

        $why = $verdict === null ? 'not_judged' : ($verdict['trial'] === TrialSiteGuard::OPEN ? (string) $verdict['claim'] : $verdict['trial']);
        $guard->pause($siteId, $why, ['via' => 'signup'], $status);

        return match ($verdict['trial'] ?? null) {
            TrialSiteGuard::CLAIMED => 'trial_used',
            TrialSiteGuard::OVER_LIMIT => 'over_limit',
            default => 'unchecked',
        };
    }

    /**
     * The judgement threw: a website already open (a re-run) is paused, in a transaction of its own, so it
     * is never left open unjudged; one not opened yet stays as the rolled-back transaction left it. True
     * when it closed an open website. A failure here is reported, never put in place of the judgement's
     * own error.
     */
    private function closeUnjudged(TrialSiteGuard $guard, int $siteId): bool
    {
        try {
            return DB::transaction(fn (): bool => $guard->pause($siteId, 'not_judged', ['via' => 'signup']));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
