<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The page behind «Không phải tôi» in the notice an earlier sign-in address gets when the account's
 * email changed. Nobody needs to be signed in: the token of the link is the only right used, and the
 * page speaks of nothing but that one change.
 *
 * Opening the link only reads (mail programs open links by themselves); the button alone takes the
 * account back (EmailChangeReversals::use()). When the address went back, the member goes on to the
 * reset page with the reset token that step made, and sets a new password there like after any reset
 * link. When it could not, the page sends them to support. A wrong, used or late link, on opening or on
 * the press, is one and the same answer.
 */
#[Layout('admin::layouts.auth')]
final class NotMe extends Component
{
    use FocusesAuthField;
    use SwitchesLocale;

    /** Session key: the reset page opened next says that the account was just taken back. */
    public const string TAKEN_BACK = 'account-taken-back';

    private const string LIMITER = 'admin-not-me-ip-minute:';

    /** From the link, read once on opening. */
    #[Locked]
    public string $token = '';

    /** ask · kept · address_taken · staff_without_app · dead */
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
        }
        // a screen reader hears what this page is before anything else
        $this->focusField('rp-h');
    }

    /** «Chặn và lấy lại tài khoản». */
    public function block(): mixed
    {
        if ($this->state !== 'ask') {
            return null;
        }
        if (ForgotPassword::tooFast(self::LIMITER)) {
            $this->addError('block', __('auth.too_many_attempts', ['seconds' => RateLimiter::availableIn(ForgotPassword::fastKey(self::LIMITER))]));

            return null;
        }

        // the reset page opens on the host account links are built on; without one the link stays unused
        $result = AdminPlane::hasAccountHost() ? app(EmailChangeReversals::class)->use($this->token) : null;
        if ($result !== null && $result->outcome === EmailReversalOutcome::Restored) {
            session()->put(self::TAKEN_BACK, true);

            return $this->redirect(AdminPlane::accountRoute('password.reset', [
                'token' => $result->resetToken,
                'email' => $result->user->email,
            ]), navigate: false);
        }

        $this->token = '';
        $this->state = $result === null ? 'dead' : $result->outcome->value;
        $this->focusField('rp-h');

        return null;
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
        ]);
        $view->title($title);

        return $view;
    }
}
