<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Staff;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Actions\AcceptPlatformInvitation;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The page an invitation to the platform's staff links to, on the console's host, in the sign-in
 * frame. It offers one road: join (signed in as the invited address, or signed out when that address
 * has an account), sign out first (signed in as someone else), or make the account. Nobody is signed
 * in here: the person goes on to the console's own sign-in and its second step. That sign-in refuses
 * anyone not on the staff yet, so «sign in first», as on a website's page, would lead nowhere.
 *
 * The link is looked up before anything else, so an unknown, used, withdrawn or expired one never
 * waits for the staff lock. Whatever would refuse the person afterwards (an account of a website, of
 * the staff or with an unconfirmed address, a sender who lost the right) is told at once too; the
 * action asks again under the lock.
 */
#[Layout('admin::layouts.auth')]
final class Accept extends Component
{
    use ConsoleOnly;
    use FocusesAuthField;
    use SwitchesLocale;

    #[Locked]
    public string $token = '';

    public string $name = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function boot(): void
    {
        app(SupportSession::class)->forbid();   // never on someone's behalf
    }

    public function mount(string $token): void
    {
        $this->token = $token;
        try {
            $this->name = app(AcceptPlatformInvitation::class)->find($token)->name ?? '';
        } catch (PlatformStaffRejectedException) {
            // the page says why
        }
    }

    public function join(): mixed
    {
        $user = Auth::user();
        if ($user instanceof User) {
            return $this->answered(fn (AcceptPlatformInvitation $accept) => $accept->asSignedInUser($this->token, $user))
                ? $this->redirectRoute('platform.dashboard', navigate: false)
                : null;
        }

        return $this->answered(fn (AcceptPlatformInvitation $accept) => $accept->forExistingAccount($this->token))
            ? $this->toSignIn('staff.accept_joined')
            : null;
    }

    public function createAccount(): mixed
    {
        // First, before the checks: the new password's breach check calls out and holds a worker.
        if (ForgotPassword::tooFast('admin-invite-ip-minute:')) {
            $this->resetErrorBag();   // what the last send said of the password may not hold for this one
            $this->addError('invitation', __('auth.too_many_attempts', ['seconds' => RateLimiter::availableIn(ForgotPassword::fastKey('admin-invite-ip-minute:'))]));

            return null;
        }

        // the link is looked up first: one that no longer holds is said before a password is looked at
        $made = $this->answered(function (AcceptPlatformInvitation $accept): void {
            $this->validateOrFocus([
                'name' => ['required', 'string', 'max:120'],
                'password' => ['required', 'confirmed', PasswordRule::defaults()],
            ]);
            $accept->withNewAccount($this->token, $this->name, $this->password);
        });
        $this->reset('password', 'password_confirmation');
        if (! $made) {
            return null;
        }

        return $this->toSignIn('staff.accept_created');
    }

    private function toSignIn(string $said): mixed
    {
        session()->flash('status', __($said));

        return $this->redirectRoute('platform.login', navigate: false);
    }

    public function render(): View
    {
        $view = view('admin::livewire.platform.staff.accept', $this->viewData());
        $view->title(__('staff.accept_title'));

        return $view;
    }

    /** @param  Closure(AcceptPlatformInvitation): mixed  $answer */
    private function answered(Closure $answer): bool
    {
        $accept = app(AcceptPlatformInvitation::class);
        try {
            $accept->find($this->token);
            $answer($accept);

            return true;
        } catch (PlatformStaffRejectedException $e) {
            $this->addError('invitation', PlatformStaffWords::refused($e->reason));

            return false;
        }
    }

    /** @return array<string, mixed> */
    private function viewData(): array
    {
        $accept = app(AcceptPlatformInvitation::class);
        try {
            $invitation = $accept->find($this->token);
        } catch (PlatformStaffRejectedException $e) {
            return ['mode' => 'closed', 'closed' => PlatformStaffWords::refused($e->reason)];
        }

        $user = Auth::user();
        $isInvited = $user instanceof User && Str::lower($user->email) === Str::lower($invitation->email);
        $account = $isInvited ? $user : User::query()->where('email', $invitation->email)->first();
        $roster = app(PlatformStaffRoster::class);
        $refused = match (true) {
            $account !== null && $roster->roleOf($account) !== null => 'already_staff',
            $account !== null && $roster->belongsToWebsite($account) => 'website_account',
            $account !== null && ! $isInvited && ! $account->hasVerifiedEmail() => 'unconfirmed',
            ! $accept->inviterMayStill($invitation) => 'no_longer_valid',
            default => null,
        };
        if ($refused !== null) {
            return ['mode' => 'closed', 'closed' => PlatformStaffWords::refused($refused)];
        }

        return [
            'mode' => match (true) {
                $isInvited => 'join',
                $user instanceof User => 'wrong_account',
                $account !== null => 'join',
                default => 'create',
            },
            'email' => $invitation->email,
            'group' => PlatformStaffWords::group($invitation->role),
            'inviter' => $invitation->inviter()->value('name'),
            'signInAfter' => $user === null,
            'signedInAs' => $user instanceof User ? $user->email : null,
        ];
    }
}
