<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\OAuthError;
use App\Modules\Admin\Support\OAuthFlow;
use App\Modules\Admin\Support\OAuthState;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SocialAuth;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * Centralized OAuth2 — social login + email-sender connect. ONE canonical redirect URI
 * (OAuthFlow::callbackUrl(), on the project's main domain) is registered with each provider
 * and shared by EVERY tenant — so an operator registers it once, not per-site.
 *
 * Flow: start() runs on the tenant host, stashes the ORIGIN host in a single-use, 10-min
 * server-side `state` (cache → cross-host safe), and sends the canonical redirect URI. The
 * central callback() resolves the origin → its site → enters that tenant's context to read
 * its OAuth app + exchange the code, then:
 *   - email   → stores the refresh token in that tenant's email config;
 *   - login   → (session lives on the origin host) bounces back to {origin}/oauth/finish
 *               with a single-use token; finish() logs the user in there.
 *
 * Security: state + login token are single-use (Cache::pull); social login NEVER auto-
 * provisions — the provider-verified email must already be a member of the origin site.
 * The state of a link or a sender connection and every login token carry the account's
 * signInFingerprint(): when the account's address or password changed since (an email change taken
 * back, for one), the flow ends as any failed one, and a link or a website's sender is written only
 * with that checked under the member's row lock. One without a fingerprint is refused too.
 *
 * The platform console (no website) starts one thing only: an operator linking a sign-in account
 * to their own account (connectFromConsole). Its callback reads the platform's shared app, enters
 * no website and returns to the console's /account?tab=linked, built from the console's own route,
 * never from the stored origin.
 */
final readonly class OAuthController
{
    private const int STATE_TTL = 600;

    private const int LOGIN_TTL = 120;

    private const string LOGIN_NONCE_COOKIE = 'oauth_login_nonce';

    public function __construct(
        private OAuthFlow $flow,
        private SocialAuth $social,
        private SettingsRepository $tenant,
        private PlatformSettings $platform,
        private PlatformAccess $platformAccess,
        private Tenancy $tenancy,
        private SiteResolver $sites,
    ) {}

    public function start(Request $request, string $provider): RedirectResponse
    {
        $purpose = match ($request->query('purpose')) {
            'email' => 'email',
            'connect' => 'connect',
            default => 'login',
        };

        return $this->begin($request, $provider, $purpose);
    }

    /**
     * «Liên kết» on the console's account page. The console has no social sign-in, so whatever the
     * address asks for this only links a sign-in account to the signed-in operator's own account;
     * the route's middleware has already required a signed-in operator.
     */
    public function connectFromConsole(Request $request, string $provider): RedirectResponse
    {
        return $this->begin($request, $provider, 'connect');
    }

    private function begin(Request $request, string $provider, string $purpose): RedirectResponse
    {
        $cfg = config("oauth.providers.$provider");

        if (! is_array($cfg) || ! in_array($purpose, Cast::arr($cfg['supports'] ?? null), true)) {
            return $this->failLocal($purpose, OAuthError::NotConfigured);
        }

        // 'email' (sender connect) and 'connect' (social link) act on the current account.
        if (in_array($purpose, ['email', 'connect'], true) && ! Auth::check()) {
            return redirect()->route('admin.login');
        }

        // Linking a sign-in account or connecting the site's sender is never done on someone's behalf.
        if (in_array($purpose, ['email', 'connect'], true)) {
            app(SupportSession::class)->forbid();
        }

        // The sender is a SITE setting — it carries every mail the site sends (sign-in codes,
        // invitations) — so it takes the Email screen's right on this site. Signing in on a site's
        // host does not require membership, so being signed in is not enough.
        if ($purpose === 'email' && ! Gate::allows('settings.manage')) {
            abort(403);
        }
        // The sign-in pages stay open on a free trial paused as idle (site.active:paused), so its owner or
        // an admin can sign in and reopen it; changing its sender is not signing in: refused like every
        // other admin page of a paused website.
        if ($purpose === 'email' && $request->attributes->get(EnsureSiteActive::PAUSED) === true) {
            throw new SiteNotActive('paused');
        }

        // start runs on the tenant host (tenant context resolved) — its OAuth app lives there.
        [$clientId, $clientSecret] = $this->creds($provider, $purpose);
        if ($clientId === null || $clientSecret === null) {
            return $this->failLocal($purpose, OAuthError::NotConfigured);
        }

        $origin = $request->getSchemeAndHttpHost();
        $state = OAuthState::mint($origin);
        $verifier = Str::random(64);

        // Bind this flow to the initiating browser. A random nonce is set as an HttpOnly cookie on
        // THIS host — finish() runs on the same origin host, so the cookie is readable there — and
        // only its hash is stored server-side. finish() refuses a login token whose nonce cookie is
        // missing or wrong, closing the login-CSRF / session-fixation window in which a captured
        // handoff token could otherwise complete into any browser.
        $nonce = Str::random(40);
        $member = Auth::user();

        Cache::put('oauth-state:'.$state, [
            'origin' => $origin,
            'provider' => $provider,
            'purpose' => $purpose,
            'verifier' => $verifier,
            'user_id' => Auth::id(),
            // a link or a sender is finished only while the account still signs in the way it does now
            'account' => in_array($purpose, ['email', 'connect'], true) && $member instanceof User ? $member->signInFingerprint() : null,
            'nonce' => hash('sha256', $nonce),
        ], self::STATE_TTL);

        // Cookie must outlive a login token minted at the very end of the state window (state TTL)
        // and living LOGIN_TTL beyond it — otherwise a slow consent screen leaves a valid token with
        // no cookie to match. +1 min of headroom.
        $cookieMinutes = intdiv(self::STATE_TTL + self::LOGIN_TTL, 60) + 1;

        return redirect()->away(
            $this->flow->authorizeUrl($provider, $purpose, $clientId, OAuthFlow::callbackUrl(), $state, $this->pkceChallenge($verifier)),
        )->withCookie(Cookie::make(self::LOGIN_NONCE_COOKIE, $nonce, $cookieMinutes, null, null, null, true, false, 'lax'));
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = $request->query('state');
        $data = is_string($state) ? Cache::pull('oauth-state:'.$state) : null;

        // Expired, already used or never ours: the flow is over, but the person still goes back to
        // the sign-in page of the website they started from when the value itself proves which.
        if (! is_array($data)) {
            return $this->failBack(OAuthState::origin($state), OAuthError::StateMismatch);
        }

        $origin = Cast::string($data['origin'] ?? null);
        $provider = Cast::string($data['provider'] ?? null);
        $purpose = Cast::string($data['purpose'] ?? null, 'login');
        $verifier = Cast::string($data['verifier'] ?? null);
        $userId = Cast::int($data['user_id'] ?? null);
        $nonceHash = Cast::string($data['nonce'] ?? null);
        $account = Cast::string($data['account'] ?? null);
        $host = (string) (parse_url($origin, PHP_URL_HOST) ?: '');

        // The console host is a return target for a link and nothing else (only a link starts there).
        $console = $this->isConsole($origin);
        if ($console && $purpose !== 'connect') {
            return $this->failBack(null, OAuthError::Failed);
        }

        if ($request->query('error') !== null || ! is_string($request->query('code'))) {
            return $this->failTo($origin, $purpose, OAuthError::Failed);
        }

        // An operator linking an account on the console: no website to enter, the platform's shared
        // app only.
        if ($console) {
            // The start and this callback share the console's host and session. The session gets
            // the same checks as every console page first (a password changed or this device signed
            // out since the start ends it here too), then the link is finished only by the operator
            // who started it and still is one: a consent page passed to someone else, a shared
            // browser where another person has signed in since, or a platform role removed since,
            // links nothing. Website returns skip these checks:
            // their member is signed in on the website's host, not here.
            $response = (new Pipeline(app()))->send($request)
                ->through([AuthenticateSession::class, TrackSignedInDevice::class])
                ->then(fn (Request $request): RedirectResponse => Auth::id() === $userId && $this->signedInOperator()
                    ? $this->complete($request, $origin, $provider, $purpose, $verifier, $userId, $nonceHash, $account)
                    : $this->failTo($origin, $purpose, OAuthError::Failed));

            return $response instanceof RedirectResponse ? $response : $this->failTo($origin, $purpose, OAuthError::Failed);
        }

        // The origin rode along in server-side state, but it is still a redirect target: only a
        // verified domain of a site is one. Anything else lands on the console's sign-in page.
        $resolved = $this->sites->resolve($host);
        if ($resolved === null) {
            return $this->failBack(null, OAuthError::Failed);
        }

        // Re-enter the originating tenant's context to read its app + store/verify.
        return $this->tenancy->enter(
            $resolved->siteId,
            fn (): RedirectResponse => $this->complete($request, $origin, $provider, $purpose, $verifier, $userId, $nonceHash, $account),
        );
    }

    public function finish(Request $request): RedirectResponse
    {
        $token = $request->query('token');
        $data = is_string($token) ? Cache::pull('oauth-login:'.$token) : null;
        $cookieNonce = $request->cookie(self::LOGIN_NONCE_COOKIE);

        // Drop the one-shot nonce cookie whatever happens next.
        $forget = Cookie::forget(self::LOGIN_NONCE_COOKIE);

        // The login token must be presented by the SAME browser that began the flow: its payload
        // carries the hash of the nonce set as an HttpOnly cookie at start(). A token replayed or
        // forged into a different browser has no matching cookie and is refused (fail closed).
        if (! is_array($data)
            || ! is_string($cookieNonce) || $cookieNonce === ''
            || ! hash_equals(Cast::string($data['nonce'] ?? null), hash('sha256', $cookieNonce))) {
            return redirect()->route('admin.login')->withErrors(['email' => __('admin.oauth_failed')])->withCookie($forget);
        }

        // Whether the provider vouched for the mailbox was worked out for the account as it was then: a
        // token of an account whose address or password changed since signs nobody in.
        $user = User::find(Cast::int($data['uid'] ?? null));
        if (! $user instanceof User || ! $user->signsInAs(Cast::string($data['account'] ?? null))) {
            return redirect()->route('admin.login')->withErrors(['email' => __('admin.oauth_failed')])->withCookie($forget);
        }

        // A platform operator signs in on the console only, as on the password path (Login): on a
        // website's host an operator's social sign-in ends like any failed one, before any code is
        // mailed, so a website's page never opens a session for an account that opens every website.
        if (! AdminPlane::isPlatform() && app(PlatformAccess::class)->isOperator($user)) {
            return redirect()->route('admin.login')->withErrors(['email' => __('admin.oauth_failed')])->withCookie($forget);
        }

        $provider = Cast::string($data['provider'] ?? null);

        // The second factor applies here exactly as after a password: the authenticator app when the
        // person turned it on; otherwise the emailed code, unless the provider itself vouched for the
        // account's own mailbox (a code sent there would reach whoever already holds that inbox).
        // Platform staff without the app never skip the code: the console needs the app, and their
        // account opens every website, so the provider's word alone does not sign them in anywhere.
        // Not authenticated until the challenge passes; the provider rides along for the log.
        // Unlike the password path, an account email not yet verified is no refusal here: the
        // vouching provider verified that very address, and the emailed code proves the inbox.
        if ($user->two_factor_confirmed_at !== null || ($data['trusted'] ?? false) !== true
            || app(PlatformAccess::class)->isOperator($user)) {
            PassedFirstStep::begin($user, $provider);

            if ($user->two_factor_confirmed_at !== null) {
                return redirect()->route('admin.two-factor.challenge')->withCookie($forget);
            }

            // Same flood guard as the password path: never a new code while one is outstanding, and
            // none yet for a member with a passkey for this host (the next screen offers it first).
            if (! app(PasskeySignIn::class)->available($user) && app(EmailOtp::class)->canResend($user)) {
                app(EmailOtp::class)->send($user);
            }

            return redirect()->route('admin.otp.challenge')->withCookie($forget);
        }

        // A half-done second-factor step from an earlier attempt is not left lying in the session.
        PassedFirstStep::end();
        Auth::login($user);
        $request->session()->regenerate();
        Audit::record('auth.login.succeeded', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => ['factor' => 'social', 'provider' => $provider],
        ]);

        return redirect()->intended(route('admin.dashboard'))->withCookie($forget);
    }

    private function complete(Request $request, string $origin, string $provider, string $purpose, string $verifier, int $userId, string $nonceHash, string $account): RedirectResponse
    {
        // The right may have been taken away while the person was at the provider, or the account may
        // have changed its address or password: check again, in the origin site's context, before the
        // site's sender is replaced.
        if ($purpose === 'email') {
            $user = User::find($userId);
            if (! $user instanceof User || ! $user->signsInAs($account) || ! Gate::forUser($user)->allows('settings.manage')) {
                return $this->failTo($origin, $purpose, OAuthError::Failed);
            }
        }

        [$clientId, $clientSecret] = $this->creds($provider, $purpose);
        if ($clientId === null || $clientSecret === null) {
            return $this->failTo($origin, $purpose, OAuthError::NotConfigured);
        }

        try {
            $tokens = $this->flow->exchangeCode($provider, (string) $request->query('code'), $clientId, $clientSecret, OAuthFlow::callbackUrl(), $verifier);
            $info = $this->flow->userInfo($provider, Cast::string($tokens['access_token'] ?? null));
        } catch (Throwable $e) {
            report($e);

            return $this->failTo($origin, $purpose, OAuthError::Failed);
        }

        return match ($purpose) {
            'email' => $this->finishEmail($origin, $provider, $tokens, $info, $userId, $account),
            'connect' => $this->finishConnect($origin, $provider, $info, $userId, $account),
            default => $this->finishLogin($origin, $provider, $info, $nonceHash),
        };
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function finishLogin(string $origin, string $provider, array $info, string $nonceHash): RedirectResponse
    {
        $sub = Cast::string($info[$this->subjectField($provider)] ?? null);

        // Fast path: a previously-established (provider, sub) link. The link was created by an
        // AUTHENTICATED connect (or an earlier verified-email login), so it is itself the proof
        // of ownership — no email_verified needed, which is what lets Facebook/MS/Yahoo work.
        $linkedElsewhere = false;
        if ($sub !== '') {
            $linked = SocialIdentity::query()->where('provider', $provider)->where('sub', $sub)->first();
            if ($linked !== null) {
                $user = User::find($linked->user_id);
                if ($user instanceof User && $this->memberOfOrigin($user)) {
                    return $this->bounceLogin($origin, $user, $nonceHash, $provider, $this->vouchesForMailbox($info, $provider, $user));
                }
                $linkedElsewhere = $user instanceof User;
            }
        }

        // Email path: the provider must ASSERT a verified email (default-deny if absent) — closes
        // takeover via a provider that doesn't verify ownership (e.g. Facebook's /me email).
        $field = Cast::string(config("oauth.providers.$provider.email_field"), 'email');
        $email = $info[$field] ?? null;
        if (! is_string($email) || $email === '' || ($info['email_verified'] ?? false) !== true) {
            // Nothing proves which account this is: say how to link it, not "try again" (retrying
            // never helps — Facebook never asserts a verified email). A linked account that is
            // simply not a member of this website is told so.
            return $this->failTo($origin, 'login', $linkedElsewhere ? OAuthError::NotMember : OAuthError::NotLinked);
        }

        $user = User::query()->where('email', $email)->first();
        if (! $user instanceof User) {
            return $this->failTo($origin, 'login', OAuthError::NoAccount);
        }

        // We are inside the origin site's tenant context — membership = a role there.
        if (! $this->memberOfOrigin($user)) {
            return $this->failTo($origin, 'login', OAuthError::NotMember);
        }

        // Remember this verified identity so next time the fast path matches by sub, unless the account
        // stopped being the one this email found while the provider was asked.
        if ($sub !== '') {
            $kept = DB::transaction(function () use ($user, $provider, $sub, $email): bool {
                if (! $this->lockedMember(Cast::int($user->getKey()), $user->signInFingerprint()) instanceof User) {
                    return false;
                }
                SocialIdentity::query()->firstOrCreate(
                    ['provider' => $provider, 'sub' => $sub],
                    ['user_id' => $user->getKey(), 'email' => $email],
                );

                return true;
            });
            if (! $kept) {
                return $this->failTo($origin, 'login', OAuthError::Failed);
            }
        }

        return $this->bounceLogin($origin, $user, $nonceHash, $provider, $this->vouchesForMailbox($info, $provider, $user));
    }

    /**
     * The website's sender becomes the mailbox just connected, written with the row of the member who
     * began it locked and only while $account, the fingerprint taken at the start, is still theirs
     * (as finishConnect(): the provider was asked in between).
     *
     * @param  array<string, mixed>  $tokens
     * @param  array<string, mixed>  $info
     */
    private function finishEmail(string $origin, string $provider, array $tokens, array $info, int $userId, string $account): RedirectResponse
    {
        $refresh = $tokens['refresh_token'] ?? null;
        if (! is_string($refresh) || $refresh === '') {
            return $this->failTo($origin, 'email', OAuthError::NoRefreshToken);
        }

        $field = Cast::string(config("oauth.providers.$provider.email_field"), 'email');
        $connectedEmail = is_string($info[$field] ?? null) ? $info[$field] : null;

        $stored = DB::transaction(function () use ($provider, $refresh, $connectedEmail, $userId, $account): bool {
            if (! $this->lockedMember($userId, $account) instanceof User) {
                return false;
            }
            $cfg = $this->tenant->get('email') ?? [];
            $cfg['method'] = 'oauth2';
            $cfg['provider'] = $provider;
            $cfg['oauth'] = array_merge(Cast::arr($cfg['oauth'] ?? null), [
                'provider' => $provider,
                'refresh_token' => SecretCipher::encrypt($refresh),
                'email' => $connectedEmail,
            ]);
            $cfg['from_address'] ??= $connectedEmail;
            $this->tenant->put('email', 'config', $cfg);

            return true;
        });
        if (! $stored) {
            return $this->failTo($origin, 'email', OAuthError::Failed);
        }
        app(TenantMailer::class)->forgetOwnOutboxFailing();

        return redirect()->away($this->originPath($origin, 'settings/email').'?oauth=connected');
    }

    /**
     * Link the authenticated member's account to this provider identity (sub). The member was
     * authenticated on the ORIGIN host when they started connect; their id rode along in the
     * single-use state, so it is trustworthy here. A website's callback host has no session of its
     * member; a console link is checked against the signed-in operator before it gets here. The link
     * is written with the member's row locked and only while $account, the fingerprint taken at the
     * start, is still the account's: an email change taken back at the same moment either comes first
     * and is seen here, or waits and then finds the link.
     *
     * @param  array<string, mixed>  $info
     */
    private function finishConnect(string $origin, string $provider, array $info, int $userId, string $account): RedirectResponse
    {
        $sub = Cast::string($info[$this->subjectField($provider)] ?? null);
        if ($sub === '') {
            return $this->failTo($origin, 'connect', OAuthError::Failed);
        }

        $user = DB::transaction(function () use ($provider, $info, $userId, $account, $sub): User|OAuthError {
            $member = $this->lockedMember($userId, $account);
            if (! $member instanceof User) {
                return OAuthError::Failed;
            }

            // A provider identity belongs to only ONE account — fail with a clear message rather
            // than letting the (provider, sub) unique index throw.
            $owner = SocialIdentity::query()->where('provider', $provider)->where('sub', $sub)->first();
            if ($owner !== null && $owner->user_id !== $member->getKey()) {
                return OAuthError::AlreadyLinked;
            }

            SocialIdentity::query()->updateOrCreate(
                ['user_id' => $member->getKey(), 'provider' => $provider],
                ['sub' => $sub, 'email' => Cast::stringOrNull($info['email'] ?? null)],
            );

            return $member;
        });
        if ($user instanceof OAuthError) {
            return $this->failTo($origin, 'connect', $user);
        }
        Audit::record('auth.social.linked', [
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            // The provider only, as the unlink row: the provider's email must not outlive the link.
            'meta' => ['provider' => $provider],
        ]);

        if ($this->isConsole($origin)) {
            return redirect()->route('platform.account', ['tab' => 'linked', 'oauth' => 'connected']);
        }

        return redirect()->away($this->originPath($origin, 'account').'?tab=linked&oauth=connected');
    }

    /**
     * The member's row, locked until the caller's transaction ends; null when the account is gone or
     * no longer signs in the way $fingerprint was taken from (User::signInFingerprint()).
     */
    private function lockedMember(int $userId, string $fingerprint): ?User
    {
        $member = User::query()->whereKey($userId)->lockForUpdate()->first();

        return $member instanceof User && $member->signsInAs($fingerprint) ? $member : null;
    }

    /**
     * Whether the provider asserted, as verified, the very email the account uses — the mailbox the
     * emailed code would go to. Facebook never asserts it; another verified email is not the account's.
     *
     * @param  array<string, mixed>  $info
     */
    private function vouchesForMailbox(array $info, string $provider, User $user): bool
    {
        $email = $info[Cast::string(config("oauth.providers.$provider.email_field"), 'email')] ?? null;

        return ($info['email_verified'] ?? false) === true
            && is_string($email) && $email !== ''
            && mb_strtolower($email) === mb_strtolower((string) $user->email);
    }

    private function subjectField(string $provider): string
    {
        return Cast::string(config("oauth.providers.$provider.subject_field"), 'sub');
    }

    /** Inside the origin site's tenant context — membership = a role there (or a platform op). */
    private function memberOfOrigin(User $user): bool
    {
        return $this->platformAccess->isSuperAdmin($user) || $user->roles()->exists();
    }

    /**
     * The session lives on the origin host — bounce there with a single-use login token. The token
     * payload carries the nonce hash so finish() can verify the same browser that began the flow, and
     * the fingerprint of the account $trusted was worked out for, so finish() can tell it is unchanged.
     */
    private function bounceLogin(string $origin, User $user, string $nonceHash, string $provider, bool $trusted): RedirectResponse
    {
        $token = Str::random(48);
        Cache::put('oauth-login:'.$token, [
            'uid' => $user->getAuthIdentifier(),
            'nonce' => $nonceHash,
            'provider' => $provider,
            'trusted' => $trusted,
            'account' => $user->signInFingerprint(),
        ], self::LOGIN_TTL);

        return redirect()->away($this->originPath($origin, 'oauth/finish').'?token='.$token);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function creds(string $provider, string $purpose): array
    {
        if ($purpose === 'login' || $purpose === 'connect') {
            // A provider the website switched off has no app here, even when the shared app works.
            $cfg = $this->social->enabled($provider) ? ($this->social->config($provider) ?? []) : [];

            return [
                is_string($cfg['client_id'] ?? null) ? $cfg['client_id'] : null,
                is_string($cfg['client_secret'] ?? null) ? SecretCipher::decrypt($cfg['client_secret']) : null,
            ];
        }

        $email = $this->tenant->get('email') ?? $this->platform->get('email') ?? [];
        $oauth = Cast::arr($email['oauth'] ?? null);

        return [
            is_string($oauth['client_id'] ?? null) ? $oauth['client_id'] : null,
            is_string($oauth['client_secret'] ?? null) ? SecretCipher::decrypt($oauth['client_secret']) : null,
        ];
    }

    private function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function originPath(string $origin, string $path): string
    {
        $prefix = trim(Cast::string(config('admin.prefix'), 'admin'), '/');

        return rtrim($origin, '/').'/'.$prefix.'/'.ltrim($path, '/');
    }

    private function failTo(string $origin, string $purpose, OAuthError $error): RedirectResponse
    {
        if ($purpose === 'connect' && $this->isConsole($origin)) {
            return redirect()->route('platform.account', ['tab' => 'linked', 'oauth_error' => $error->value]);
        }

        $path = match ($purpose) {
            'email' => 'settings/email?',
            'connect' => 'account?tab=linked&',
            default => 'login?',
        };

        return redirect()->away($this->originPath($origin, $path).'oauth_error='.$error->value);
    }

    /**
     * A failure before the origin's site is entered: back to the origin's sign-in page only when it
     * is a verified domain of a site (the same test the success path passes), otherwise to the
     * sign-in page of the console host, which is where the callback itself lives. A flow begun on
     * the console (only ever a link) goes back to the console's linked accounts.
     */
    private function failBack(?string $origin, OAuthError $error): RedirectResponse
    {
        if ($origin !== null && $this->isConsole($origin)) {
            return $this->failTo($origin, 'connect', $error);
        }

        $host = $origin === null ? '' : (string) (parse_url($origin, PHP_URL_HOST) ?: '');

        if ($origin !== null && $host !== '' && $this->sites->resolve($host) !== null) {
            return $this->failTo($origin, 'login', $error);
        }

        return redirect()->route('platform.login', ['oauth_error' => $error->value]);
    }

    /** Whether the person signed in right now is platform staff (any platform role). */
    private function signedInOperator(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $this->platformAccess->isOperator($user);
    }

    /** Whether a flow's origin is the platform console's host (the configured one, exactly). */
    private function isConsole(string $origin): bool
    {
        $console = Cast::string(config('tenancy.platform_host'));

        return $console !== '' && parse_url($origin, PHP_URL_HOST) === $console;
    }

    private function failLocal(string $purpose, OAuthError $error): RedirectResponse
    {
        [$route, $params] = match (true) {
            $purpose === 'email' && Auth::check() => ['admin.settings.email', []],
            $purpose === 'connect' && Auth::check() => [AdminPlane::prefix().'.account', ['tab' => 'linked']],
            default => ['admin.login', []],
        };

        return redirect()->route($route, $params)->withErrors(['oauth' => $error->message()]);
    }
}
