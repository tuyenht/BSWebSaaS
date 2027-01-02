<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Identity\Security\AccountSecurity;
use App\Modules\Identity\Security\SecurityTask;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Rbac\Http\Middleware\EnsureTenantMember;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;

/**
 * What both second-step screens (the app's code and the emailed code) share: the passkey way
 * through the step, and the offer to make a passkey after a code passed (the owner's board
 * «Bước 2 khi đăng nhập»).
 *
 * One way through the step shows at a time, the safest this account has here: the passkey (only
 * when the member waiting here holds one for this host, PasskeySignIn::options(), and the browser
 * can use it), then the code (the app's, or the emailed one), then a recovery code. Every screen
 * opens on the safest way; nothing remembers a weaker way used last time. «Dùng cách khác» lists
 * the other ways, safest first, the recovery code last. admin-passkey.js (lazy part bsPasskeyStep)
 * clears $pkSupported when the browser cannot use passkeys, which only changes what is drawn. The browser's
 * prompt never opens by itself: the button's click runs it, with options made beforehand so the
 * click itself opens it (Safari opens a passkey prompt only straight from a click). Every answer is
 * checked by PasskeySignIn::attempt(), which counts it in the budget the app's codes share.
 *
 * After a right CODE the member is signed in, and may be reminded of ONE missing safety step, the
 * safest first: a passkey for this host right here (AccountPasskeys::optionsAfterSignIn(), no
 * password; only when they hold none here, the browser can make one and this device did not ask
 * «Không hỏi lại»), else the authenticator app instead of the emailed code, else a new set of
 * recovery codes when fewer than SecurityCheck::FEW_CODES are left (three levels: a few left, the
 * last one, none). What is missing comes from AccountSecurity, the source the account menu's
 * reminder and «Tài khoản của tôi › Bảo mật» read too. The last two open «Tài khoản của tôi ›
 * Bảo mật», whose own dialogs ask for the password. Never in a support session, never after a
 * passkey sign-in, never to console staff without the app nor to a member whose website asks for it
 * (either is sent to «Bảo mật» as it is), and not while the member's «Để sau» holds (LATER_DAYS, kept in their own preferences, so it
 * follows them to every browser). The reminder's state is the member's own, already signed in:
 * leaving the page loses nothing.
 */
trait PasskeySecondStep
{
    /** The device cookie of «Không hỏi lại trên máy này»: "1", for whoever signs in on this browser and host. */
    public const string NO_OFFER_COOKIE = 'bs_passkey_no_offer';

    /** How long the device keeps «Không hỏi lại» (minutes): 400 days, the longest a browser keeps a cookie. */
    public const int NO_OFFER_MINUTES = 400 * 24 * 60;

    /** How long «Để sau» keeps every reminder after the step away from the member (days). */
    public const int LATER_DAYS = 7;

    /**
     * Where «Để sau» is kept in the member's own users.preferences: when the reminders may show again
     * (UTC, ISO 8601).
     *
     * @var non-empty-list<string>
     */
    public const array LATER_PATH = ['signin_nudge', 'later_until'];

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

    /**
     * Why the offer's last prompt left no passkey: '' | 'cancel' (closed or timed out) | 'failed' (the browser
     * could not make one) | 'refused' (made, and not kept here: its options are spent, so no second try).
     */
    #[Locked]
    public string $offerError = '';

    /** The reminder on screen once a code passed: '' (none), 'pk' (make a passkey), 'app' (the authenticator app) or 'rc' (new recovery codes). */
    #[Locked]
    public string $offerKind = '';

    /** The member's unused recovery codes, said by the 'rc' reminder. */
    #[Locked]
    public int $offerCodesLeft = 0;

    /** «Không hỏi lại trên máy này», read when «Để sau» is pressed. */
    public bool $offerNoAsk = false;

    /** The way picked from «Dùng cách khác»: '' (the safest this account has), 'pk', 'code' or 'recovery'. */
    #[Locked]
    public string $method = '';

    /** Whether «Dùng cách khác» is open: its list takes the place of the way's body. */
    #[Locked]
    public bool $methodsOpen = false;

    /** Whether the code comes first, the passkey a retry below it: after a prompt was cancelled or refused the key. */
    #[Locked]
    public bool $pkFallback = false;

    /** Whether the code of this screen comes by email (no recovery codes then); the app's screen says no. */
    protected function codeByEmail(): bool
    {
        return false;
    }

    /**
     * The ways through the step this account has here, safest first.
     *
     * @return list<'pk'|'code'|'recovery'>
     */
    protected function stepTwoMethods(): array
    {
        $ways = $this->passkeyReady() ? ['pk', 'code'] : ['code'];
        if (! $this->codeByEmail()) {
            $ways[] = 'recovery';
        }

        return $ways;
    }

    /** The way on screen now: the one picked, else the safest (a way no longer open falls back to the safest). */
    protected function currentMethod(): string
    {
        $ways = $this->stepTwoMethods();

        return in_array($this->method, $ways, true) ? $this->method : $ways[0];
    }

    /** «Dùng cách khác»: the list of the other ways, the cursor on its title. */
    public function openMethods(): void
    {
        if ($this->phase !== 'code' || count($this->stepTwoMethods()) < 2) {
            return;
        }

        $this->methodsOpen = true;
        $this->focusField('step2-list-title');
    }

    /** «Quay lại …»: back to the way on screen, the cursor on «Dùng cách khác». */
    public function closeMethods(): void
    {
        if ($this->phase !== 'code') {
            return;
        }

        $this->methodsOpen = false;
        $this->focusField('step2-other');
    }

    /**
     * A way picked from the list: it shows on its own, empty, with the cursor on its button or field.
     * A spent budget covers every way (also when the app's codes spent it), so the lock line shows
     * with the way's button or field closed, and the cursor goes to that line when the way has a field.
     */
    public function useMethod(string $method): void
    {
        if ($this->phase !== 'code' || ! in_array($method, $this->stepTwoMethods(), true)) {
            return;
        }

        if ($this->pkState === 'wait') {
            // the passkey prompt still open closes with its way
            $this->pkState = '';
            $this->dispatch('step2-passkey-abort');
        }
        $this->method = $method;
        $this->methodsOpen = false;
        $this->pkFallback = false;
        $this->pkMsg = '';
        $this->reset('code');
        $this->resetErrorBag();
        $this->passkeyLocked();
        $this->focusField(match (true) {
            $method === 'pk' => 'step2-pk',
            $this->lockedNow() => 'step2-msg',
            default => $this->codeFocusId(),
        });
    }

    /** Where the cursor goes for the code way: its field (the emailed step may first ask to send). */
    protected function codeFocusId(): string
    {
        return 'code';
    }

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
            $this->pkFallback = false;
            if ($this->method === 'pk') {
                $this->method = '';
            }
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
        $this->pkFallback = false;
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
        $this->pkFallback = false;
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

        // the next way shows right under the line, nothing to look for (a list opened meanwhile closes)
        $this->pkMsg = 'refused';
        $this->pkFallback = true;
        $this->methodsOpen = false;
        if ($result === PasskeySignInResult::Unknown) {
            $id = $signIn->unknownCredentialId($response);
            if ($id !== null) {
                $this->dispatch('step2-passkey-unknown', rpId: request()->getHost(), credentialId: $id);
            }
        }
        // the challenge was used up by this answer: a fresh one for the next click
        $this->preparePasskey();
        $this->focusField($this->codeFocusId());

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

        // as after a refused key: a list opened meanwhile closes, so the line and the code show
        $this->pkMsg = 'cancel';
        $this->pkFallback = true;
        $this->methodsOpen = false;
        $this->focusField($this->codeFocusId());
    }

    /** «Hủy, dùng mã thay thế»: the prompt is closed and the code shows first, with the cursor. */
    public function passkeyCancel(): void
    {
        if ($this->phase !== 'code') {
            return;
        }

        $this->pkState = '';
        $this->pkMsg = '';
        $this->pkFallback = true;
        $this->dispatch('step2-passkey-abort');
        $this->focusField($this->codeFocusId());
    }

    /**
     * A code passed and the member is signed in: the one reminder that fits, safest first, else on
     * to the page they came for.
     */
    protected function afterCodePassed(User $user): mixed
    {
        // On the console, staff without the authenticator app reach only «Tài khoản của tôi › Bảo mật»
        // (RequireConsoleAuthenticator, which also refuses this screen's updates): no reminder, the
        // console takes them there itself. A website that asks its members for the app does the same
        // (RequireWebsiteAuthenticator).
        $consoleWithoutApp = AdminPlane::isPlatform() && $user->two_factor_confirmed_at === null;
        if ($consoleWithoutApp || app(RequireWebsiteAuthenticator::class)->holds(request()) || app(SupportSession::class)->active() || self::laterHolds($user)) {
            return $this->continueSignedIn();
        }

        $security = app(AccountSecurity::class)->check($user, request()->getHost());
        if ($security->needs(SecurityTask::Passkey) && $this->offerFits()) {
            $options = app(AccountPasskeys::class)->optionsAfterSignIn($user);
            if ($options !== null) {
                $this->offerOptions = $options;
                $this->offerKind = 'pk';
                $this->phase = 'offer';

                return null;
            }
        }

        $kind = match (true) {
            $security->needs(SecurityTask::AuthenticatorApp) => 'app',
            $security->needs(SecurityTask::RecoveryCodes) => 'rc',
            default => '',
        };
        if ($kind === '' || ! $this->accountReminderFits($user)) {
            return $this->continueSignedIn();
        }

        // no passkey is offered: the grant for adding one without the password ends here
        session()->forget([PasskeyService::REGISTER, AccountPasskeys::FRESH_GRANT]);
        $this->offerKind = $kind;
        $this->offerCodesLeft = $kind === 'rc' ? $security->codesLeft : 0;
        $this->phase = 'offer';

        return null;
    }

    /**
     * The app and recovery-code reminders lead to «Tài khoản của tôi › Bảo mật»: not for someone on
     * the way to another page (an invitation link, a bookmarked screen), and only for someone this
     * website's admin lets in (EnsureTenantMember's own rule; the console has no website).
     */
    private function accountReminderFits(User $user): bool
    {
        $intended = session('url.intended');
        if (is_string($intended) && $intended !== AdminErrorPages::home()) {
            return false;
        }

        return ! app(CurrentSite::class)->hasId() || app(EnsureTenantMember::class)->admits($user);
    }

    /** Whether the member's «Để sau» still keeps the reminders away. */
    private static function laterHolds(User $user): bool
    {
        $mark = Cast::arr($user->preferences[self::LATER_PATH[0]] ?? null)[self::LATER_PATH[1]] ?? null;
        if (! is_string($mark)) {
            return false;
        }

        try {
            return now()->lt(CarbonImmutable::parse($mark));
        } catch (InvalidFormatException) {
            return false;
        }
    }

    /** The member holds no passkey here (AccountSecurity said so): whether this browser and session may make one now. */
    private function offerFits(): bool
    {
        return $this->pkSupported
            && request()->cookie(self::NO_OFFER_COOKIE) === null
            && ! app(SupportSession::class)->active();
    }

    /** «Tạo khóa truy cập» with options at hand: the browser's prompt opens, the screen says it waits. */
    public function offerBegin(): void
    {
        if ($this->phase !== 'offer' || $this->offerOptions === '' || ! Auth::check()) {
            return;
        }

        $this->offerBusy = true;
        $this->offerError = '';
    }

    /** «Tạo khóa truy cập» once its options are spent or ran out: nothing more to offer, on to the admin. */
    public function offerCreate(): mixed
    {
        if ($this->phase !== 'offer') {
            return null;
        }

        return $this->continueSignedIn();
    }

    /**
     * The browser made the passkey: kept (the member is told in the bell and by mail), then on to the admin.
     * $discoverable: what the browser said of it (AccountPasskeys::add()).
     */
    public function offerCreated(string $response, mixed $discoverable = null): mixed
    {
        $user = Auth::user();
        if ($this->phase !== 'offer' || ! $this->offerBusy || ! $user instanceof User) {
            return null;
        }

        $this->offerBusy = false;
        // add() takes the challenge whatever it says: these options are spent
        $this->offerOptions = '';
        try {
            $passkey = app(AccountPasskeys::class)->add($user, $response, afterSignIn: true, discoverable: $discoverable);
        } catch (PasswordReplaced) {
            $passkey = null;
        }
        if ($passkey === null) {
            $this->offerError = 'refused';
            // the button that asked for it goes
            $this->focusField('step2-offer-refused');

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
        $this->offerError = $reason === 'cancel' ? 'cancel' : 'failed';
    }

    /**
     * «Để sau»: no reminder for LATER_DAYS, kept in the signed-in member's own preferences (never
     * another member's: the browser names no one), and for the passkey offer «Không hỏi lại trên
     * máy này» remembered on this device when ticked.
     */
    public function offerLater(): mixed
    {
        $user = Auth::user();
        if ($this->phase !== 'offer' || ! $user instanceof User) {
            return null;
        }

        UserPreferences::set($user, self::LATER_PATH, now()->addDays(self::LATER_DAYS)->utc()->toIso8601ZuluString());
        if ($this->offerKind === 'pk' && $this->offerNoAsk) {
            // host-only, the same for whoever signs in here, and nothing about them in it
            Cookie::queue(Cookie::make(self::NO_OFFER_COOKIE, '1', self::NO_OFFER_MINUTES, '/', null, true, true, false, 'lax'));
            session()->flash('admin.notice', __('auth.step2_offer_no_ask_toast'));
        } else {
            session()->flash('admin.notice', __('auth.step2_offer_later_toast', ['days' => self::LATER_DAYS]));
        }

        return $this->continueSignedIn();
    }

    /**
     * «Bật ứng dụng xác thực» / «Tạo lại mã khôi phục»: on to «Tài khoản của tôi › Bảo mật», where
     * each is done behind the password as always.
     */
    public function offerOpen(): mixed
    {
        if ($this->phase !== 'offer' || ! in_array($this->offerKind, ['app', 'rc'], true) || ! Auth::user() instanceof User) {
            return null;
        }

        $this->endOffer();
        // the first page asked for was used up here: it does not wait for the next sign-in
        session()->forget('url.intended');

        return $this->redirect(AdminPlane::route('account', ['tab' => 'security']).'#ac-h-tfa', navigate: false);
    }

    private function continueSignedIn(): mixed
    {
        $this->endOffer();

        return $this->redirectIntended(AdminErrorPages::home(), navigate: false);
    }

    private function endOffer(): void
    {
        $this->phase = 'done';
        $this->offerOptions = '';
        // the offer's grant and challenge end with the offer (or when it does not fit): nothing is
        // left that a replayed screen could finish without the password
        session()->forget([PasskeyService::REGISTER, AccountPasskeys::FRESH_GRANT]);
        $this->offerBusy = false;
        $this->dispatch('step2-passkey-abort');
    }

    /** The member holds no passkey here any more (removed meanwhile): the button goes, the code stays. */
    private function passkeyLeft(): mixed
    {
        if ($this->stagedMember() === null) {
            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }
        $this->pkState = '';
        $this->pkMsg = '';
        $this->pkFallback = false;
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
        $this->pkFallback = false;
        // the lock line shows in the way's place, not behind a list opened while the prompt was open
        $this->methodsOpen = false;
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
        return PassedFirstStep::member();
    }

    /**
     * What the shared parts of both screens draw.
     *
     * @return array{planeName: string, host: string, locked: bool, pkReady: bool, pkUnsupported: bool, pkBusy: bool, maskedEmail: string, way: string, wayName: string, ways: list<array{key: string, icon: string, name: string, desc: string, best: bool}>, hasOther: bool, methodsOpen: bool, pkFallback: bool}
     */
    protected function stepTwoView(?User $user): array
    {
        if ($this->pkMsg === 'locked' && ! $this->lockedNow()) {
            $this->pkMsg = '';
        }
        $host = request()->getHost();
        $masked = $user instanceof User ? EmailChange::mask($user->email, '•••') : '';
        $all = $this->stepTwoMethods();
        $way = $this->currentMethod();
        $others = [];
        foreach ($all as $key) {
            if ($key !== $way) {
                $others[] = ['key' => $key, 'best' => $key === $all[0], ...$this->wayLabels($key, $masked)];
            }
        }

        return [
            'way' => $way,
            'wayName' => __($this->wayNameKey($way)),
            'ways' => $others,
            'hasOther' => count($all) > 1,
            'methodsOpen' => $this->methodsOpen && count($all) > 1,
            'pkFallback' => $this->pkFallback,
            'planeName' => AdminPlane::isPlatform()
                ? __('auth.step2_plane_platform')
                : (app(SiteDirectory::class)->nameForHost($host) ?? app(PlatformBrand::class)->name()),
            'host' => $host,
            'locked' => $this->lockedNow(),
            'pkReady' => $this->passkeyReady(),
            'pkUnsupported' => $this->hasPasskey() && ! $this->pkSupported,
            'pkBusy' => $this->pkState === 'wait',
            'maskedEmail' => $masked,
        ];
    }

    /** The way's name inside a sentence («Bạn đang dùng …», «Quay lại …»). */
    private function wayNameKey(string $way): string
    {
        return match ($way) {
            'pk' => 'auth.step2_way_pk',
            'recovery' => 'auth.step2_way_recovery',
            default => $this->codeByEmail() ? 'auth.step2_way_email' : 'auth.step2_way_app',
        };
    }

    /**
     * A row of «Dùng cách khác»: its glyph, name and line.
     *
     * @return array{icon: string, name: string, desc: string}
     */
    private function wayLabels(string $way, string $masked): array
    {
        return match ($way) {
            'pk' => ['icon' => 'ri-fingerprint', 'name' => __('auth.step2_opt_pk'), 'desc' => __('auth.step2_opt_pk_desc')],
            'recovery' => ['icon' => 'ri-key-2', 'name' => __('auth.recovery_label'), 'desc' => __('auth.step2_opt_recovery_desc')],
            default => $this->codeByEmail()
                ? ['icon' => 'ri-mail', 'name' => __('auth.step2_opt_email'), 'desc' => __('auth.step2_opt_email_desc', ['email' => $masked])]
                : ['icon' => 'ri-smartphone', 'name' => __('auth.step2_opt_app'), 'desc' => __('auth.step2_opt_app_desc')],
        };
    }
}
