<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Admin\Support\Sites\OwnerInvitation;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Shared\Contracts\SiteProvisioner;
use App\Modules\Shared\Sites\NewSite;
use App\Modules\Shared\Sites\SiteRefused;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Domains\HostnameRegistry;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\ContactPhone;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * «Tạo website» (design 04 "Website nền tảng", section #tao-website): six steps — the customer (one
 * that exists, or a new one with its plan), the website type, the name and temporary address, the
 * default language, the owner, a review — then the website is created through ProvisionSite, the
 * single path that creates one (the customer's website limit, the platform subdomain rules and the
 * owner's account all hold there), and the next things to do are offered.
 *
 * Seeing the screen needs platform.sites.view. Making a website needs platform.sites.manage and a way
 * to name its customer: picking one that exists needs platform.tenants.view (the list and its search),
 * making a new one needs platform.billing.manage (it writes the customer's plan, as «Đổi gói» does). A
 * member with neither sees why they cannot create one; a member with one sees only that choice. Every
 * later request (each step, each field, through livewire/update, which skips route middleware) is
 * checked again. Every table read here is platform-wide (D6, no RLS).
 *
 * A customer at its website limit is shown the board's warning and may still get the website: the run
 * says so to ProvisionSite, which records the staff member, the limit and the count. Only a warning the
 * member moved on from counts: a customer that reached its limit after step 1 opens step 1 again.
 *
 * An owner whose account the run makes gets the board's invitation (OwnerInvitation): a mail with a
 * link to set the password on the new website's admin, sent once the website is made. An owner who
 * already had an account gets none. A website is made whether or not its invitation could be sent, and
 * the done screen says which. When an invitation is due and the member's password was replaced during the
 * run, none is sent and the request ends like one of a session that is over; the website stands.
 *
 * The answers are kept as a draft in the member's session at every change, so leaving midway loses
 * nothing; opening the screen again offers it back («Có bản nháp…»). A run that stopped after making
 * the customer or the website keeps them in the draft too, so it can be finished later.
 */
#[Layout('admin::layouts.platform')]
final class Create extends Component
{
    use ConsoleOnly;

    /** Where the draft lives in the session. */
    public const string DRAFT = 'platform.sites.wizard_draft';

    public const int STEPS = 6;

    /** The steps whose answers are checked before moving on (the board's stepErr). */
    private const array CHECKED = [1, 3, 5];

    /** The fields a draft carries. */
    private const array FIELDS = ['step', 'khMode', 'kh', 'khQ', 'newName', 'newPhone', 'newPlan', 'type', 'name', 'sub', 'subEdited', 'lang', 'email', 'ownerName', 'tried'];

    /** What a stopped run made, kept in the draft beside the answers (server-side only, never from the browser). */
    private const array RUN = ['createdCustomer', 'pendingCustomer', 'stoppedHost', 'ownerMade', 'warnedFor'];

    public int $step = 1;

    /** 'old' = a customer that exists · 'new' = a new customer */
    public string $khMode = 'old';

    /** the chosen customer's ulid */
    public string $kh = '';

    public string $khQ = '';

    public string $newName = '';

    public string $newPhone = '';

    /** the new customer's plan key */
    public string $newPlan = '';

    public string $type = 'corporate';

    public string $name = '';

    public string $sub = '';

    public bool $subEdited = false;

    public string $lang = 'vi';

    public string $email = '';

    public string $ownerName = '';

    /** @var list<int> the steps whose «Tiếp tục» was pressed with an answer missing: their errors show */
    public array $tried = [];

    /** The member answered or chose something since the screen opened: the draft offer is gone. */
    #[Locked]
    public bool $touched = false;

    /** The member took or dropped the draft: it is not offered again on this visit. */
    #[Locked]
    public bool $draftSeen = false;

    /**
     * A run that stopped midway: the steps done and the message; null when none.
     *
     * @var array{done: int, message: string}|null
     */
    #[Locked]
    public ?array $stopped = null;

    /**
     * The website just created, its owner's email, and whether the owner's invitation was sent ('sent'),
     * could not be ('failed'), or was not needed (an owner who already had an account: 'none').
     *
     * @var array{ulid: string, name: string, host: string, email: string, invite: 'sent'|'failed'|'none'}|null
     */
    #[Locked]
    public ?array $done = null;

    /**
     * A new customer that a stopped run already created (its ulid): the customer is settled, and the
     * next run finishes that customer's website instead of asking for another customer of that name.
     */
    #[Locked]
    public string $createdCustomer = '';

    /** The code (ulid) the next run gives the new customer it makes, so a stopped run can tell whether it made it. */
    #[Locked]
    public string $pendingCustomer = '';

    /** The address of the website a stopped run made: that website is finished, not counted as taken. */
    #[Locked]
    public string $stoppedHost = '';

    /**
     * The code (ulid) of the owner's account when this run made it, as ProvisionSite reports it once the
     * account is committed: that owner is invited once the website is made. Kept across a stopped run
     * that made the account already; an account made anywhere else, even after a stop, is never set here.
     */
    #[Locked]
    public string $ownerMade = '';

    /** The customer (its ulid) whose website-limit warning the member saw at step 1 and moved on from. */
    #[Locked]
    public string $warnedFor = '';

    public function hydrate(): void
    {
        abort_unless($this->canCreate($this->member()), 403);
    }

    public function mount(): void
    {
        abort_unless(app(SitePermissions::class)->canView(auth()->user()), 403);
        $this->newPlan = $this->defaultPlan();
        $user = $this->member();
        if (! $this->canPick($user) && $this->canNew($user)) {
            $this->khMode = 'new';
        }
    }

    public function updated(string $property): void
    {
        $name = Str::before($property, '.');
        if (! in_array($name, self::FIELDS, true)) {
            return;
        }
        if ($name === 'name' && ! $this->subEdited) {
            // the address follows the name until the member edits it
            $this->sub = mb_substr(Str::slug(Str::ascii($this->name)), 0, SiteWizard::SUB_MAX);
        }
        if ($name === 'sub') {
            $this->sub = mb_strtolower($this->sub);
            $this->subEdited = true;
        }
        if ($name === 'email' && trim($this->email) !== '') {
            // the email field is sent when it is left: its check shows from then on (the board's onBlur)
            $this->tried = array_values(array_unique([...$this->tried, 5]));
        }
        $this->clean();
        $this->save();
    }

    public function pickMode(string $mode): void
    {
        $mode = $mode === 'new' ? 'new' : 'old';
        abort_unless($mode === 'new' ? $this->canNew($this->member()) : $this->canPick($this->member()), 403);
        if ($this->madeSomething()) {
            return; // the run already made its customer or its website
        }
        $this->khMode = $mode;
        $this->save();
    }

    public function pickCustomer(string $ulid): void
    {
        abort_unless($this->canPick($this->member()), 403);
        if (! $this->madeSomething() && Tenant::query()->where('ulid', $ulid)->exists()) {
            $this->kh = $ulid;
            $this->save();
        }
    }

    public function pickPlan(string $key): void
    {
        abort_unless($this->canNew($this->member()), 403);
        if ($this->createdCustomer === '' && Plan::query()->where('key', $key)->where('is_active', true)->exists()) {
            $this->newPlan = $key;
            $this->save();
        }
    }

    public function pickType(string $key): void
    {
        if (in_array($key, array_column(app(SiteWizard::class)->types(), 'key'), true)) {
            $this->type = $key;
            $this->save();
        }
    }

    public function pickLang(string $code): void
    {
        if (array_key_exists($code, SiteWizard::languages())) {
            $this->lang = $code;
            $this->save();
        }
    }

    public function next(): void
    {
        $this->clean();
        if ($this->stepErrors($this->step) !== []) {
            $this->tried = array_values(array_unique([...$this->tried, $this->step]));
            $this->save();
            $this->dispatch('wz-invalid');

            return;
        }
        if ($this->step >= self::STEPS) {
            $this->provision();

            return;
        }
        if ($this->step === 1) {
            // the warning on screen now is the one the member goes on with
            $customer = $this->khMode === 'old' && $this->createdCustomer === '' ? $this->customer() : null;
            $this->warnedFor = $customer !== null && $this->fullText($customer) !== null ? $customer->ulid : '';
        }
        $this->goStep($this->step + 1);
    }

    public function back(): void
    {
        $this->goStep(max(1, $this->step - 1));
    }

    /** «Tạo website» on the review (its own action, so only it shows the run while it works). */
    public function createSite(): void
    {
        if ($this->step < self::STEPS) {
            $this->next();

            return;
        }
        $this->provision();
    }

    /** «Sửa» on the review: back to the step that asked it. */
    public function edit(int $step): void
    {
        $this->goStep(min(max(1, $step), self::STEPS - 1));
    }

    public function useDraft(): void
    {
        $draft = $this->draft();
        if ($draft !== null) {
            $wz = $draft['wz'];
            foreach (self::FIELDS as $field) {
                if (! array_key_exists($field, $wz)) {
                    continue;
                }
                match ($field) {
                    'step' => $this->step = Cast::int($wz[$field]),
                    'subEdited' => $this->subEdited = Cast::bool($wz[$field]),
                    'tried' => $this->tried = array_values(array_map(Cast::int(...), Cast::arr($wz[$field]))),
                    default => $this->{$field} = Cast::string($wz[$field]),
                };
            }
            // what a stopped run made (kept server-side in the session, never sent by the browser)
            foreach (self::RUN as $field) {
                $this->{$field} = $draft['run'][$field] ?? '';
            }
            $this->clean();
        }
        $this->draftSeen = true;
    }

    public function dropDraft(): void
    {
        session()->forget(self::DRAFT);
        $this->draftSeen = true;
    }

    /**
     * «Thử lại» after a run stopped: the same answers, checked again like any run (a stale page or a
     * crafted request may have changed one meanwhile), then provisioning finishes what it started.
     */
    public function retry(): void
    {
        if ($this->stopped !== null) {
            $this->provision();
        }
    }

    /** «Tạo website khác»: the steps from the start, with no draft. */
    public function again(): void
    {
        $this->reset(...self::FIELDS);
        $this->newPlan = $this->defaultPlan();
        $this->done = $this->stopped = null;
        $this->createdCustomer = $this->pendingCustomer = $this->stoppedHost = $this->ownerMade = $this->warnedFor = '';
        $this->touched = false;
        $this->draftSeen = true;
        $this->dispatch('wz-step');
    }

    public function render(): View
    {
        $user = $this->member();
        $wizard = app(SiteWizard::class);
        $canManage = $this->canCreate($user);
        $draft = $canManage && ! $this->touched && ! $this->draftSeen && $this->done === null && $this->stopped === null ? $this->draft() : null;

        $data = [
            'canManage' => $canManage,
            'lockedWhy' => $canManage ? '' : $this->lockedWhy($user),
            'draftAt' => $draft['at'] ?? null,
            'base' => SiteWizard::base(),
            'canPick' => $this->canPick($user),
            'canNew' => $this->canNew($user),
        ];

        if ($canManage && $this->done === null) {
            $data['wzErr'] = in_array($this->step, $this->tried, true) ? $this->stepErrors($this->step) : [];
            $data['subError'] = trim($this->sub) !== '' || isset($data['wzErr']['sub']) ? $wizard->subError($this->sub, $this->finishing()) : null;
            $data['plans'] = $wizard->plans();
            $data['types'] = $wizard->types();
            $data['langs'] = SiteWizard::languages();
            $data['customer'] = $this->customer();
            $data['full'] = $data['customer'] === null ? null : $this->fullText($data['customer']);
            $data['planNames'] = Plan::query()->get(['id', 'name', 'is_active'])->keyBy('id');
            $data['customers'] = $this->step === 1 && $this->khMode === 'old' && $data['canPick'] ? $wizard->customers($this->khQ) : [];
            $data['runSteps'] = $this->runSteps();
        }

        $view = view('admin::livewire.platform.sites.create', $data);
        $view->title(__('admin.psites.wz_title'));

        return $view;
    }

    /**
     * Create the website through ProvisionSite. Every answer is checked again first, a retry's too (a
     * draft, a stale page or a crafted request may carry one that no longer holds): the first step with
     * a problem opens with it. The one exception is the address of the website a stopped run of this
     * customer made: it is finished, not counted as taken (finishing()).
     */
    private function provision(): void
    {
        $user = $this->member();
        $this->clean();
        foreach (self::CHECKED as $step) {
            if ($this->stepErrors($step) !== []) {
                $this->reopen($step);

                return;
            }
        }

        $host = $this->host();
        $customer = $this->runCustomer();
        $new = $customer === null && $this->khMode === 'new';
        if ($customer === null && ! $new) {
            // the customer picked was removed after the check above: the customer step asks again
            $this->reopen(1);

            return;
        }
        // clean() keeps khMode to a choice the member has; asked again where it counts
        abort_unless($new ? $this->canNew($user) : ($this->createdCustomer !== '' || $this->canPick($user)), 403);
        // the board: «Vẫn tạo được, nhưng nên đổi gói» — only where step 1 showed that warning for this
        // customer: a customer picked from the list, never one this run made (its website is this run's
        // own), nor a website a stopped run already made (finishing it is never refused)
        $overLimit = $this->createdCustomer === '' && $this->khMode === 'old' && $customer !== null && $this->stoppedHost === ''
            && $this->fullText($customer) !== null;
        if ($overLimit && $this->warnedFor !== $customer->ulid) {
            // it reached its limit after step 1: the warning is shown before anything goes past it
            $this->reopen(1);

            return;
        }
        $email = mb_strtolower(trim($this->email));
        $ownerName = trim($this->ownerName) !== '' ? trim($this->ownerName) : Str::before($email, '@');
        $plan = $new ? Plan::query()->where('key', $this->newPlan)->where('is_active', true)->first(['id']) : null;
        if ($new && $plan === null) {
            // the plan stopped being sold after the check above: a new customer never starts with none
            $this->reopen(1);

            return;
        }
        if ($new && $this->pendingCustomer === '') {
            $this->pendingCustomer = (string) Str::ulid();
            $this->save(); // in the draft before the run, so even a run cut off midway can be found again
        }
        try {
            $site = app(SiteProvisioner::class)->provision(new NewSite(
                siteName: trim($this->name),
                hostname: $host,
                locale: $this->lang,
                ownerEmail: $email,
                ownerName: $ownerName,
                tenantId: $customer?->id,
                newTenantName: $new ? trim($this->newName) : null,
                newTenantPlanId: $plan?->id,
                newTenantPhone: $new && trim($this->newPhone) !== '' ? trim($this->newPhone) : null,
                actorUserId: Cast::int($user->getKey()),
                newTenantUlid: $new ? $this->pendingCustomer : null,
                overLimit: $overLimit,
            ), function (string $ulid): void {
                // the owner's account this run made, committed (kept in the draft should the run stop later)
                $this->ownerMade = $ulid;
            });
        } catch (Throwable $e) {
            $this->stopAt($host, $customer, $new, $e);

            return;
        }

        // every transaction of the run has committed: the website stands whatever the mail does
        session()->forget(self::DRAFT);
        $invite = 'none';
        if ($this->madeOwner($email)) {
            try {
                $invite = app(OwnerInvitation::class)->send($site['ulid'], $email, $this->lang, $user) ? 'sent' : 'failed';
            } catch (PasswordReplaced) {
                throw new AuthenticationException;   // what the next request of this session is told
            }
        }

        $this->done = ['ulid' => $site['ulid'], 'name' => $site['name'], 'host' => $host, 'email' => $email, 'invite' => $invite];
        $this->stopped = null;
        $this->createdCustomer = $this->pendingCustomer = $this->stoppedHost = $this->ownerMade = $this->warnedFor = '';
        $this->reset(...self::FIELDS);
        $this->newPlan = $this->defaultPlan();
        $this->dispatch('wz-step');
    }

    /**
     * A run that did not finish: how far it got (a new customer, the website with its address) and why,
     * in plain words. Only what this run made counts: the new customer by the code the run gave it
     * (pendingCustomer), the website only when it belongs to the run's own customer — never a customer
     * or a website someone else made at the same moment. What it made is remembered (and kept in the
     * draft), so «Thử lại», or the draft taken up later, finishes it.
     */
    private function stopAt(string $host, ?Tenant $customer, bool $new, Throwable $e): void
    {
        $refused = $e instanceof SiteRefused ? $e->reason : null;
        if ($new) {
            $this->settleRun();
        }
        $owner = $customer !== null ? $customer->id : $this->createdTenant()?->id;
        $siteId = $refused === SiteRefused::ADDRESS || $owner === null ? null : HostnameRegistry::verifiedSiteId($host);
        $ours = $siteId !== null && Site::query()->whereKey($siteId)->where('tenant_id', $owner)->exists();
        $this->stoppedHost = $ours ? $host : '';
        $first = $this->khMode === 'new' || $this->createdCustomer !== '' ? 1 : 0;
        $done = $ours ? $first + 2 : ($this->createdCustomer !== '' ? 1 : 0);

        $message = match (true) {
            $e instanceof SiteRefused && $refused === SiteRefused::LIMIT => __('provisioning.sites_limit_reached', ['limit' => $e->limit, 'count' => $e->count]),
            $refused === SiteRefused::ADDRESS => __('admin.psites.wz_err_sub_taken', ['sub' => Str::before($host, '.')]),
            $refused === SiteRefused::NAME => __('admin.psites.wz_err_new_name_taken', ['name' => trim($this->newName)]),
            $refused === SiteRefused::PLAN => __('admin.psites.wz_err_plan'),
            $refused === SiteRefused::OWNER => __('provisioning.owner_is_staff'),
            default => __('admin.psites.wz_run_failed'),
        };
        if ($refused === null) {
            report($e);
        }

        $this->stopped = ['done' => $done, 'message' => Cast::string($message)];
        $this->save();
    }

    /** Back to $step with its problem shown (a run checked again and found one). */
    private function reopen(int $step): void
    {
        $this->tried = array_values(array_unique([...$this->tried, $step]));
        $this->stopped = null;
        $this->goStep($step);
        $this->dispatch('wz-invalid');
    }

    /** The website's address as answered. */
    private function host(): string
    {
        return mb_strtolower(trim($this->sub)).'.'.SiteWizard::base();
    }

    /** The customer the run makes the website for: the one a stopped run made, else the one chosen; null for a new one. */
    private function runCustomer(): ?Tenant
    {
        if ($this->createdCustomer !== '') {
            return $this->createdTenant();
        }

        return $this->khMode === 'old' ? $this->customer() : null;
    }

    private function createdTenant(): ?Tenant
    {
        return $this->createdCustomer === '' ? null : Tenant::query()->where('ulid', $this->createdCustomer)->first(['id', 'ulid', 'name', 'plan_id']);
    }

    /**
     * The customer whose website still being made at the answered address is this run's to finish: only
     * at the address a stopped run made its website at (clean() keeps the address there). Null otherwise:
     * the address then counts as taken like any other.
     */
    private function finishing(): ?int
    {
        if ($this->stoppedHost === '' || $this->stoppedHost !== $this->host()) {
            return null;
        }

        return $this->runCustomer()?->id;
    }

    /** The run already made its customer or its website: who it is for and where it lives stay as they are. */
    private function madeSomething(): bool
    {
        $this->forgetGoneRun();

        return $this->createdCustomer !== '' || $this->stoppedHost !== '';
    }

    /**
     * The website a stopped run made, held to its customer: read from the website at that address, never
     * from the answers (the customer field is sent by the browser). While that customer is there it stays
     * the run's customer and the address stays locked. Once the website or its customer is gone (removed
     * meanwhile, a soft-deleted customer too) nothing is left to finish, so the address is let go and
     * another customer may be picked.
     */
    private function forgetGoneRun(): void
    {
        if ($this->stoppedHost === '') {
            return;
        }
        $siteId = HostnameRegistry::verifiedSiteId($this->stoppedHost);
        $owner = $siteId === null ? null : Tenant::query()->whereIn('id', Site::query()->whereKey($siteId)->select('tenant_id'))->value('ulid');
        if (! is_string($owner)) {
            $this->stoppedHost = '';

            return;
        }
        if ($this->createdCustomer === '') {
            // a customer picked from the list: the one the website belongs to
            $this->khMode = 'old';
            $this->kh = $owner;
        }
    }

    /**
     * What a run made, settled: a code the run gave a new customer that now exists (or existed: a
     * soft-deleted customer still holds its code) makes it the run's customer; a customer the run made
     * that is gone since clears what the run made, so the next run gives a new customer a new code and
     * the answers stand as typed.
     */
    private function settleRun(): ?Tenant
    {
        if ($this->pendingCustomer !== '' && $this->createdCustomer === '' && Tenant::withTrashed()->where('ulid', $this->pendingCustomer)->exists()) {
            $this->createdCustomer = $this->pendingCustomer;
            $this->pendingCustomer = '';
        }
        if ($this->createdCustomer === '') {
            return null;
        }
        $made = $this->createdTenant();
        if ($made === null) {
            $this->createdCustomer = $this->pendingCustomer = $this->stoppedHost = '';
        }

        return $made;
    }

    /**
     * What a step's answers are missing (the board's stepErr), as field → message. Only the steps that
     * ask something are checked: the others always have an answer chosen.
     *
     * @return array<string, string>
     */
    private function stepErrors(int $step): array
    {
        $errors = [];
        // a customer at its website limit is a warning, not a stop (the board: «Vẫn tạo được»)
        if ($step === 1 && $this->khMode === 'old' && $this->customer() === null) {
            $errors['kh'] = __('admin.psites.wz_err_kh');
        }
        if ($step === 1 && $this->khMode === 'new' && $this->createdCustomer === '') {
            $name = trim($this->newName);
            if (mb_strlen($name) < 2) {
                $errors['newName'] = __('admin.psites.wz_err_new_name');
            } elseif (mb_strlen($name) > SiteWizard::NAME_MAX) {
                $errors['newName'] = __('admin.psites.wz_err_new_name_long', ['max' => SiteWizard::NAME_MAX]);
            } elseif (app(SiteProvisioner::class)->namesakes($name) !== '') {
                $errors['newName'] = __('admin.psites.wz_err_new_name_taken', ['name' => $name]);
            }
            if (trim($this->newPhone) !== '' && ContactPhone::normalize(trim($this->newPhone)) === null) {
                $errors['newPhone'] = __('customers.phone_invalid');
            }
            if (! Plan::query()->where('key', $this->newPlan)->where('is_active', true)->exists()) {
                $errors['newPlan'] = __('admin.psites.wz_err_plan');
            }
        }
        if ($step === 3) {
            if (mb_strlen(trim($this->name)) < 2) {
                $errors['name'] = __('admin.psites.wz_err_name');
            }
            $sub = app(SiteWizard::class)->subError($this->sub, $this->finishing());
            if ($sub !== null) {
                $errors['sub'] = __($sub[0], $sub[1]);
            }
        }
        if ($step === 5 && preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/u', trim($this->email)) !== 1) {
            $errors['email'] = __('admin.psites.wz_err_email');
        }

        return array_map(fn (mixed $m): string => Cast::string($m), $errors);
    }

    /**
     * The run's lines (the board's startRun), each with its state: done, stopped at, or waiting.
     *
     * @return list<array{label: string, state: 'ok'|'err'|'wait'}>
     */
    private function runSteps(): array
    {
        $labels = [];
        if ($this->khMode === 'new' || $this->createdCustomer !== '') {
            $labels[] = __('admin.psites.wz_run_customer', ['name' => trim($this->newName)]);
        }
        $labels[] = __('admin.psites.wz_run_site');
        $labels[] = __('admin.psites.wz_run_domain', ['host' => $this->host()]);
        $labels[] = __('admin.psites.wz_run_modules');
        $email = mb_strtolower(trim($this->email));
        // drawn on the review and after a stop only (where the run's lines show)
        if (($this->step === self::STEPS || $this->stopped !== null) && $email !== '' && ($this->madeOwner($email) || ! $this->hasAccount($email))) {
            $labels[] = __('admin.psites.wz_run_invite', ['email' => $email]);
        }

        $done = $this->stopped['done'] ?? 0;
        $out = [];
        foreach ($labels as $i => $label) {
            $out[] = ['label' => Cast::string($label), 'state' => $i < $done ? 'ok' : ($i === $done && $this->stopped !== null ? 'err' : 'wait')];
        }

        return $out;
    }

    private function goStep(int $step): void
    {
        $this->step = $step;
        $this->save();
        $this->dispatch('wz-step');
    }

    /**
     * The answers as typed, kept in range: a field the browser sent out of shape falls back, the
     * customer choice stays one the member may make, and a customer a run already made stays the
     * customer (its name as it was made).
     */
    private function clean(): void
    {
        $this->step = min(max(1, $this->step), self::STEPS);
        $user = $this->member();
        $this->khMode = match (true) {
            $this->khMode === 'new' && $this->canNew($user), ! $this->canPick($user) => 'new',
            default => 'old',
        };
        // a run cut off after it made its customer (the draft kept the code it gave it), or one removed since
        $made = $this->settleRun();
        if ($made !== null) {
            $this->khMode = 'new';
            $this->newName = $made->name;
            if ($this->stoppedHost === '') {
                // made in one transaction with its first website: that is the run's website
                $this->stoppedHost = HostnameRegistry::firstSiteHost($made->id) ?? '';
            }
        }
        $this->forgetGoneRun();
        if ($this->stoppedHost !== '') {
            // the run made its website at this address: it is finished there, never moved to a second one
            $this->sub = Str::before($this->stoppedHost, '.');
            $this->subEdited = true;
        }
        $this->tried = array_values(array_filter(array_map(fn (mixed $s): int => Cast::int($s), $this->tried), fn (int $s): bool => in_array($s, self::CHECKED, true)));
        if (! array_key_exists($this->lang, SiteWizard::languages())) {
            $this->lang = (string) array_key_first(SiteWizard::languages());
        }
        foreach (['khQ' => 100, 'newName' => SiteWizard::NAME_MAX, 'newPhone' => 40, 'name' => 255, 'sub' => 63, 'email' => 254, 'ownerName' => 255] as $field => $max) {
            $this->{$field} = mb_substr($this->{$field}, 0, $max);
        }
    }

    /** Keep the answers as the member's draft (the board's saveDraft), with when it was kept. */
    private function save(): void
    {
        $this->touched = true;
        $wz = [];
        foreach (self::FIELDS as $field) {
            $wz[$field] = $this->{$field};
        }
        $run = [];
        foreach (self::RUN as $field) {
            $run[$field] = $this->{$field};
        }
        $at = app(SiteTime::class)->forDisplay(now())?->isoFormat('HH:mm DD/MM') ?? '';
        session()->put(self::DRAFT, ['wz' => $wz, 'run' => $run, 'at' => $at]);
    }

    /** @return array{wz: array<string, mixed>, run: array<string, string>, at: string}|null */
    private function draft(): ?array
    {
        $draft = session()->get(self::DRAFT);
        if (! is_array($draft) || ! is_array($draft['wz'] ?? null)) {
            return null;
        }
        $wz = [];
        foreach (self::FIELDS as $field) {
            $value = $draft['wz'][$field] ?? null;
            $default = $this->{$field};
            if (is_int($default) ? is_int($value) : (is_bool($default) ? is_bool($value) : (is_array($default) ? is_array($value) : is_string($value)))) {
                $wz[$field] = $value;
            }
        }

        $run = [];
        foreach (self::RUN as $field) {
            $value = is_array($draft['run'] ?? null) ? ($draft['run'][$field] ?? null) : null;
            $run[$field] = is_string($value) ? $value : '';
        }

        return ['wz' => $wz, 'run' => $run, 'at' => Cast::string($draft['at'] ?? '')];
    }

    /** Whether the account with this email is the one this run made (ownerMade): only that owner is invited. */
    private function madeOwner(string $email): bool
    {
        return $this->ownerMade !== '' && User::query()->where('ulid', $this->ownerMade)->where('email', $email)->exists();
    }

    /** Whether an account has this email already (its owner then signs in as before, with no invitation). */
    private function hasAccount(string $email): bool
    {
        return User::query()->where('email', $email)->exists();
    }

    private function customer(): ?Tenant
    {
        return $this->kh === '' ? null : Tenant::query()->where('ulid', $this->kh)->first(['id', 'ulid', 'name', 'plan_id']);
    }

    /**
     * «Khách đã dùng X / Y website của gói Z…» when the customer has as many websites as its plan
     * allows (ProvisionSite would refuse a new one), else null.
     */
    private function fullText(Tenant $customer): ?string
    {
        $usage = app(SiteWizard::class)->usage($customer);
        if ($usage['count'] < $usage['max']) {
            return null;
        }
        $plan = $customer->plan_id === null ? null : Plan::query()->whereKey($customer->plan_id)->first(['name', 'is_active']);
        if ($plan === null) {
            return Cast::string(__('admin.psites.wz_kh_full_none', ['count' => $usage['count'], 'max' => $usage['max']]));
        }
        $planName = $plan->is_active ? $plan->name : __('admin.customers_plan_legacy', ['plan' => $plan->name]);

        return Cast::string(__('admin.psites.wz_kh_full', ['count' => $usage['count'], 'max' => $usage['max'], 'plan' => $planName]));
    }

    /** The recommended plan on sale, else the first plan on sale. */
    private function defaultPlan(): string
    {
        $plans = app(SiteWizard::class)->plans();
        foreach ($plans as $plan) {
            if ($plan['recommended']) {
                return $plan['key'];
            }
        }

        return $plans[0]['key'] ?? '';
    }

    /** May make a website here: change websites, and name its customer one way or the other. */
    private function canCreate(User $user): bool
    {
        return app(SitePermissions::class)->canManage($user) && ($this->canPick($user) || $this->canNew($user));
    }

    /** May pick a customer that exists: the customer list and its search (platform.tenants.view). */
    private function canPick(User $user): bool
    {
        return app(SitePermissions::class)->canOpenCustomers($user);
    }

    /** May make a new customer, which writes its plan (platform.billing.manage, as «Đổi gói»). */
    private function canNew(User $user): bool
    {
        return app(CustomerPermissions::class)->canChangePlan($user);
    }

    /** «Nhóm … chỉ xem — việc này do Quản trị nền tảng làm.» (the board's manageWhy) */
    private function lockedWhy(User $user): string
    {
        return Cast::string(__('admin.psites.wz_locked_why', ['role' => app(CustomerPermissions::class)->groupName($user)]));
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
