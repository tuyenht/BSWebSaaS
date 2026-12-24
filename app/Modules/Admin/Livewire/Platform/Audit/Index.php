<?php

namespace App\Modules\Admin\Livewire\Platform\Audit;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\ShowsAuditLog;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Models\Site;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Operator Audit log (platform plane, read-only). `audit_logs` is GLOBAL (D6 — no RLS; nullable
 * site_id for context) so operators get cross-site visibility directly. Gated by platform.audit.view,
 * re-checked in boot() on every request, actions included.
 *
 * The list, its filters, pages and details are ShowsAuditLog's, shared with a website's own log; the
 * Website filter and column are only here, and the Website choices are searched by name.
 *
 * The search, the filters and the order are an AuditLogFilter, shared with the download.
 *
 * The head's main button «Tải về bảng tính (CSV)» downloads the rows the search and filters select,
 * in the order shown (AuditExportController); it stays, locked with why, when there is no row or
 * during a support session. The platform super-admin also gets "Dọn nhật ký" in the head's ⋮
 * (CleanupDialog, which checks that again on every request); a month deleted there brings the list
 * back to its first page, where its own row is.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;
    use ShowsAuditLog;

    public const int SITE_CHOICES = 20;

    /** The value of the "Nền tảng" choice under Website: rows with no website. */
    public const string NO_SITE = AuditLogFilter::NO_SITE;

    /** @var list<string> site ulids, or NO_SITE */
    #[Url]
    public array $sites = [];

    /** What the Website filter section is searching for. */
    public string $siteQuery = '';

    public function boot(): void
    {
        abort_unless(AuditLogFilter::mayRead(auth()->user()), 403);
    }

    public function removeSite(string $site): void
    {
        $this->sites = array_values(array_diff($this->sites, [$site]));
        $this->firstPage();
    }

    #[On('audit-month-deleted')]
    public function monthDeleted(): void
    {
        $this->open = '';
        $this->firstPage();
    }

    public function render(): View
    {
        return $this->screen();
    }

    protected function filter(): AuditLogFilter
    {
        return AuditLogFilter::of($this->q, $this->groups, $this->sites, $this->people, $this->when, $this->from, $this->to, $this->support, $this->session, $this->sort);
    }

    protected function bounded(Closure $read): mixed
    {
        return app(BoundedRead::class)->run($read);
    }

    protected function onSite(): bool
    {
        return false;
    }

    protected function screenTitle(): string
    {
        return Cast::string(__('admin.platform_audit'));
    }

    protected function exportUrl(): string
    {
        return route('platform.audit.export', $this->filter()->toQuery());
    }

    protected function peopleNamed(array $ids): Collection
    {
        return User::query()
            ->where(fn (Builder $w) => $w->whereIn('id', $ids)->orWhereIn('ulid', $this->people))
            ->get(['id', 'ulid', 'name', 'email'])
            // an account with no name goes by its email, whatever words a row keeps for the website's log
            ->each(fn (User $user) => trim($user->name) === '' ? $user->name = $user->email : null);
    }

    protected function sitesChosen(): bool
    {
        return $this->sites !== [];
    }

    protected function clearSites(): void
    {
        $this->sites = [];
        $this->siteQuery = '';
    }

    protected function cleanSites(AuditLogFilter $filter): void
    {
        $this->sites = $filter->sites;
        $this->siteQuery = mb_substr($this->siteQuery, 0, AuditLogFilter::SEARCH_MAX);
    }

    /**
     * @param  Collection<int, AuditLog>  $rows
     * @return array<int, string>
     */
    protected function siteNames(Collection $rows, ?AuditLog $open): array
    {
        $siteIds = [];
        foreach ([...$rows, ...($open === null ? [] : [$open])] as $row) {
            if ($row->site_id !== null) {
                $siteIds[$row->site_id] = true;
            }
        }
        $siteNames = [];
        foreach (Site::query()->whereIn('id', array_keys($siteIds))->get(['id', 'name']) as $site) {
            $siteNames[Cast::int($site->getKey())] = Cast::string($site->getAttribute('name'));
        }

        return $siteNames;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function siteChoices(): array
    {
        $needle = VietnameseFold::text(trim($this->siteQuery));
        $sites = Site::query()
            ->when($needle !== '', fn (Builder $w) => $w->whereRaw(VietnameseFold::sql('name').' LIKE ?', [VietnameseFold::like($needle)]))
            ->orderBy('name')->orderBy('id')->limit(self::SITE_CHOICES)
            ->get(['ulid', 'name']);
        $chosen = array_values(array_diff($this->sites, [self::NO_SITE]));
        $missing = array_diff($chosen, Cast::strings($sites->pluck('ulid')->all()));
        if ($missing !== []) {
            $sites = $sites->concat(Site::query()->whereIn('ulid', $missing)->get(['ulid', 'name']));
        }

        $choices = [['value' => self::NO_SITE, 'label' => __('admin.audit.no_site')]];
        foreach ($sites as $site) {
            $choices[] = ['value' => Cast::string($site->getAttribute('ulid')), 'label' => Cast::string($site->getAttribute('name'))];
        }

        return $choices;
    }

    protected function canPurge(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(PlatformAccess::class)->isSuperAdmin($user);
    }
}
