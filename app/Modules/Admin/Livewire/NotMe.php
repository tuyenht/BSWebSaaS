<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Livewire\Concerns\WithdrawsSentInvitations;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Admin\Support\SentInvitations;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SignInPages;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * The page behind «Không phải tôi» in the notice an earlier sign-in address gets when the account's
 * email changed. Nobody needs to be signed in: the token of the link is the only right used, and the
 * page speaks of nothing but that one change.
 *
 * Opening the link only reads (mail programs open links by themselves); the button alone takes the
 * account back (EmailChangeReversals::use()). When the address went back, the member goes on to the
 * reset page with the reset token that step made, and sets a new password there like after any reset
 * link; someone who is no longer a member of this website is told to do that on one they belong to, as
 * the reset page here would refuse them. When the address could not go back, the page sends them to
 * support. A wrong, used or late link, on opening or on the press, is one and the same answer: the account
 * may be back already, so «Quên mật khẩu» with the earlier address comes first and support second. Where
 * this website's sign-in pages do not open (SignInPages), it says why and what to do instead, and no link leads there.
 *
 * Whatever sign-in the browser still holds, stale or good, stops neither the page nor its updates
 * (AccountRecoveryPages). It ends with the press that takes the account back, whoever is signed in, so the
 * password is set in a clean browser; opening the page, «Đúng là tôi đổi» and a dead link leave it alone.
 *
 * That press also lets this browser withdraw the invitations the account sent around the change, for a
 * short while (SentInvitations): below the new password on the reset page, or here where the page stays
 * (the address could not go back, or the person is no longer a member of this website; the account's other
 * websites are listed either way). For that while, and in that browser alone, reloading the page shows the
 * same again with what still waits, though the link is used: the list may be longer than one page holds.
 */
#[Layout('admin::layouts.auth')]
final class NotMe extends Component
{
    use FocusesAuthField;
    use SwitchesLocale;
    use WithdrawsSentInvitations;

    /** Session key: the SHA-256 of the reset token made as the account was taken back, whose page says so. */
    public const string TAKEN_BACK = 'account-taken-back';

    private const string LIMITER = 'admin-not-me-ip-minute:';

    /** From the link, read once on opening. */
    #[Locked]
    public string $token = '';

    /** ask · kept · set_elsewhere · address_taken · staff_without_app · dead */
    #[Locked]
    public string $state = 'dead';

    /** The change the link is about, as the page shows it: both addresses masked, the time as the site writes it. */
    #[Locked]
    public string $oldAddress = '';

    #[Locked]
    public string $newAddress = '';

    #[Locked]
    public string $changedAt = '';

    public function mount(): void
    {
        $token = Cast::string(request('token'));
        // what issue() hands out; anything else is no link and is not looked up
        $change = preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 ? app(EmailChangeReversals::class)->find($token) : null;
        if ($change !== null) {
            $this->token = $token;
            $this->state = 'ask';
            $this->oldAddress = ResetPassword::masked($change->old_email);
            $this->newAddress = ResetPassword::masked($change->new_email);
            $this->changedAt = app(SiteTime::class)->forDisplay($change->changed_at)?->format('H:i d/m/Y') ?? '';
        } else {
            $this->showAgain($token);
        }
        // a screen reader hears what this page is before anything else
        $this->focusField('rp-h');
    }

    /** The page the press on this very link left in this browser, while it may still withdraw invitations. */
    private function showAgain(string $token): void
    {
        $page = app(SentInvitations::class)->page();
        if (! hash_equals(Cast::string($page['link'] ?? null), hash('sha256', $token))) {
            return;
        }
        $this->state = Cast::string($page['state'] ?? null);
        $this->oldAddress = Cast::string($page['old'] ?? null);
        $this->listInvitations();
    }

    /** «Chặn và lấy lại tài khoản». */
    public function block(): mixed
    {
        // no token any more: a second press while the browser is on its way to the reset page
        if ($this->state !== 'ask' || $this->token === '') {
            return null;
        }
        if (ForgotPassword::tooFast(self::LIMITER)) {
            $this->addError('block', __('auth.too_many_attempts', ['seconds' => RateLimiter::availableIn(ForgotPassword::fastKey(self::LIMITER))]));
            $this->focusField('nm-block');

            return null;
        }

        // the reset page opens on the host account links are built on; without one the link stays unused
        $result = AdminPlane::hasAccountHost() ? app(EmailChangeReversals::class)->use($this->token) : null;
        $link = hash('sha256', $this->token);
        $this->token = '';
        if ($result !== null) {
            $this->endSignInHere();
        }
        $restored = $result !== null && $result->outcome === EmailReversalOutcome::Restored;
        if ($restored && ResetPassword::serves($result->user)) {
            session()->put(self::TAKEN_BACK, hash('sha256', (string) $result->resetToken));
            app(SentInvitations::class)->open($result);

            return $this->redirect(AdminPlane::accountRoute('password.reset', [
                'token' => $result->resetToken,
                'email' => $result->user->email,
            ]), navigate: false);
        }

        $this->state = match (true) {
            $result === null => 'dead',
            $restored => 'set_elsewhere',
            default => $result->outcome->value,
        };
        if ($result !== null) {
            app(SentInvitations::class)->open($result, ['link' => $link, 'state' => $this->state, 'old' => $this->oldAddress]);
            $this->listInvitations();
        }
        $this->focusField('rp-h');

        return null;
    }

    /**
     * This browser holds no sign-in any more and gets a new session and form token; only the language of
     * the page stays. The updates of this page skip the middleware that keeps the device index, so the
     * entry is dropped here, and a support session ends on record. The account is already back: trouble
     * with either record never holds that up (reported).
     */
    private function endSignInHere(): void
    {
        $member = Auth::user();
        if ($member instanceof User) {
            try {
                app(SignedInDevices::class)->forget($member->id, SignedInDevices::keyOf(session()->getId()));
                $support = app(SupportSession::class)->current()['session_ulid'] ?? null;
                if ($support !== null) {
                    // in its own savepoint, so a failed statement or a lock conflict there does not undo the account's return
                    DB::transaction(fn (): bool => app(SupportSignIn::class)->endAsMember($member, $support, 'logged_out'));
                }
            } catch (Throwable $e) {
                report($e);
            }
            // not logout(): that writes the member's remember token and so signs out other browsers too
            Auth::guard()->logoutCurrentDevice();
        }
        session()->invalidate();
        session()->regenerateToken();
        session()->put('locale', app()->getLocale());
    }

    /** «Đúng là tôi đổi»: nothing changes, the link keeps working until it expires. */
    public function keep(): void
    {
        if ($this->state === 'ask') {
            $this->state = 'kept';
            $this->focusField('rp-h');
        }
    }

    public function render(): View
    {
        $title = match ($this->state) {
            'ask' => __('auth.not_me_title'),
            'kept' => __('auth.not_me_kept_title'),
            'dead' => __('auth.not_me_dead_title'),
            default => __('auth.not_me_blocked_title'),
        };

        $view = view('admin::livewire.not-me', [
            'title' => $title,
            'hours' => EmailChangeReversals::TTL_HOURS,
            'lookback' => EmailChangeReversals::LOOKBACK_HOURS,
            'support' => SupportChannels::links(),
            'closed' => in_array($this->state, ['ask', 'kept', 'set_elsewhere'], true) ? null : app(SignInPages::class)->closedBy(),
        ]);
        $view->title($title);

        return $view;
    }
}
