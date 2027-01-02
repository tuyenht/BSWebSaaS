<?php

declare(strict_types=1);

namespace App\Modules\Admin\Errors;

use App\Modules\Admin\Http\Controllers\BuilderPreviewController;
use App\Modules\Admin\Http\Controllers\ChromePreviewController;
use App\Modules\Admin\Http\Middleware\RequireUnlockedScreen;
use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Support\AccessRequests;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\Builder\BuilderFrameError;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\PlanOffer;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Billing\Support\PauseReason;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Exceptions\ModuleNotEnabled;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The admin's own error pages (design board 25 "Trang lỗi quản trị"): what happened, why, whose
 * side it is on, and one button to go on — in the member's admin language. Drawn for requests to
 * the tenant admin (/admin…), the platform console host and Livewire updates; any other request
 * (the storefront, JSON callers) keeps its own handling (null).
 *
 * Inside the admin frame (menu + top bar kept) when the member is signed in and passed the
 * membership check of this request; otherwise a page of its own with the platform logo, "Về trang
 * chủ" and "Liên hệ hỗ trợ". Never shows an exception's text, a stack, a class name or a record id:
 * only fixed sentences, the member's own role, the roles that can do the job, and — for a fault of
 * ours — a short random reference also written to the log.
 *
 * Tenancy: inside a request whose site is resolved, the page reads only what the admin frame reads
 * already (menu, roles of this site), on "Phiên đã hết hạn" the site's zone and day format, and on a paused
 * website why it was paused and, for its customer's owner, how many websites their plan allows, in the
 * request's own tenant transaction; on a section outside the plan, the platform's upgrade switch and,
 * for a member who may not take a higher plan, the roles of this site that may (PlanOffer). With no site (the
 * platform host, maintenance before any middleware, a 419 before the site is resolved) it reads no
 * tenant table: everything comes from config, the session and the platform's own name and support
 * channels (PlatformBrand, which leaves the database alone for a 503 or a database fault).
 */
final class AdminErrorPages
{
    /** The states a page exists for; any other status keeps Laravel's own handling. */
    private const array STATUSES = [403, 404, 419, 429, 500, 503];

    /** On a Livewire update refused because the website is not open: who reads it, for the page's own box. */
    public const string SITE_CLOSED_HEADER = 'X-Bs-Site-Closed';

    public function render(Throwable $e, Request $request): ?Response
    {
        // The preview frames of the page builder and of the header and footer: the parent cannot read a frame's status, so every refusal
        // the route's middleware raises (an unknown host, the address limit, a closed site, a member of
        // no role here: 403/404; the CSRF check, or a sign-in that ended: 419; the limiter: 429; a body
        // over PHP's limit: 413; maintenance: 503) and a fault of ours gets the frame's own small page,
        // which says the code to the editor instead of a full admin page nobody sees.
        if ((BuilderPreviewController::handles($request) || ChromePreviewController::handles($request)) && ! $e instanceof ValidationException && ! $e instanceof HttpResponseException) {
            $code = $e instanceof AuthenticationException ? 419 : self::status($e);
            if (! in_array($code, BuilderFrameError::CODES, true) || ($code === 500 && (bool) config('app.debug'))) {
                return null;
            }
            try {
                $retry = $e instanceof HttpExceptionInterface ? ($e->getHeaders()['Retry-After'] ?? null) : null;

                return BuilderFrameError::response($code, $request, is_numeric($retry) ? (int) $retry : null);
            } catch (Throwable $drawFailed) {
                // as below: a page that cannot be drawn must not hide the first fault
                report($drawFailed);

                return null;
            }
        }
        if (! self::isAdminRequest($request)
            || $e instanceof ValidationException
            || $e instanceof HttpResponseException) {
            return null;
        }
        $livewire = $request->hasHeader('X-Livewire');
        if ((! $livewire && $request->wantsJson()) || ($e instanceof AuthenticationException && ! $livewire)) {
            return null; // a page whose sign-in ended goes to the right login (bootstrap/app.php)
        }

        // A Livewire update whose sign-in ended (signed out from another device, or the password
        // changed elsewhere): "Phiên đã hết hạn", which the page opens on a 419 to sign in again.
        $status = $e instanceof AuthenticationException ? 419 : self::status($e);
        if (! in_array($status, self::STATUSES, true) || ($status === 500 && (bool) config('app.debug'))) {
            return null;
        }

        // Before any text is built (the platform's name and support channels are in it): with the
        // database down, or during maintenance, they come from their last known copy.
        if ($status === 503 || self::isDatabaseFault($e)) {
            app(PlatformBrand::class)->stayOffDatabase();
        }

        try {
            $this->applyLocale($request);
            $page = match (true) {
                // a Livewire update keeps the plain page: only a page the member opened says why
                $e instanceof SiteNotActive && ! $livewire && PausedRefusal::of($request) !== null => $this->sitePaused(PausedRefusal::of($request)),
                $e instanceof SiteNotActive => $this->siteClosed($e->siteStatus),
                $e instanceof AdminAddressNotAllowed => $this->addressNotAllowed(),
                $e instanceof MemberAuthenticatorNeeded => $this->authenticatorNeeded(),
                $e instanceof ModuleNotEnabled => $this->locked($e->module),
                $status === 419 => $this->expired($request),
                $status === 429 => $this->rate($e),
                $status === 503 => $this->maintenance(),
                $status === 403 => $this->noPermission($request),
                $status === 404 => $this->notFound($request),
                default => $this->systemError($e),
            };

            return $this->respond($page, $status, $request, $e, $livewire);
        } catch (Throwable $drawFailed) {
            // A page that cannot be drawn must not hide the first fault: Laravel's own page instead.
            report($drawFailed);

            return null;
        }
    }

    /** The tenant admin (/admin…), the platform console host, or a Livewire update (admin only). */
    public static function isAdminRequest(Request $request): bool
    {
        if ($request->getHost() === config('tenancy.platform_host')) {
            return true;
        }
        $prefix = Cast::string(config('admin.prefix', 'admin'));

        return $request->is($prefix, $prefix.'/*') || ($request->is('livewire/update') && $request->hasHeader('X-Livewire'));
    }

    private static function status(Throwable $e): int
    {
        return match (true) {
            $e instanceof TokenMismatchException => 419,
            $e instanceof AuthorizationException => $e->hasStatus() ? (int) $e->status() : 403,
            $e instanceof ModelNotFoundException, $e instanceof RecordsNotFoundException => 404,
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            default => 500,
        };
    }

    /**
     * The admin language of this request, as SetLocale picks it (that middleware may not have run
     * yet when the fault happened): the member's own switch, else their saved language, else the
     * site's default language, or the admin's own default when there is no site (the console host,
     * an unknown host) rather than the app's default, which may be another language. The session is
     * read only when this request started one (not during maintenance); the saved language only
     * when the member was already loaded (a database fault never loads them here).
     */
    private function applyLocale(Request $request): void
    {
        $locale = $request->hasSession() ? $request->session()->get('locale') : null;
        if (! is_string($locale) || ! in_array($locale, Locales::codes(), true)) {
            $member = Auth::guard()->hasUser() ? Auth::user() : null;
            $locale = $member instanceof User ? ($member->preferences['locale'] ?? null) : null;
        }
        if (! is_string($locale) || ! in_array($locale, Locales::codes(), true)) {
            $locale = app(SiteLocale::class)->default();
        }
        if (in_array($locale, Locales::codes(), true)) {
            app()->setLocale($locale);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function page(string $key, string $title, string $line, array $extra = []): array
    {
        return array_merge([
            'key' => $key, 'tone' => '', 'icon' => 'ri-error-warning', 'num' => null, 'title' => $title, 'line' => $line,
            'groups' => [], 'primary' => null, 'secondary' => [], 'why' => null, 'code' => null, 'support' => null,
            'retryAfter' => null, 'inShell' => false, 'request' => null, 'ok' => null, 'exit' => null, 'card' => null,
        ], $extra);
    }

    /**
     * @return array{label: string, icon: string, href: string|null, action: string|null}
     */
    private static function action(string $label, string $icon, ?string $href = null, ?string $action = null): array
    {
        return ['label' => $label, 'icon' => $icon, 'href' => $href, 'action' => $action];
    }

    /**
     * The support box: every configured channel. With a phone, the main button calls it and the
     * box says "Hoặc nhắn…" (the number is then in the box too, never cut on a narrow phone).
     *
     * @return array{title: string, channels: list<array{icon: string, label: string, href: string}>}|null
     */
    private static function supportBox(string $title): ?array
    {
        $links = SupportChannels::links();

        return $links === [] ? null : ['title' => $title, 'channels' => $links];
    }

    /**
     * "Gọi hỗ trợ" as the main button (when a phone is configured) + the box of every channel.
     *
     * @return array<string, mixed>
     */
    private static function callSupport(): array
    {
        $tel = SupportChannels::all()['tel'];

        return [
            'primary' => $tel !== '' ? self::action(__('errors.call_support'), 'ri-phone', $tel) : null,
            'support' => self::supportBox($tel !== '' ? __('errors.support_or') : __('errors.support_box')),
        ];
    }

    /** @return array<string, mixed> */
    private function siteClosed(string $siteStatus): array
    {
        return match ($siteStatus) {
            'provisioning' => self::page('provisioning', __('errors.provisioning.title'), __('errors.provisioning.line'), [
                'icon' => 'ri-hammer',
                'primary' => self::action(__('errors.reload'), 'ri-refresh', null, 'reload'),
                'support' => self::supportBox(__('errors.support_box')),
            ]),
            'archived' => self::page('archived', __('errors.archived.title'), __('errors.archived.line'), [
                'tone' => 'muted', 'icon' => 'ri-archive', ...self::callSupport(),
            ]),
            default => self::page('suspended', __('errors.suspended.title'), __('errors.suspended.line'), [
                'tone' => 'muted', 'icon' => 'ri-pause-circle', ...self::callSupport(),
            ]),
        };
    }

    /**
     * A paused free-trial website that stayed paused for this member (design board 02 «Tổng quan», the
     * «Tạm dừng» states), as a card in the admin frame: what holds it, what to do next, and the support
     * desk. That nobody opened its admin for so many days is said only when its pause on record says so.
     * «Liên hệ hỗ trợ» asks for a paid plan by mail, as the plans' own screen does not open while the website is
     * paused: only while the platform invites upgrades, to the customer's owner or a member who may take one
     * (UpgradeInvitation::mayTake()), and with a mailbox to ask; any other admin reads what a paid plan does and,
     * in place of the button, whom to ask.
     * With no invitation the line names the support desk, never a plan nobody offers.
     *
     * @return array<string, mixed>
     */
    private function sitePaused(PausedRefusal $refusal): array
    {
        $card = ['next' => '', 'upgrade' => null, 'ask' => null, 'call' => self::supportLink()];
        if ($refusal === PausedRefusal::NotReopened) {
            return self::page('paused-failed', __('errors.paused.failed_title'), __('errors.paused.failed'), [
                'icon' => 'ri-error-warning', 'inShell' => true,
                'primary' => self::action(__('errors.retry'), 'ri-refresh', null, 'reload'),
                'card' => ['next' => __('errors.paused.failed_next')] + $card,
            ]);
        }

        $siteId = app(CurrentSite::class)->id();
        $line = match ($refusal) {
            PausedRefusal::OwnerOverLimit => self::overLimitLine($siteId),
            PausedRefusal::OwnerTrialUsed => __('errors.paused.used_owner'),
            PausedRefusal::Admin => __('errors.paused.admin'),
            PausedRefusal::Member => __('errors.paused.member'),
        };
        $days = app(PauseReason::class)->idleDays($siteId);
        if ($days !== null) {
            $line = __('errors.paused.because_idle', ['days' => $days, 'rest' => $line]);
        }
        if ($refusal === PausedRefusal::Member) {
            return self::page('paused-member', __('errors.paused.title'), $line, [
                'icon' => 'ri-lock', 'inShell' => true, 'card' => ['next' => __('errors.paused.member_ask')] + $card,
            ]);
        }

        $mailto = SupportChannels::all()['mailto'];
        $invited = self::invitedToUpgrade($refusal !== PausedRefusal::Admin);
        $upgrade = $mailto !== '' && $invited === true ? $mailto : null;
        $ask = $invited === false ? __('errors.paused.plan_ask_billing') : null;

        return self::page('paused-trial', __('errors.paused.title'), $line, [
            'icon' => 'ri-zzz', 'inShell' => true,
            'card' => ['next' => __($upgrade !== null || $ask !== null ? 'errors.paused.plan' : 'errors.paused.plan_ask'), 'upgrade' => $upgrade, 'ask' => $ask] + $card,
        ]);
    }

    /**
     * What the customer's owner reads when their other unpaid websites take every place: with the number their
     * plan allows (SiteLimit), read in a savepoint. When it cannot be read, or the plan allows none, the line
     * any other admin reads, which is true as well.
     */
    private static function overLimitLine(int $siteId): string
    {
        try {
            $max = DB::transaction(static fn (): int => app(SiteLimit::class)->max(Cast::int(Site::query()->whereKey($siteId)->value('tenant_id'))));
        } catch (QueryException $e) {
            report($e);
            $max = 0;
        }

        return $max < 1 ? __('errors.paused.admin') : __('errors.paused.other_owner', ['max' => $max]);
    }

    /**
     * The upgrade offer of a section outside the plan, read in a savepoint: when it cannot be read, no
     * plan is offered.
     *
     * @return array{title: string, benefit: string, href: string|null, label: string, icon: string|null, ask: string|null}|null
     */
    private static function planOffer(string $module, string $name): ?array
    {
        try {
            return DB::transaction(static fn (): ?array => app(PlanOffer::class)->for($module, $name));
        } catch (QueryException $e) {
            report($e);

            return null;
        }
    }

    /**
     * While the platform invites upgrades, whether this member may take one ($customer: the customer's owner, whose
     * account pays, whatever their role here); null while it invites none. Read in a savepoint: when it cannot be
     * read, no plan is offered.
     */
    private static function invitedToUpgrade(bool $customer): ?bool
    {
        try {
            return DB::transaction(static fn (): ?bool => app(UpgradeInvitation::class)->isOn() ? $customer || UpgradeInvitation::mayTake() : null);
        } catch (QueryException $e) {
            report($e);

            return null;
        }
    }

    /**
     * «Gọi hỗ trợ <number>», else the first other channel that is set, else null.
     *
     * @return array{label: string, icon: string, href: string|null, action: string|null}|null
     */
    private static function supportLink(): ?array
    {
        $support = SupportChannels::all();
        if ($support['tel'] !== '') {
            return self::action(__('errors.paused.call', ['phone' => $support['phone']]), 'ri-phone', $support['tel']);
        }
        $first = SupportChannels::links()[0] ?? null;

        return $first === null ? null : self::action($first['label'], $first['icon'], $first['href']);
    }

    /**
     * The website's admin is limited to some network addresses and this one is not among them
     * (RestrictAdminAddress): no word about addresses or lists, only that this place is not
     * allowed and that the platform's support opens it again.
     *
     * @return array<string, mixed>
     */
    private function addressNotAllowed(): array
    {
        return self::page('ipblock', __('errors.ipblock.title'), __('errors.ipblock.line', ['platform' => app(PlatformBrand::class)->name()]), [
            'tone' => 'muted', 'icon' => 'ri-shield-keyhole', ...self::callSupport(),
        ]);
    }

    /** @return array<string, mixed> */
    private function locked(string $module): array
    {
        // The module's name as the catalog labels it (an unknown language reads the English one).
        $name = null;
        foreach (ModuleCatalog::all() as $entry) {
            if ($entry['key'] === $module) {
                $name = $entry['label'][app()->getLocale()] ?? $entry['label']['en'];
            }
        }

        $name ??= __('errors.lock.this_item');
        $offer = self::planOffer($module, $name);
        if ($offer !== null) {
            return self::page('lock', $offer['title'], $offer['benefit'], [
                'icon' => 'ri-lock-2', 'inShell' => true, 'why' => $offer['ask'],
                'primary' => $offer['href'] === null ? null : self::action($offer['label'], $offer['icon'] ?? 'ri-vip-crown-2', $offer['href']),
            ]);
        }

        return self::page('lock', __('errors.lock.title', ['module' => $name]), __('errors.lock.line'), [
            'tone' => 'muted', 'icon' => 'ri-lock', 'inShell' => true, ...self::callSupport(),
        ]);
    }

    /** @return array<string, mixed> */
    private function expired(Request $request): array
    {
        // Back to the page the member was on once they sign in again (this host's admin only).
        $referer = (string) $request->headers->get('referer');
        $query = (string) parse_url($referer, PHP_URL_QUERY);
        $path = (string) parse_url($referer, PHP_URL_PATH).($query !== '' ? '?'.$query : '');
        $back = self::safeReturnPath($request, $path, (string) parse_url($referer, PHP_URL_HOST));
        if ($back !== null && $request->hasSession()) {
            $request->session()->put('url.intended', $request->getSchemeAndHttpHost().$back);
        }

        return self::expiredPage();
    }

    /**
     * "Phiên đã hết hạn". Drawn as for a device that keeps no unsaved text: only this device knows that
     * (the session dialog's «Xoá chữ và thoát»), so the page carries the addresses that exit needs and
     * admin-session.js shows its states when some is kept. No request is made before it is pressed.
     *
     * @return array<string, mixed>
     */
    public static function expiredPage(): array
    {
        $time = app(SiteTime::class);

        return self::page('expired', __('errors.expired.title'), __('errors.expired.line'), [
            'icon' => 'ri-time',
            'primary' => self::action(__('errors.expired.login'), 'ri-login-box', AdminPlane::route('login')),
            'exit' => [
                'state' => AdminPlane::route('session.state'),
                'logout' => AdminPlane::route('logout'),
                // no page to come back to: whoever signs in next on this device starts at the first page
                'signin' => AdminPlane::route('session.expired').'?signin=1',
                // the «Khôi phục» preview's time as the editor writes it: the site's zone and day format
                'zone' => $time->zone(),
                'format' => $time->dateFormat(),
            ],
        ]);
    }

    /**
     * The page Meta links a person to after their Facebook sign-in data was deleted on request: what
     * was removed, that the password still works, and the confirmation code Meta showed them.
     *
     * @return array<string, mixed>
     */
    public static function facebookDataDeletedPage(string $code): array
    {
        return self::page('fb-data-deleted', __('admin.oauth_fb_deletion_title'), __('admin.oauth_fb_deletion_line'), [
            'icon' => 'ri-checkbox-circle',
            'ok' => __('admin.oauth_fb_deletion_code', ['code' => $code]),
        ]);
    }

    /**
     * A path on this host's own admin plane to come back to, with its query string (a list's
     * filter, the Thùng rác tab), or null (anything else: another host, a scheme, a
     * protocol-relative or odd path, a backslash or control character, the sign-in pages).
     */
    public static function safeReturnPath(Request $request, string $path, string $host = ''): ?string
    {
        if ($host !== '' && $host !== $request->getHost()) {
            return null;
        }
        $cut = strpos($path, '?');
        $query = $cut === false ? null : substr($path, $cut + 1);
        $path = $cut === false ? $path : substr($path, 0, $cut);
        if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')
            || preg_match('#^/[A-Za-z0-9/_\-.~%]*$#', $path) !== 1) {
            return null;
        }
        // The query only ever follows this host's own path, so it cannot change where the browser
        // goes: printable characters only, no backslash, no fragment.
        if ($query !== null && preg_match('#^[A-Za-z0-9/_\-.~%=&+,:;@!$\'()*\[\]?]*$#', $query) !== 1) {
            return null;
        }
        // The checks below read the path as the server will: percent-decoded, and with no "." or ".."
        // segment (either could walk out of the admin, or into a sign-in page, after the checks).
        $plain = rawurldecode($path);
        if (preg_match('#(^|/)\.{1,2}(/|$)#', $plain) === 1 || str_contains($plain, '\\') || str_contains($plain, '//')) {
            return null;
        }
        $prefix = '/'.trim(Cast::string(config('admin.prefix', 'admin')), '/');
        if (! AdminPlane::isPlatform() && $plain !== $prefix && ! str_starts_with($plain, $prefix.'/')) {
            return null;
        }
        if (preg_match('#/(login|logout|session-expired|forgot-password|reset-password|email/not-me|two-factor|otp)(/|$)#', $plain) === 1) {
            return null;
        }

        return $query === null || $query === '' ? $path : $path.'?'.$query;
    }

    /** @return array<string, mixed> */
    private function rate(Throwable $e): array
    {
        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];
        $retry = $headers['Retry-After'] ?? null;
        $seconds = is_numeric($retry) ? max(1, (int) $retry) : 30;

        // one download at a time per person: the same page, saying why in one sentence
        $line = $e instanceof ExportAlreadyRunning ? __($e->lineKey) : __('errors.rate.wait', ['seconds' => $seconds]);

        return self::page('rate', __('errors.rate.title'), $line, [
            'tone' => 'warn', 'icon' => 'ri-timer', 'inShell' => true, 'retryAfter' => $seconds,
            'primary' => self::action(__('errors.retry'), 'ri-refresh', null, 'retry'),
            'why' => __('errors.rate.why'),
        ]);
    }

    /** @return array<string, mixed> */
    private function maintenance(): array
    {
        $end = MaintenanceWindow::expectedEnd();
        $line = $end !== null
            ? __('errors.maint.line', ['time' => $end->format('H:i d/m/Y')])
            : __('errors.maint.line_plain');

        return self::page('maint', __('errors.maint.title'), $line, [
            'icon' => 'ri-tools',
            'primary' => self::action(__('errors.reload'), 'ri-refresh', null, 'reload'),
        ]);
    }

    /** @return array<string, mixed> */
    private function systemError(Throwable $e): array
    {
        // A logged fault already carries its reference (bootstrap/app.php adds it before the log
        // line). One that was not logged (an abort(500)), even after another fault of the same
        // request was, gets a reference and a log line of its own: support must find this one.
        $ref = ErrorReference::of($e);
        if ($ref === null) {
            $ref = ErrorReference::assign($e);
            Log::warning('Admin error page shown', ['status' => 500, 'exception' => $e::class, 'error_ref' => $ref]);
        }

        return self::page('e500', __('errors.e500.title'), __('errors.e500.line'), [
            'tone' => 'danger', 'icon' => 'ri-error-warning', 'num' => '500', 'inShell' => ! self::isDatabaseFault($e),
            'primary' => self::action(__('errors.retry'), 'ri-refresh', null, 'reload'),
            'code' => $ref,
            'support' => self::supportBox(__('errors.support')),
        ]);
    }

    private static function isDatabaseFault(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException || $cause instanceof PDOException) {
                return true;
            }
        }

        return false;
    }

    /**
     * The website asks its members for the authenticator app and this one has none yet: no role is missing,
     * so nobody is asked for one; the button leads to where the app is turned on.
     *
     * @return array<string, mixed>
     */
    private function authenticatorNeeded(): array
    {
        $user = Auth::user();
        $noPassword = $user instanceof User && $user->getAuthPassword() === '';

        return self::page('authenticator', __('admin.account.tfa_site_need_title'),
            __($noPassword ? 'errors.authenticator.line_no_password' : 'errors.authenticator.line'), [
                'icon' => 'ri-shield-keyhole', 'inShell' => true,
                'primary' => self::action(__('admin.adv.app.open'), 'ri-arrow-right', RequireWebsiteAuthenticator::accountUrl()),
            ]);
    }

    /** @return array<string, mixed> */
    private function noPermission(Request $request): array
    {
        $user = Auth::user();
        $member = $user instanceof User && $request->attributes->get('admin.member') === true;
        $role = $member ? RoleLabel::topOf($user) : null;
        $screen = self::screenTitle($request);
        $permission = self::routePermission($request);
        $page = self::page('noperm', __('errors.noperm.title', ['screen' => $screen ?? __('errors.this_item')]),
            $role !== null ? __('errors.noperm.line', ['role' => $role]) : __('errors.noperm.line_plain'), [
                'icon' => 'ri-shield-keyhole', 'inShell' => true,
                'groups' => $member && $permission !== null ? self::rolesHolding($permission) : [],
                'primary' => $member ? self::action(__('errors.back_dashboard'), 'ri-dashboard', self::home()) : null,
            ]);

        $ask = self::accessRequest($request);
        if ($ask === null) {
            return $page;
        }

        // "Nhờ cấp quyền" leads; "Về Tổng quan" stays as the quiet second action (board 25)
        $page['primary'] = null;
        $page['secondary'] = [self::action(__('errors.back_dashboard'), 'ri-dashboard', self::home())];
        $page['request'] = $ask;
        $page['ok'] = $ask['ok'];
        $page['why'] = $ask['why'];

        return $page;
    }

    /**
     * The "Nhờ cấp quyền" button of a no-permission page (the 403 page, or a screen's own
     * no-permission card): where it posts, the screen it names (this request's route), the address
     * to come back to, its state, who it tells, and the line that says it was sent (ok) or why no
     * more go out today (why) — null when there is nothing to ask, or the user is not a member here.
     *
     * @return array{url: string, screen: string, back: string, state: string, to: string, ok: string|null, why: string|null}|null
     */
    public static function accessRequest(Request $request): ?array
    {
        $user = Auth::user();
        if (! $user instanceof User || $request->attributes->get('admin.member') !== true) {
            return null;
        }
        $screen = (string) $request->route()?->getName();
        $requests = app(AccessRequests::class);
        if ($requests->askable($user, $screen) === null) {
            return null;
        }
        $names = $requests->recipients($user);
        if ($names === []) {
            return null; // nobody else runs this website: there is no one to ask
        }
        $state = $requests->state($user, $screen);
        $to = implode(', ', $names);

        return [
            'url' => route('admin.access.request', absolute: false),
            'screen' => $screen,
            'back' => self::safeReturnPath($request, $request->getRequestUri()) ?? self::home(),
            'state' => $state,
            'to' => $to,
            'ok' => $state === 'sent' ? Cast::string(__('errors.noperm.sent', ['to' => $to])) : null,
            'why' => $state === 'limited' ? Cast::string(__('errors.noperm.limited', ['count' => AccessRequests::PER_DAY])) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function notFound(Request $request): array
    {
        $member = Auth::user() instanceof User && $request->attributes->get('admin.member') === true;
        $list = $member ? self::listOf($request) : null;
        $extra = ['icon' => 'ri-file-search', 'num' => '404', 'inShell' => true];

        if ($list === null) {
            $extra['primary'] = self::action(__('errors.back_dashboard'), 'ri-dashboard', $member ? self::home() : AdminPlane::route('login'));
        } elseif ($list['trash'] !== null) {
            $extra['primary'] = self::action(__('errors.notfound.trash'), 'ri-delete-bin-2', $list['trash']);
            $extra['secondary'] = [self::action(__('errors.notfound.list'), 'ri-list-check', $list['url'])];
        } else {
            $extra['primary'] = self::action(__('errors.notfound.list'), 'ri-list-check', $list['url']);
        }

        return self::page('notfound', __('errors.notfound.title'), __('errors.notfound.line'), $extra);
    }

    /** The plane's first page: «Tổng quan», a site's or the console's. */
    public static function home(): string
    {
        return AdminPlane::isPlatform() ? route('platform.dashboard') : route('admin.dashboard');
    }

    /**
     * The list a missing record belonged to, and its Thùng rác tab when the member may open it.
     *
     * @return array{url: string, trash: string|null}|null
     */
    private static function listOf(Request $request): ?array
    {
        $name = (string) $request->route()?->getName();

        return match (true) {
            str_starts_with($name, 'admin.entries.') => [
                'url' => route('admin.entries.index'),
                'trash' => Gate::any(['entries.delete.own', 'entries.delete.any']) ? route('admin.entries.index', ['tab' => 'trash']) : null,
            ],
            str_starts_with($name, 'admin.catalog.') => [
                'url' => route('admin.catalog.index'),
                'trash' => Gate::allows('catalog.manage') ? route('admin.catalog.index', ['tab' => 'trash']) : null,
            ],
            str_starts_with($name, 'admin.forms.') => ['url' => route('admin.forms.index'), 'trash' => null],
            str_starts_with($name, 'platform.tenants.') => ['url' => route('platform.tenants.index'), 'trash' => null],
            str_starts_with($name, 'platform.sites.') => ['url' => route('platform.sites.index'), 'trash' => null],
            default => null,
        };
    }

    /** The screen the member tried to open, as the menu names it; null when it is not a known screen. */
    private static function screenTitle(Request $request): ?string
    {
        return self::screenTitleOf((string) $request->route()?->getName());
    }

    /** A screen's name as the menu says it, from its route name; null when it is not a known screen. */
    public static function screenTitleOf(string $name): ?string
    {
        $titles = [
            'admin.users.' => 'admin.members.title',
            'admin.settings.domains' => 'admin.domains_title',
            'admin.settings.' => 'admin.settings',
            'admin.billing.' => 'admin.bl.title',
            'admin.entries.' => 'errors.screen.content',
            'admin.catalog.' => 'admin.catalog',
            'admin.taxonomies.' => 'admin.categories',
            'admin.menus.' => 'admin.menu_builder',
            'admin.forms.' => 'leads.title',
            'admin.media.' => 'media.nav_label',
            'platform.tenants.' => 'admin.platform_tenants',
            'platform.sites.' => 'admin.platform_sites',
        ];
        foreach ($titles as $prefix => $key) {
            if ($name === $prefix || str_starts_with($name, $prefix)) {
                return __($key);
            }
        }

        return null;
    }

    /** The permission the route's own `can:` gate asked for, when it names one plainly. */
    private static function routePermission(Request $request): ?string
    {
        return AccessRequests::permissionOf($request->route());
    }

    /**
     * This site's roles that hold $permission (the owner always can), as people read them.
     *
     * @return list<string>
     */
    public static function rolesHolding(string $permission): array
    {
        $site = app(CurrentSite::class);
        if (! $site->hasId()) {
            return [];
        }
        $roles = Role::query()->where('site_id', $site->id())
            ->where(fn ($q) => $q->where('name', 'owner')->orWhereHas('permissions', fn ($p) => $p->where('name', $permission)))
            ->select(['id', 'name', 'is_system', 'level'])->orderByDesc('level')->limit(20)->get();

        return array_values($roles->map(fn (Role $role): string => RoleLabel::for($role))->all());
    }

    /**
     * @param  array<string, mixed>  $page
     */
    private function respond(array $page, int $status, Request $request, Throwable $e, bool $livewire): Response
    {
        $headers = ['Cache-Control' => 'no-store, private'];
        $retry = $e instanceof HttpExceptionInterface ? ($e->getHeaders()['Retry-After'] ?? null) : null;
        if (is_int($retry) || is_string($retry)) {
            $headers['Retry-After'] = (string) $retry;
        }
        if ($livewire && $e instanceof SiteNotActive) {
            $headers[self::SITE_CLOSED_HEADER] = $e->siteStatus === 'paused'
                ? app(ResumePausedSite::class)->openTabReader($request)
                : 'closed';
        } elseif ($livewire && $e instanceof HttpExceptionInterface && isset($e->getHeaders()[self::SITE_CLOSED_HEADER])) {
            $headers[self::SITE_CLOSED_HEADER] = 'closed'; // a support session ended because the website is not open
        }

        $inShell = $page['inShell'] === true && ! $livewire && Auth::user() instanceof User
            && $request->attributes->get('admin.member') === true;
        if ($inShell) {
            try {
                // a locked session, or one whose lock cannot be read (that fault may be this very page): no frame around it
                $inShell = ! app(RequireUnlockedScreen::class)->holds($request);
            } catch (Throwable $lockUnread) {
                report($lockUnread);
                $inShell = false;
            }
        }
        if ($inShell) {
            try {
                // whichever check refused the request, before the website's own rule was reached or after
                if (app(RequireWebsiteAuthenticator::class)->holds($request)) {
                    $request->attributes->set(RequireWebsiteAuthenticator::HELD, true);
                }
                $layout = AdminPlane::isPlatform() ? 'admin::layouts.platform' : 'admin::layouts.app';

                return response()->view('admin::errors.shell', ['page' => $page, 'layout' => $layout], $status, $headers);
            } catch (Throwable) {
                // the frame could not be drawn (its own reads failed): the page on its own instead
            }
        }

        return response()->view('admin::errors.page', [
            'page' => $page,
            'chrome' => $this->chrome($status, $e),
            'brandTokens' => AdminBrandColor::cssVariables(app(PlatformBrand::class)->color()),
        ], $status, $headers);
    }

    /**
     * The member's light/dark choice for a page on its own — skipped when the database may be the
     * fault or is not to be touched (maintenance), and never allowed to fail the page.
     *
     * @return array<string, string>
     */
    private function chrome(int $status, Throwable $e): array
    {
        // No site resolved on a tenant host (a 419 before the site is known): no read at all.
        if ($status === 503 || self::isDatabaseFault($e) || (! AdminPlane::isPlatform() && ! app(CurrentSite::class)->hasId())) {
            return [];
        }
        try {
            $user = Auth::user();
            $attributes = app(AdminChromeResolver::class)->attributes($user instanceof User ? $user : null);

            return array_filter($attributes, fn (string $attr): bool => $attr === 'data-bs-theme', ARRAY_FILTER_USE_KEY);
        } catch (Throwable) {
            return [];
        }
    }
}
