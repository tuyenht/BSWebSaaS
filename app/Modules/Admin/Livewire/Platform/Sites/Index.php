<?php

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Eloquent\Model;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Operator Site directory (platform plane, read-only). `sites`/`domains` are GLOBAL (D6 — no RLS)
 * so they are queried directly without tenant context. Gated by platform.sites.view; re-checked
 * in boot() (livewire/update bypasses route middleware). Eager-loads domain/tenant/site_type so
 * the list never N+1s.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $status = '';

    /**
     * Every later request (each search or filter change, through livewire/update, which skips route
     * middleware) is refused to a member who may not see websites. The first one draws them the
     * no-permission card instead (render), from the same decision: no website is read for them.
     */
    public function hydrate(): void
    {
        abort_unless($this->mayView(), 403);
    }

    private function mayView(): bool
    {
        $user = auth()->user();
        $platform = app(PlatformAccess::class);

        return $user instanceof User && ($platform->isSuperAdmin($user) || $platform->can($user, 'platform.sites.view'));
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        if (! $this->mayView()) {
            $user = auth()->user();
            $role = $user instanceof User ? app(PlatformAccess::class)->onPlatform(fn (): ?Model => $user->roles()->orderByDesc('level')->first(['roles.name', 'roles.is_system'])) : null;
            $view = view('admin::livewire.noperm', [
                'title' => __('admin.platform_sites'),
                'heading' => __('admin.state.sites_title'),
                'text' => $role !== null ? __('admin.state.sites_text', ['role' => RoleLabel::forName(Cast::string($role->getAttribute('name')), (bool) $role->getAttribute('is_system'))]) : __('admin.state.sites_text_plain'),
                'align' => 'start',
                'back' => false,
            ]);
            $view->title(__('admin.platform_sites'));

            return $view;
        }

        $query = Site::query()->with(['domains', 'tenant', 'siteType']);

        $term = trim($this->search);
        if ($term !== '') {
            // accents and case are ignored; written as the trigram index on sites.name is, so it can serve the search
            $query->whereRaw(VietnameseFold::sql('name').' like ?', [VietnameseFold::like(VietnameseFold::text($term))]);
        }

        if ($this->status !== '') {
            $query->where('status', $this->status);
        }

        $sites = $query->orderBy('id')->paginate(20);

        $view = view('admin::livewire.platform.sites.index', ['sites' => $sites]);
        $view->title(__('admin.platform_sites'));

        return $view;
    }
}
