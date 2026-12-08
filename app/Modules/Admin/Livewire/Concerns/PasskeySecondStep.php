<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;

/**
 * What both second-step screens (the app's code and the emailed code) share: the passkey way
 * through the step, and the offer to make a passkey after a code passed (the owner's board
 * «Bước 2 khi đăng nhập»).
 *
 * The passkey button shows only when the member waiting here holds a passkey for this host
 * (PasskeySignIn::options()) and the browser can use one: admin-passkey.js (lazy part
 * bsPasskeyStep) clears $pkSupported when it cannot, which only changes what is drawn. The browser's
 * prompt never opens by itself: the button's click runs it, with options made beforehand so the
 * click itself opens it (Safari opens a passkey prompt only straight from a click). Every answer is
 * checked by PasskeySignIn::attempt(), which counts it in the budget the app's codes share.
 *
 * After a right CODE the member is signed in, and may be offered a passkey for this host right
 * here (AccountPasskeys::optionsAfterSignIn(), no password): only when they hold none here, the
 * browser can make one, it is not a support session and this device did not ask «Không hỏi lại».
 * The offer's state is the member's own, already signed in: leaving the page loses nothing.
 */
trait PasskeySecondStep
{
    /** The device cookie of «Không hỏi lại trên máy này»: "1", for whoever signs in on this browser and host. */
    public const string NO_OFFER_COOKIE = 'bs_passkey_no_offer';

    /** How long the device keeps «Không hỏi lại» (minutes): 400 days, the longest a browser keeps a cookie. */
    public const int NO_OFFER_MINUTES = 400 * 24 * 60;

    /** Cleared by admin-passkey.js when this browser cannot use passkeys; it only changes what is drawn. */
    public bool $pkSupported = true;

    /** The options for the browser's passkey prompt ('' when the member holds no passkey for this host). */
    #[Locked]
    public string $pkOptions = '';

    /** '' or 'wait' (the browser's passkey prompt is open). */
    #[Locked]
    public string $pkState = '';

    /** The passkey line under the button: '' | 'cancel' | 'refused' | 'locked'. */
    #[Locked]
    public string $pkMsg = '';

    /** Until when (timestamp) a passkey try reads as locked. */
    #[Locked]
    public int $pkLockedUntil = 0;

    /** 'code' (the step itself), 'offer' (signed in, offered a passkey) or 'done' (signed in, on the way). */
    #[Locked]
    public string $phase = 'code';

    /** The options for the browser's prompt that makes the offered passkey ('' once spent). */
    #[Locked]
    public string $offerOptions = '';

    /** Whether the offered passkey's prompt is open. */
    #[Locked]
    public bool $offerBusy = false;

    /** Whether the offer's last prompt ended without a passkey. */
    #[Locked]
    public bool $offerError = false;

    /** «Không hỏi lại trên máy này», read when «Để sau» is pressed. */
    public bool $offerNoAsk = false;

    /** Reads the passkey options for the member waiting here (none: no passkey on this host, or not staff on the console). */
    protected function preparePasskey(): void
    {
        $this->pkOptions = (string) app(PasskeySignIn::class)->options();
    }

    protected function hasPasskey(): bool
    {
        return $this->pkOptions !== '';
    }

    /** The passkey way is open: a passkey here and a browser that can use it. */
    protected function passkeyReady(): bool
    {
        return $this->hasPasskey() && $this->pkSupported;
    }

    /** The passkey way closed on this screen (no passkey any more, or a browser that cannot): the emailed step sends a code then. */
    protected function passkeyGone(): void {}

    public function updatedPkSupported(): void
    {
        if (! $this->pkSupported) {
            $this->pkState = '';
            $this->passkeyGone();
        }
    }

    /** The button's click, with options at hand: the prompt opens in the browser, the screen says it waits. */
    public function passkeyBegin(): void
    {
        if ($this->phase !== 'code' || ! $this->hasPasskey()) {
            return;
        }
        if ($this->passkeyLocked()) {
            $this->dispatch('step2-passkey-abort');

            return;
        }

        $this->pkState = 'wait';
        $this->pkMsg = '';
    }

    /** The button's click without fresh options (they ran out): new ones, then the prompt. */
    public function passkeyStart(): mixed
    {
        if ($this->phase !== 'code' || ! $this->hasPasskey()) {
            return null;
        }
        if ($this->passkeyLocked()) {
            return null;
        }

        $this->preparePasskey();
        if (! $this->hasPasskey()) {
            return $this->passkeyLeft();
        }

        $this->pkState = 'wait';
        $this->pkMsg = '';
        $this->dispatch('step2-passkey-get', options: $this->pkOptions);

        return null;
    }

    /** The browser's answer: checked by PasskeySignIn (one try of the shared budget). */
    public function passkeyAnswer(string $response): mixed
    {
        if ($this->phase !== 'code' || $this->pkState !== 'wait') {
            return null;
        }

        $this->pkState = '';
        $user = $this->stagedMember();
        $signIn = app(PasskeySignIn::class);
        $result = $signIn->attempt($response);

        if ($result === PasskeySignInResult::SignedIn) {
            $this->phase = 'done';

            return $this->redirectIntended(AdminErrorPages::home(), navigate: false);
        }
        if ($result === PasskeySignInResult::NotStaged || ! $user instanceof User) {
            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }
        if ($result === PasskeySignInResult::Locked) {
            $this->showLocked($user);

            return null;
        }

        $this->pkMsg = 'refused';
        if ($result === PasskeySignInResult::Unknown) {
            $id = $signIn->unknownCredentialId($response);
            if ($id !== null) {
                $this->dispatch('step2-passkey-unknown', rpId: request()->getHost(), credentialId: $id);
            }
        }
        // the challenge was used up by this answer: a fresh one for the next click
        $this->preparePasskey();

        return $this->hasPasskey() ? null : $this->passkeyLeft();
    }

    /** The prompt ended in the browser without an answer: 'cancel' (closed or timed out), 'unsupported', else failed. */
    public function passkeyFailed(string $reason): void
    {
        if ($this->phase !== 'code' || $this->pkState !== 'wait') {
            return;
        }

        $this->pkState = '';
        if ($reason === 'unsupported') {
            $this->pkSupported = false;
            $this->passkeyGone();

            return;
        }

        $this->pkMsg = 'cancel';
    }

    /** «Hủy, nhập mã thay thế»: the prompt is closed and the code field takes the cursor. */
    public function passkeyCancel(): void
    {
        if ($this->phase !== 'code') {
            return;
        }

        $this->pkState = '';
        $this->pkMsg = '';
        $this->dispatch('step2-passkey-abort');
        $this->focusField('code');
    }

    /**
     * A code passed and the member is signed in: the offer to make a passkey here when it fits,
     * else on to the page they came for.
     */
    protected function afterCodePassed(User $user): mixed
    {
        if ($this->offerFits($user)) {
            $options = app(AccountPasskeys::class)->optionsAfterSignIn($user);
            if ($options !== null) {
                $this->offerOptions = $options;
                $this->phase = 'offer';

                return null;
            }
        }

        return $this->continueSignedIn();
    }

    private function offerFits(User $user): bool
    {
        return $this->pkSupported
            && request()->cookie(self::NO_OFFER_COOKIE) === null
            && ! app(SupportSession::class)->active()
            && ! app(PasskeyService::class)->has($user, request()->getHost());
    }

    /** «Tạo khóa truy cập» with options at hand: the browser's prompt opens, the screen says it waits. */
    public function offerBegin(): void
    {
        if ($this->phase !== 'offer' || $this->offerOptions === '' || ! Auth::check()) {
            return;
        }

        $this->offerBusy = true;
        $this->offerError = false;
    }

    /** «Tạo khóa truy cập» once its options are spent or ran out: nothing more to offer, on to the admin. */
    public function offerCreate(): mixed
    {
        if ($this->phase !== 'offer') {
            return null;
        }

        return $this->continueSignedIn();
    }

    /** The browser made the passkey: kept (the member is told in the bell and by mail), then on to the admin. */
    public function offerCreated(string $response): mixed
    {
        $user = Auth::user();
        if ($this->phase !== 'offer' || ! $this->offerBusy || ! $user instanceof User) {
            return null;
        }

        $this->offerBusy = false;
        // add() takes the challenge whatever it says: these options are spent
        $this->offerOptions = '';
        $passkey = app(AccountPasskeys::class)->add($user, $response, afterSignIn: true);
        if ($passkey === null) {
            $this->offerError = true;

            return null;
        }

        session()->flash('admin.notice', __('auth.step2_offer_created', ['name' => $passkey->name]));

        return $this->continueSignedIn();
    }

    /** The prompt for the offered passkey ended without one. */
    public function offerFailed(string $reason): void
    {
        if ($this->phase !== 'offer' || ! $this->offerBusy) {
            return;
        }

        $this->offerBusy = false;
        $this->offerError = true;
    }

    /** «Để sau», with «Không hỏi lại trên máy này» remembered on this device when ticked. */
    public function offerLater(): mixed
    {
        if ($this->phase !== 'offer') {
            return null;
        }

        if ($this->offerNoAsk) {
            // host-only, the same for whoever signs in here, and nothing about them in it
            Cookie::queue(Cookie::make(self::NO_OFFER_COOKIE, '1', self::NO_OFFER_MINUTES, '/', null, true, true, false, 'lax'));
            session()->flash('admin.notice', __('auth.step2_offer_no_ask_toast'));
        }

        return $this->continueSignedIn();
    }

    private function continueSignedIn(): mixed
    {
        $this->phase = 'done';
        $this->offerOptions = '';
        // the offer's grant and challenge end with the offer (or when it does not fit): nothing is
        // left that a replayed screen could finish without the password
        session()->forget([PasskeyService::REGISTER, AccountPasskeys::FRESH_GRANT]);
        $this->offerBusy = false;
        $this->dispatch('step2-passkey-abort');

        return $this->redirectIntended(AdminErrorPages::home(), navigate: false);
    }

    /** The member holds no passkey here any more (removed meanwhile): the button goes, the code stays. */
    private function passkeyLeft(): mixed
    {
        if ($this->stagedMember() === null) {
            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }
        $this->pkState = '';
        $this->pkMsg = '';
        $this->passkeyGone();

        return null;
    }

    /** Whether the shared budget is spent; the lock line shows then. */
    private function passkeyLocked(): bool
    {
        $user = $this->stagedMember();
        if ($user === null || ! RateLimiter::tooManyAttempts(SecondFactorGuesses::key($user), SecondFactorGuesses::ATTEMPTS)) {
            return false;
        }

        $this->showLocked($user);

        return true;
    }

    private function showLocked(User $user): void
    {
        $seconds = SecondFactorGuesses::retryIn($user);
        $this->pkState = '';
        $this->pkMsg = 'locked';
        $this->pkLockedUntil = now()->getTimestamp() + $seconds;
        // the page clears the lock itself once the wait is over
        $this->dispatch('step2-passkey-locked', seconds: $seconds);
    }

    /** Whether a passkey lock is on screen now (it also closes the code field). */
    protected function lockedNow(): bool
    {
        return $this->pkMsg === 'locked' && $this->pkLockedUntil > now()->getTimestamp();
    }

    protected function stagedMember(): ?User
    {
        $id = session('2fa.user_id');
        $user = $id === null ? null : User::find($id);

        return $user instanceof User ? $user : null;
    }

    /**
     * What the shared parts of both screens draw.
     *
     * @return array{planeName: string, host: string, locked: bool, pkReady: bool, pkUnsupported: bool, pkBusy: bool, maskedEmail: string}
     */
    protected function stepTwoView(?User $user): array
    {
        if ($this->pkMsg === 'locked' && ! $this->lockedNow()) {
            $this->pkMsg = '';
        }
        $host = request()->getHost();

        return [
            'planeName' => AdminPlane::isPlatform()
                ? __('auth.step2_plane_platform')
                : (app(SiteDirectory::class)->nameForHost($host) ?? Cast::string(config('admin.brand.name'))),
            'host' => $host,
            'locked' => $this->lockedNow(),
            'pkReady' => $this->passkeyReady(),
            'pkUnsupported' => $this->hasPasskey() && ! $this->pkSupported,
            'pkBusy' => $this->pkState === 'wait',
            'maskedEmail' => $user instanceof User ? EmailChange::mask($user->email, '•••') : '',
        ];
    }
}
