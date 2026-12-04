<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * System-wide login security — one control today: whether the Cloudflare Turnstile challenge is
 * enforced on the login form (every tenant admin + the platform console). Platform-only, super_admin
 * surface ("the highest admin"); the toggle lets an operator turn an already-configured challenge
 * off/on without a redeploy (e.g. if a Cloudflare hostname mis-config is locking people out). The CF
 * keys still gate rendering — this only flips the enforce switch. Guarded server-side in boot() AND
 * save() (the livewire/update endpoint bypasses route middleware; never trust the client-hydrated prop).
 */
#[Layout('admin::layouts.platform')]
final class LoginSecuritySettings extends Component
{
    use ConsoleOnly;
    use TracksSavedState;

    public bool $turnstileLogin = true;

    public function boot(): void
    {
        abort_unless($this->isSuperAdmin(), 403);
    }

    public function mount(): void
    {
        $this->load();
    }

    /** Saves the switch; false when nothing differed (no write, no audit entry) or nothing was saved. */
    public function save(): bool
    {
        abort_unless($this->isSuperAdmin(), 403);
        $this->validate(['turnstileLogin' => ['required', 'boolean']]);
        if ($this->unsavedCount() === 0) {
            return false;
        }

        $security = app(PlatformSettings::class)->get(LoginTurnstile::GROUP) ?? [];
        $security[LoginTurnstile::KEY] = $this->turnstileLogin;
        app(PlatformSettings::class)->put(LoginTurnstile::GROUP, 'config', $security);

        // Disabling the bot challenge is system-wide (every tenant admin + the console) — leave a trail
        // of who flipped it and to what, since the login flow itself can't audit an absent challenge.
        Audit::record('platform.security.turnstile_login', [
            'actor_id' => auth()->id(),
            'meta' => ['enabled' => $this->turnstileLogin],
        ]);

        $this->rememberSaved();
        session()->flash('status', __('admin.saved'));

        return true;
    }

    /** Back to the saved switch (the save bar's "Bỏ thay đổi"). */
    public function resetChanges(): void
    {
        abort_unless($this->isSuperAdmin(), 403);
        $this->load();
        $this->resetErrorBag();
    }

    public function render(): View
    {
        $view = view('admin::livewire.login-security-settings', ['changes' => $this->unsavedCount()]);
        $view->title(__('admin.settings_login_security'));

        return $view;
    }

    /** @return array{turnstileLogin: bool} */
    protected function trackedState(): array
    {
        return ['turnstileLogin' => $this->turnstileLogin];
    }

    /** The saved switch, and the save bar's baseline with it. */
    private function load(): void
    {
        $this->turnstileLogin = LoginTurnstile::enabled();
        $this->rememberSaved();
    }

    private function isSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user !== null && app(PlatformAccess::class)->isSuperAdmin($user);
    }
}
