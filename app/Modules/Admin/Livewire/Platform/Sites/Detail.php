<?php

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Billing\Actions\SuspendSite;
use App\Modules\Billing\Support\PauseReason;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\WebsiteConnections;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\TenantContextMismatch;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * One website on the platform (design 04, detail): its name, status and address, then the tabs
 * «Tổng quan» (what it is, its customer and the customer's plan), «Tên miền» (the console's domain
 * screen, drawn inside the tab), «Tính năng» (what the website gets of each feature and its own
 * values over the plan, Features inside the tab) and «Quy trình duyệt» (the approval-workflow switchboard, drawn
 * inside the tab; it enters the website's own context for its rows). Addressed by ulid (D2): the component keeps only the ulid and reads
 * the website on each render. Gated by platform.sites.view, re-checked in boot() (livewire/update
 * skips the route middleware). `sites`, `tenants`, `plans`, `site_types` and `domains` are
 * platform-wide tables (D6): no tenant context is entered.
 *
 * A paused free trial says since when and why, with «Mở lại» (ReopenDialog) for who may change websites; a suspended
 * one says the reason staff gave (StatusDialog).
 * «Tổng quan» also says how many outside applications (Claude Code) are connected to it, which ConnectionsDialog
 * lists and stops; Mcp counts them in the website's own context.
 *
 * An unknown ulid answers 404 with the design's "not found" card inside the console.
 */
#[Layout('admin::layouts.platform')]
final class Detail extends Component
{
    use ConsoleOnly;

    public const array TABS = ['tong-quan', 'ten-mien', 'tinh-nang', 'quy-trinh'];

    #[Locked]
    public string $ulid = '';

    #[Url(except: 'tong-quan')]
    public string $tab = 'tong-quan';

    public function boot(): void
    {
        abort_unless(app(SitePermissions::class)->canView(auth()->user()), 403);
    }

    public function mount(string $ulid): void
    {
        if (! Site::query()->where('ulid', $ulid)->exists()) {
            throw new HttpResponseException(response()->view('admin::layouts.platform', [
                'slot' => new HtmlString(view('admin::livewire.platform.sites.missing')->render()),
                'title' => __('admin.psites.notfound_title'),
            ], 404));
        }
        $this->ulid = $ulid;
        $this->clean();
    }

    /** The embedded «Tên miền» tab changed a name: the render reads the site again, header included. */
    #[On('site-domains-changed')]
    public function domainsChanged(): void {}

    /**
     * A dialog changed the website's status, or found it changed (ReopenDialog, StatusDialog): the render reads
     * it again. The button goes with its alert, so the focus goes to the website's name.
     */
    #[On(ReopenDialog::CHANGED)]
    public function siteChanged(): void
    {
        $this->js("if (! document.activeElement || document.activeElement === document.body) document.getElementById('ws-title')?.focus()");
    }

    /** A connection was stopped (ConnectionsDialog): the render counts them again. */
    #[On(ConnectionsDialog::CHANGED)]
    public function connectionsChanged(): void {}

    public function updatedTab(): void
    {
        $this->clean();
    }

    public function render(): View
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $this->clean();
        $permissions = app(SitePermissions::class);

        $site = Site::query()
            ->where('ulid', $this->ulid)
            ->select(['id', 'ulid', 'code', 'tenant_id', 'plan_id', 'site_type_id', 'name', 'status', 'last_admin_seen_at', 'created_at'])
            ->with([
                'tenant' => fn (BelongsTo $q) => $q->withTrashed()->select(['id', 'ulid', 'name', 'plan_id']),
                'siteType' => fn (BelongsTo $q) => $q->select(['id', 'key', 'label']),
                'domains' => fn (HasMany $q) => $q->select(SiteDirectory::DOMAIN_COLUMNS)->orderBy('id'),
            ])
            ->firstOrFail();
        // the plan the website carries, else (not backfilled yet) its customer's: what Entitlement reads
        $planId = $site->plan_id ?? $site->tenant?->plan_id;
        $plan = $planId === null ? null : Plan::query()->whereKey($planId)->first(['id', 'name', 'is_active']);

        // when and why it was paused, read only for a paused website
        $pause = $site->status === 'paused' ? app(PauseReason::class)->latest(Cast::int($site->getKey())) : null;

        $notes = $permissions->viewOnlyNotes($user);
        $view = view('admin::livewire.platform.sites.detail', [
            'site' => $site,
            'plan' => $plan,
            'host' => SiteDirectory::shownHost($site),
            'served' => SiteDirectory::servedHost($site),
            'typeName' => SiteDirectory::typeName($site->siteType),
            'siteTime' => app(SiteTime::class),
            'canOpenCustomers' => $permissions->canOpenCustomers($user),
            'canImpersonate' => $permissions->canImpersonate($user),
            'roleStrip' => $notes['strip'],
            'pause' => $pause,
            'lastVisit' => $pause === null ? null : app(PauseReason::class)
                ->visitBefore($pause, Cast::int($site->getKey()), Cast::int($site->tenant_id), $site->last_admin_seen_at),
            'suspendReason' => $site->status === 'suspended' ? $this->suspendReason(Cast::int($site->getKey())) : null,
            // the lock on «Tạm ngưng website» and «Mở lại» (the board's manageWhy); an archived website has neither
            'manageLock' => $site->status === 'archived' ? null : $notes['lock'],
            'canManage' => $permissions->canManage($user),
            'connections' => $this->tab === 'tong-quan' ? $this->connections(Cast::int($site->getKey())) : null,
        ]);
        $view->title($site->name);

        return $view;
    }

    /** Why staff suspended it, as the end of a sentence; null when nothing on record says so. */
    private function suspendReason(int $siteId): ?string
    {
        $reason = rtrim((string) app(SuspendSite::class)->reasonOf($siteId), " .\n");

        return $reason === '' ? null : $reason;
    }

    /** How many applications are connected to the website; false when that could not be read, null when there is no card for it. */
    private function connections(int $siteId): int|false|null
    {
        try {
            return app(WebsiteConnections::class)->openCount($siteId);
        } catch (TenantContextMismatch $e) {
            throw $e;   // nothing may go on after it
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The tab comes from the browser: keep only one the screen draws. */
    private function clean(): void
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'tong-quan';
    }
}
