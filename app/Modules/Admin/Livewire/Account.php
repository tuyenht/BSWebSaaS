<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Jobs\LearnSiteVoice;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\DisplayName;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\MemberAuthenticatorSwitch;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Admin\Support\SecurityReminder;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SignInRules;
use App\Modules\Admin\Support\SocialAuth;
use App\Modules\Admin\Support\SocialLinkGrant;
use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Actions\IdentityCheck;
use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Identity\Security\SecurityCheck;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Notifications\Registry\NotificationKinds;
use App\Modules\Notifications\Support\NotificationPreferences;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Contracts\OutsideConnections;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Shared\Support\OpenTransaction;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Support\ContactPhone;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * My account (Tài khoản của tôi): the signed-in member's own profile (name, job title, phone),
 * sign-in email (EmailChange), password, two-factor sign-in, signed-in devices, linked sign-in
 * accounts, appearance and
 * notification choices. Everything here
 * scopes to auth()->user() only; no role is needed, the member's own password gates the
 * sensitive changes.
 *
 * During a support session the page opens read only: staff signed in as the member see it but
 * every change is refused (SupportSession::forbid). Password checks (the current password, a
 * dialog's re-entry, a two-factor code) are rate limited per member.
 *
 * The same page serves both planes: a website's admin (/admin/account, its layout) and the
 * platform console (/account, the console's layout, operators only). On the console it reads no
 * website: no site chip, no site defaults, and the notification choices give way to a note (the
 * console's notices offer no choice per kind yet).
 */
final class Account extends Component
{
    /** The sections the screen shows. */
    public const array TABS = ['profile', 'security', 'sessions', 'linked', 'prefs'];

    public const int NAME_MAX = 120;

    public const int TITLE_MAX = 80;

    /** A passkey's name, once cleaned (AccountPasskeys::rename() takes 1 to 80 characters). */
    public const int PASSKEY_NAME_MAX = 80;

    /**
     * The country a member's phone is read in: a number typed with a leading 0 is Vietnamese (10
     * digits for a mobile, 11 for a landline), any other is typed with its own +country code. Fixed
     * rather than customers.phone_country_code: the signed rule names Vietnamese numbers, as the
     * floating contact button does.
     */
    private const string PHONE_HOME = '84';

    /** Wrong passwords or codes allowed per member before a pause of DECAY seconds. */
    public const int ATTEMPTS = 5;

    public const int DECAY = 300;

    /** The pending two-factor secret lives in the session, never in the page's public state. */
    private const string TFA_SESSION = 'account.tfa_secret';

    /** When the setup started; a setup left open longer than TFA_PENDING_SECONDS is dropped. */
    private const string TFA_SESSION_AT = 'account.tfa_secret_at';

    /** Whose password opened the setup: the session may sign in as someone else before it is finished. */
    private const string TFA_SESSION_USER = 'account.tfa_secret_user';

    private const int TFA_PENDING_SECONDS = 600;

    /**
     * A move of the authenticator app to a new phone, past its first step: the step (2 scan, 3 type
     * the new code), the new secret, the fingerprint of the secret it started from, the sha256 of
     * the recovery code step 1 passed with (null for an app code) and when it started. In the
     * session like the setup's secret, never in the page's public state; dropped after
     * TFA_PENDING_SECONDS like the setup.
     */
    private const string MOVE_SESSION = 'account.tfa_move';

    /**
     * Kinds shown in the notification table and who receives each (a permission, `owner` for the
     * site owner role, null for everyone; any of them, or all of those NEEDS_ALL names). Kinds the platform does not send yet stay out.
     */
    private const array NOTICE_AUDIENCE = [
        'workflow.pending_review' => ['entries.review', 'entries.approve'],
        'workflow.assigned' => ['entries.review', 'entries.approve'],
        'workflow.returned' => ['entries.submit'],
        'workflow.published' => ['entries.submit'],
        'workflow.scheduled' => ['entries.submit', 'entries.approve'],
        'lead.new' => ['forms.view'],
        'security.two_factor_disabled' => null,
        'security.support_sign_in' => 'owner',
        'security.domain_taken_over' => ['domains.manage'],
        'system.storage_near_limit' => ['settings.manage', 'media.view'],
        'system.ai_topup_done' => ['settings.manage', 'billing.manage'],
        'system.ai_voice_learned' => ['settings.manage'],
        'system.domain_problem' => ['domains.manage'],
        'member.access_requested' => ['users.manage'],
        'member.upgrade_requested' => ['billing.manage'],
        'member.role_changed' => null,
    ];

    /** Kinds sent only to a member who holds every right of their audience. */
    private const array NEEDS_ALL = ['system.storage_near_limit', 'system.ai_topup_done'];

    /** The icon of each kind of device (board 23). */
    private const array DEVICE_ICONS = [
        'windows' => 'ri-computer', 'mac' => 'ri-macbook', 'linux' => 'ri-computer', 'chromeos' => 'ri-computer',
        'iphone' => 'ri-smartphone', 'ipad' => 'ri-tablet', 'android' => 'ri-android', 'android_tablet' => 'ri-tablet',
        'other' => 'ri-device',
    ];

    private const array BROWSER_NAMES = [
        'chrome' => 'Chrome', 'safari' => 'Safari', 'firefox' => 'Firefox', 'edge' => 'Edge',
        'samsung' => 'Samsung Internet', 'opera' => 'Opera', 'coccoc' => 'Cốc Cốc',
    ];

    /** Kinds whose sender also mails (the only ones with an e-mail switch). */
    private const array MAILED = ['system.domain_problem', 'system.storage_near_limit', 'system.ai_topup_done', 'member.upgrade_requested'];

    #[Url(except: 'profile')]
    public string $tab = 'profile';

    public string $profileName = '';

    /** The saved name, so the page can tell an unsaved edit ("Chưa lưu"). */
    #[Locked]
    public string $savedName = '';

    public string $profileTitle = '';

    #[Locked]
    public string $savedTitle = '';

    /** As typed; stored as E.164 and shown back in the national form for a Vietnamese number. */
    public string $profilePhone = '';

    #[Locked]
    public string $savedPhone = '';

    #[Locked]
    public string $profileSavedAt = '';

    /** Which preferences card shows "Đã lưu — áp dụng ngay": '' (none yet), 'ui' or 'ntf'. */
    #[Locked]
    public string $savedNote = '';

    public string $current_password = '';

    public string $password = '';

    public string $password_confirmation = '';

    #[Locked]
    public bool $passwordChanged = false;

    /** How many of the member's other devices the password change signed out. */
    #[Locked]
    public int $passwordOthers = 0;

    /** The short message at the bottom of the screen ("Đã đăng xuất …"). */
    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    /** 0 = idle, 1 = scan the code, 2 = type the code, 3 = keep the recovery codes. */
    #[Locked]
    public int $tfaStep = 0;

    public string $tfaCode = '';

    /**
     * «Chuyển sang điện thoại mới» while two-step sign-in stays on: 0 = closed, 1 = password + a code
     * of the old app (or a recovery code), 2 = scan the new code, 3 = type the new app's code,
     * 4 = moved. Steps 2 and 3 are only ever reached through the session's record (MOVE_SESSION).
     */
    #[Locked]
    public int $mvStep = 0;

    /** Step 1 passed with a recovery code: the success line says it now counts as used. */
    #[Locked]
    public bool $mvUsedRecovery = false;

    public string $mvPassword = '';

    public string $mvOld = '';

    public string $mvNew = '';

    /** @var list<string> shown once, right after they are made */
    #[Locked]
    public array $recoveryCodes = [];

    public bool $dialogOpen = false;

    /** '' | 'enable' | 'regen' | 'codes' | 'disable' | 'link' | 'unlink' | 'email' | a passkey dialog */
    #[Locked]
    public string $dialog = '';

    #[Locked]
    public string $dialogProvider = '';

    public string $confirmPassword = '';

    /** Changing the sign-in email: 0 = closed, 1 = new address + password, 2 = the second step, 3 = the new address's code. */
    #[Locked]
    public int $emailStep = 0;

    /** The second step this change asks for: 'app' (authenticator or recovery code) or 'mail' (a code to the current address). */
    #[Locked]
    public string $emailFactor = '';

    /** Where the code of the current step went (shown in its wording). */
    #[Locked]
    public string $emailSentTo = '';

    /**
     * The hourly number of code mails is used up: 'resend' when a code of the current step was
     * already mailed and can still be used, 'dead' when it no longer can, 'entry' when none was
     * mailed, '' when mails can go out. Set by the server's answer to the latest send or code.
     */
    #[Locked]
    public string $emailCap = '';

    /** Unix time from which a code can be mailed again (only while $emailCap is set). */
    #[Locked]
    public int $emailCapUntil = 0;

    public string $newEmail = '';

    public string $emailPassword = '';

    public string $emailFactorCode = '';

    public bool $emailUseRecovery = false;

    public string $emailCode = '';

    /**
     * The browser cannot make passkeys: set by admin-passkey.js, which alone can tell. It changes
     * only what the passkey card shows (its warning, the add button locked); nothing trusts it.
     */
    public bool $pkUnsupported = false;

    /** The passkey dialog's step: '' | 'ask' (password) | 'wait' (the browser's prompt) | 'name' | 'confirm' (remove). */
    #[Locked]
    public string $pkStep = '';

    /** The ulid of the passkey being named, renamed or removed. */
    #[Locked]
    public string $pkTarget = '';

    /** The ulid of the passkey this page just added: its row says «Vừa thêm». */
    #[Locked]
    public string $pkFresh = '';

    /** The name the passkey just added got from the server (its provider or device). */
    #[Locked]
    public string $pkSuggested = '';

    /** The browser's prompt is open (step 2 of adding). */
    #[Locked]
    public bool $pkWaiting = false;

    /** Why step 2 left no passkey: '' | 'cancel' | 'exists' (on this device already) | 'failed' (the browser could not make one) | 'refused' (made, and not kept here). */
    #[Locked]
    public string $pkError = '';

    /**
     * The options of step 2, kept for «Thử lại» while their challenge lives (until $pkOptionsUntil):
     * the browser already has them, and the server checks the answer against its own copy.
     */
    #[Locked]
    public string $pkOptions = '';

    #[Locked]
    public int $pkOptionsUntil = 0;

    public string $pkName = '';

    public function boot(): void
    {
        // The livewire/update endpoint bypasses route middleware: re-assert a signed-in member
        // (an operator on the console) on every request. Each change also scopes to auth()->user().
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        abort_if(AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user), 403);
    }

    public function mount(): void
    {
        $this->fillProfile($this->member());
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'profile';
        $this->tfaStep = $this->pendingSecret() !== null && $this->member()->two_factor_confirmed_at === null ? 1 : 0;
        $move = $this->pendingMove();
        $this->mvStep = $move !== null && $this->member()->two_factor_confirmed_at !== null ? $move['step'] : 0;
        $this->mvUsedRecovery = $move !== null && $move['recovery'] !== null;
        // Platform staff must use an authenticator app: until it is on, the page opens on «Bảo mật»
        // unless a link asked for another tab (the warning above the tabs shows on every tab).
        if ($this->tab === 'profile' && AdminPlane::isPlatform() && $this->member()->two_factor_confirmed_at === null) {
            $this->tab = 'security';
        }
    }

    public function updatedTab(): void
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'profile';
    }

    // ───────────────────────────── profile ─────────────────────────────

    /** Checked when the member leaves the field. */
    public function updatedProfileName(): void
    {
        $this->resetErrorBag('profileName');
        $this->checkName();
    }

    public function updatedProfileTitle(): void
    {
        $this->resetErrorBag('profileTitle');
        $this->checkTitle();
    }

    public function updatedProfilePhone(): void
    {
        $this->resetErrorBag('profilePhone');
        $this->checkPhone();
    }

    /**
     * Save the name, job title and phone together, once all three pass. The phone is stored in one
     * international form. A change goes on record with the names of the fields changed only: the
     * values (the phone is personal data) stay out of the long-kept activity log.
     */
    public function saveProfile(): void
    {
        $this->writable();
        $this->resetErrorBag(['profileName', 'profileTitle', 'profilePhone']);
        $nameOk = $this->checkName();
        $titleOk = $this->checkTitle();
        $phone = $this->checkPhone();
        if (! $nameOk || ! $titleOk || $phone === false) {
            return;
        }

        $user = $this->member();
        $title = self::plain($this->profileTitle);
        $user->forceFill([
            'name' => self::plain($this->profileName),
            'job_title' => $title !== '' ? $title : null,
            'phone' => $phone,
        ]);
        $changed = array_keys($user->getDirty());
        $user->save();
        if ($changed !== []) {
            Audit::record('identity.profile.updated', [
                'actor_id' => $user->getKey(),
                'actor_label' => $user->email,
                'meta' => ['fields' => $changed],
            ]);
        }

        $this->fillProfile($user);
        $this->profileSavedAt = app(SiteTime::class)->now()->format('H:i');
    }

    public function resetProfile(): void
    {
        $this->fillProfile($this->member());
        $this->resetErrorBag(['profileName', 'profileTitle', 'profilePhone']);
    }

    // ───────────────────────────── password ─────────────────────────────

    /**
     * Change the member's own password, gated by the current one. Every other device is signed
     * out at once (a support session too, on record) and counted for the message; rotating the
     * hash signs out any session the device index does not know (AuthenticateSession). This one is
     * re-seeded so the member stays in.
     *
     * The current password is checked, and the new one hashed, before the member's row is locked (both
     * are slow on purpose). Under the lock the account must still have the password that was checked:
     * when something else replaced it meanwhile (a reset, or an email change taken back), the one typed
     * here is no longer the account's, and it is refused as any wrong one.
     *
     * An account that has no password is told how to get one, whatever was typed, and no try is counted.
     *
     * No passkey of the member replaces the new password until it has passed step two under it.
     */
    public function changePassword(): void
    {
        $this->writable();
        $this->passwordChanged = false;
        $this->passwordOthers = 0;
        $this->resetErrorBag(['current_password', 'password', 'password_confirmation']);
        $user = $this->member();
        if ($this->refusedWithoutPassword($user, 'current_password')) {
            return;
        }

        $errors = $this->passwordErrors();
        if ($errors !== []) {
            foreach ($errors as $field => $message) {
                $this->addError($field, $message);
            }

            return;
        }

        if (! $this->passwordMatches($user, $this->current_password, 'current_password', __('admin.account.pw_current_wrong'))) {
            return;
        }

        if (Validator::make(['password' => $this->password], ['password' => [Password::defaults()]])->fails()) {
            // the length may have been raised since it was looked at above: then that is the reason, not a leak
            $this->addError('password', $this->passwordErrors()['password'] ?? __('admin.account.pw_breached'));

            return;
        }

        $hash = Hash::make($this->password);
        try {
            [$others, $changed] = DB::transaction(function () use ($user, $hash): array {
                $changed = $user->lockUnderSamePassword();
                // before anyone is signed out: a line that undoes the change leaves the other devices as they were
                Audit::record('auth.password.changed', ['actor_id' => $user->getKey(), 'actor_label' => $user->email]);
                // Counted while the index still knows the old password; then the new one is saved.
                $others = $this->signOutOthersQuietly($user);
                $changed->forceFill(['password' => $hash])->save();
                app(PasskeyService::class)->requirePasswordFirst($changed);
                event(new PasswordChanged($changed));

                return [$others, $changed];
            });
        } catch (PasswordReplaced) {
            $this->addError('current_password', __('admin.account.pw_current_wrong'));

            return;
        }
        // Only now the signed-in member: this browser's session takes their password at the end of the request
        // (AuthenticateSession), and one that was undone would sign it out, as it still does on a website when
        // the request's own transaction fails later.
        $user->setRawAttributes($changed->getAttributes(), sync: true);
        // A new session id with the new password: an id copied before the change is worth nothing.
        session()->regenerate(true);
        session()->put('password_hash_'.Cast::string(config('auth.defaults.guard')), $user->getAuthPassword());

        $this->reset('current_password', 'password', 'password_confirmation');
        $this->passwordChanged = true;
        $this->passwordOthers = $others;
    }

    // ───────────────────────────── signed-in devices ─────────────────────────────

    /**
     * "Đăng xuất thiết bị này" on one of the member's other devices: its session ends at once. Only
     * a device of the signed-in member, never the one asking; $key is the row's opaque key.
     */
    public function signOutDevice(string $key): void
    {
        $this->writable();
        $user = $this->member();
        if (! SignedInDevices::isKey($key)) {
            $this->notify(__('admin.account.ses_gone'), 'info');

            return;
        }

        try {
            $ended = app(SignedInDevices::class)->signOut($user, session()->getId(), $key);
        } catch (Throwable $e) {
            $this->failed($e);

            return;
        }

        if ($ended === null) {
            $this->notify(__('admin.account.ses_gone'), 'info');

            return;
        }

        if ($ended['kind'] === SignedInDevices::KIND_SUPPORT) {
            // its own record is the support session's end row, on the session's website
            $this->notify(__('admin.account.ses_out_support'));

            return;
        }
        $this->recordSignOut($user, 1);
        $this->notify(__('admin.account.ses_out_one', ['device' => self::deviceLabel($ended['device'])]));
    }

    /** "Đăng xuất mọi thiết bị khác": every other session ends, a support session included. */
    public function signOutOtherDevices(): void
    {
        $this->writable();
        $user = $this->member();

        $open = OpenTransaction::now();
        try {
            $ended = app(SignedInDevices::class)->signOutOthers($user, session()->getId());
        } catch (Throwable $e) {
            $open->goneThrows($e);
            // a lock conflict too: the support sessions that did end keep their end row
            report($e);
            $this->notify(__('admin.account.ses_failed'), 'error');

            return;
        }

        if ($ended['members'] > 0) {
            $this->recordSignOut($user, $ended['members']);
            $this->notify(__('admin.account.ses_out_all', ['count' => $ended['members']]));
        } elseif ($ended['support'] > 0) {
            // only a support session was signed in as the member: its end row is its record
            $this->notify(__('admin.account.ses_out_support'));
        }
    }

    public function dismissToast(?int $seq = null): void
    {
        if ($seq === null || $seq === $this->toastSeq) {
            $this->toast = '';
        }
    }

    // ───────────────────────────── two-factor ─────────────────────────────

    /**
     * Start the setup from the "Bật xác thực 2 lớp" dialog, once the member typed their password
     * again: adding a sign-in factor (and getting its recovery codes) must not be open to someone
     * who only holds a session.
     */
    public function startTwoFactor(): void
    {
        $this->writable();
        $this->resetErrorBag('confirmPassword');
        $user = $this->member();
        if ($this->dialog !== 'enable' || $user->two_factor_confirmed_at !== null) {
            return;
        }
        if ($this->refusedWithoutPassword($user, 'confirmPassword')) {
            return;
        }
        if (! $this->passwordMatches($user, $this->confirmPassword, 'confirmPassword', __('admin.account.dlg_pw_wrong'))) {
            return;
        }

        $this->closeDialog();
        session()->put(self::TFA_SESSION, app(TwoFactorService::class)->generateSecret());
        session()->put(self::TFA_SESSION_AT, now()->getTimestamp());
        session()->put(self::TFA_SESSION_USER, $user->getKey());
        $this->tfaStep = 1;
        $this->reset('tfaCode', 'recoveryCodes');
        $this->resetErrorBag('tfaCode');
    }

    public function twoFactorNext(): void
    {
        $this->writable();
        if ($this->tfaStep === 1 && $this->pendingSecret() !== null) {
            $this->tfaStep = 2;
        }
    }

    public function twoFactorBack(): void
    {
        if ($this->tfaStep === 2) {
            $this->tfaStep = 1;
            $this->resetErrorBag('tfaCode');
        }
    }

    public function cancelTwoFactor(): void
    {
        session()->forget([self::TFA_SESSION, self::TFA_SESSION_AT, self::TFA_SESSION_USER]);
        $this->tfaStep = 0;
        $this->reset('tfaCode');
        $this->resetErrorBag('tfaCode');
    }

    public function confirmTwoFactor(): void
    {
        $this->writable();
        $this->resetErrorBag('tfaCode');
        $user = $this->member();
        $secret = $this->pendingSecret();
        if ($this->tfaStep !== 2 || $secret === null || $user->two_factor_confirmed_at !== null) {
            return;
        }

        $code = (string) preg_replace('/\s+/', '', $this->tfaCode);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            $this->addError('tfaCode', __('admin.account.tfa_code_format'));

            return;
        }

        $key = 'account-2fa:'.$user->id;
        if (! $this->takeTry($key)) {
            $this->addError('tfaCode', __('admin.account.throttled', ['seconds' => max(1, RateLimiter::availableIn($key))]));

            return;
        }

        try {
            $enabled = app(TwoFactorService::class)->enable($user, $secret, $code);
        } catch (PasswordReplaced) {
            // the password this setup was opened with is no longer the account's: back to asking for it
            $this->cancelTwoFactor();
            $this->openDialog('enable');
            $this->addError('confirmPassword', __('admin.account.dlg_pw_wrong'));

            return;
        }
        if (! $enabled) {
            $this->addError('tfaCode', __('admin.account.tfa_code_wrong'));

            return;
        }

        RateLimiter::clear($key);
        session()->forget([self::TFA_SESSION, self::TFA_SESSION_AT, self::TFA_SESSION_USER]);
        // A new sign-in factor is a security event too: the member hears of it in the bell and by
        // mail (the same locked notice as turning it off), so it cannot be added quietly.
        Audit::record('auth.2fa.enabled', ['actor_id' => $user->getKey(), 'actor_label' => $user->email]);
        (new TwoFactorDisabledNotification(
            app(SiteTime::class)->now()->format('d/m/Y H:i'),
            turnedOn: true,
        ))->forCurrentSite()->locale(app()->getLocale())->tellAfterCommit($user);

        // read from what enable() has just stored on $user: never read again, or this session would take over
        // the hash of a password replaced in between and stay signed in
        $this->recoveryCodes = $user->recoveryCodes();
        $this->tfaStep = 3;
        $this->reset('tfaCode');
        $this->securityChanged($user);
    }

    /** "Xong" after the member confirmed they kept the codes: they are never shown again. */
    public function finishTwoFactor(): void
    {
        $this->tfaStep = 0;
        $this->reset('recoveryCodes');
    }

    // ───────────────────────────── move to a new phone ─────────────────────────────

    /**
     * «Chuyển sang điện thoại mới»: open step 1 with empty fields. Only while two-step sign-in is on
     * and nothing else of it is open; whatever move was pending is dropped.
     */
    public function openMove(): void
    {
        $this->writable();
        $user = $this->member();
        $this->forgetMove();
        if ($user->two_factor_confirmed_at === null || $this->tfaStep !== 0) {
            $this->mvStep = 0;

            return;
        }
        if ($this->refusedWithoutPassword($user)) {
            $this->mvStep = 0;

            return;
        }

        $this->mvStep = 1;
        $this->focus('ac-mv-pw');
    }

    /**
     * Step 1: the password (the page's re-check, rate limited) and then a code of the old app or one
     * unused recovery code (rate limited like the setup's code). A code of the old app is taken at
     * once (it never passes twice); a recovery code is only checked here and taken in step 3, so
     * «Hủy» leaves it unused. Then a new secret is made and kept in the session.
     */
    public function checkMove(): void
    {
        $this->writable();
        $this->resetErrorBag(['mvPassword', 'mvOld']);
        $user = $this->member();
        if ($this->mvStep !== 1 || $user->two_factor_confirmed_at === null) {
            return;
        }
        if ($this->refusedWithoutPassword($user, 'mvPassword')) {
            $this->focus('ac-mv-pw');

            return;
        }

        $typed = trim($this->mvOld);
        $digits = (string) preg_replace('/\s+/', '', $typed);
        $isApp = preg_match('/^\d{6}$/', $digits) === 1;
        $isRecovery = ! $isApp && TwoFactorService::looksLikeRecoveryCode($typed);
        $pwMissing = $this->mvPassword === '';
        $oldBad = $typed === '' || (! $isApp && ! $isRecovery);
        if ($pwMissing) {
            $this->addError('mvPassword', __('admin.account.pw_current_required'));
        }
        if ($typed === '') {
            $this->addError('mvOld', __('admin.account.mv_old_required'));
        } elseif ($oldBad) {
            $this->addError('mvOld', __('admin.account.mv_old_format'));
        }
        if ($pwMissing || $oldBad) {
            $this->focus($pwMissing ? 'ac-mv-pw' : 'ac-mv-old');

            return;
        }

        if (! $this->passwordMatches($user, $this->mvPassword, 'mvPassword', __('admin.account.dlg_pw_wrong'))) {
            $this->focus('ac-mv-pw');

            return;
        }

        // a code of the old app or a recovery code is a guess at the sign-in second factor: it
        // spends the budget sign-in spends (SecondFactorGuesses), so switching between the two
        // places buys no extra guesses, and a refused try is on record as sign-in's are
        $key = SecondFactorGuesses::key($user);
        if (! SecondFactorGuesses::take($user)) {
            SecondFactorGuesses::recordLocked($user, $isApp ? 'totp' : 'recovery');
            $this->addError('mvOld', __('admin.account.throttled', ['seconds' => SecondFactorGuesses::retryIn($user)]));
            $this->focus('ac-mv-old');

            return;
        }

        $service = app(TwoFactorService::class);
        $passed = $isApp ? $service->verifyOnce($user, $digits) : $service->hasRecoveryCode($user, $typed);
        if (! $passed) {
            // Unused recovery codes are all the account keeps, so a code that never existed and one
            // already used read the same: the wording names both.
            $this->addError('mvOld', $isApp ? __('admin.account.mv_old_wrong') : __('admin.account.mv_rc_wrong'));
            $this->focus('ac-mv-old');

            return;
        }

        RateLimiter::clear($key);
        session()->put(self::MOVE_SESSION, [
            'user' => Cast::int($user->getKey()),
            'step' => 2,
            'secret' => $service->generateSecret(),
            'from' => $service->fingerprint($user),
            'recovery' => $isApp ? null : TwoFactorService::recoveryDigest($typed),
            'at' => now()->getTimestamp(),
        ]);
        $this->reset('mvPassword', 'mvOld', 'mvNew');
        $this->mvUsedRecovery = ! $isApp;
        $this->mvStep = 2;
        $this->focus('ac-mv-s2');
    }

    /** Step 2 → 3, once the new code was shown (only from the session's step 2). */
    public function moveNext(): void
    {
        $this->writable();
        $move = $this->pendingMove();
        if ($move === null || $move['step'] !== 2) {
            $this->moveGone();

            return;
        }

        session()->put(self::MOVE_SESSION, [...$move, 'step' => 3]);
        $this->mvStep = 3;
        $this->focus('ac-mv-new');
    }

    /** «Quay lại» on step 3: the same new code again. */
    public function moveBack(): void
    {
        $this->writable();
        $move = $this->pendingMove();
        if ($move === null || $move['step'] !== 3) {
            $this->moveGone();

            return;
        }

        session()->put(self::MOVE_SESSION, [...$move, 'step' => 2]);
        $this->mvStep = 2;
        $this->reset('mvNew');
        $this->resetErrorBag('mvNew');
        $this->focus('ac-mv-s2');
    }

    /**
     * Step 3: a code of the new app. The secret is replaced (and the recovery code of step 1 taken)
     * in one transaction; two-step sign-in never goes off and the other recovery codes stay. On
     * record and told to the member in the bell and by mail, like turning it on or off.
     */
    public function confirmMove(): void
    {
        $this->writable();
        $this->resetErrorBag('mvNew');
        $user = $this->member();
        $move = $this->pendingMove();
        if ($move === null || $move['step'] !== 3 || $this->mvStep !== 3) {
            $this->moveGone();

            return;
        }

        $code = (string) preg_replace('/\s+/', '', $this->mvNew);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            $this->addError('mvNew', __('admin.account.tfa_code_format'));
            $this->focus('ac-mv-new');

            return;
        }

        $key = 'account-2fa:'.$user->id;
        if (! $this->takeTry($key)) {
            $this->addError('mvNew', __('admin.account.throttled', ['seconds' => max(1, RateLimiter::availableIn($key))]));
            $this->focus('ac-mv-new');

            return;
        }

        try {
            $result = app(TwoFactorService::class)->moveTo($user, $move['from'], $move['secret'], $code, $move['recovery']);
        } catch (PasswordReplaced) {
            // the password of step 1 is no longer the account's: step 1 again
            $this->forgetMove();
            $this->reset('mvPassword', 'mvOld', 'mvNew', 'mvUsedRecovery');
            $this->mvStep = 1;
            $this->addError('mvPassword', __('admin.account.dlg_pw_wrong'));
            $this->focus('ac-mv-pw');

            return;
        }
        if ($result === TwoFactorService::MOVE_WRONG_CODE) {
            $this->addError('mvNew', __('admin.account.mv_new_wrong'));
            $this->focus('ac-mv-new');

            return;
        }
        // the new app's code was right: whatever happens next, it was no wrong guess
        RateLimiter::clear($key);
        if ($result === TwoFactorService::MOVE_RECOVERY_GONE) {
            // used to sign in somewhere meanwhile: step 1 again, with another code
            $this->forgetMove();
            $this->reset('mvPassword', 'mvOld', 'mvNew', 'mvUsedRecovery');
            $this->mvStep = 1;
            $this->addError('mvOld', __('admin.account.mv_rc_used'));
            $this->focus('ac-mv-old');

            return;
        }
        if ($result !== TwoFactorService::MOVED) {
            $this->moveGone();

            return;
        }

        $this->forgetMove();
        Audit::record('auth.2fa.moved', [
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            'meta' => ['factor' => $move['recovery'] === null ? 'totp' : 'recovery'],
        ]);
        (new TwoFactorDisabledNotification(
            app(SiteTime::class)->now()->format('d/m/Y H:i'),
            moved: true,
        ))->forCurrentSite()->locale(app()->getLocale())->tellAfterCommit($user);

        $this->reset('mvPassword', 'mvOld', 'mvNew');
        $this->mvStep = 4;
        // a move begun with a recovery code leaves one code fewer
        $this->securityChanged($user);
        $this->notify(__('admin.account.mv_toast'));
        $this->focus('ac-mv-done');
    }

    /** «Hủy» at any step: the pending move is dropped, nothing changes (a recovery code stays unused). */
    public function cancelMove(): void
    {
        $this->writable();
        $this->forgetMove();
        $this->reset('mvStep', 'mvUsedRecovery', 'mvPassword', 'mvOld', 'mvNew');
        $this->resetErrorBag(['mvPassword', 'mvOld', 'mvNew']);
        $this->focus('ac-mv-open');
    }

    /** «Xong» after the move. */
    public function finishMove(): void
    {
        $this->writable();
        if ($this->mvStep !== 4) {
            return;
        }

        $this->reset('mvStep', 'mvUsedRecovery');
        $this->focus('ac-mv-open');
    }

    // ───────────────────────────── dialogs ─────────────────────────────

    /** Open a confirm dialog: turn two-factor on / regenerate codes / turn it off / link a provider (all ask for the password) or unlink one. */
    public function openDialog(string $kind, string $provider = ''): void
    {
        $this->writable();
        $user = $this->member();
        $twoFactorOn = $user->two_factor_confirmed_at !== null;

        $allowed = match ($kind) {
            'enable' => ! $twoFactorOn,
            'regen' => $twoFactorOn,
            // Nor where it must stay on (keepsAuthenticator).
            'disable' => $twoFactorOn && ! $this->keepsAuthenticator($user),
            // the dialog asks for the password: nothing to open for a member who has none
            'link' => ! $this->lacksPassword($user) && $this->linkable($user, $provider),
            'unlink' => $user->socialIdentities()->where('provider', $provider)->exists(),
            default => false,
        };
        if (! $allowed || (in_array($kind, ['enable', 'regen', 'disable'], true) && $this->refusedWithoutPassword($user))) {
            return;
        }

        $this->dialog = $kind;
        $this->dialogProvider = in_array($kind, ['link', 'unlink'], true) ? $provider : '';
        $this->reset('confirmPassword', 'recoveryCodes');
        $this->resetErrorBag('confirmPassword');
        $this->dialogOpen = true;
    }

    public function closeDialog(): void
    {
        if ($this->dialog === 'email') {
            // only the change pending in this browser session is dropped (EmailChange::cancel)
            app(EmailChange::class)->cancel($this->member(), session()->getId());
            $this->resetEmailChange();
        }
        $this->endPasskeyDialog();
        $this->dialogOpen = false;
        $this->dialog = '';
        $this->dialogProvider = '';
        $this->reset('confirmPassword', 'recoveryCodes');
        $this->resetErrorBag('confirmPassword');
    }

    public function regenerateRecoveryCodes(): void
    {
        $this->writable();
        $this->resetErrorBag('confirmPassword');
        $user = $this->member();
        if ($this->dialog !== 'regen' || $user->two_factor_confirmed_at === null) {
            return;
        }
        if ($this->refusedWithoutPassword($user, 'confirmPassword')) {
            return;
        }
        if (! $this->passwordMatches($user, $this->confirmPassword, 'confirmPassword', __('admin.account.dlg_pw_wrong'))) {
            return;
        }

        $codes = app(TwoFactorService::class)->generateRecoveryCodes();
        if (! $this->saveUnderCheckedPassword($user, ['two_factor_recovery_codes' => $codes])) {
            return;
        }
        Audit::record('auth.2fa.recovery_regenerated', ['actor_id' => $user->getKey(), 'actor_label' => $user->email]);

        $this->recoveryCodes = $codes;
        $this->dialog = 'codes';
        $this->reset('confirmPassword');
        $this->securityChanged($user);
    }

    public function disableTwoFactor(): void
    {
        $this->writable();
        $user = $this->member();
        abort_if($this->keepsAuthenticator($user), 403);
        $this->resetErrorBag('confirmPassword');
        if ($this->dialog !== 'disable' || $user->two_factor_confirmed_at === null) {
            return;
        }
        if ($this->refusedWithoutPassword($user, 'confirmPassword')) {
            return;
        }
        if (! $this->passwordMatches($user, $this->confirmPassword, 'confirmPassword', __('admin.account.dlg_pw_wrong'))) {
            return;
        }

        $saved = $this->saveUnderCheckedPassword($user, [
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_secret_set_at' => null,
        ]);
        if (! $saved) {
            return;
        }

        // Weakening sign-in is a security event: on record, and the member is told in the bell
        // and by mail (a locked notice), so a hijacked session cannot do it quietly.
        Audit::record('auth.2fa.disabled', ['actor_id' => $user->getKey(), 'actor_label' => $user->email]);
        (new TwoFactorDisabledNotification(
            app(SiteTime::class)->now()->format('d/m/Y H:i'),
        ))->forCurrentSite()->locale(app()->getLocale())->tellAfterCommit($user);

        $this->closeDialog();
        $this->tfaStep = 0;
        $this->securityChanged($user);
    }

    /**
     * Saves $values on the member with their row locked, while the account still has the password the
     * dialog just checked. False, with nothing saved and the line of a wrong password, when it does not.
     *
     * @param  array<string, mixed>  $values
     */
    private function saveUnderCheckedPassword(User $user, array $values): bool
    {
        try {
            DB::transaction(static function () use ($user, $values): void {
                $user->lockUnderSamePassword();
                $user->forceFill($values)->save();
            });
        } catch (PasswordReplaced) {
            $this->addError('confirmPassword', __('admin.account.dlg_pw_wrong'));

            return false;
        }

        return true;
    }

    /**
     * «Liên kết»: the member's password again (ConfirmIdentity, with its own try limit), then on to the
     * provider. The confirmation is a one-time grant the start of the link spends (SocialLinkGrant), so
     * opening the start's address without it links nothing. The console's start takes only this page's
     * form post (CSRF token), which the browser sends on account-link-start.
     */
    public function linkProvider(): void
    {
        $this->writable();
        $this->resetErrorBag('confirmPassword');
        $user = $this->member();
        if ($this->dialog !== 'link') {
            return;
        }
        $provider = $this->dialogProvider;
        if (! $this->linkable($user, $provider)) {
            $this->closeDialog();

            return;
        }

        $check = app(ConfirmIdentity::class)->password($user, $this->confirmPassword);
        if (! $check->confirmed()) {
            $this->addError('confirmPassword', $this->identityRefused($check, $user));
            $this->focus('ac-dlg-pw');

            return;
        }

        SocialLinkGrant::put($user, $provider);
        $this->closeDialog();
        if (AdminPlane::isPlatform()) {
            $this->dispatch('account-link-start', provider: $provider);

            return;
        }
        $this->redirectRoute('admin.oauth.start', ['provider' => $provider, 'purpose' => 'connect'], navigate: false);
    }

    public function unlinkProvider(): void
    {
        $this->writable();
        $user = $this->member();
        if ($this->dialog !== 'unlink') {
            return;
        }

        $provider = $this->dialogProvider;
        $links = $user->socialIdentities()->pluck('provider')->all();
        // Never remove the last way in: a member with no password keeps their only link.
        if (! in_array($provider, $links, true) || ($this->lacksPassword($user) && count($links) === 1)) {
            $this->closeDialog();

            return;
        }

        $user->socialIdentities()->where('provider', $provider)->delete();
        Audit::record('auth.social.unlinked', [
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            'meta' => ['provider' => $provider],
        ]);

        $this->closeDialog();
    }

    // ───────────────────────────── passkeys ─────────────────────────────

    /**
     * «Thêm khóa truy cập»: the add dialog at step 1 (the password), only while adding is open
     * (passkeyLock()). The passkeys are the member's own on the host the page is open on.
     */
    public function openPasskeyAdd(): void
    {
        $this->writable();
        $user = $this->member();
        if ($this->passkeyLock($user, $this->passkeyQuery($user)->count()) !== null) {
            return;
        }

        $this->openPasskeyDialog('pkAdd', 'ask');
    }

    /** «Đổi tên»: the name step for one of the member's own passkeys on this host (no password). */
    public function openPasskeyRename(string $ulid): void
    {
        $this->writable();
        $passkey = Str::isUlid($ulid) ? $this->passkeyQuery($this->member())->where('ulid', $ulid)->first(['id', 'name', 'credential']) : null;
        if ($passkey === null) {
            return;
        }

        $this->openPasskeyDialog('pkRen', 'name', $ulid);
        $this->pkName = self::passkeyName($passkey);
        $this->focus('ac-pk-name');
    }

    /** «Xóa»: the confirmation for one of the member's own passkeys on this host (no password). */
    public function openPasskeyRemove(string $ulid): void
    {
        $this->writable();
        if (! Str::isUlid($ulid) || ! $this->passkeyQuery($this->member())->where('ulid', $ulid)->exists()) {
            return;
        }

        $this->openPasskeyDialog('pkDel', 'confirm', $ulid);
    }

    /**
     * Step 1 → 2 of adding: the password again (ConfirmIdentity, with its own try limit), then the
     * options for the browser's prompt, sent to admin-passkey.js (account-passkey-create).
     */
    public function passkeyOptions(): void
    {
        $this->writable();
        $this->resetErrorBag('confirmPassword');
        $user = $this->member();
        if ($this->dialog !== 'pkAdd' || $this->pkStep !== 'ask') {
            return;
        }
        if ($this->passkeyLock($user, $this->passkeyQuery($user)->count()) !== null) {
            $this->closeDialog();

            return;
        }

        $options = app(AccountPasskeys::class)->options($user, $this->confirmPassword);
        if ($options instanceof IdentityCheck) {
            $this->addError('confirmPassword', $this->identityRefused($options, $user));
            $this->focus('ac-dlg-pw');

            return;
        }

        $this->reset('confirmPassword');
        $this->pkOptions = $options;
        $this->pkOptionsUntil = now()->getTimestamp() + PasskeyService::TTL;
        $this->pkStep = 'wait';
        $this->promptPasskey();
    }

    /** «Thử lại» at step 2: the same options while their challenge lives, else back to the password. */
    public function passkeyRetry(): void
    {
        $this->writable();
        if ($this->dialog !== 'pkAdd' || $this->pkStep !== 'wait' || $this->pkWaiting) {
            return;
        }
        if ($this->pkOptions === '' || $this->pkOptionsUntil <= now()->getTimestamp()) {
            $this->reset('pkOptions', 'pkOptionsUntil', 'pkError');
            $this->pkStep = 'ask';
            $this->focus('ac-dlg-pw');

            return;
        }

        $this->promptPasskey();
    }

    /**
     * The browser made a passkey (its JSON answer): kept under its suggested name, the member told
     * in the bell and by mail (AccountPasskeys), then step 3 names it. A refused answer (the
     * challenge ran out, the password or address changed since, another add filled the ten) is said as one: the
     * member did confirm, and «Thử lại» starts from the password again. $discoverable: what the browser said of the passkey (AccountPasskeys::add()).
     */
    public function passkeyCreated(string $response, mixed $discoverable = null): void
    {
        $this->writable();
        if ($this->dialog !== 'pkAdd' || $this->pkStep !== 'wait' || ! $this->pkWaiting) {
            return;
        }

        $this->reset('pkOptions', 'pkOptionsUntil');
        $this->pkWaiting = false;
        try {
            $passkey = app(AccountPasskeys::class)->add($this->member(), $response, discoverable: $discoverable);
        } catch (PasswordReplaced) {
            // the password of step 1 is no longer the account's: step 1 again
            $this->pkError = '';
            $this->pkStep = 'ask';
            $this->addError('confirmPassword', __('admin.account.dlg_pw_wrong'));
            $this->focus('ac-dlg-pw');

            return;
        }
        if ($passkey === null) {
            $this->pkError = 'refused';

            return;
        }

        $this->pkFresh = $this->pkTarget = $passkey->ulid;
        $this->pkName = $this->pkSuggested = (string) $passkey->name;
        $this->pkError = '';
        $this->pkStep = 'name';
        $this->focus('ac-pk-name');
        $this->securityChanged($this->member());
    }

    /** The browser's prompt ended without a passkey: 'exists' (this device has one already), 'cancel' (closed or timed out), else the browser could not make one. */
    public function passkeyFailed(string $reason): void
    {
        $this->writable();
        if ($this->dialog !== 'pkAdd' || $this->pkStep !== 'wait' || ! $this->pkWaiting) {
            return;
        }

        $this->pkWaiting = false;
        $this->pkError = in_array($reason, ['exists', 'cancel'], true) ? $reason : 'failed';
    }

    /** «Lưu khóa» (step 3 of adding) or «Lưu tên» (renaming): 1 to PASSKEY_NAME_MAX characters once cleaned. */
    public function savePasskeyName(): void
    {
        $this->writable();
        $this->resetErrorBag('pkName');
        if (! in_array($this->dialog, ['pkAdd', 'pkRen'], true) || $this->pkStep !== 'name') {
            return;
        }

        $name = self::plain($this->pkName);
        $length = mb_strlen($name);
        if ($length === 0 || $length > self::PASSKEY_NAME_MAX) {
            $this->addError('pkName', __($length === 0 ? 'admin.account.pk_name_required' : 'admin.account.pk_name_long'));
            $this->focus('ac-pk-name');

            return;
        }

        $adding = $this->dialog === 'pkAdd';
        $saved = ($adding && $name === $this->pkSuggested)
            || app(AccountPasskeys::class)->rename($this->member(), $this->pkTarget, $name);
        if ($saved) {
            $this->notify(__($adding ? 'admin.account.pk_added_toast' : 'admin.account.pk_renamed_toast', ['name' => $name]));
        }
        // the toast is said: closing must not say «added» again under the suggested name
        $this->pkStep = '';
        $this->closeDialog();
    }

    /**
     * «Xóa khóa»: removes the passkey (the member is told in the bell and by mail), then hands the
     * passkeys this host still accepts to the browser (account-passkey-signal), so a provider that
     * listens hides the removed one. The toast says how many outside applications stopped with it.
     */
    public function removePasskey(): void
    {
        $this->writable();
        if ($this->dialog !== 'pkDel' || $this->pkStep !== 'confirm') {
            return;
        }

        $user = $this->member();
        $passkey = $this->passkeyQuery($user)->where('ulid', $this->pkTarget)->first(['id', 'name', 'credential']);
        $name = $passkey === null ? '' : self::passkeyName($passkey);
        $accepted = app(AccountPasskeys::class)->remove($user, $this->pkTarget);
        if ($accepted !== null) {
            $this->dispatch('account-passkey-signal', accepted: $accepted->toArray());
            $this->notify($accepted->connectionsEnded > 0
                ? trans_choice('admin.account.pk_removed_ended_toast', $accepted->connectionsEnded, ['name' => $name])
                : __('admin.account.pk_removed_toast', ['name' => $name]));
            if ($this->pkFresh === $this->pkTarget) {
                $this->pkFresh = '';
            }
            $this->securityChanged($user);
        }
        $this->closeDialog();
    }

    /**
     * The shared dialog's `dismiss`: Escape, the backdrop or ✕ hid it in the browser, which sends the
     * closed state (updatedDialogOpen) with this call at once, so a pending email change is dropped
     * then and not at its expiry. Any other dialog is left to updatedDialogOpen. Not #[Renderless]:
     * closing a passkey dialog may raise the toast, which is drawn outside the dialog.
     */
    public function dismissDialog(): void
    {
        $this->writable();
        if ($this->dialog === 'email') {
            $this->closeDialog();
        }
    }

    /**
     * The dialog was closed from the browser (Escape, the backdrop, ✕): a passkey dialog or the
     * email change ends as «Hủy» would.
     */
    public function updatedDialogOpen(bool $open): void
    {
        if (! $open && in_array($this->dialog, ['pkAdd', 'pkRen', 'pkDel', 'email'], true)) {
            $this->closeDialog();
        }
    }

    // ───────────────────────────── sign-in email ─────────────────────────────

    /**
     * "Đổi email": open the «Đổi email đăng nhập» dialog at its first step. An account without a
     * password cannot change its email (it would pass with no secret at all); it sets one first.
     */
    public function openEmailChange(): void
    {
        $this->writable();
        $user = $this->member();
        app(EmailChange::class)->cancel($user, session()->getId());
        $this->resetEmailChange();
        if ($this->lacksPassword($user)) {
            $this->notify(__('admin.account.em_no_password'), 'info');

            return;
        }

        $this->emailStep = 1;
        $this->dialog = 'email';
        $this->dialogProvider = '';
        $this->dialogOpen = true;
        $this->focus('ac-em-new');
    }

    /**
     * Step 2 with the authenticator app: «Dùng mã khôi phục» ↔ «Dùng mã trên ứng dụng». The field
     * and its error start empty again; which code is checked is still decided by verifyEmailFactor.
     */
    public function toggleEmailRecovery(): void
    {
        $this->writable();
        if ($this->emailStep !== 2 || $this->emailFactor !== EmailChange::FACTOR_APP) {
            return;
        }

        $this->emailUseRecovery = ! $this->emailUseRecovery;
        $this->reset('emailFactorCode');
        $this->resetErrorBag('emailFactorCode');
        $this->focus('ac-em-f');
    }

    /** Checked when the member leaves the field. */
    public function updatedNewEmail(): void
    {
        $this->resetErrorBag('newEmail');
        if (trim($this->newEmail) !== '') {
            $this->checkNewEmail($this->member());
        }
    }

    /**
     * Step 1: the new address and the password. Whether another account holds the address is not
     * told here (nor anywhere before its mailbox code is typed), so the change cannot be used to
     * find out who has an account. Then the second step: the app, or a code to the current address.
     */
    public function startEmailChange(): void
    {
        $this->writable();
        $this->resetErrorBag(['newEmail', 'emailPassword']);
        $user = $this->member();
        if ($this->emailStep !== 1 || $this->lacksPassword($user)) {
            return;
        }

        $new = $this->checkNewEmail($user);
        $pwMissing = $this->emailPassword === '';
        if ($pwMissing) {
            $this->addError('emailPassword', __('admin.account.dlg_pw_required'));
        }
        if ($pwMissing || $new === null || ! $this->passwordMatches($user, $this->emailPassword, 'emailPassword', __('admin.account.dlg_pw_wrong'))) {
            $this->focus($new === null ? 'ac-em-new' : 'ac-em-pw');

            return;
        }

        $change = app(EmailChange::class);
        $this->emailFactor = $change->begin($user, session()->getId(), $new);
        $this->newEmail = $new;
        $this->reset('emailPassword', 'emailFactorCode', 'emailUseRecovery', 'emailCode');
        $this->emailSentTo = '';
        if ($this->emailFactor === EmailChange::FACTOR_MAIL) {
            $this->emailSentTo = $user->email;
        }
        $this->emailStep = 2;
        if ($this->emailFactor === EmailChange::FACTOR_MAIL && $this->mailEmailCode($user) !== EmailChange::SENT) {
            $this->notify($this->emailSendRefused(), 'info');
        }
        $this->focus('ac-em-f');
    }

    /** Step 2: the code of the second step; once it passes, a code goes to the new address. */
    public function verifyEmailFactor(): void
    {
        $this->writable();
        $this->resetErrorBag('emailFactorCode');
        $user = $this->member();
        if ($this->emailStep !== 2) {
            return;
        }

        $recovery = $this->emailUseRecovery && $this->emailFactor === EmailChange::FACTOR_APP;
        $code = $recovery ? trim($this->emailFactorCode) : (string) preg_replace('/\s+/', '', $this->emailFactorCode);
        if ($recovery ? $code === '' : preg_match('/^\d{6}$/', $code) !== 1) {
            $this->addError('emailFactorCode', match (true) {
                $recovery => __('admin.account.em_recovery_wrong'),
                $this->emailNoCode() => __('admin.account.em_no_code'),
                default => __('admin.account.tfa_code_format'),
            });
            $this->focus('ac-em-f');

            return;
        }

        $change = app(EmailChange::class);
        $result = $change->passFactor($user, session()->getId(), $code, $recovery);
        if ($result !== EmailChange::PASSED) {
            $this->emailCodeRefused('emailFactorCode', $result, $user, $recovery);

            return;
        }

        if ($recovery) {
            // a recovery code was used up: the top bar's reminder may now ask for a new set
            $this->securityChanged($user);
        }
        $this->emailSentTo = (string) $change->newAddress($user, session()->getId());
        $this->reset('emailFactorCode', 'emailUseRecovery', 'emailCode');
        $this->emailStep = 3;
        $this->focus('ac-em-code');
        $sent = $this->mailEmailCode($user) === EmailChange::SENT;
        // one toast at a time: when the code must wait, the member still learns how many recovery codes are left
        $said = array_filter([
            $recovery ? __('admin.account.em_rc_used', ['count' => count($user->recoveryCodes())]) : '',
            $sent ? '' : $this->emailSendRefused(),
        ]);
        if ($said !== []) {
            $this->notify(implode(' ', $said), $sent ? 'success' : 'info');
        }
    }

    /**
     * "Gửi lại mã": the code of the current step again, after the cooldown and within the hourly
     * caps. When either refuses it, digits already typed stay: the code mailed last still counts.
     */
    public function resendEmailCode(): void
    {
        $this->writable();
        $user = $this->member();
        $toNew = $this->emailStep === 3;
        if (! $toNew && ! ($this->emailStep === 2 && $this->emailFactor === EmailChange::FACTOR_MAIL)) {
            return;
        }

        $result = $this->mailEmailCode($user);
        match ($result) {
            EmailChange::SENT => $this->notify(__('admin.account.em_resent', ['email' => $this->emailSentTo])),
            EmailChange::WAIT, EmailChange::CAPPED => $this->notify($this->emailSendRefused(), 'info'),
            default => $this->emailChangeGone(),
        };
        $field = $toNew ? 'emailCode' : 'emailFactorCode';
        // an older error would hide the hint, or still ask for the press just made
        $this->resetErrorBag($field);
        if (! in_array($result, [EmailChange::WAIT, EmailChange::CAPPED], true)) {
            $this->reset($field);
        }
    }

    /**
     * Step 3: the code mailed to the new address. The account moves to the address that code went
     * to (never the field as it reads now), the old address is told, every other device is signed
     * out (it signed in under the old address; a support session too) and this one gets a new
     * session id.
     */
    public function confirmEmailChange(): void
    {
        $this->writable();
        $this->resetErrorBag('emailCode');
        $user = $this->member();
        if ($this->emailStep !== 3) {
            return;
        }

        $code = (string) preg_replace('/\s+/', '', $this->emailCode);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            $this->addError('emailCode', __($this->emailNoCode() ? 'admin.account.em_no_code' : 'admin.account.tfa_code_format'));
            $this->focus('ac-em-code');

            return;
        }

        $result = app(EmailChange::class)->confirm($user, session()->getId(), $code);
        if ($result === EmailChange::TAKEN) {
            $this->addError('emailCode', __('admin.account.em_taken'));
            $this->focus('ac-em-code');

            return;
        }
        if ($result !== EmailChange::CHANGED) {
            $this->emailCodeRefused('emailCode', $result, $user, false);

            return;
        }

        // Unlike a password change nothing else signs those devices out, so a failure is said out loud.
        // A failed statement or a lock conflict there undoes that device's own savepoint alone, and the
        // request's transaction still commits the change; without that transaction nothing was changed.
        $open = OpenTransaction::now();
        try {
            $others = app(SignedInDevices::class)->signOutOthers($user, session()->getId())['members'];
        } catch (Throwable $e) {
            $open->goneThrows($e);
            report($e);
            $others = null;
        }
        session()->regenerate(true);
        $this->resetEmailChange();
        $this->closeEmailDialog();
        match (true) {
            $others === null => $this->notify(__('admin.account.em_done_others_kept'), 'error'),
            $others > 0 => $this->notify(__('admin.account.em_done_others', ['count' => $others])),
            default => $this->notify(__('admin.account.em_done')),
        };
    }

    /** "Quay lại": back to the address, which starts the change again (password and second step too). */
    public function backEmailChange(): void
    {
        $this->writable();
        if ($this->emailStep < 2) {
            return;
        }

        app(EmailChange::class)->cancel($this->member(), session()->getId());
        $new = $this->newEmail;
        $this->resetEmailChange();
        $this->newEmail = $new;
        $this->emailStep = 1;
        $this->focus('ac-em-pw');
    }

    /** «Hủy»: drop the change and close the dialog. */
    public function cancelEmailChange(): void
    {
        $this->writable();
        app(EmailChange::class)->cancel($this->member(), session()->getId());
        $this->resetEmailChange();
        $this->closeEmailDialog();
    }

    // ───────────────────────────── preferences ─────────────────────────────

    public function setLocale(string $code): void
    {
        $this->writable();
        if (! in_array($code, Locales::codes(), true)) {
            return;
        }

        session(['locale' => $code]);
        UserPreferences::set($this->member(), ['locale'], $code);

        // The whole admin changes language: reload the page in it.
        $this->redirectRoute(AdminPlane::prefix().'.account', ['tab' => 'prefs']);
    }

    /** Light, dark, or follow the device ('auto'); the member's own pick wins over the site default. */
    public function setScheme(string $scheme): void
    {
        $this->writable();
        if (! in_array($scheme, [...AdminChromeResolver::FIELDS['scheme'], AdminChromeResolver::SCHEME_AUTO], true)) {
            return;
        }

        $this->savePreference(['theme', 'scheme'], $scheme);
    }

    public function setTextSize(string $size): void
    {
        $this->writable();
        if (! in_array($size, AdminChromeResolver::FIELDS['text_size'], true)) {
            return;
        }

        $this->savePreference(['theme', 'text_size'], $size);
    }

    /** "Về mặc định": drop the member's own size, the site default applies again. */
    public function resetTextSize(): void
    {
        $this->writable();
        UserPreferences::forget($this->member(), ['theme', 'text_size']);
        $this->repaint();
    }

    public function setMotion(string $motion): void
    {
        $this->writable();
        if (! in_array($motion, AdminChromeResolver::FIELDS['motion'], true)) {
            return;
        }

        $this->savePreference(['theme', 'motion'], $motion);
    }

    /** "Tương phản cao": high or normal, the member's own from then on (no longer the device's). */
    public function setContrast(string $contrast): void
    {
        $this->writable();
        if (! in_array($contrast, AdminChromeResolver::FIELDS['contrast'], true)) {
            return;
        }

        $this->savePreference(['theme', 'contrast'], $contrast);
    }

    /**
     * Turn one notification kind on or off for one channel. Locked kinds, kinds the member does
     * not receive, and channels the kind is not sent on are refused.
     */
    public function setNotification(string $kind, string $channel, bool $on): void
    {
        $this->writable();
        $user = $this->member();
        $spec = NotificationKinds::all()[$kind] ?? null;

        $channelOk = $channel === 'in_app' || ($channel === 'mail' && in_array($kind, self::MAILED, true));
        if ($spec === null || $spec['locked'] || ! $channelOk || ! $this->receives($user, $kind)) {
            return;
        }

        UserPreferences::set($user, ['notifications', $kind, $channel], $on);
        UserPreferences::reload($user);
        $this->savedNote = 'ntf';
    }

    public function render(): View
    {
        $user = $this->member();
        $readOnly = app(SupportSession::class)->active();
        $twoFactorOn = $user->two_factor_confirmed_at !== null;
        $secret = $this->tfaStep === 1 || $this->tfaStep === 2 ? $this->pendingSecret() : null;
        // A setup on screen whose record is gone (expired, or another account's): closed, never an empty step.
        if (in_array($this->tfaStep, [1, 2], true) && ($secret === null || $twoFactorOn)) {
            $this->cancelTwoFactor();
            $secret = null;
            if (! $twoFactorOn) {
                $this->notify(__('admin.account.tfa_gone'), 'info');
            }
        }
        // A step 2 or 3 on screen whose record is gone (expired, or another account's): closed, as a step would.
        $move = in_array($this->mvStep, [2, 3], true) ? $this->pendingMove() : null;
        if (in_array($this->mvStep, [2, 3], true) && $move === null) {
            $this->moveGone();
        }
        $moveSecret = $this->mvStep === 2 && $twoFactorOn ? $move['secret'] ?? null : null;
        $platform = AdminPlane::isPlatform();
        $passkeyCard = $this->passkeyCard($user, $twoFactorOn);
        $codesLeft = count($user->recoveryCodes());
        $twoFactorSince = $twoFactorOn ? app(SiteTime::class)->forDisplay($user->two_factor_confirmed_at)?->format('d/m/Y') : null;

        $view = view('admin::livewire.account', [
            'user' => $user,
            'platform' => $platform,
            'platformName' => $platform ? app(PlatformBrand::class)->name() : '',
            'readOnly' => $readOnly,
            'initials' => self::initials($user->name),
            'roleLabel' => RoleLabel::topOf($user),
            'siteName' => ! $platform && app(CurrentSite::class)->hasId() ? app(SiteDirectory::class)->nameOfCurrent(app(CurrentSite::class)) : '',
            'twoFactorOn' => $twoFactorOn,
            // on a website: whoever may open nothing else there until the app is on
            'needTwoFactor' => ! $twoFactorOn && ($platform || app(RequireWebsiteAuthenticator::class)->holds(request())),
            // a support session has its own reason, which comes first
            'noPassword' => ! $readOnly && $this->lacksPassword($user),
            // only the «Bảo mật» tab shows it: other tabs ask nothing more of the database
            'keepsAuthenticator' => $this->tab === 'security' && $this->keepsAuthenticator($user),
            // whose rule the lines name: the platform's for its staff, else the website's
            'staffAccount' => $this->tab === 'security' && $this->isPlatformStaff($user),
            'passwordMin' => $this->tab === 'security' ? app(SignInRules::class)->sharedPasswordMin() : 0,
            'twoFactorSince' => $twoFactorSince,
            'codesLeft' => $codesLeft,
            'emailCapText' => $this->emailCapText(),
            // with no code mailed in this step the step line never says one was, not even once the hour is over
            'emailNotSent' => $this->emailCap === 'entry' || $this->emailCapHolds(),
            'emailNoCode' => $this->emailNoCode(),
            'tfaQr' => $secret !== null ? app(TwoFactorService::class)->qrSvg($user, $secret) : null,
            'tfaKey' => $secret !== null ? implode(' ', str_split($secret, 4)) : null,
            'tfaRawKey' => $secret,
            'mvQr' => $moveSecret !== null ? app(TwoFactorService::class)->qrSvg($user, $moveSecret) : null,
            'mvKey' => $moveSecret !== null ? implode(' ', str_split($moveSecret, 4)) : null,
            'mvRawKey' => $moveSecret,
            'providers' => $this->providerRows($user),
            // platform staff may link an account but never sign in by it: the «Tài khoản liên kết» tab says so
            'linkedStaff' => $this->tab === 'linked' && $this->isPlatformStaff($user),
            'locales' => Locales::available(),
            'prefs' => $this->preferenceState($user),
            'noticeGroups' => $this->noticeGroups($user),
            ...$passkeyCard,
            ...$this->securityCheckCard($user, $passkeyCard['passkeys'], $twoFactorSince),
            ...($this->tab === 'sessions' ? $this->deviceRows($user) : ['devices' => [], 'deviceOthers' => 0]),
        ]);
        $view->layout($platform ? 'admin::layouts.platform' : 'admin::layouts.app');
        $view->title(__('admin.account.title'));

        return $view;
    }

    // ───────────────────────────── helpers ─────────────────────────────

    /**
     * «Kiểm tra bảo mật» at the top of «Bảo mật» (board 23): the account's security tasks, safest
     * first, from the same source as the account menu's reminder (SecurityCheck), built from the
     * passkey rows the tab already lists, so it asks the database nothing more. A done task reads
     * «Đã xong»; «Thiết bị đang đăng nhập» closes the list (neutral, never counted). Only a task
     * still to do counts in the chip; whether its button shows is the view's call (support session,
     * a locked passkey add).
     *
     * @param  list<array<string, mixed>>  $passkeys
     * @return array{checkRows: list<array{key: string, icon: string, tone: string, name: string, desc: string, done: bool}>, checkTodo: int, checkWarn: bool}
     */
    private function securityCheckCard(User $user, array $passkeys, ?string $twoFactorSince): array
    {
        if ($this->tab !== 'security') {
            return ['checkRows' => [], 'checkTodo' => 0, 'checkWarn' => false];
        }

        $check = SecurityCheck::of($user, $passkeys !== []);
        $t = self::accountText(...);
        $rows = [
            $check->hasPasskey
                ? ['key' => 'passkey', 'icon' => 'ri-fingerprint', 'tone' => 'ok', 'name' => $t('chk_pk_name'), 'desc' => $t('chk_pk_ok', ['count' => count($passkeys)]), 'done' => true]
                : ['key' => 'passkey', 'icon' => 'ri-fingerprint', 'tone' => $check->appOn ? 'info' : 'warn', 'name' => $t('chk_pk_name'), 'desc' => $t('chk_pk_todo'), 'done' => false],
            $check->appOn
                ? ['key' => 'app', 'icon' => 'ri-smartphone', 'tone' => 'ok', 'name' => $t('chk_app_name'), 'desc' => $t('chk_app_ok', ['date' => (string) $twoFactorSince]), 'done' => true]
                : ['key' => 'app', 'icon' => 'ri-smartphone', 'tone' => 'warn', 'name' => $t('chk_app_name'), 'desc' => $t('chk_app_todo'), 'done' => false],
        ];
        if ($check->appOn) {
            $rows[] = $check->fewCodes()
                ? ['key' => 'codes', 'icon' => 'ri-key-2', 'tone' => 'warn', 'name' => $t('chk_codes_name'), 'desc' => $t('chk_codes_few', ['count' => $check->codesLeft]), 'done' => false]
                : ['key' => 'codes', 'icon' => 'ri-key-2', 'tone' => 'ok', 'name' => $t('chk_codes_name'), 'desc' => $t('chk_codes_ok', ['count' => $check->codesLeft]), 'done' => true];
        }
        $rows[] = ['key' => 'devices', 'icon' => 'ri-computer', 'tone' => 'neutral', 'name' => $t('chk_dev_name'), 'desc' => $t('chk_dev_desc'), 'done' => false];

        return ['checkRows' => $rows, 'checkTodo' => count($check->todo()), 'checkWarn' => $check->warns()];
    }

    /** @param array<string, int|string> $replace */
    private static function accountText(string $key, array $replace = []): string
    {
        return Cast::string(__('admin.account.'.$key, $replace));
    }

    /**
     * What the passkey card and its dialogs draw (read on the «Bảo mật» tab only, where they are). «Chưa có bước 2» shows
     * when this account can sign in with no second step at all: no authenticator app, and no
     * password (a password sign-in always asks for an emailed code, Login), so only Google or
     * Facebook vouching for the mailbox lets it in; platform staff never skip the code. The card says a passkey
     * signs in alone (`passkeyAlone`) where the switch of this website, or of the console, is on, unless the member
     * has passkeys here and none of them may (Passkey::canSignInAlone()); its text tells when one passes step two first.
     * The outside applications that would stop with a passkey are counted only while its removal is being confirmed.
     *
     * @return array{passkeys: list<array{ulid: string, name: string, provider: ?string, icon: string, synced: bool, alone: bool, meta: string}>, passkeyHost: string, passkeyLock: ?string, passkeyLeft: int, passkeyNoStep: bool, passkeyAlone: bool, passkeyTarget: ?array{ulid: string, name: string, provider: ?string, icon: string, synced: bool, alone: bool, meta: string}, passkeyConnections: int}
     */
    private function passkeyCard(User $user, bool $twoFactorOn): array
    {
        if ($this->tab !== 'security') {
            return ['passkeys' => [], 'passkeyHost' => '', 'passkeyLock' => null, 'passkeyLeft' => 0, 'passkeyNoStep' => false, 'passkeyAlone' => false, 'passkeyTarget' => null, 'passkeyConnections' => 0];
        }

        $rows = $this->passkeyRows($user);
        $target = null;
        foreach ($rows as $row) {
            if ($this->pkTarget !== '' && $row['ulid'] === $this->pkTarget) {
                $target = $row;
            }
        }

        return [
            'passkeys' => $rows,
            'passkeyHost' => request()->getHost(),
            'passkeyLock' => $this->passkeyLock($user, count($rows)),
            'passkeyLeft' => max(0, PasskeyService::MAX_PER_HOST - count($rows)),
            'passkeyNoStep' => ! $twoFactorOn && $this->lacksPassword($user) && ! $this->keepsAuthenticator($user),
            'passkeyAlone' => ($rows === [] || in_array(true, array_column($rows, 'alone'), true)) && app(PasskeyFirstSwitch::class)->on(),
            'passkeyTarget' => $target,
            'passkeyConnections' => $this->dialog === 'pkDel' && $target !== null ? app(OutsideConnections::class)->countOf($user->id) : 0,
        ];
    }

    /**
     * The rows of "Phiên đăng nhập": this device first, then the others by last use. A support
     * session is not listed yet (its row waits for its design); ending every other device still
     * ends it, so it counts among the others (deviceOthers): the member is never told nobody else is
     * signed in while staff are. During a support session the staff member's own session is not
     * shown either.
     *
     * @return array{devices: list<array{key: string, current: bool, icon: string, device: string, meta: string, out: string}>, deviceOthers: int}
     */
    private function deviceRows(User $user): array
    {
        $current = app(CurrentSite::class);
        $support = app(SupportSession::class)->active();
        $all = app(SignedInDevices::class)->rows($user, session()->getId(), request()->userAgent(), $current->hasId() ? $current->id() : null);
        $others = count(array_filter($all, fn (array $row): bool => ! $row['current']));
        $rows = array_values(array_filter(
            $all,
            // staff signed in for support see the member's devices, never their own as "Thiết bị này"
            fn (array $row): bool => $row['kind'] === SignedInDevices::KIND_MEMBER && ! ($row['current'] && $support),
        ));

        $siteIds = array_values(array_unique(array_filter(array_column($rows, 'site_id'), is_int(...))));
        $names = $siteIds === [] ? [] : Site::withTrashed()->whereIn('id', $siteIds)->pluck('name', 'id')->all();

        $shown = [];
        foreach ($rows as $row) {
            $device = self::deviceLabel($row['device']);
            $browser = self::browserLabel($row['browser']);
            $site = $row['site_id'] === null
                ? __('admin.account.ses_platform')
                : (trim(Cast::string($names[$row['site_id']] ?? null)) ?: __('admin.account.ses_site_unknown'));
            $shown[] = [
                'key' => $row['key'],
                'current' => $row['current'],
                'icon' => self::DEVICE_ICONS[$row['device']] ?? 'ri-device',
                'device' => $device,
                'meta' => implode(' · ', [$browser, $site, $row['current'] ? __('admin.account.ses_active') : $this->lastUsed($row['last'])]),
                'out' => __('admin.account.ses_out_label', ['device' => $device, 'browser' => $browser]),
            ];
        }

        return ['devices' => $shown, 'deviceOthers' => $others];
    }

    /** When a device was last used, in the site's time: the index knows it to THROTTLE seconds. */
    private function lastUsed(int $timestamp): string
    {
        $time = app(SiteTime::class);
        $at = $time->forDisplay(CarbonImmutable::createFromTimestamp($timestamp));
        $now = $time->now();
        if ($at === null) {
            return '';
        }

        $seconds = max(0, $now->getTimestamp() - $at->getTimestamp());

        return match (true) {
            $seconds < SignedInDevices::THROTTLE => __('admin.account.ses_active'),
            $seconds < 3600 => __('admin.account.ses_minutes', ['n' => intdiv($seconds, 60)]),
            $at->isSameDay($now) => __('admin.account.ses_hours', ['n' => intdiv($seconds, 3600)]),
            $at->isSameDay($now->subDay()) => __('admin.account.ses_yesterday', ['time' => $at->format('H:i')]),
            default => __('admin.account.ses_on', ['date' => $at->format('d/m/Y'), 'time' => $at->format('H:i')]),
        };
    }

    private static function deviceLabel(string $device): string
    {
        return __('admin.account.ses_dev_'.(in_array($device, SignedInDevices::DEVICES, true) ? $device : 'other'));
    }

    /** Browser names are names: written as their makers write them, in every language. */
    private static function browserLabel(string $browser): string
    {
        return self::BROWSER_NAMES[$browser] ?? __('admin.account.ses_browser_other');
    }

    /**
     * Sign the other devices out for a password change, in the transaction that makes it. A failure
     * here only loses the count: rotating the hash still signs those sessions out. One that took the
     * transaction with it is thrown on: the new password would be saved without the lock on the row.
     */
    private function signOutOthersQuietly(User $user): int
    {
        $open = OpenTransaction::now();
        try {
            // a failed statement or a lock conflict there undoes its own savepoint alone, never the password change
            return app(SignedInDevices::class)->signOutOthers($user, session()->getId())['members'];
        } catch (Throwable $e) {
            $open->goneThrows($e);
            report($e);

            return 0;
        }
    }

    /** One sign-out on record, on the website the member is on: how many, never which devices. */
    private function recordSignOut(User $user, int $count): void
    {
        Audit::record('auth.session.signed_out', [
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            'meta' => ['count' => $count],
        ]);
    }

    private function failed(Throwable $e): void
    {
        if (ConcurrencyError::is($e)) {
            throw $e;
        }
        report($e);
        $this->notify(__('admin.account.ses_failed'), 'error');
    }

    private function notify(string $message, string $tone = 'success'): void
    {
        $this->toast = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Platform staff must keep the authenticator app on: on the console, and on any website they are
     * also a member of (accounts are shared, so a website's page reaches the same account). Asked
     * once per request at most (PlatformAccess memoizes it); the console's boot has already asked. A
     * member whose app is on keeps it while the website the page is open on asks its members for it.
     */
    private function keepsAuthenticator(User $user): bool
    {
        return $this->isPlatformStaff($user) || ($user->hasAuthenticatorApp() && app(MemberAuthenticatorSwitch::class)->on());
    }

    private function isPlatformStaff(User $user): bool
    {
        return AdminPlane::isPlatform() || app(PlatformAccess::class)->isOperator($user);
    }

    /** Never on someone's behalf: staff signed in for support only look. */
    private function writable(): void
    {
        app(SupportSession::class)->forbid();
    }

    /**
     * The member's own passkeys on the host the page is open on: a passkey is bound to its host
     * (PasskeyService), so another address's never shows here, nor is touched from here.
     *
     * @return Builder<Passkey>
     */
    private function passkeyQuery(User $user): Builder
    {
        return Passkey::query()->where('user_id', $user->id)->where('rp_id', request()->getHost());
    }

    /**
     * Why «Thêm khóa truy cập» is locked, in the board's order, or null when it is open: a support
     * session, a browser without passkeys, an account with no password to confirm, the ten on this host.
     */
    private function passkeyLock(User $user, int $count): ?string
    {
        return match (true) {
            app(SupportSession::class)->active() => Cast::string(__('admin.account.pk_why_ro')),
            $this->pkUnsupported => Cast::string(__('admin.account.pk_why_unsupported')),
            $this->lacksPassword($user) => Cast::string(__('admin.account.pk_why_no_password')),
            $count >= PasskeyService::MAX_PER_HOST => Cast::string(__('admin.account.pk_why_full', ['max' => PasskeyService::MAX_PER_HOST])),
            default => null,
        };
    }

    /**
     * The passkey card's rows, oldest first (a new passkey joins at the end), in one query of the
     * columns they need: the provider, its icon and whether it syncs are read from the stored record.
     *
     * @return list<array{ulid: string, name: string, provider: ?string, icon: string, synced: bool, alone: bool, meta: string}>
     */
    private function passkeyRows(User $user): array
    {
        $time = app(SiteTime::class);
        $today = $time->now();
        $console = AdminPlane::isPlatform();
        $rows = [];
        foreach ($this->passkeyQuery($user)->orderBy('id')->get(['id', 'ulid', 'name', 'credential', 'is_discoverable', 'created_at', 'last_used_at']) as $passkey) {
            $provider = $passkey->providerName();
            $name = self::passkeyName($passkey);
            $added = $time->forDisplay($passkey->created_at);
            $used = $time->forDisplay($passkey->last_used_at);
            $rows[] = [
                'ulid' => $passkey->ulid,
                'name' => $name,
                'provider' => $provider,
                // the provider's Remix line icon, drawn by the admin icon set under its short name
                'icon' => (string) preg_replace('/-line$/', '', $passkey->providerIcon()),
                'synced' => $passkey->synced(),
                'alone' => $passkey->canSignInAlone($console),
                'meta' => implode(' · ', array_filter([
                    $provider !== null && $provider !== $name ? $provider : null,
                    $added !== null ? __('admin.account.pk_added_on', ['date' => $added->format('d/m/Y')]) : null,
                    match (true) {
                        $used === null => __('admin.account.pk_never'),
                        $used->isSameDay($today) => __('admin.account.pk_last_today', ['time' => $used->format('H:i')]),
                        $used->isSameDay($today->subDay()) => __('admin.account.pk_last_yesterday', ['time' => $used->format('H:i')]),
                        default => __('admin.account.pk_last_on', ['date' => $used->format('d/m/Y')]),
                    },
                ])),
            ];
        }

        return $rows;
    }

    /** A passkey's name as the list shows it: its own, else its provider's, else «another device». */
    private static function passkeyName(Passkey $passkey): string
    {
        return $passkey->name ?? $passkey->providerName() ?? __('auth.passkey.device.other');
    }

    private function openPasskeyDialog(string $kind, string $step, string $target = ''): void
    {
        $this->closeDialog();
        $this->dialog = $kind;
        $this->pkStep = $step;
        $this->pkTarget = $target;
        $this->dialogOpen = true;
    }

    /** Opens the browser's prompt with the kept options (admin-passkey.js); its answer comes back to passkeyCreated()/passkeyFailed(). */
    private function promptPasskey(): void
    {
        $this->pkWaiting = true;
        $this->pkError = '';
        $this->dispatch('account-passkey-create', options: $this->pkOptions);
    }

    /**
     * A passkey dialog closing: a passkey added and not named yet («Bỏ qua, giữ tên gợi ý», or the
     * dialog shut at step 3) keeps its suggested name and is said added; a browser prompt still open
     * is closed (account-passkey-abort), and its options and challenge are let go.
     */
    private function endPasskeyDialog(): void
    {
        if ($this->dialog === 'pkAdd' && $this->pkStep === 'name' && $this->pkSuggested !== '') {
            $this->notify(__('admin.account.pk_added_toast', ['name' => $this->pkSuggested]));
        }
        if ($this->dialog === 'pkAdd' && $this->pkWaiting) {
            $this->dispatch('account-passkey-abort');
        }
        if ($this->dialog === 'pkAdd') {
            // the challenge the password opened ends with the dialog, not 5 minutes later
            session()->forget(PasskeyService::REGISTER);
        }
        $this->reset('pkStep', 'pkTarget', 'pkSuggested', 'pkWaiting', 'pkError', 'pkOptions', 'pkOptionsUntil', 'pkName');
        $this->resetErrorBag('pkName');
    }

    private function pendingSecret(): ?string
    {
        $secret = session(self::TFA_SESSION);
        // A setup left open (the member walked away) is dropped, so a session picked up later
        // cannot finish it and read the recovery codes without the password. So is one another account
        // started in this session: it is never shown to, nor finished by, anyone else.
        if (Cast::int(session(self::TFA_SESSION_USER)) !== Cast::int(auth()->id())
            || now()->getTimestamp() - Cast::int(session(self::TFA_SESSION_AT)) > self::TFA_PENDING_SECONDS) {
            session()->forget([self::TFA_SESSION, self::TFA_SESSION_AT, self::TFA_SESSION_USER]);

            return null;
        }

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * The pending move past step 1, or null (none, or left open longer than TFA_PENDING_SECONDS,
     * which drops it: a session picked up later cannot finish it without the password).
     *
     * A record started by another account (the session signed in as someone else since) is dropped
     * the same way: one account's new secret is never shown to, nor finished by, another.
     *
     * @return array{user: int, step: int, secret: string, from: string, recovery: ?string, at: int}|null
     */
    private function pendingMove(): ?array
    {
        $move = Cast::arr(session(self::MOVE_SESSION));
        $owner = Cast::int($move['user'] ?? null);
        $step = Cast::int($move['step'] ?? null);
        $secret = Cast::string($move['secret'] ?? null);
        $from = Cast::string($move['from'] ?? null);
        $recovery = $move['recovery'] ?? null;
        $at = Cast::int($move['at'] ?? null);
        if ($owner === 0 || $owner !== Cast::int(auth()->id())
            || ! in_array($step, [2, 3], true) || $secret === '' || $from === '' || ($recovery !== null && ! is_string($recovery))
            || now()->getTimestamp() - $at > self::TFA_PENDING_SECONDS) {
            $this->forgetMove();

            return null;
        }

        return ['user' => $owner, 'step' => $step, 'secret' => $secret, 'from' => $from, 'recovery' => $recovery, 'at' => $at];
    }

    /**
     * Count this try of a password or a code before it is checked (an atomic increment), so tries
     * sent side by side never get more than ATTEMPTS checks in a window; false once over it.
     */
    private function takeTry(string $key): bool
    {
        return RateLimiter::hit($key, self::DECAY) <= self::ATTEMPTS;
    }

    private function forgetMove(): void
    {
        session()->forget(self::MOVE_SESSION);
    }

    /** The pending move expired, or a step was asked for out of turn: back to «Đang bật», nothing changed. */
    private function moveGone(): void
    {
        $open = $this->mvStep !== 0;
        $this->forgetMove();
        $this->reset('mvStep', 'mvUsedRecovery', 'mvPassword', 'mvOld', 'mvNew');
        $this->resetErrorBag(['mvPassword', 'mvOld', 'mvNew']);
        if ($open) {
            $this->notify(__('admin.account.mv_gone'), 'info');
        }
    }

    /** Move keyboard focus to the element with $id once the page has redrawn (board 23's focus order). */
    private function focus(string $id): void
    {
        $this->dispatch('account-focus', id: $id);
    }

    /** The form fields and their "saved" twins from what is stored. */
    private function fillProfile(User $user): void
    {
        $this->profileName = $this->savedName = $user->name;
        $this->profileTitle = $this->savedTitle = (string) $user->job_title;
        $this->profilePhone = $this->savedPhone = $user->phone === null ? '' : ContactPhone::display($user->phone, self::PHONE_HOME);
    }

    /**
     * A name or title as stored: any run of spaces, tabs or line breaks (Unicode ones too) becomes one
     * space, invisible format and control characters (zero-width spaces, a right-to-left override
     * that would show the text reversed to colleagues) are dropped, and the ends are trimmed.
     * Invalid UTF-8 comes back as typed, for the check to refuse.
     */
    private static function plain(string $text): string
    {
        $spaced = preg_replace('/[\s\p{Z}]+/u', ' ', $text);
        $clean = $spaced === null ? null : preg_replace('/[\p{Cc}\p{Cf}]/u', '', $spaced);

        return $clean === null ? $text : trim($clean);
    }

    /** Optional, at most TITLE_MAX characters once cleaned (plain()), plain text only (no markup). */
    private function checkTitle(): bool
    {
        $title = self::plain($this->profileTitle);
        if (! mb_check_encoding($title, 'UTF-8') || preg_match('/[<>]/', $title) === 1) {
            $this->addError('profileTitle', __('admin.account.title_markup'));

            return false;
        }

        $over = mb_strlen($title) - self::TITLE_MAX;
        if ($over > 0) {
            $this->addError('profileTitle', __('admin.account.title_too_long', ['count' => $over]));

            return false;
        }

        return true;
    }

    /**
     * The phone to store: null when left empty, the E.164 form of a Vietnamese number (10 or 11
     * digits from 0, or +84) or of a +country number, false (with the error shown) for anything else.
     */
    private function checkPhone(): string|false|null
    {
        $typed = trim($this->profilePhone);
        if ($typed === '') {
            return null;
        }

        $phone = mb_check_encoding($typed, 'UTF-8') ? ContactPhone::normalize($typed, self::PHONE_HOME) : null;
        if ($phone === null) {
            $this->addError('profilePhone', __('admin.account.phone_bad'));

            return false;
        }

        return $phone;
    }

    private function checkName(): bool
    {
        $name = self::plain($this->profileName);
        if ($name === '') {
            $this->addError('profileName', __('admin.account.name_required'));

            return false;
        }

        $over = mb_strlen($name) - self::NAME_MAX;
        if ($over > 0) {
            $this->addError('profileName', __('admin.account.name_too_long', ['count' => $over]));

            return false;
        }

        return true;
    }

    /** The new address in its stored form (trimmed, lower case), or null with the board's error shown. */
    private function checkNewEmail(User $user): ?string
    {
        $email = Str::lower(trim($this->newEmail));
        if (! mb_check_encoding($email, 'UTF-8')
            || mb_strlen($email) > 254
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/', $email) !== 1) {
            $this->addError('newEmail', __('admin.account.em_new_bad'));

            return null;
        }
        if ($email === Str::lower($user->email)) {
            $this->addError('newEmail', __('admin.account.em_new_same'));

            return null;
        }

        return $email;
    }

    /** Ask for a code mail of the current step and keep what the hourly caps answered for the dialog. */
    private function mailEmailCode(User $user): string
    {
        $send = app(EmailChange::class)->sendCode($user, session()->getId(), toNew: $this->emailStep === 3);
        $this->reset('emailCap', 'emailCapUntil');
        if ($send->result === EmailChange::CAPPED) {
            $this->emailCap = match (true) {
                $send->codeStands => 'resend',
                $send->codeMailed => 'dead',
                default => 'entry',
            };
            // The full minute the member is told, never the exact second: the page's snapshot carries it.
            $this->emailCapUntil = (int) ceil((now()->getTimestamp() + $send->retryIn) / 60) * 60;
        }

        return $send->result;
    }

    /** Why the code mail just asked for did not go out: the hourly caps, else the short wait. */
    private function emailSendRefused(): string
    {
        return $this->emailCapText() ?? __('admin.account.em_wait');
    }

    /**
     * The sentence of the used-up hourly number: from what time on the website's clock (the full
     * minute after the caps lift, so never too early) and how many minutes that is from now, rounded
     * up. The same words whichever cap is full. Null when no cap refused the last mail, or
     * once that time has come: «Gửi lại mã» sends again then.
     */
    private function emailCapText(): ?string
    {
        if (! $this->emailCapHolds()) {
            return null;
        }

        $opens = CarbonImmutable::createFromTimestampUTC($this->emailCapUntil);
        $key = match (true) {
            $this->emailCap === 'resend' => 'em_cap_resend',
            $this->emailStep === 3 => 'em_cap_entry_new',
            default => 'em_cap_entry_current',
        };

        return __('admin.account.'.$key, [
            'time' => (string) app(SiteTime::class)->forDisplay($opens)?->format('H:i'),
            'minutes' => max(1, (int) ceil(($this->emailCapUntil - now()->getTimestamp()) / 60)),
        ]);
    }

    /** No code was mailed in this step, and one can be again now: there is nothing to type yet. */
    private function emailNoCode(): bool
    {
        return $this->emailCap === 'entry' && ! $this->emailCapHolds();
    }

    /** Whether the hourly caps that refused the last code mail are still full, as far as the dialog was told. */
    private function emailCapHolds(): bool
    {
        return $this->emailCap !== '' && now()->getTimestamp() < $this->emailCapUntil;
    }

    /** A code of the change was refused: say why, on $field (a gone change starts again). */
    private function emailCodeRefused(string $field, string $result, User $user, bool $recovery): void
    {
        $app = $field === 'emailFactorCode' && $this->emailFactor === EmailChange::FACTOR_APP;
        // The code mailed last is dead. While no other can be mailed, say from when, not «Gửi lại mã».
        $capped = null;
        if (! $app && in_array($result, [EmailChange::LOCKED, EmailChange::EXPIRED], true) && $this->emailCapHolds()) {
            $this->emailCap = $this->emailCap === 'entry' ? 'entry' : 'dead';
            $capped = $this->emailCapText();
        }
        match ($result) {
            EmailChange::WRONG => $this->addError($field, match (true) {
                $app && $recovery => __('admin.account.em_recovery_wrong'),
                $app => __('admin.account.tfa_code_wrong'),
                default => __('admin.account.em_code_wrong', ['email' => $this->emailSentTo]),
            }),
            EmailChange::LOCKED => $this->addError($field, $app
                ? __('admin.account.throttled', ['seconds' => app(EmailChange::class)->retryIn($user)])
                : $capped ?? __('admin.account.em_locked')),
            EmailChange::EXPIRED => $this->addError($field, $capped ?? __(! $app && $this->emailNoCode() ? 'admin.account.em_no_code' : 'admin.account.em_code_expired')),
            default => $this->emailChangeGone(),
        };
        if ($this->emailStep !== 1) {
            $this->focus($field === 'emailFactorCode' ? 'ac-em-f' : 'ac-em-code');
        }
    }

    /** The pending change is gone (expired, another session, the account changed): start again from the address. */
    private function emailChangeGone(): void
    {
        $new = $this->newEmail;
        $this->resetEmailChange();
        $this->newEmail = $new;
        $this->emailStep = 1;
        $this->notify(__('admin.account.em_gone'), 'info');
        $this->focus('ac-em-pw');
    }

    /** The «Đổi email đăng nhập» dialog is shut once the change ends (done or «Hủy»); any other dialog stays. */
    private function closeEmailDialog(): void
    {
        if ($this->dialog === 'email') {
            $this->dialogOpen = false;
            $this->dialog = '';
        }
    }

    private function resetEmailChange(): void
    {
        $this->reset('emailStep', 'emailFactor', 'emailSentTo', 'emailCap', 'emailCapUntil', 'newEmail', 'emailPassword', 'emailFactorCode', 'emailUseRecovery', 'emailCode');
        $this->resetErrorBag(['newEmail', 'emailPassword', 'emailFactorCode', 'emailCode']);
    }

    /** @return array<string, string> field => message, in the order the board checks them */
    private function passwordErrors(): array
    {
        $errors = [];
        if ($this->current_password === '') {
            $errors['current_password'] = __('admin.account.pw_current_required');
        }

        $min = app(SignInRules::class)->passwordMin();
        $length = mb_strlen($this->password);
        if ($length === 0) {
            $errors['password'] = __('admin.account.pw_new_required', ['min' => $min]);
        } elseif ($length < $min) {
            $errors['password'] = __('admin.account.pw_new_short', ['min' => $min, 'count' => $min - $length]);
        } elseif ($this->current_password !== '' && $this->password === $this->current_password) {
            $errors['password'] = __('admin.account.pw_new_same');
        }

        if ($this->password_confirmation === '') {
            $errors['password_confirmation'] = __('admin.account.pw_confirm_required');
        } elseif ($this->password_confirmation !== $this->password) {
            $errors['password_confirmation'] = __('admin.account.pw_confirm_mismatch');
        }

        return $errors;
    }

    /**
     * Check the member's own password, at most ATTEMPTS tries per DECAY seconds: each try is
     * counted before the password is checked, and the count is cleared once it is right.
     */
    private function passwordMatches(User $user, string $password, string $field, string $wrong): bool
    {
        $key = 'account-reauth:'.$user->id;
        if (! $this->takeTry($key)) {
            $this->addError($field, __('admin.account.throttled', ['seconds' => max(1, RateLimiter::availableIn($key))]));

            return false;
        }

        if ($password === '' || ! Hash::check($password, $user->getAuthPassword())) {
            $this->addError($field, $password === '' ? __('admin.account.dlg_pw_required') : $wrong);

            return false;
        }

        RateLimiter::clear($key);

        return true;
    }

    /** Why ConfirmIdentity did not take the password typed in a dialog. */
    private function identityRefused(IdentityCheck $check, User $user): string
    {
        return match ($check) {
            IdentityCheck::Throttled => __('admin.account.throttled', ['seconds' => app(ConfirmIdentity::class)->retryIn($user)]),
            IdentityCheck::NoPassword => __('admin.account.pk_why_no_password'),
            IdentityCheck::Missing => __('admin.account.dlg_pw_required'),
            default => __('admin.account.dlg_pw_wrong'),
        };
    }

    /**
     * A new password and a change to two-step sign-in ask for the password again, so an account that has
     * none (it signs in by a provider only) is refused with the sentence the page shows by the buttons:
     * on $field where a dialog or step is open, in the toast where one was asked to open.
     */
    private function refusedWithoutPassword(User $user, ?string $field = null): bool
    {
        if (! $this->lacksPassword($user)) {
            return false;
        }

        $why = self::accountText('pk_why_no_password');
        if ($field === null) {
            $this->notify($why, 'info');
        } else {
            $this->addError($field, $why);
        }

        return true;
    }

    private function lacksPassword(User $user): bool
    {
        return $user->getAuthPassword() === '';
    }

    /** @param  non-empty-list<string>  $path */
    private function savePreference(array $path, string $value): void
    {
        UserPreferences::set($this->member(), $path, $value);
        $this->repaint();
    }

    /**
     * A sign-in factor changed here: the account menu in the top bar (topbar-user) gets the tasks left
     * (SecurityReminder, the same list the page load drew), so its dot, its «Bảo mật tài khoản» row and
     * the account button's label follow at once, appearing or going away. Nothing in a support session
     * (the reminder is not drawn there, and changes are refused anyway).
     */
    private function securityChanged(User $user): void
    {
        $reminder = app(SecurityReminder::class)->forShell($user);
        if ($reminder !== null) {
            $this->dispatch('account-security-changed', warn: $reminder['warn'], tasks: $reminder['tasks']);
        }
    }

    /** The look panel saved a choice: draw «Giao diện» again from the same stored preferences. */
    #[On('admin-look-saved')]
    public function lookSaved(): void {}

    /** Repaint <html> at once with the member's new appearance (app.js `admin-chrome-changed`). */
    private function repaint(): void
    {
        $user = $this->member();
        UserPreferences::reload($user);
        $state = $this->preferenceState($user);
        $this->dispatch('admin-chrome-changed', attributes: app(AdminChromeResolver::class)->attributes($user),
            ownTextSize: $state['ownTextSize'], siteTextSize: $state['siteTextSize']);
        $this->savedNote = 'ui';
    }

    private function receives(User $user, string $kind): bool
    {
        // The console's notices (PlatformNotificationKinds) offer no choice per kind yet.
        if (AdminPlane::isPlatform() || ! array_key_exists($kind, self::NOTICE_AUDIENCE)) {
            return false;
        }
        // nothing sends it while the platform has the learning switched off
        if ($kind === LearnSiteVoice::KIND && ! AiGateway::enabled(AiTask::LearnVoice)) {
            return false;
        }

        $audience = self::NOTICE_AUDIENCE[$kind];
        if ($audience === null) {
            return true;
        }
        if ($audience === 'owner') {
            return $user->hasRole('owner');
        }

        return in_array($kind, self::NEEDS_ALL, true)
            ? array_all($audience, fn (string $permission): bool => $user->can($permission))
            : array_any($audience, fn (string $permission): bool => $user->can($permission));
    }

    /** Whether «Liên kết» shows for this provider: offered here and not linked yet. */
    private function linkable(User $user, string $provider): bool
    {
        foreach ($this->providerRows($user) as $row) {
            if ($row['key'] === $provider) {
                return ! $row['linked'];
            }
        }

        return false;
    }

    /**
     * The sign-in providers a member can link: those that support linking and are switched on
     * for this site, plus any the member already linked (so a link can always be removed).
     *
     * @return list<array{key: string, label: string, linked: bool, email: ?string, since: ?string, lastWay: bool, noPassword: bool}>
     */
    private function providerRows(User $user): array
    {
        $links = $user->socialIdentities()->get(['provider', 'email', 'created_at'])->keyBy('provider');
        $social = app(SocialAuth::class);
        $noPassword = $this->lacksPassword($user);
        $time = app(SiteTime::class);

        $rows = [];
        foreach (Cast::arr(config('oauth.providers')) as $key => $cfg) {
            $key = Cast::string($key);
            $cfg = Cast::arr($cfg);
            if (! in_array('connect', Cast::strings($cfg['supports'] ?? null), true)) {
                continue;
            }

            $link = $links->get($key);
            if ($link === null && ! $social->enabled($key)) {
                continue;
            }

            $created = $link?->getAttribute('created_at');
            $rows[] = [
                'key' => $key,
                'label' => Cast::string($cfg['label'] ?? null, $key),
                'linked' => $link !== null,
                'email' => $link !== null ? Cast::string($link->getAttribute('email')) : null,
                'since' => $created instanceof DateTimeInterface ? $time->forDisplay($created)?->format('m/Y') : null,
                'lastWay' => $link !== null && $noPassword && $links->count() === 1,
                // linking asks for the password first: without one «Liên kết» is off (linkProvider refuses it too)
                'noPassword' => $link === null && $noPassword,
            ];
        }

        return $rows;
    }

    /**
     * @return array{locale: string, scheme: string, textSize: string, ownTextSize: bool, siteTextSize: string, motion: string, contrast: string}
     */
    private function preferenceState(User $user): array
    {
        $own = Cast::arr($user->preferences['theme'] ?? null);
        $chrome = app(AdminChromeResolver::class);
        $resolved = $chrome->resolve($user);
        // the console has no site tier (AdminChromeResolver::resolve skips it there too)
        $site = AdminPlane::isPlatform() ? [] : $chrome->siteDefaults();
        $siteSize = Cast::string($site['text_size'] ?? null);

        return [
            'locale' => app()->getLocale(),
            'scheme' => $chrome->followsDeviceFor($user) ? AdminChromeResolver::SCHEME_AUTO : $resolved['scheme'],
            'textSize' => $resolved['text_size'],
            'ownTextSize' => in_array($own['text_size'] ?? null, AdminChromeResolver::FIELDS['text_size'], true),
            'siteTextSize' => in_array($siteSize, AdminChromeResolver::FIELDS['text_size'], true) ? $siteSize : 'md',
            'motion' => $resolved['motion'],
            // the saved choice, or the default when the device decides (the switch reads <html> then)
            'contrast' => $resolved['contrast'],
        ];
    }

    /**
     * @return list<array{group: string, rows: list<array{kind: string, locked: bool, inApp: bool, mail: ?bool}>}>
     */
    private function noticeGroups(User $user): array
    {
        $groups = [];
        foreach (NotificationKinds::all() as $kind => $spec) {
            if (! $this->receives($user, $kind)) {
                continue;
            }

            $groups[$spec['group']][] = [
                'kind' => $kind,
                'locked' => $spec['locked'],
                'inApp' => NotificationPreferences::wants($user, $kind, 'in_app'),
                // null = this kind sends no e-mail yet ("Để sau")
                'mail' => $spec['locked'] || in_array($kind, self::MAILED, true) ? NotificationPreferences::wants($user, $kind, 'mail') : null,
            ];
        }

        $out = [];
        foreach (['workflow', 'lead', 'security', 'system'] as $group) {
            if (isset($groups[$group])) {
                $out[] = ['group' => $group, 'rows' => $groups[$group]];
            }
        }

        return $out;
    }

    /** The avatar's letters (DisplayName::initials, board 23 as board 01): «Nguyễn Ngọc Anh» → «NA»; an empty name «?». */
    public static function initials(string $name): string
    {
        return DisplayName::initials($name) ?: '?';
    }
}
