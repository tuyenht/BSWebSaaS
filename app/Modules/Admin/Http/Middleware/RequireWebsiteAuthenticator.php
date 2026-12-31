<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Errors\MemberAuthenticatorNeeded;
use App\Modules\Admin\Livewire\AcceptInvitation;
use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Support\AccountRecoveryPages;
use App\Modules\Admin\Support\LivewireUpdate;
use App\Modules\Admin\Support\MemberAuthenticatorSwitch;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While a website asks its members for the authenticator app (MemberAuthenticatorSwitch), a signed-in
 * person without the app reaches only their own account page in its admin, where the app is turned on,
 * and what that page itself uses (OPEN_ROUTES, and its Livewire updates: the Account component alone,
 * every component of the batch), and the list behind the website switcher, so that they can leave for
 * another website of theirs. Everything else is refused: a page opened in the browser goes to the
 * account page's «Bảo mật» tab, anything else (another screen's update, a form post, a JSON caller)
 * gets 403, whose page says why (MemberAuthenticatorNeeded). It counts from a person's next sign-in, the
 * owner included: a session signed in before the website asked (its own sign-in time, kept by
 * TrackSignedInDevice) works on until it ends, so nothing being written in it is lost.
 *
 * It runs on every signed-in page of a website's admin and on /livewire/update. A route of that group
 * is refused unless it is listed here, so a new one needs nothing. Outside the group, and open: sign-out,
 * the language switch, the sign-in pages, and the pages that ask for no sign-in and may be used with
 * one: getting an account back (AccountRecoveryPages) and accepting an invitation, whose updates pass
 * here. The start and the return of a «Liên kết» are open there too, but the same two addresses also
 * connect the website's mailbox, which is work: OAuthController asks holds() for that. So does
 * GoogleDrivePickController for the return of a pick of pictures, which is work too.
 *
 * Never held: a guest (`auth` answers), the console's host (RequireConsoleAuthenticator is its rule), and
 * a live support session for this very website: the staff member has passed the console's own rule.
 * The user row is the one the guard has loaded; nothing is kept between requests.
 */
final readonly class RequireWebsiteAuthenticator
{
    /** Routes of the signed-in admin still open without the app: the account page, what it uses, and the list of the person's own websites. */
    public const array OPEN_ROUTES = [
        'admin.account',
        'admin.session.ping',
        'admin.session.lock',
        'admin.session.unlock',
        'admin.theme.save',
        'admin.theme.reset',
        'admin.hint.dismiss',
        'admin.websites.mine',
    ];

    /**
     * Set on the request of a person without the app whose page is drawn in the admin's frame: the account page here, any
     * error page in AdminErrorPages. The frame then draws nothing that would be refused and tells nothing of the website's work.
     */
    public const string HELD = 'bs.authenticator_needed';

    public function __construct(
        private MemberAuthenticatorSwitch $switch,
        private SupportSession $support,
        private CurrentSite $current,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->holds($request)) {
            return $next($request);
        }
        if ($this->open($request)) {
            $request->attributes->set(self::HELD, true);

            return $next($request);
        }
        if (($request->isMethod('GET') || $request->isMethod('HEAD'))
            && ! $request->hasHeader('X-Livewire') && ! $request->expectsJson()) {
            return self::toAccount();
        }

        throw new MemberAuthenticatorNeeded;
    }

    /** Whether the person behind $request must turn the app on before working in this website. Reads only. */
    public function holds(Request $request): bool
    {
        if ($request->getHost() === config('tenancy.platform_host') || ! $this->current->hasId()) {
            return false;
        }
        $user = $request->user();

        return $user instanceof User && ! $user->hasAuthenticatorApp()
            && $this->switch->asks($request->hasSession() ? TrackSignedInDevice::signedInAt($request->session()) : null)
            && ! $this->support->liveOn($this->current->id());
    }

    /** Where the app is turned on. */
    public static function toAccount(): RedirectResponse
    {
        return redirect()->to(self::accountUrl());
    }

    /** The «Xác thực 2 lớp» card of the person's own account page. */
    public static function accountUrl(): string
    {
        return route('admin.account', ['tab' => 'security']).'#ac-h-tfa';
    }

    private function open(Request $request): bool
    {
        if ($request->routeIs('livewire.update')) {
            return LivewireUpdate::only($request, [Account::class, AcceptInvitation::class, ...AccountRecoveryPages::COMPONENTS]);
        }

        return $request->routeIs(...self::OPEN_ROUTES);
    }
}
