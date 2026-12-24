<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * System-wide login security — two controls. Whether platform staff may sign in to the console with a
 * passkey instead of the password (PasskeyFirstSwitch; on asks first, as on a website's page), and whether the Cloudflare Turnstile challenge is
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

    /** The passkey switch as drafted; changed only through togglePasskey() and allowPasskey(). */
    #[Locked]
    public bool $passkeyOn = false;

    /** The passkey switch as saved: its chip follows it. */
    #[Locked]
    public bool $passkeySavedOn = false;

    /** The question before the passkey switch goes on is open (entangled: closing it sets it back). */
    public bool $askPasskey = false;

    public function boot(): void
    {
        abort_unless($this->isSuperAdmin(), 403);
    }

    public function mount(): void
    {
        $this->load();
    }

    /** Off at once; on asks first. */
    public function togglePasskey(): void
    {
        abort_unless($this->isSuperAdmin(), 403);
        $this->askPasskey = ! $this->passkeyOn;
        $this->passkeyOn = false;
    }

    /** The dialog's «Cho phép»: the drafted switch goes on, for the save bar to save. */
    public function allowPasskey(): void
    {
        abort_unless($this->isSuperAdmin(), 403);
        $this->passkeyOn = true;
        $this->askPasskey = false;
    }

    /** Saves the switches that changed; false when nothing differed (no write, no audit entry) or nothing was saved. */
    public function save(): bool
    {
        abort_unless($this->isSuperAdmin(), 403);
        $this->validate(['turnstileLogin' => ['required', 'boolean']]);
        $changed = $this->unsavedFields();
        if ($changed === []) {
            return false;
        }
        if (in_array('passkeyOn', $changed, true)) {
            $user = auth()->user();
            abort_unless($user instanceof User, 403);
            app(PasskeyFirstSwitch::class)->setConsole($user, $this->passkeyOn);
        }
        if (in_array('turnstileLogin', $changed, true)) {
            $this->saveTurnstile();
        }

        $this->load();
        session()->flash('status', __('admin.saved'));

        return true;
    }

    private function saveTurnstile(): void
    {
        $security = app(PlatformSettings::class)->get(LoginTurnstile::GROUP) ?? [];
        $security[LoginTurnstile::KEY] = $this->turnstileLogin;
        app(PlatformSettings::class)->put(LoginTurnstile::GROUP, 'config', $security);

        // Disabling the bot challenge is system-wide (every tenant admin + the console) — leave a trail
        // of who flipped it and to what, since the login flow itself can't audit an absent challenge.
        Audit::record('platform.security.turnstile_login', [
            'actor_id' => auth()->id(),
            'meta' => ['enabled' => $this->turnstileLogin],
        ]);
    }

    /** Back to the saved switches (the save bar's "Bỏ thay đổi"). */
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

    /** @return array{turnstileLogin: bool, passkeyOn: bool} */
    protected function trackedState(): array
    {
        return ['turnstileLogin' => $this->turnstileLogin, 'passkeyOn' => $this->passkeyOn];
    }

    /** The saved switches, and the save bar's baseline with it. */
    private function load(): void
    {
        $this->turnstileLogin = LoginTurnstile::enabled();
        $this->passkeyOn = $this->passkeySavedOn = app(PasskeyFirstSwitch::class)->onConsole();
        $this->askPasskey = false;
        $this->rememberSaved();
    }

    private function isSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user !== null && app(PlatformAccess::class)->isSuperAdmin($user);
    }
}
