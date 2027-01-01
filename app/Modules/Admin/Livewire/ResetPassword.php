<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Livewire\Concerns\WithdrawsSentInvitations;
use App\Modules\Admin\Support\ClientAddress;
use App\Modules\Admin\Support\SentInvitations;
use App\Modules\Admin\Support\SignInPages;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Passwords\OwnerInvites;
use App\Modules\Identity\Passwords\ResetLinkGone;
use App\Modules\Identity\Passwords\ResetLinks;
use App\Modules\Rbac\Http\Middleware\EnsureTenantMember;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterTake;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use DateTimeInterface;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
 *
 * A link sets one password: the submit checks it and hashes the new password first (both slow on
 * purpose), then, with the member's row locked, stores the password only while it can take the very
 * link it checked. One used, replaced or dropped in between (the same link sent twice side by side, an
 * email change taken back) changes nothing and reads as any dead link.
 *
 * A dead link says why where the page can truly tell: an ordinary link whose token is the account's
 * latest one, refused only for its age, is «expired» (only the holder of the mailed token learns
 * that). Anything else (wrong, cut short, used, replaced by a newer link, not a member here) reads as
 * one «broken» line; a used link cannot be told apart, as a reset deletes its row. An invitation has
 * its own single line.
 *
 * Under a dead ordinary link the page offers one new link, sent to the link's own address (fixed
 * on opening, never taken from the browser) through the «Quên mật khẩu» send path and its hourly
 * caps, after the same floor, with the same reply whether or not the address has an account. One
 * ask per address and source address per RESEND_EVERY_S; asking again sooner shows the wait. An
 * invitation is not resent here (staff make those): it points to «Quên mật khẩu» instead.
 *
 * In the browser that has just taken this very account back (NotMe) the page also lists the invitations
 * the account sent around the change of its email, to withdraw (SentInvitations). Never beside a dead link.
 *
 * A reset ends on this page: it is done, and which sign-in accounts (Google, Facebook…) stay linked,
 * as a reset unlinks none. The list is read once, for the account whose token was just spent, and
 * holds each provider's name and the month it was linked, no address and no id; it lives in this page alone, so opening the link again shows a
 * dead link and no list. Where this website's sign-in pages do not open for the person (SignInPages), the
 * page says why and what to do instead, with no way to sign in and no list.
 */
#[Layout('admin::layouts.auth')]
final class ResetPassword extends Component
{
    use FocusesAuthField;
    use SwitchesLocale;
    use WithdrawsSentInvitations;

    /** Seconds before the same address may ask this page for another new link. */
    public const int RESEND_EVERY_S = 600;

    /** From the link, read once on opening; the browser never changes them. */
    #[Locked]
    public string $token = '';

    #[Locked]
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

    /** Why a dead link cannot be used: 'broken' (any case the page cannot tell apart) or 'expired'. */
    #[Locked]
    public string $deadReason = 'broken';

    /** This link was made as the account was taken back in this browser (NotMe): said above the form, never beside a dead link. */
    #[Locked]
    public bool $takenBack = false;

    /** A new link was asked for from this page («Kiểm tra hộp thư»). */
    #[Locked]
    public bool $sent = false;

    /** The password was set from this page. */
    #[Locked]
    public bool $done = false;

    /**
     * After a reset: the providers still linked to the account (config key => the month it was linked,
     * «02/2026»; nothing else of the links).
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $stillLinked = [];

    /** After a reset: platform staff, who never sign in by a linked account, so the page does not say they can. */
    #[Locked]
    public bool $staff = false;

    /** Minutes before this page may ask for a new link again; 0 when it may now. */
    #[Locked]
    public int $resendWait = 0;

    public function mount(): void
    {
        // Broken bytes or control characters in either one make no link (and would break the page's
        // own state and the lookup), so they count as missing.
        $this->token = self::clean(Cast::string(request('token')));
        $this->email = self::clean(Cast::string(request('email')));
        $this->invite = Cast::string(request('invite')) === '1';
        $this->linkValid = $this->linkHoldsOnOpen();
        $takenBack = session()->pull(NotMe::TAKEN_BACK);
        $this->takenBack = $this->linkValid && is_string($takenBack) && hash_equals($takenBack, hash('sha256', $this->token));

        if ($this->linkValid) {
            $this->listInvitations($this->email);
        }

        if ($this->takenBack) {
            $this->focusField('rp-h');
        }
        if (! $this->linkValid) {
            $this->resendWait = $this->mayOfferResend() ? self::waitMinutes(self::resendKey($this->email), 1) : 0;
            // A screen reader hears why before anything else.
            $this->focusField('rp-h');
        }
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
        if (! $user instanceof CanResetPassword) {
            return false;
        }

        if ($broker->tokenExists($user, $this->token)) {
            return true;
        }

        $this->deadReason = $this->reasonFor($user);

        return false;
    }

    /** 'expired' only for an ordinary link whose token is the account's latest; 'broken' otherwise. */
    private function reasonFor(?CanResetPassword $user): string
    {
        return ! $this->invite && $user !== null && app(ResetLinks::class)->onlyAgeRefuses($user, $this->token)
            ? 'expired' : 'broken';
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

    public function resetPassword(): void
    {
        if ($this->done) {
            return;
        }

        // The two are fixed on opening; cleaned again so nothing broken ever reaches the lookup.
        $this->token = self::clean($this->token);
        $this->email = self::clean($this->email);

        // First, before the checks: the new password's breach check calls out and holds a worker too.
        if (ForgotPassword::tooFast('admin-reset-ip-minute:')) {
            $this->resetErrorBag();   // what the last send said of the password may not hold for this one
            $this->addError('email', __('auth.too_many_attempts', ['seconds' => ForgotPassword::fastWait('admin-reset-ip-minute:')]));

            return;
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
        app(Timebox::class)->call(fn () => $this->attempt(), ForgotPassword::REPLY_FLOOR_US);
    }

    private function attempt(): void
    {
        if (! $this->mayResetHere()) {
            $this->linkGoneOnSubmit('broken');

            return;
        }

        $member = null;
        // read before the broker checks the token: the same row still there afterwards is the one it checked
        $link = $this->storedLink();
        try {
            $status = $this->broker()->reset(
                [
                    'email' => $this->email,
                    'password' => $this->password,
                    'password_confirmation' => $this->password_confirmation,
                    'token' => $this->token,
                ],
                function (CanResetPassword $user, string $password) use ($link, &$member): void {
                    if ($user instanceof User) {
                        $this->setPassword($user, $password, $link);

                        // Security-sensitive event — parity with login/OTP/2FA, which all audit.
                        Audit::record('auth.password.reset', [
                            'actor_id' => $user->getAuthIdentifier(),
                            'actor_label' => $user->email,
                        ]);
                        $member = $user;
                    }
                },
            );
        } catch (ResetLinkGone) {
            $status = Password::INVALID_TOKEN;
        }

        if ($status === Password::PASSWORD_RESET) {
            SentInvitations::close();
            $this->dropInvitations();
            $this->done = true;
            $this->takenBack = false;
            if ($member instanceof User) {
                $this->noteStillLinked($member);
            }
            // the link is spent: neither it nor the password stays in the page
            $this->reset('token', 'email', 'password', 'password_confirmation');
            // the title first, then the confirmation under it
            $this->focusField('rp-h');

            return;
        }

        // The link did not hold (used, run out or wrong since the page opened): no form to fill in again.
        $user = $this->broker()->getUser(['email' => $this->email]);
        $this->linkGoneOnSubmit($this->reasonFor($user instanceof CanResetPassword ? $user : null));
    }

    /**
     * Which providers stay linked to the account whose token the broker just took: those the «Tài khoản
     * liên kết» tab lists, each with its month in the time zone that tab uses. Called for no other account.
     */
    private function noteStillLinked(User $user): void
    {
        $links = $user->socialIdentities()->get(['provider', 'created_at'])->keyBy('provider');
        $time = app(SiteTime::class);
        $this->stillLinked = [];
        foreach (array_keys(self::linkableProviders()) as $key) {
            $link = $links->get($key);
            if ($link !== null) {
                $created = $link->getAttribute('created_at');
                $this->stillLinked[$key] = $created instanceof DateTimeInterface ? (string) $time->forDisplay($created)?->format('m/Y') : '';
            }
        }
        // by the account, not the host: the console's reset page serves every account
        $this->staff = app(PlatformAccess::class)->isOperator($user);
    }

    /** @return array<string, string> each provider an account can be linked to => its name */
    private static function linkableProviders(): array
    {
        $names = [];
        foreach (Cast::arr(config('oauth.providers')) as $key => $cfg) {
            $cfg = Cast::arr($cfg);
            if (in_array('connect', Cast::strings($cfg['supports'] ?? null), true)) {
                $names[Cast::string($key)] = Cast::string($cfg['label'] ?? null, Cast::string($key));
            }
        }

        return $names;
    }

    /**
     * Store the new password and take the link, in one transaction and in the order every other step
     * on the account locks: the member's row, then the link's. Nothing is written when $link, the
     * hash its row had when it was checked, is not there any more. No passkey of the member replaces
     * the new password until it has passed step two under it.
     *
     * The link came by mail, so an email that was proved before is proved anew: a sign-up left open since an
     * earlier proof cannot replace this password (Signup's ReopenSignup goes by the newest proof).
     */
    private function setPassword(User $user, #[\SensitiveParameter] string $password, ?string $link): void
    {
        // hashed before the lock: it is slow on purpose
        $hash = Hash::make($password);

        DB::transaction(function () use ($user, $hash, $link): void {
            $member = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if (! $member instanceof User || $link === null
                || $this->links()->where('email', $user->getEmailForPasswordReset())->where('token', $link)->delete() !== 1) {
                throw new ResetLinkGone('The set-password link is gone.');
            }
            $member->forceFill(['password' => $hash]);
            if ($member->getAttribute('email_verified_at') !== null) {
                $member->forceFill(['email_verified_at' => now()]);
            }
            $member->save();
            app(PasskeyService::class)->requirePasswordFirst($member);
            event(new PasswordChanged($member));
        });
    }

    /** The hash stored for the link waiting on the account of this address; null without either. */
    private function storedLink(): ?string
    {
        $email = User::query()->where('email', $this->email)->value('email');
        $stored = is_string($email) ? $this->links()->where('email', $email)->value('token') : null;

        return is_string($stored) ? $stored : null;
    }

    /** The table of the broker that checks this link. */
    private function links(): Builder
    {
        return DB::table(Cast::string(
            config($this->invite ? 'auth.owner_invites.table' : 'auth.passwords.'.Cast::string(config('auth.defaults.passwords'), 'users').'.table'),
            'password_reset_tokens',
        ));
    }

    private function linkGoneOnSubmit(string $reason): void
    {
        $this->linkValid = false;
        $this->takenBack = false;
        $this->dropInvitations();
        $this->deadReason = $reason;
        $this->addError('email', __('auth.reset_failed'));
        $this->resendWait = $this->mayOfferResend() ? self::waitMinutes(self::resendKey($this->email), 1) : 0;
        $this->focusField('rp-h');
    }

    /**
     * «Gửi liên kết mới»: one new link to the link's own address, offered only under a dead ordinary
     * link that carries an address. The reply is the same whether or not the address has an account
     * (the send path decides that, after the floor); only the wait, keyed on the address and the
     * source address alone, is ever shown.
     */
    public function resend(): void
    {
        if (! $this->mayOfferResend()) {
            return;
        }

        // This address's own wait first: a press while it waits must not spend the shared budget below.
        $key = self::resendKey($this->email);
        if (RateLimiter::tooManyAttempts($key, 1)) {
            $this->resendWait = self::waitMinutes($key, 1);

            return;
        }

        // The same per-minute guard as «Quên mật khẩu»: the floor below holds a worker.
        if (ForgotPassword::tooFast('admin-forgot-ip-minute:')) {
            $this->resendWait = self::waitMinutes(ForgotPassword::fastKey('admin-forgot-ip-minute:'), ForgotPassword::FLOORS_PER_IP_MINUTE);

            return;
        }
        if (! LimiterTake::one($key, 1, self::RESEND_EVERY_S)) {
            $this->resendWait = self::waitMinutes($key, 1); // another press at the same moment took this wait's one send

            return;
        }

        $email = $this->email;
        app(Timebox::class)->call(static fn () => ForgotPassword::sendLink($email), ForgotPassword::REPLY_FLOOR_US);

        $this->sent = true;
        $this->resendWait = 0;
        $this->focusField('rp-h');
    }

    private function mayOfferResend(): bool
    {
        return ! $this->done && ! $this->linkValid && ! $this->invite && ! $this->sent && self::isAddress($this->email);
    }

    private static function isAddress(string $email): bool
    {
        return $email !== '' && validator(['email' => $email], ['email' => 'email'])->passes();
    }

    private static function resendKey(string $email): string
    {
        return 'admin-reset-resend:'.sha1(Str::lower($email).'|'.ClientAddress::current());
    }

    /** Whole minutes left on a limiter key that has reached $max; 0 when it has not. */
    private static function waitMinutes(string $key, int $max): int
    {
        return RateLimiter::tooManyAttempts($key, $max) ? max(1, (int) ceil(RateLimiter::availableIn($key) / 60)) : 0;
    }

    /** The address as the page shows it: the first letters of the name, then the whole domain. */
    public static function masked(string $email): string
    {
        $at = mb_strrpos($email, '@');
        if ($at === false) {
            return '';
        }
        $name = mb_substr($email, 0, $at);

        return mb_substr($name, 0, mb_strlen($name) > 2 ? 2 : 1).'***'.mb_substr($email, $at);
    }

    /** No website (the platform console) serves every account; a website only its members. */
    private function mayResetHere(): bool
    {
        if (! app(CurrentSite::class)->hasId()) {
            return true;
        }

        $user = Password::broker()->getUser(['email' => $this->email]);

        return ! $user instanceof User || self::serves($user);
    }

    /** Whether this host's reset page sets a password for $user: the console for anyone, a website for its members. */
    public static function serves(User $user): bool
    {
        return ! app(CurrentSite::class)->hasId() || app(EnsureTenantMember::class)->admits($user);
    }

    public function render(): View
    {
        $state = match (true) {
            $this->done => 'done',
            $this->linkValid => 'form',
            $this->sent => 'sent',
            default => 'dead',
        };
        $title = match ($state) {
            'done' => __('auth.reset_done_title'),
            'form' => __('auth.reset_title'),
            'sent' => __('auth.reset_sent_title'),
            'dead' => __('auth.reset_dead_title'),
        };

        // the dead page says the same to everybody, wherever they come from
        $closed = in_array($state, ['form', 'done'], true) ? app(SignInPages::class)->closedBy() : null;

        $view = view('admin::livewire.reset-password', [
            'state' => $state,
            'title' => $title,
            'masked' => self::masked($this->email),
            'minutes' => app(ResetLinks::class)->minutes(),
            'offerResend' => $this->mayOfferResend(),
            'closed' => $closed,
            'providers' => $closed === null ? array_intersect_key(self::linkableProviders(), $this->stillLinked) : [],
        ]);
        $view->title($title);

        return $view;
    }
}
