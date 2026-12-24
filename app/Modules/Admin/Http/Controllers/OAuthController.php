<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Admin\Notifications\SocialLinkedNotification;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\OAuthError;
use App\Modules\Admin\Support\OAuthFlow;
use App\Modules\Admin\Support\OAuthNonces;
use App\Modules\Admin\Support\OAuthState;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SocialAuth;
use App\Modules\Admin\Support\SocialLinkGrant;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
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
 * its OAuth app + exchange the code. The member's session lives on the origin host, so nothing is
 * decided on the callback's host; it bounces back to the origin with a single-use token:
 *   - login          → {origin}/oauth/finish; finish() logs the user in there;
 *   - email, connect → {origin}/oauth/return; finishOnSite() stores the site's sender or links the
 *                      account there, only in the browser that began it and for the signed-in member
 *                      who began it.
 *
 * «Liên kết» on the account page starts only right after that page confirmed who the member is
 * (SocialLinkGrant), and the member is told of the link (SocialLinkedNotification). One link is made
 * without that page: a sign-in with a provider account whose verified email is the member's own keeps
 * that account as linked (finishLogin).
 *
 * Security: state + return tokens are single-use (Cache::pull); social login NEVER auto-
 * provisions — the provider-verified email must already be a member of the origin site.
 * The state and the return token of a link or a sender connection, and every login token, carry the
 * account's signInFingerprint(): when the account's address or password changed since (an email change
 * taken back, for one), the flow ends as any failed one, and a link or a website's sender is written only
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

    /** How long the way back from the callback to the origin host may take, for a login and for a link. */
    private const int LOGIN_TTL = 120;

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
        // One more way to sign in is added only by someone who just confirmed they are the member: the
        // account page asks, and its one-time grant is spent here first, whatever the start then answers.
        $member = Auth::user();
        $granted = $purpose === 'connect' && $member instanceof User && SocialLinkGrant::take($member, $provider);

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

        if ($purpose === 'connect' && ! $granted) {
            return $this->failLocal($purpose, OAuthError::Failed);
        }

        $origin = $request->getSchemeAndHttpHost();
        $state = OAuthState::mint($origin);
        $verifier = Str::random(64);

        // Bind this flow to the browser that begins it: a random nonce goes into an HttpOnly cookie on
        // THIS host (OAuthNonces), where finish() and finishOnSite() run too, and only its hash is
        // stored server-side. Both complete a token only in the browser that holds its nonce.
        $nonce = Str::random(40);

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

        return redirect()->away(
            $this->flow->authorizeUrl($provider, $purpose, $clientId, OAuthFlow::callbackUrl(), $state, $this->pkceChallenge($verifier)),
        )->withCookie(OAuthNonces::add($request, $nonce, self::nonceMinutes()));
    }

    /**
     * The nonce cookie must outlive a login token minted at the very end of the state window (state
     * TTL) and living LOGIN_TTL beyond it — otherwise a slow consent screen leaves a valid token with
     * no cookie to match. +1 min of headroom.
     */
    private static function nonceMinutes(): int
    {
        return intdiv(self::STATE_TTL + self::LOGIN_TTL, 60) + 1;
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
            // who started it and still is one. A website's member is signed in on the website's host,
            // not here: the same is asked there (finishOnSite).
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

        // The login token completes only in the browser that began the flow: its payload carries the
        // hash of that browser's nonce (fail closed). The nonce is spent whatever happens next; those
        // of other flows in the browser stay.
        $cookie = is_array($data) ? OAuthNonces::spend($request, Cast::string($data['nonce'] ?? null), self::nonceMinutes()) : null;
        if (! is_array($data) || $cookie === null) {
            return redirect()->route('admin.login')->withErrors(['email' => __('admin.oauth_failed')]);
        }

        // Whether the provider vouched for the mailbox was worked out for the account as it was then: a
        // token of an account whose address or password changed since signs nobody in.
        $user = User::find(Cast::int($data['uid'] ?? null));
        if (! $user instanceof User || ! $user->signsInAs(Cast::string($data['account'] ?? null))) {
            return redirect()->route('admin.login')->withErrors(['email' => __('admin.oauth_failed')])->withCookie($cookie);
        }

        // A platform operator signs in on the console only, as on the password path (Login): on a
        // website's host an operator's social sign-in ends like any failed one, before any code is
        // mailed, so a website's page never opens a session for an account that opens every website.
        if (! AdminPlane::isPlatform() && app(PlatformAccess::class)->isOperator($user)) {
            return redirect()->route('admin.login')->withErrors(['email' => __('admin.oauth_failed')])->withCookie($cookie);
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
                return redirect()->route('admin.two-factor.challenge')->withCookie($cookie);
            }

            // Same flood guard as the password path: never a new code while one is outstanding, and
            // none yet for a member with a passkey for this host (the next screen offers it first).
            if (! app(PasskeySignIn::class)->available($user) && app(EmailOtp::class)->canResend($user)) {
                $otp = app(EmailOtp::class);
                PassedFirstStep::holdCode($otp->send($user) ? 0 : $otp->opensAt($user));
            }

            return redirect()->route('admin.otp.challenge')->withCookie($cookie);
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

        return redirect()->intended(route('admin.dashboard'))->withCookie($cookie);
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

        if ($purpose === 'login') {
            return $this->finishLogin($origin, $provider, $info, $nonceHash);
        }

        if ($purpose === 'email') {
            $refresh = $tokens['refresh_token'] ?? null;
            if (! is_string($refresh) || $refresh === '') {
                return $this->failTo($origin, $purpose, OAuthError::NoRefreshToken);
            }
            $field = Cast::string(config("oauth.providers.$provider.email_field"), 'email');
            $answer = ['refresh' => $refresh, 'email' => Cast::string($info[$field] ?? null)];
        } else {
            $answer = ['sub' => Cast::string($info[$this->subjectField($provider)] ?? null), 'email' => Cast::string($info['email'] ?? null)];
            if ($this->isConsole($origin)) {
                return $this->finishConnect($origin, $provider, $answer, $userId, $account);
            }
        }

        return $this->bounceToSite($origin, $provider, $purpose, $userId, $nonceHash, $account, $answer);
    }

    /**
     * Back to the website the member started from, where their session lives: finishOnSite() checks it
     * and only then stores the provider's answer. Until then the answer waits encrypted, for LOGIN_TTL
     * at most, under the hash of a single-use token.
     *
     * @param  array<string, string>  $answer
     */
    private function bounceToSite(string $origin, string $provider, string $purpose, int $userId, string $nonceHash, string $account, array $answer): RedirectResponse
    {
        $token = Str::random(48);
        Cache::put(self::returnKey($token), SecretCipher::encrypt(json_encode([
            'origin' => $origin,
            'site' => app(CurrentSite::class)->id(),
            'provider' => $provider,
            'purpose' => $purpose,
            'user_id' => $userId,
            'account' => $account,
            'nonce' => $nonceHash,
            'answer' => $answer,
        ], JSON_THROW_ON_ERROR)), self::LOGIN_TTL);

        return redirect()->away($this->originPath($origin, 'oauth/return').'?for='.$purpose.'&token='.$token);
    }

    /**
     * The end of a link or a mailbox connect on a website, on the host it began on. The route has
     * already ended a session that no longer counts (password changed, signed out elsewhere, signed in
     * on another host). Stored only when the browser is the one that started (it holds the flow's
     * nonce), the signed-in member is the one who started and still signs in the way they did then, on the
     * same website and host, not in a support session, and, for the site's sender, they still hold its
     * right and the website is not paused. Otherwise nothing is stored and the screen they came from says
     * the connection was not completed. The token is spent either way, and the flow's nonce with it; other flows keep theirs.
     * A refused return keeps nothing of the provider's answer here; what the member agreed to at the
     * provider stands there until they withdraw it there.
     */
    public function finishOnSite(Request $request): RedirectResponse
    {
        $data = $this->takeReturn($request->query('token'));
        $cookie = $data === null ? null : OAuthNonces::spend($request, Cast::string($data['nonce'] ?? null), self::nonceMinutes());
        $origin = $request->getSchemeAndHttpHost();
        $purpose = Cast::string($data['purpose'] ?? $request->query('for')) === 'email' ? 'email' : 'connect';
        $member = Auth::user();
        $account = Cast::string($data['account'] ?? null);

        $mayFinish = $data !== null && $cookie !== null
            && $member instanceof User && $member->id === Cast::int($data['user_id'] ?? null) && $member->signsInAs($account)
            && ($data['origin'] ?? null) === $origin
            && Cast::int($data['site'] ?? null) === app(CurrentSite::class)->id()
            && ! app(SupportSession::class)->active()
            && ($purpose !== 'email' || (Gate::allows('settings.manage') && $request->attributes->get(EnsureSiteActive::PAUSED) !== true));

        if (! $mayFinish) {
            $back = $this->failTo($origin, $member instanceof User ? $purpose : 'login', OAuthError::Failed);

            return $cookie === null ? $back : $back->withCookie($cookie);
        }

        $provider = Cast::string($data['provider'] ?? null);
        $answer = Cast::arr($data['answer'] ?? null);

        return ($purpose === 'email'
            ? $this->finishEmail($origin, $provider, $answer, $member->id, $account)
            : $this->finishConnect($origin, $provider, $answer, $member->id, $account))->withCookie($cookie);
    }

    /**
     * What bounceToSite() left under this token, once: of two requests with the same token only the
     * first gets it (add() is an atomic set-if-absent). Nothing is written for a token that holds nothing.
     *
     * @return array<array-key, mixed>|null
     */
    private function takeReturn(mixed $token): ?array
    {
        if (! is_string($token) || preg_match('/\A[A-Za-z0-9]{48}\z/', $token) !== 1) {
            return null;
        }
        $key = self::returnKey($token);
        if (! Cache::has($key) || ! Cache::add($key.':used', 1, self::LOGIN_TTL * 2)) {
            return null;
        }
        $held = Cache::pull($key);
        $data = is_string($held) ? json_decode(SecretCipher::decrypt($held), true) : null;

        return is_array($data) ? $data : null;
    }

    private static function returnKey(string $token): string
    {
        return 'oauth-return:'.hash('sha256', $token);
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
     * The connected mailbox becomes the website's sender; finishOnSite() has checked who asks. Written with
     * the row of the member locked and only while $account, the fingerprint taken at the start, is still
     * theirs (as finishConnect(): the provider was asked in between).
     *
     * @param  array<array-key, mixed>  $answer  the provider's refresh token and the mailbox's address
     */
    private function finishEmail(string $origin, string $provider, array $answer, int $userId, string $account): RedirectResponse
    {
        $connectedEmail = Cast::string($answer['email'] ?? null) ?: null;

        $stored = DB::transaction(function () use ($provider, $answer, $connectedEmail, $userId, $account): bool {
            if (! $this->lockedMember($userId, $account) instanceof User) {
                return false;
            }
            $cfg = $this->tenant->get('email') ?? [];
            $cfg['method'] = 'oauth2';
            $cfg['provider'] = $provider;
            $cfg['oauth'] = array_merge(Cast::arr($cfg['oauth'] ?? null), [
                'provider' => $provider,
                'refresh_token' => SecretCipher::encrypt(Cast::string($answer['refresh'] ?? null)),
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
     * Link the member's account to this provider identity (sub), and tell the member. $userId is the
     * member who started and is signed in now: finishOnSite() checked it on a website, callback() on
     * the console. The link is written with the member's row locked and only while $account, the
     * fingerprint taken at the start, is still the account's: an email change taken back at the same
     * moment either comes first and is seen here, or waits and then finds the link. The link stands
     * whether or not its notice could be queued.
     *
     * @param  array<array-key, mixed>  $answer  the provider's subject and its account's address
     */
    private function finishConnect(string $origin, string $provider, array $answer, int $userId, string $account): RedirectResponse
    {
        $sub = Cast::string($answer['sub'] ?? null);
        if ($sub === '') {
            return $this->failTo($origin, 'connect', OAuthError::Failed);
        }

        $user = DB::transaction(function () use ($provider, $answer, $userId, $account, $sub): User|OAuthError {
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
                ['sub' => $sub, 'email' => Cast::string($answer['email'] ?? null) ?: null],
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
        $notice = (new SocialLinkedNotification(
            Cast::string(config("oauth.providers.$provider.label"), $provider),
            app(SiteTime::class)->now()->format('d/m/Y H:i'),
            // platform staff sign in on the console only, which has no social sign-in
            signsIn: ! $this->platformAccess->isOperator($user),
        ))->forCurrentSite()->locale($this->localeOf($user));
        try {
            $user->notify($notice);
        } catch (Throwable $e) {
            // Not queued: on record as a notice the queue could not send.
            report($e);
            $notice->failed($e);
        }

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
     * The language the member reads the admin in, as SetLocale picks it: the callback's host, where a
     * console link ends, does not run it.
     */
    private function localeOf(User $user): string
    {
        foreach ([session('locale'), $user->preferences['locale'] ?? null] as $locale) {
            if (is_string($locale) && in_array($locale, Locales::codes(), true)) {
                return $locale;
            }
        }

        return app()->getLocale();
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
