<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\OwnerInvites;
use App\Modules\Rbac\Http\Middleware\EnsureTenantMember;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use LogicException;

/**
 * Tenant admin password reset (token from the emailed link). Uses Laravel's password
 * broker against the global identity; the new password is hashed by the configured
 * PepperedArgon2Id hasher via the model's 'hashed' cast.
 *
 * On a website's host only someone who may enter that website's admin (EnsureTenantMember) can
 * use a link here; anyone else gets the same «link no longer valid» line as a bad token, and the
 * token is left untouched. The platform console (no website) serves every account.
 *
 * A link marked as an invitation (`invite=1`, the set-password link «Tạo website» mails a new owner)
 * is checked by the owner invitation broker (OwnerInvites), whose links live longer; any other by the
 * ordinary reset broker. Each broker accepts only its own tokens, so the mark changes nothing for a
 * link of the other kind but which broker turns it down.
 *
 * The link is checked as soon as the page opens, so a used, expired or wrong one says so before the
 * visitor types a new password. That check only reads the token (never spends it), answers every bad
 * case after the same floor as the submit, and has its own per-IP limit; the submit checks again, as the
 * link may run out in between, and a link it finds dead takes the form away too.
 */
#[Layout('admin::layouts.auth')]
final class ResetPassword extends Component
{
    use FocusesAuthField;
    use SwitchesLocale;

    public string $token = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    /** The link is an owner invitation (read from the link once, never from the browser after). */
    #[Locked]
    public bool $invite = false;

    /**
     * The link held when the page opened: the form shows only then. Set on the server alone; the submit
     * never trusts it and checks the link again.
     */
    #[Locked]
    public bool $linkValid = false;

    public function mount(): void
    {
        // Broken bytes or control characters in either one make no link (and would break the page's
        // own state and the lookup), so they count as missing.
        $this->token = self::clean(Cast::string(request('token')));
        $this->email = self::clean(Cast::string(request('email')));
        $this->invite = Cast::string(request('invite')) === '1';
        $this->linkValid = $this->linkHoldsOnOpen();
    }

    private static function clean(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1 ? $value : '';
    }

    /**
     * A link with no token, no address or an address that is no email (the submit's own rule) carries
     * nothing to look up, so it is refused without a lookup.
     * Any other goes through the per-IP limit and then the same floor as the submit, whatever is wrong
     * with it. Over the limit the link is not looked up and the form shows, as before this check existed:
     * the answer then says nothing about any link, and a visitor behind a busy shared IP is not told
     * that a good link is dead (asking for a new one would spend it). The submit still checks the link,
     * under its own limit.
     */
    private function linkHoldsOnOpen(): bool
    {
        if ($this->token === '' || $this->email === ''
            || validator(['email' => $this->email], ['email' => 'email'])->fails()) {
            return false;
        }

        if (ForgotPassword::tooFast('admin-reset-open-ip-minute:')) {
            return true;
        }

        return (bool) app(Timebox::class)->call(fn (): bool => $this->linkHolds(), ForgotPassword::REPLY_FLOOR_US);
    }

    /** Read only: asks the link's broker whether the token is still there; never spends it. */
    private function linkHolds(): bool
    {
        if (! $this->mayResetHere()) {
            return false;
        }

        $broker = $this->broker();
        $user = $broker->getUser(['email' => $this->email]);

        return $user instanceof CanResetPassword && $broker->tokenExists($user, $this->token);
    }

    /** The owner invitation broker for a link marked as one, the ordinary reset broker otherwise. */
    private function broker(): PasswordBroker
    {
        if ($this->invite) {
            return app(OwnerInvites::class)->broker();
        }

        $broker = Password::broker();
        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('The reset broker is not a token password broker.');
        }

        return $broker;
    }

    public function resetPassword(): mixed
    {
        // First, before the checks: the new password's breach check calls out and holds a worker too.
        if (ForgotPassword::tooFast('admin-reset-ip-minute:')) {
            $this->addError('email', __('auth.too_many_attempts', ['seconds' => RateLimiter::availableIn(ForgotPassword::fastKey('admin-reset-ip-minute:'))]));

            return null;
        }

        // The email shows as "Account" on this page too: name it the same way in its error message.
        $this->validateOrFocus([
            'token' => 'required',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ], ['email' => Str::lower(__('auth.email_label'))]);

        // Every way out below (an unknown address, not a member here, no link or an expired one, a
        // wrong token, a reset done) answers after the same floor, so the reply time tells nobody
        // whether an address has an account, a link waiting or a place on this website.
        return app(Timebox::class)->call(fn (): mixed => $this->attempt(), ForgotPassword::REPLY_FLOOR_US);
    }

    private function attempt(): mixed
    {
        if (! $this->mayResetHere()) {
            $this->linkValid = false;
            $this->addError('email', __('auth.reset_failed'));

            return null;
        }

        $status = $this->broker()->reset(
            [
                'email' => $this->email,
                'password' => $this->password,
                'password_confirmation' => $this->password_confirmation,
                'token' => $this->token,
            ],
            function (CanResetPassword $user, string $password): void {
                if ($user instanceof User) {
                    $user->forceFill(['password' => $password])->save();

                    // Security-sensitive event — parity with login/OTP/2FA, which all audit.
                    Audit::record('auth.password.reset', [
                        'actor_id' => $user->getAuthIdentifier(),
                        'actor_label' => $user->email,
                    ]);
                }
            },
        );

        if ($status === Password::PASSWORD_RESET) {
            session()->flash('status', __('auth.reset_done'));

            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }

        // The link did not hold (used, run out or wrong since the page opened): no form to fill in again.
        $this->linkValid = false;
        $this->addError('email', __('auth.reset_failed'));

        return null;
    }

    /** No website (the platform console) serves every account; a website only its members. */
    private function mayResetHere(): bool
    {
        if (! app(CurrentSite::class)->hasId()) {
            return true;
        }

        $user = Password::broker()->getUser(['email' => $this->email]);

        return ! $user instanceof User || app(EnsureTenantMember::class)->admits($user);
    }

    public function render(): View
    {
        $view = view('admin::livewire.reset-password');
        $view->title(__('auth.reset_title'));

        return $view;
    }
}
