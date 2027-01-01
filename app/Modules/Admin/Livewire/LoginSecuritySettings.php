<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SignInRules;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * System-wide login security. Whether platform staff may sign in to the console with a
 * passkey instead of the password (PasskeyFirstSwitch; on asks first, as on a website's page), and whether the Cloudflare Turnstile challenge is
 * enforced on the login form (every tenant admin + the platform console). Platform-only, super_admin
 * surface ("the highest admin"); the toggle lets an operator turn an already-configured challenge
 * off/on without a redeploy (e.g. if a Cloudflare hostname mis-config is locking people out). The CF
 * keys still gate rendering — this only flips the enforce switch. And three numbers (SignInRules): how long
 * a new password is at least, how many wrong tries are allowed before the next one waits, and after how
 * many minutes without use a signed-in session ends. Guarded
 * server-side in boot() AND save() (the livewire/update endpoint bypasses route middleware; never trust the
 * client-hydrated prop).
 */
#[Layout('admin::layouts.platform')]
final class LoginSecuritySettings extends Component
{
    use ConsoleOnly;
    use TracksSavedState;

    /** @var array<string, string> field => the number of SignInRules it holds */
    private const array NUMBERS = ['passwordMin' => SignInRules::PASSWORD_MIN, 'tries' => SignInRules::TRIES, 'idleMinutes' => SignInRules::IDLE_MINUTES];

    public bool $turnstileLogin = true;

    /** The passkey switch as drafted; changed only through togglePasskey() and allowPasskey(). */
    #[Locked]
    public bool $passkeyOn = false;

    /** The passkey switch as saved: its chip follows it. */
    #[Locked]
    public bool $passkeySavedOn = false;

    /** The question before the passkey switch goes on is open (entangled: closing it sets it back). */
    public bool $askPasskey = false;

    /** The three numbers as typed: anything the browser sends, checked on save. */
    public mixed $passwordMin = null;

    public mixed $tries = null;

    public mixed $idleMinutes = null;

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

    /** A number is checked as its field is left, so its error goes once it is right. */
    public function updated(string $property): void
    {
        if (isset(self::NUMBERS[$property])) {
            $this->validateOnly($property, $this->numberRules(), $this->numberMessages());
        }
    }

    /** Saves what changed; false when nothing differed (no write, no audit entry) or nothing was saved. */
    public function save(): bool
    {
        abort_unless($this->isSuperAdmin(), 403);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $this->validate(['turnstileLogin' => ['required', 'boolean'], ...$this->numberRules()], $this->numberMessages());
        $changed = $this->unsavedFields();
        if ($changed === []) {
            return false;
        }
        if (in_array('passkeyOn', $changed, true)) {
            app(PasskeyFirstSwitch::class)->setConsole($user, $this->passkeyOn);
        }
        if (in_array('turnstileLogin', $changed, true)) {
            $this->saveTurnstile();
        }
        // only the numbers changed here: the others may have been changed in another tab meanwhile
        $numbers = [];
        if (in_array('passwordMin', $changed, true)) {
            $numbers[SignInRules::PASSWORD_MIN] = Cast::int(self::number($this->passwordMin));
        }
        if (in_array('tries', $changed, true)) {
            $numbers[SignInRules::TRIES] = Cast::int(self::number($this->tries));
        }
        if (in_array('idleMinutes', $changed, true)) {
            $numbers[SignInRules::IDLE_MINUTES] = Cast::int(self::number($this->idleMinutes));
        }
        if ($numbers !== []) {
            app(SignInRules::class)->change($user, $numbers);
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

    /** @return array<string, list<string>> */
    private function numberRules(): array
    {
        $rules = [];
        foreach (self::NUMBERS as $property => $key) {
            $range = SignInRules::RANGES[$key];
            $rules[$property] = ['bail', 'required', 'integer', 'between:'.$range['min'].','.$range['max']];
        }

        return $rules;
    }

    /** @return array<string, string> one sentence per field, whatever is wrong with the number */
    private function numberMessages(): array
    {
        $messages = [];
        foreach (self::NUMBERS as $property => $key) {
            $range = SignInRules::RANGES[$key];
            $said = Cast::string(__('admin.sign_in_rules.error', ['min' => $range['min'], 'max' => $range['max']]));
            foreach (['required', 'integer', 'between'] as $rule) {
                $messages[$property.'.'.$rule] = $said;
            }
        }

        return $messages;
    }

    /** The whole number in $typed, read as the `integer` rule reads it; null when there is none. */
    private static function number(mixed $typed): ?int
    {
        $number = filter_var($typed, FILTER_VALIDATE_INT);

        return is_int($number) ? $number : null;
    }

    /** Back to the saved values (the save bar's "Bỏ thay đổi"). */
    public function resetChanges(): void
    {
        abort_unless($this->isSuperAdmin(), 403);
        $this->load();
        $this->resetErrorBag();
    }

    public function render(): View
    {
        ['password_min' => $length, 'tries' => $tries, 'idle_minutes' => $idle] = SignInRules::RANGES;
        $view = view('admin::livewire.login-security-settings', [
            'changes' => $this->unsavedCount(),
            'numbers' => [
                ['passwordMin', 'ls-pw-min', __('admin.sign_in_rules.password_min'), __('admin.sign_in_rules.password_unit'), __('admin.sign_in_rules.password_hint', ['min' => $length['min'], 'max' => $length['max']]), $length],
                ['tries', 'ls-tries', __('admin.sign_in_rules.tries'), __('admin.sign_in_rules.tries_unit'), __('admin.sign_in_rules.tries_hint', ['min' => $tries['min'], 'max' => $tries['max']]), $tries],
                ['idleMinutes', 'ls-idle', __('admin.sign_in_rules.idle'), __('admin.sign_in_rules.idle_unit'), __('admin.sign_in_rules.idle_hint', ['min' => $idle['min'], 'max' => $idle['max']]), $idle],
            ],
        ]);
        $view->title(__('admin.settings_login_security'));

        return $view;
    }

    /** @return array<string, mixed> */
    protected function trackedState(): array
    {
        return [
            'turnstileLogin' => $this->turnstileLogin,
            'passkeyOn' => $this->passkeyOn,
            // "12" typed equals the 12 saved; what is no whole number is always one change
            'passwordMin' => self::number($this->passwordMin) ?? 'none',
            'tries' => self::number($this->tries) ?? 'none',
            'idleMinutes' => self::number($this->idleMinutes) ?? 'none',
        ];
    }

    /** @return array<string, list<string>> */
    protected function storedFields(): array
    {
        return [
            'turnstileLogin' => ['turnstileLogin'],
            'passkeyOn' => ['passkeyOn', 'passkeySavedOn'],
            'passwordMin' => ['passwordMin'],
            'tries' => ['tries'],
            'idleMinutes' => ['idleMinutes'],
        ];
    }

    protected function loadStored(): void
    {
        $this->load();
    }

    /** The saved values, and the save bar's baseline with them. */
    private function load(): void
    {
        $this->turnstileLogin = LoginTurnstile::enabled();
        $this->passkeyOn = $this->passkeySavedOn = app(PasskeyFirstSwitch::class)->onConsole();
        ['password_min' => $this->passwordMin, 'tries' => $this->tries, 'idle_minutes' => $this->idleMinutes] = app(SignInRules::class)->all();
        $this->askPasskey = false;
        $this->rememberSaved();
    }

    private function isSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user !== null && app(PlatformAccess::class)->isSuperAdmin($user);
    }
}
