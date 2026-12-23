<?php

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\PauseReason;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * «Mở lại website» (design 04): platform staff open a paused free trial again, with a reason kept in the
 * platform's log. One component on the website list and the website page; a page opens it with
 * $dispatch('open-site-reopen', { ulid }).
 *
 *  - Every method checks platform.sites.manage again, and none answers a support session, which acts as
 *    somebody else. A website is named by its ulid only.
 *  - The trial is judged by the same rules as when its owner signs in (ResumeIdleSite). open() asks first,
 *    so a website that cannot be opened says so before a reason is written; submit() judges again, and only
 *    its answer counts.
 *  - However it ends (opened, opened by its owner meanwhile, paused no more), the page is told (CHANGED) and
 *    reads the website again.
 */
class ReopenDialog extends Component
{
    use ConsoleOnly;

    /** Sent to the page once the website it shows may have changed. */
    public const string CHANGED = 'platform-site-reopened';

    #[Locked]
    public string $siteUlid = '';

    #[Locked]
    public string $siteName = '';

    /** The day it was paused, as shown; '' when no pause is on record. */
    #[Locked]
    public string $pausedAt = '';

    /** After how many days without a visit it is paused again once open; null when no rule would. */
    #[Locked]
    public ?int $idleDays = null;

    /** Why it cannot be opened on the trial: '' · over_limit · trial_used. */
    #[Locked]
    public string $blocked = '';

    /** With over_limit: how many trial websites the customer may have at a time; null when that is not known. */
    #[Locked]
    public ?int $max = null;

    /** The customer's page, where the plan is changed, for who may open it; '' otherwise. */
    #[Locked]
    public string $customerUrl = '';

    /** What the last try ended in while the website stays paused: '' · failed · unchecked. */
    #[Locked]
    public string $failure = '';

    public bool $isOpen = false;

    public string $reason = '';

    /** A submit was tried: a missing reason says so. */
    public bool $tried = false;

    public function boot(): void
    {
        // the console's box only: a website's host never answers it, whoever is signed in there
        abort_unless(AdminPlane::isPlatform(), 404);
        $this->staff();
    }

    public function open(string $siteUlid): void
    {
        $user = $this->staff();
        $this->reset();

        $site = Str::isUlid($siteUlid)
            ? Site::query()->where('ulid', strtoupper($siteUlid))->with('tenant:id,ulid')->first(['id', 'ulid', 'tenant_id', 'name', 'status'])
            : null;
        if ($site === null) {
            $this->finish(Cast::string(__('admin.psites.notfound_title')));

            return;
        }
        $this->siteUlid = Cast::string($site->getAttribute('ulid'));
        $this->siteName = Cast::string($site->getAttribute('name'));
        if ($site->status !== 'paused') {
            $this->finish($this->nothingToOpen($site->status === 'active'));

            return;
        }

        $siteId = Cast::int($site->getKey());
        $pause = app(PauseReason::class)->latest($siteId);
        $this->pausedAt = $pause === null ? '' : app(SiteTime::class)->forDisplay($pause->at)?->settings(['locale' => app()->getLocale()])->isoFormat('L') ?? '';
        $this->idleDays = app(PauseIdleTrialSites::class)->daysFor($siteId);
        $customer = $site->tenant;
        if ($customer !== null && app(SitePermissions::class)->canOpenCustomers($user)) {
            $this->customerUrl = route('platform.tenants.show', Cast::string($customer->getAttribute('ulid')));
        }
        try {
            $this->say(app(ResumeIdleSite::class)->refusal($siteId), $siteId, Cast::int($site->getAttribute('tenant_id')));
        } catch (Throwable $e) {
            // not known beforehand: the staff member may still try, and submit() says what came of it
            report($e);
        }
        $this->isOpen = true;
    }

    public function submit(): void
    {
        $staff = $this->staff();
        if (! $this->isOpen || $this->siteUlid === '' || $this->blocked !== '') {
            return;
        }
        $this->tried = true;
        $this->reason = mb_substr($this->reason, 0, ResumeIdleSite::REASON_MAX);
        if (! ResumeIdleSite::saysSomething($this->reason)) {
            $this->js("document.getElementById('wn-reason')?.focus()");

            return;
        }

        $this->failure = '';
        try {
            $site = Site::query()->where('ulid', $this->siteUlid)->first(['id', 'tenant_id']);
            if ($site === null) {
                $this->finish(Cast::string(__('admin.psites.notfound_title')));

                return;
            }
            $siteId = Cast::int($site->getKey());
            $outcome = app(ResumeIdleSite::class)->reopenForStaff($siteId, $staff, $this->reason);
        } catch (Throwable $e) {
            report($e);
            // what follows the commit (the caches, the queue) may fail once the website is open: its status says which
            if ($this->isNowOpen()) {
                $this->finish($this->openedBy($staff) ? Cast::string(__('admin.psites.reopen_done', ['name' => $this->siteName])) : $this->nothingToOpen(true));
            } else {
                $this->failure = 'failed';
            }

            return;
        }

        match ($outcome) {
            ResumeOutcome::Opened => $this->finish(Cast::string(__('admin.psites.reopen_done', ['name' => $this->siteName]))),
            ResumeOutcome::AlreadyOpen, ResumeOutcome::NotPaused => $this->finish($this->nothingToOpen($outcome === ResumeOutcome::AlreadyOpen)),
            default => $this->say($outcome, $siteId, Cast::int($site->getAttribute('tenant_id'))),
        };
    }

    public function render(): View
    {
        return view('admin::livewire.platform.sites.reopen-dialog');
    }

    /** Shows why the website stays paused; null: nothing stands in the way. */
    private function say(?ResumeOutcome $refused, int $siteId, int $tenantId): void
    {
        if ($refused === ResumeOutcome::Unchecked) {
            // the operator's to set right, as when an owner signs in
            Log::warning('A paused website was not reopened: its trial claim cannot be checked without the claim key', ['site_id' => $siteId]);
            $this->failure = 'unchecked';
        } elseif ($refused === ResumeOutcome::TrialUsed) {
            $this->blocked = 'trial_used';
        } elseif ($refused === ResumeOutcome::OverLimit) {
            $this->blocked = 'over_limit';
            $this->max = $this->trialMax($tenantId);
        }
    }

    /** How many websites the customer's plan allows, read in a savepoint; null when it allows none or cannot be read. */
    private function trialMax(int $tenantId): ?int
    {
        try {
            $max = DB::transaction(static fn (): int => app(SiteLimit::class)->max($tenantId));
        } catch (QueryException $e) {
            report($e);
            $max = 0;
        }

        return $max < 1 ? null : $max;
    }

    /** The website's status read again after a fault; false when it cannot be read. */
    private function isNowOpen(): bool
    {
        try {
            return Site::query()->where('ulid', $this->siteUlid)->value('status') === 'active';
        } catch (Throwable) {
            return false;
        }
    }

    /** Whether the newest opening on record is $staff's; false when it cannot be read. */
    private function openedBy(User $staff): bool
    {
        try {
            $actor = AuditLog::query()->where('action', ResumeIdleSite::AUDIT)
                ->where('site_id', Site::query()->where('ulid', $this->siteUlid)->value('id'))
                ->whereNotNull('meta->reason')
                ->orderByDesc('created_at')->orderByDesc('id')->value('actor_id');

            return $actor !== null && Cast::int($actor) === Cast::int($staff->getKey());
        } catch (Throwable) {
            return false;
        }
    }

    private function nothingToOpen(bool $isOpen): string
    {
        return Cast::string(__($isOpen ? 'admin.psites.reopen_already' : 'admin.psites.reopen_not_paused', ['name' => $this->siteName]));
    }

    /** Closes the dialog, empties it, says how it ended and has the page read the website again. */
    private function finish(string $toast): void
    {
        $this->reset();
        $this->dispatch('bs-toast', text: $toast);
        $this->dispatch(self::CHANGED);
    }

    /** The staff member acting: may change websites, and is nobody else's stand-in. */
    private function staff(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(SitePermissions::class)->canManage($user), 403);
        abort_if(app(SupportSession::class)->active(), 403);

        return $user;
    }
}
