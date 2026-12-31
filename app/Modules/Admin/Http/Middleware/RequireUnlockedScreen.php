<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Support\AccountRecoveryPages;
use App\Modules\Admin\Support\ScreenLock;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A session whose screen is locked (ScreenLock) is refused with 423 everything it asks of a website's admin
 * until the member unlocks it: a page opened in the browser is answered by the lock box alone, with nothing
 * of the page asked for (its address loads once unlocked), anything else (a Livewire update, a form post, a
 * JSON caller, an upload, a frame inside a page) by an empty answer. HEADER marks them all, so the page
 * that asked covers itself (resources/js/admin-screen-lock.js).
 *
 * It runs on every signed-in page of a website's admin and on /livewire/update, right after
 * TrackSignedInDevice (an ended session goes to the sign-in instead), and on what acts with the sign-in
 * outside that group: the start and the return of a link with another account, the return of a pick of
 * pictures in Google Drive, accepting an invitation, and an address that is no screen. So are the sign-in,
 * «Quên mật khẩu» and the second-step pages: their updates are refused, and the box holds the way on,
 * «Đăng xuất». A route of the group is refused unless OPEN_ROUTES lists it. Open outside: signing out, the language, the state and the end of the session, a sign-in by its own
 * single-use proof, and getting an account back (AccountRecoveryPages), whose updates pass here.
 * An error page's frame (AdminErrorPages) and the storefront's member views (AdminSignedInSession) ask holds().
 *
 * Never held: a guest, the console's host, a live support session for this website.
 */
final readonly class RequireUnlockedScreen
{
    /** @var list<string> */
    public const array OPEN_ROUTES = ['admin.session.lock', 'admin.session.unlock'];

    public const string HEADER = 'X-Bs-Screen-Locked';

    public function __construct(
        private ScreenLock $lock,
        private SupportSession $support,
        private CurrentSite $current,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $open = $request->routeIs(...self::OPEN_ROUTES) || AccountRecoveryPages::updatedBy($request);
        if (! $open && $this->holds($request)) {
            return $this->refuse($request);
        }

        $user = $request->user();
        $id = $request->hasSession() ? $request->session()->getId() : '';
        $response = $next($request);
        if ($id !== '' && $user instanceof User && $user->is($request->user())) {
            $this->lock->follow($user, $id, $request->session()->getId());
        }

        return $response;
    }

    /** Whether the session behind $request is locked. */
    public function holds(Request $request): bool
    {
        if ($request->getHost() === config('tenancy.platform_host') || ! $this->current->hasId() || ! $request->hasSession()) {
            return false;
        }
        $user = $request->user();

        return $user instanceof User && ! $this->support->liveOn($this->current->id())
            && $this->lock->locked($user, $request->session()->getId());
    }

    private function refuse(Request $request): Response
    {
        $headers = ['Cache-Control' => 'no-store, private', self::HEADER => '1'];
        if (! self::opensPage($request)) {
            return response('', Response::HTTP_LOCKED, $headers);
        }
        $user = $request->user();

        return response()->view('admin::screen-lock', [
            'chrome' => app(AdminChromeResolver::class)->attributes($user instanceof User ? $user : null),
            'brandTokens' => AdminBrandColor::cssVariables(app(PlatformBrand::class)->color()),
        ], Response::HTTP_LOCKED, $headers);
    }

    /** A page the member opened: a top-level navigation, or a `wire:navigate` click (Livewire fetches the page and shows it). */
    private static function opensPage(Request $request): bool
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return false;
        }
        if ($request->header('X-Livewire-Navigate') === '1') {
            return true;
        }

        return ! $request->hasHeader('X-Livewire') && ! $request->expectsJson()
            && $request->header('Sec-Fetch-Dest', 'document') === 'document';
    }
}
