<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\FindTenant;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\HostnameNotPlatformSubdomainException;
use App\Modules\Provisioning\Exceptions\HostnameOwnedByAnotherTenantException;
use App\Modules\Provisioning\Exceptions\HostnamePendingVerificationException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\ContactPhone;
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
 * Seeing the screen needs platform.sites.view: a member without platform.sites.manage sees why they
 * cannot create one. Every later request (each step, each field, through livewire/update, which skips
 * route middleware) needs platform.sites.manage. Every table read here is platform-wide (D6, no RLS).
 *
 * The answers are kept as a draft in the member's session at every change, so leaving midway loses
 * nothing; opening the screen again offers it back («Có bản nháp…»).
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
     * The website just created.
     *
     * @var array{ulid: string, name: string, host: string}|null
     */
    #[Locked]
    public ?array $done = null;

    /** A new customer that a stopped run already created: its retry continues that customer. */
    #[Locked]
    public string $createdCustomer = '';

    public function hydrate(): void
    {
        abort_unless(app(SitePermissions::class)->canManage($this->member()), 403);
    }

    public function mount(): void
    {
        abort_unless(app(SitePermissions::class)->canView(auth()->user()), 403);
        $this->newPlan = $this->defaultPlan();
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
        $this->khMode = $mode === 'new' ? 'new' : 'old';
        $this->save();
    }

    public function pickCustomer(string $ulid): void
    {
        if (Tenant::query()->where('ulid', $ulid)->exists()) {
            $this->kh = $ulid;
            $this->save();
        }
    }

    public function pickPlan(string $key): void
    {
        if (Plan::query()->where('key', $key)->where('is_active', true)->exists()) {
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
            $this->clean();
        }
        $this->draftSeen = true;
    }

    public function dropDraft(): void
    {
        session()->forget(self::DRAFT);
        $this->draftSeen = true;
    }

    /** «Thử lại» after a run stopped: the same answers again (provisioning finishes what it started). */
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
        $this->createdCustomer = '';
        $this->touched = false;
        $this->draftSeen = true;
        $this->dispatch('wz-step');
    }

    public function render(): View
    {
        $user = $this->member();
        $permissions = app(SitePermissions::class);
        $wizard = app(SiteWizard::class);
        $canManage = $permissions->canManage($user);
        $draft = $canManage && ! $this->touched && ! $this->draftSeen && $this->done === null && $this->stopped === null ? $this->draft() : null;

        $data = [
            'canManage' => $canManage,
            'lockedWhy' => $canManage ? '' : $this->lockedWhy($user),
            'draftAt' => $draft['at'] ?? null,
            'base' => SiteWizard::base(),
        ];

        if ($canManage && $this->done === null) {
            $data['wzErr'] = in_array($this->step, $this->tried, true) ? $this->stepErrors($this->step) : [];
            $data['subError'] = trim($this->sub) !== '' || isset($data['wzErr']['sub']) ? $wizard->subError($this->sub) : null;
            $data['plans'] = $wizard->plans();
            $data['types'] = $wizard->types();
            $data['langs'] = SiteWizard::languages();
            $data['customer'] = $this->customer();
            $data['full'] = $data['customer'] === null ? null : $this->fullText($data['customer']);
            $data['planNames'] = Plan::query()->get(['id', 'name', 'is_active'])->keyBy('id');
            $data['customers'] = $this->step === 1 && $this->khMode === 'old' ? $wizard->customers($this->khQ) : [];
            $data['runSteps'] = $this->runSteps();
        }

        $view = view('admin::livewire.platform.sites.create', $data);
        $view->title(__('admin.psites.wz_title'));

        return $view;
    }

    /**
     * Create the website through ProvisionSite. Every answer is checked again first (a draft or a
     * stale page may carry one that no longer holds): the first step with a problem opens with it.
     */
    private function provision(): void
    {
        // a retry finishes what the stopped run started: ProvisionSite itself checks a re-run (same
        // customer, same owner), and its address is now taken by the website being finished
        foreach ($this->stopped === null ? self::CHECKED : [] as $step) {
            if ($this->stepErrors($step) !== []) {
                $this->tried = array_values(array_unique([...$this->tried, $step]));
                $this->stopped = null;
                $this->goStep($step);
                $this->dispatch('wz-invalid');

                return;
            }
        }

        $host = mb_strtolower(trim($this->sub)).'.'.SiteWizard::base();
        $customer = $this->createdCustomer !== ''
            ? Tenant::query()->where('ulid', $this->createdCustomer)->first()
            : ($this->khMode === 'old' ? $this->customer() : null);
        $new = $customer === null && $this->khMode === 'new';
        $email = mb_strtolower(trim($this->email));
        $ownerName = trim($this->ownerName) !== '' ? trim($this->ownerName) : Str::before($email, '@');
        $plan = $new ? Plan::query()->where('key', $this->newPlan)->where('is_active', true)->first(['id']) : null;
        // an address that already has a website before this run is someone else's, unless this run
        // finishes the website a stopped run of this customer started
        $existed = Domain::query()->where('hostname', $host)->exists();

        try {
            $site = app(ProvisionSite::class)->handle(new ProvisionSiteData(
                tenantName: $customer === null ? trim($this->newName) : $customer->name,
                siteName: trim($this->name),
                hostname: $host,
                ownerEmail: $email,
                ownerName: $ownerName,
                defaultLocale: $this->lang,
                locales: [$this->lang],
                tenantId: $customer?->id,
                newTenantName: $new ? trim($this->newName) : null,
                newTenantPlanId: $plan?->id,
                newTenantPhone: $new && trim($this->newPhone) !== '' ? trim($this->newPhone) : null,
            ));
        } catch (Throwable $e) {
            $this->stopAt($host, $new, $existed ? $customer?->id : null, $existed, $e);

            return;
        }

        session()->forget(self::DRAFT);
        $this->done = ['ulid' => $site->ulid, 'name' => $site->name, 'host' => $host];
        $this->stopped = null;
        $this->createdCustomer = '';
        $this->reset(...self::FIELDS);
        $this->newPlan = $this->defaultPlan();
        $this->dispatch('wz-step');
    }

    /**
     * A run that did not finish: how far it got (a new customer, the website with its address) and why,
     * in plain words. A new customer it already created is remembered, so «Thử lại» finishes that
     * customer's website instead of asking for another customer of the same name.
     */
    private function stopAt(string $host, bool $new, ?int $retryTenant, bool $existed, Throwable $e): void
    {
        $hostRefused = $e instanceof HostnameNotPlatformSubdomainException // a reserved label too (a subclass)
            || $e instanceof HostnamePendingVerificationException || $e instanceof HostnameOwnedByAnotherTenantException;
        $site = $hostRefused ? null
            : Domain::query()->where('hostname', $host)->whereNotNull('verified_at')->first(['id', 'site_id'])?->site()->first(['id', 'tenant_id', 'status']);
        // only the website this run (or the stopped run it finishes) created counts as done
        if ($site !== null && $existed && $site->tenant_id !== $retryTenant) {
            $site = null;
        }
        if ($new && $site !== null) {
            $this->createdCustomer = Cast::string(Tenant::query()->whereKey($site->tenant_id)->value('ulid'));
        }
        $first = $new || $this->createdCustomer !== '' ? 1 : 0;
        $done = $site === null ? 0 : $first + 2;

        $message = match (true) {
            $e instanceof SiteLimitReachedException => __('provisioning.sites_limit_reached', ['limit' => $e->limit, 'count' => $e->count]),
            $hostRefused => __('admin.psites.wz_err_sub_taken', ['sub' => Str::before($host, '.')]),
            default => __('admin.psites.wz_run_failed'),
        };
        if (! $e instanceof SiteLimitReachedException && ! $hostRefused) {
            report($e);
        }

        $this->stopped = ['done' => $done, 'message' => Cast::string($message)];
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
        if ($step === 1 && $this->khMode === 'old') {
            $customer = $this->customer();
            if ($customer === null) {
                $errors['kh'] = __('admin.psites.wz_err_kh');
            } else {
                $full = $this->fullText($customer);
                if ($full !== null) {
                    $errors['kh'] = $full;
                }
            }
        }
        if ($step === 1 && $this->khMode === 'new') {
            $name = trim($this->newName);
            if (mb_strlen($name) < 2) {
                $errors['newName'] = __('admin.psites.wz_err_new_name');
            } elseif (mb_strlen($name) > SiteWizard::NAME_MAX) {
                $errors['newName'] = __('admin.psites.wz_err_new_name_long', ['max' => SiteWizard::NAME_MAX]);
            } elseif ($this->createdCustomer === '' && app(FindTenant::class)->namesakes($name) !== '') {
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
            $sub = app(SiteWizard::class)->subError($this->sub);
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
        $labels[] = __('admin.psites.wz_run_domain', ['host' => mb_strtolower(trim($this->sub)).'.'.SiteWizard::base()]);
        $labels[] = __('admin.psites.wz_run_modules');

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

    /** The answers as typed, kept in range: a field the browser sent out of shape falls back. */
    private function clean(): void
    {
        $this->step = min(max(1, $this->step), self::STEPS);
        $this->khMode = $this->khMode === 'new' ? 'new' : 'old';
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
        $at = app(SiteTime::class)->forDisplay(now())?->isoFormat('HH:mm DD/MM') ?? '';
        session()->put(self::DRAFT, ['wz' => $wz, 'at' => $at]);
    }

    /** @return array{wz: array<string, mixed>, at: string}|null */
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

        return ['wz' => $wz, 'at' => Cast::string($draft['at'] ?? '')];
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
