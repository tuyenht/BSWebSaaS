<?php

use App\Modules\Admin\Http\Controllers\AccessRequestController;
use App\Modules\Admin\Http\Controllers\AiCallExportController;
use App\Modules\Admin\Http\Controllers\AuditExportController;
use App\Modules\Admin\Http\Controllers\BuilderPreviewController;
use App\Modules\Admin\Http\Controllers\ChromePreviewController;
use App\Modules\Admin\Http\Controllers\EditPresenceController;
use App\Modules\Admin\Http\Controllers\FacebookDataDeletionController;
use App\Modules\Admin\Http\Controllers\GoogleDriveImportController;
use App\Modules\Admin\Http\Controllers\GoogleDrivePickController;
use App\Modules\Admin\Http\Controllers\HintPreferenceController;
use App\Modules\Admin\Http\Controllers\LeadExportController;
use App\Modules\Admin\Http\Controllers\LeadFileDownloadController;
use App\Modules\Admin\Http\Controllers\LocaleSwitchController;
use App\Modules\Admin\Http\Controllers\MediaFileDownloadController;
use App\Modules\Admin\Http\Controllers\MemberWebsitesController;
use App\Modules\Admin\Http\Controllers\OAuthController;
use App\Modules\Admin\Http\Controllers\PricePageController;
use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Http\Controllers\ScreenLockController;
use App\Modules\Admin\Http\Controllers\SessionController;
use App\Modules\Admin\Http\Controllers\SiteExportDownloadController;
use App\Modules\Admin\Http\Controllers\SupportBackController;
use App\Modules\Admin\Http\Controllers\SupportSignInController;
use App\Modules\Admin\Http\Controllers\ThemePreferenceController;
use App\Modules\Admin\Http\Middleware\AddServerTiming;
use App\Modules\Admin\Http\Middleware\ConsoleFrontPage;
use App\Modules\Admin\Http\Middleware\EnforceSupportSession;
use App\Modules\Admin\Http\Middleware\KeepFlashOnNavWarm;
use App\Modules\Admin\Http\Middleware\OwnSpeculationRules;
use App\Modules\Admin\Http\Middleware\RecordAdminVisit;
use App\Modules\Admin\Http\Middleware\RequireConsoleAuthenticator;
use App\Modules\Admin\Http\Middleware\RequireUnlockedScreen;
use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Http\Middleware\RestrictAdminAddress;
use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Http\Middleware\SecretLinkPage;
use App\Modules\Admin\Http\Middleware\SetLocale;
use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Admin\Livewire\AcceptInvitation;
use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\Activity\Index as ActivityIndex;
use App\Modules\Admin\Livewire\AdminUiSettings;
use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Blocks\Library as BlockLibrary;
use App\Modules\Admin\Livewire\Catalog\Editor as CatalogEditor;
use App\Modules\Admin\Livewire\Catalog\Index as CatalogIndex;
use App\Modules\Admin\Livewire\CatalogSettings;
use App\Modules\Admin\Livewire\Categories\BandEditor as CategoryBandEditor;
use App\Modules\Admin\Livewire\Categories\Index as CategoriesIndex;
use App\Modules\Admin\Livewire\ComponentGallery;
use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\EmailSettings;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index as EntriesIndex;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Admin\Livewire\FloatingContactSettings;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Admin\Livewire\Forms\FormList;
use App\Modules\Admin\Livewire\Forms\Inbox as FormsInbox;
use App\Modules\Admin\Livewire\GeneralSettings;
use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Livewire\LanguageSettings;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\LoginSecuritySettings;
use App\Modules\Admin\Livewire\Media\Library as MediaLibrary;
use App\Modules\Admin\Livewire\Menus\Index as MenusIndex;
use App\Modules\Admin\Livewire\Notifications;
use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\Platform\Ai\Index as AiConsoleIndex;
use App\Modules\Admin\Livewire\Platform\Audit\Index as AuditIndex;
use App\Modules\Admin\Livewire\Platform\Notifications as PlatformNotifications;
use App\Modules\Admin\Livewire\Platform\Overview as PlatformOverview;
use App\Modules\Admin\Livewire\Platform\Payments\Index as PaymentsIndex;
use App\Modules\Admin\Livewire\Platform\Plans\Edit as PlanEdit;
use App\Modules\Admin\Livewire\Platform\Plans\Index as PlansIndex;
use App\Modules\Admin\Livewire\Platform\Pricing\Index as PricingIndex;
use App\Modules\Admin\Livewire\Platform\Promotions\Edit as PromotionEdit;
use App\Modules\Admin\Livewire\Platform\Promotions\Index as PromotionsIndex;
use App\Modules\Admin\Livewire\Platform\Promotions\Show as PromotionShow;
use App\Modules\Admin\Livewire\Platform\SearchResults as PlatformSearchResults;
use App\Modules\Admin\Livewire\Platform\Settings\Branding as PlatformBrandingSettings;
use App\Modules\Admin\Livewire\Platform\Settings\General as PlatformGeneralSettings;
use App\Modules\Admin\Livewire\Platform\Sites\Create as SiteCreate;
use App\Modules\Admin\Livewire\Platform\Sites\Detail as SiteDetail;
use App\Modules\Admin\Livewire\Platform\Sites\Index as SiteIndex;
use App\Modules\Admin\Livewire\Platform\Staff\Accept as StaffAccept;
use App\Modules\Admin\Livewire\Platform\Staff\Index as StaffIndex;
use App\Modules\Admin\Livewire\Platform\Support\Index as SupportSessionsIndex;
use App\Modules\Admin\Livewire\Platform\Tenants\Detail;
use App\Modules\Admin\Livewire\Platform\Tenants\Index;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Livewire\Roles\Index as RolesIndex;
use App\Modules\Admin\Livewire\SearchResults;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Admin\Livewire\Settings\AiVoice as AiVoiceSettings;
use App\Modules\Admin\Livewire\Settings\Billing as BillingSettings;
use App\Modules\Admin\Livewire\Settings\BillingOrder;
use App\Modules\Admin\Livewire\Settings\DataExport;
use App\Modules\Admin\Livewire\Settings\Domains as DomainSettings;
use App\Modules\Admin\Livewire\Settings\Permalinks as PermalinkSettings;
use App\Modules\Admin\Livewire\Settings\Places;
use App\Modules\Admin\Livewire\Settings\PlanUsage;
use App\Modules\Admin\Livewire\Settings\PlanUsageLog;
use App\Modules\Admin\Livewire\Settings\Redirects as RedirectSettings;
use App\Modules\Admin\Livewire\SiteChromeSettings;
use App\Modules\Admin\Livewire\SocialSettings;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Livewire\Users\Index as UsersIndex;
use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
use App\Modules\Admin\Livewire\Websites\Create as NewWebsite;
use App\Modules\Admin\Livewire\WorkflowSettings;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Admin\Support\Leads\LeadExportTicket;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Mcp\Http\AuthenticatorFirst;
use App\Modules\Mcp\Http\Controllers\AuthorizeController;
use App\Modules\Mcp\Http\Middleware\ConsentHeaders;
use App\Modules\Mcp\Http\Middleware\RequireConnectionsOn;
use App\Modules\Media\Http\Controllers\MediaUploadController;
use App\Modules\Signup\Http\Controllers\AbuseReportController;
use App\Modules\Signup\Http\Controllers\GoogleSignupController;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Http\Controllers\SignupHandoffController;
use App\Modules\Signup\Http\Controllers\SignupWebsiteController;
use App\Modules\Signup\Http\Middleware\ThrottleSignupPosts;
use App\Modules\Storefront\Http\Controllers\ConsentNoticePreviewController;
use App\Modules\Storefront\Http\Controllers\FormSubmissionController;
use App\Modules\Storefront\Http\Controllers\IssueBotCheck;
use App\Modules\Storefront\Http\Controllers\LegalDocumentFileController;
use App\Modules\Storefront\Http\Controllers\LlmsTxtController;
use App\Modules\Storefront\Http\Controllers\MaintenancePreviewController;
use App\Modules\Storefront\Http\Controllers\ProductPreviewController;
use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Http\Controllers\RecordContactClick;
use App\Modules\Storefront\Http\Controllers\RecordCspReport;
use App\Modules\Storefront\Http\Controllers\RecordEntryView;
use App\Modules\Storefront\Http\Controllers\RecordPageView;
use App\Modules\Storefront\Http\Controllers\SearchController;
use App\Modules\Storefront\Http\Controllers\SearchSuggestController;
use App\Modules\Storefront\Http\Controllers\SitemapController;
use App\Modules\Storefront\Http\Controllers\StorefrontController;
use App\Modules\Storefront\Http\Middleware\ConditionalGet;
use App\Modules\Storefront\Http\Middleware\CountAiToolReads;
use App\Modules\Storefront\Http\Middleware\EdgeCacheHeaders;
use App\Modules\Storefront\Http\Middleware\PreloadHeadAssets;
use App\Modules\Storefront\Http\Middleware\ServePageFormat;
use App\Modules\Storefront\Http\Middleware\ShowSiteStatePage;
use App\Modules\Storefront\Http\Middleware\StorefrontSession;
use App\Modules\Storefront\IndexNow\IndexNowKey;
use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Http\Controllers\CaddyAskController;
use App\Modules\Tenancy\Http\Middleware\ServeOnPrimaryDomain;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Theming\SiteSeo;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
 * Two-plane routing (P0.8) + dynamic storefront render (P1.3). Order matters: the
 * storefront catch-all is LAST so the platform/admin/login routes win first.
 */

// ── Platform plane (Bảo Sơn operator) — dedicated host (PLATFORM_HOST), NO tenant context ──
// Guest: login + 2-step challenges (reused tenant components, plane-aware via AdminPlane).
Route::domain((string) config('tenancy.platform_host'))
    ->middleware([OwnSpeculationRules::class, 'web', SetLocale::class])
    ->group(function (): void {
        Route::get('/login', Login::class)->name('platform.login');
        Route::get('/forgot-password', ForgotPassword::class)->name('platform.password.request');
        Route::get('/reset-password', ResetPassword::class)->name('platform.password.reset');
        // «Không phải tôi» in the notice of a changed sign-in email; its limit is per address, apart from sign-in
        Route::get('/email/not-me', NotMe::class)->middleware([SecretLinkPage::class, 'throttle:30,1,not-me'])->name('platform.email.not-me');
        Route::get('/otp/challenge', EmailOtpChallenge::class)->name('platform.otp.challenge');
        Route::get('/two-factor/challenge', TwoFactorChallenge::class)->name('platform.two-factor.challenge');
        // "Phiên làm việc đã hết" — where a request refused for an ended session lands.
        Route::get('/session-expired', [SessionController::class, 'expired'])->name('platform.session.expired');
        // «Xoá và thoát» asks at the moment of the exit whether the session is still signed in (no redirect for a guest).
        Route::get('/session/state', [SessionController::class, 'state'])->middleware('throttle:60,1,session-state')->name('platform.session.state');

        // The mailed invitation to the platform's staff, open to guests and to someone signed in: the page
        // decides the road. The token is 64 random characters.
        Route::get('/staff/invitations/{token}', StaffAccept::class)
            ->where('token', '[A-Za-z0-9]{64}')
            ->middleware('throttle:30,1,staff-accept')   // a count of its own: an unnamed one is shared
            ->name('platform.staff.accept');

        // Email verification target (signed, no auth) — mirrors the tenant route with a
        // platform-plane redirect, so an operator's verify link lands on the operator login.
        Route::get('/email/verify/{id}/{hash}', function (Request $request, string $id, string $hash) {
            // the signature first: an unsigned request never reaches the users table
            abort_unless($request->hasValidSignature(), 403);
            $user = User::fromVerifyLink($id);

            if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
                abort(403);
            }

            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                event(new Verified($user));
            }

            return redirect()->route('platform.login')->with('status', __('auth.email_verified'));
        })->name('platform.verification.verify');

        // Switch UI locale on the platform console — mirrors admin.locale so the shared auth
        // layout's language switcher (AdminPlane::route('locale')) resolves on this plane too. It saves a
        // signed-in member's pick to their account, so a session that was ended may not use it.
        Route::get('/locale', LocaleSwitchController::class)
            ->middleware(['auth.session', TrackSignedInDevice::class])->name('platform.locale');

        // A website's admin address typed on the console host. This host carries no website, so the
        // tenant admin routes would answer "not found": «/admin» means the console's first page (a
        // guest signs in on the way and lands there after; the front page itself would show them the intro).
        Route::get('/'.config('admin.prefix', 'admin'), function () {
            if (Auth::check()) {
                return redirect()->route('platform.dashboard');
            }
            redirect()->setIntendedUrl(route('platform.dashboard'));

            return redirect()->route('platform.login');
        })->name('platform.admin-address');
    });

// The platform's public price page, one address per language: read by anyone, so no session and no cookie;
// the language is the address's, never a visitor's choice kept elsewhere. Closed until it is switched on
// (config billing.price_page.enabled).
Route::domain((string) config('tenancy.platform_host'))
    ->middleware([OwnSpeculationRules::class, 'web'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->group(function (): void {
        Route::get('/bang-gia', [PricePageController::class, 'show'])->name('platform.price-page');
        Route::get('/en/pricing', [PricePageController::class, 'show'])->name('platform.price-page.en');
    });

// …and any deeper «/admin/…» address there is an unknown console address (the same answer as the
// fallback below: back to the console with a notice for a signed-in member who opened it, "not
// found" otherwise). Registered here, ahead of the tenant admin routes, which would otherwise take it.
Route::domain((string) config('tenancy.platform_host'))
    ->middleware([OwnSpeculationRules::class, 'web', 'auth.session', SetLocale::class])
    ->group(function (): void {
        Route::get('/'.config('admin.prefix', 'admin').'/{any}', [SessionController::class, 'unknownOnPlatform'])
            ->where('any', '.*')->name('platform.admin-unknown');
    });

// Protected: platform operators only (EnsurePlatformAccess). Signing in takes a second step (the
// authenticator app, or an e-mailed code for staff without one); working here also needs the app
// turned on (owner decision 03/12/2026): without it an operator reaches only the account page and
// what it uses (RequireConsoleAuthenticator, also on /livewire/update).
$consoleSignedIn = [AddServerTiming::class, OwnSpeculationRules::class, 'web', KeepFlashOnNavWarm::class, 'auth', 'auth.session', 'platform', SetLocale::class, TrackSignedInDevice::class, RequireConsoleAuthenticator::class];

// A signed-in operator allows an outside application (Claude Code) to work in one website; the other MCP
// addresses, which the application itself calls, are in App\Modules\Mcp\routes.php. "Not found" while
// connections are off, before anybody is sent to sign in. Without the authenticator app the screen says so
// itself: the way to the account page would lose the request.
Route::domain((string) config('tenancy.platform_host'))
    ->middleware([ConsentHeaders::class, RequireConnectionsOn::class, ...$consoleSignedIn])
    ->group(function (): void {
        Route::get('/mcp/oauth/authorize', ['uses' => AuthorizeController::class.'@show', RequireConsoleAuthenticator::NOTICE => AuthenticatorFirst::class])->name('mcp.oauth.authorize');
        Route::post('/mcp/oauth/authorize', [AuthorizeController::class, 'decide'])->name('mcp.oauth.decide');
    });

Route::domain((string) config('tenancy.platform_host'))
    ->middleware($consoleSignedIn)
    ->group(function (): void {
        // The console host's front page: «Tổng quan» for the platform's staff; a visitor (and the
        // Google/Facebook app reviews, which need a public page saying what the app is) gets the intro
        // from ConsoleFrontPage, which answers before `auth` does.
        Route::get('/', PlatformOverview::class)->middleware(ConsoleFrontPage::class)->name('platform.dashboard');

        // Operator tenant management (read-only). `tenants` is GLOBAL (D6) — queried with no
        // tenant context; addressed by ulid (D2, never the raw id).
        Route::get('/tenants', Index::class)->name('platform.tenants.index');
        Route::get('/tenants/{ulid}', Detail::class)->name('platform.tenants.show');

        // Operator site directory (read-only) + global audit log (cross-site).
        Route::get('/sites', SiteIndex::class)->name('platform.sites.index');
        // «Tạo website»: seeing it needs platform.sites.view, every step platform.sites.manage (checked by
        // the component on every request, including Livewire updates). Before /sites/{ulid}.
        Route::get('/sites/new', SiteCreate::class)->name('platform.sites.create');
        Route::get('/sites/{ulid}', SiteDetail::class)->name('platform.sites.show');
        // One site's domain names; reading needs platform.sites.view, changing platform.sites.manage
        // (checked by the component on every request, including Livewire updates).
        Route::get('/sites/{ulid}/domains', DomainSettings::class)->name('platform.sites.domains');
        // One site's approval workflow per content type (also the website page's «Quy trình duyệt» tab);
        // seeing it needs platform.sites.view, changing a flow platform.workflows.manage (checked by
        // the component on every request, including Livewire updates).
        Route::get('/sites/{ulid}/workflows', WorkflowSettings::class)->name('platform.sites.workflows');
        Route::get('/audit', AuditIndex::class)->name('platform.audit.index');
        // «Tải về bảng tính (CSV)»: the rows the log's search and filters select, in its order; the
        // controller asks platform.audit.view and "not a support session" itself.
        Route::get('/audit/export', AuditExportController::class)->middleware('throttle:10,1')->name('platform.audit.export');
        // «Nhân sự vận hành»: the platform's own staff; needs platform.users.manage (checked by the
        // component on every request, actions included).
        Route::get('/staff', StaffIndex::class)->name('platform.staff.index');
        // «Điều phối AI», read only; which tabs a staff group opens is checked by the component on every request.
        Route::get('/ai', AiConsoleIndex::class)->name('platform.ai.index');
        // «Xuất CSV» of its log: the calls the tab's search and result select; the controller asks who may read
        // them, and "not a support session", itself.
        Route::get('/ai/export', AiCallExportController::class)->middleware('throttle:10,1')->name('platform.ai.export');
        // "Đăng nhập hỗ trợ": every support session, read out of the audit trail; needs
        // platform.sites.impersonate (checked by the component on every request, actions included).
        Route::get('/support', SupportSessionsIndex::class)->name('platform.support.index');
        // Where a website sends the support desk's browser back (a refused link, an ended session):
        // the website list, with the start box open again on what was being started if that was
        // under 10 minutes ago. Only the codes the box knows are taken from the address.
        Route::get('/support/back', SupportBackController::class)->name('platform.support.back');
        // "Thông báo": the console has no notification store yet — the page shows its empty state.
        Route::get('/notifications', PlatformNotifications::class)->name('platform.notifications');
        // The top-bar search's quick results (JSON): any operator; each group asks the right of its own screen.
        Route::get('/search/quick', [QuickSearchController::class, 'platform'])->middleware('throttle:'.QuickSearchController::LIMITER)->name('platform.search.quick');
        // «Kết quả tìm kiếm», the full results of the same search: any operator; each group asks the right of its own screen.
        Route::get('/search', PlatformSearchResults::class)->name('platform.search');
        // "Tài khoản của tôi": the operator's own account, the same page as a website's (own
        // profile, password, two-step sign-in, devices, linked accounts, preferences).
        Route::get('/account', Account::class)->name('platform.account');
        // «Liên kết» on that page: links Google/Facebook to the operator's own account, on the
        // platform's shared app. The console has no social sign-in, so this start only ever links
        // (never signs in or makes an account); the shared callback returns to /account?tab=linked.
        // A form post with the page's CSRF token, so another site cannot start a link for them.
        Route::post('/oauth/{provider}/start', [OAuthController::class, 'connectFromConsole'])
            ->where('provider', '[a-z]+')
            ->name('platform.oauth.start');
        // Plans and features (+ the read-only website types at #loai-website); writes need platform.billing.manage
        Route::get('/plans', PlansIndex::class)->name('platform.plans.index');
        Route::get('/plans/new', PlanEdit::class)->name('platform.plans.create');
        Route::get('/plans/{key}', PlanEdit::class)->where('key', '[A-Za-z0-9_-]{1,64}')->name('platform.plans.edit');
        // «Giá & bán hàng»: the sales catalog's prices, plans built from features, AI packs, services and their
        // names per language; seeing it needs platform.billing.manage or platform.tenants.view (read only),
        // changing it platform.billing.manage (checked by the component on every request, actions included).
        Route::get('/pricing', PricingIndex::class)->name('platform.pricing.index');
        // «Xác nhận tiền đã về»: the orders waiting for a bank transfer; seeing them needs platform.billing.view,
        // recording money platform.billing.manage (both checked by the component on every request).
        Route::get('/payments', PaymentsIndex::class)->name('platform.payments.index');
        // «Khuyến mại»: the platform's own promotions; seeing and changing them needs platform.billing.manage
        // (checked by the components on every request, actions included), deciding on one a super admin too.
        Route::get('/promotions', PromotionsIndex::class)->name('platform.promotions.index');
        Route::get('/promotions/new', PromotionEdit::class)->name('platform.promotions.create');
        Route::get('/promotions/{promotion}', PromotionShow::class)->where('promotion', '[0-9A-Za-z]{26}')->name('platform.promotions.show');
        Route::get('/promotions/{promotion}/edit', PromotionEdit::class)->where('promotion', '[0-9A-Za-z]{26}')->name('platform.promotions.edit');

        // «Thông tin»: the platform's name, tagline and support channels (super_admin only, checked by the component on every request).
        Route::get('/settings/general', PlatformGeneralSettings::class)->name('platform.settings.general');
        Route::get('/settings/branding', PlatformBrandingSettings::class)->name('platform.settings.branding');
        Route::get('/settings/email', EmailSettings::class)->defaults('scope', 'platform')->name('platform.settings.email');
        // The platform's shared Google/Facebook sign-in apps (super_admin only, checked by the component on every request).
        Route::get('/settings/social', SocialSettings::class)->defaults('scope', 'platform')->name('platform.settings.social');
        Route::get('/settings/security', LoginSecuritySettings::class)->name('platform.settings.security');

        // Per-user Customizer persistence (fetch/JSON). Mirrored per plane because the
        // consoles live on different hosts and fetch() stays same-origin.
        Route::post('/theme-preference', [ThemePreferenceController::class, 'store'])->name('platform.theme.save');
        Route::delete('/theme-preference', [ThemePreferenceController::class, 'destroy'])->name('platform.theme.reset');
        // A first-time explanation the member put away with "Đã hiểu" (own preferences only).
        Route::post('/hint-preference', [HintPreferenceController::class, 'store'])->name('platform.hint.dismiss');
        // "Tiếp tục làm việc" in the session-ending dialog: a signed-in request keeps the session.
        Route::post('/session/ping', [SessionController::class, 'ping'])->name('platform.session.ping');
    });

// Console sign-out: anyone signed in on this host may sign out, operator or not (a platform role
// removed while signed in), with only `auth` and the form token; it still drops this device's entry.
Route::domain((string) config('tenancy.platform_host'))
    ->middleware([AddServerTiming::class, OwnSpeculationRules::class, 'web', 'auth', 'auth.session', SetLocale::class, TrackSignedInDevice::class])
    ->group(function (): void {
        Route::post('/logout', function () {
            Auth::logout();
            request()->session()->invalidate();
            request()->session()->regenerateToken();

            return redirect()->route('platform.login');
        })->name('platform.logout');
    });

// ── Customer sign-up — its own host (SIGNUP_HOST), NO tenant context, registered only when a host is
//    set. GuardSignupHost (ahead of the web group's session) answers "not found" for every address on the host
//    while sign-up is switched off (SIGNUP_ENABLED; the page that reports a website stays open) and for
//    any route not named signup.…, and gives
//    the host __Host- session and XSRF cookies. Plain server-drawn pages and form posts (no Livewire:
//    the host keeps the strict storefront CSP, and its guard serves no route but these). ──
if (($signupHost = SignupHost::host()) !== null) {
    Route::domain($signupHost)
        ->middleware(['web', SetLocale::class])
        ->group(function (): void {
            Route::get('/dang-ky', [SignupController::class, 'show'])->name('signup.start');
            Route::middleware(ThrottleSignupPosts::class)->group(function (): void {
                Route::post('/dang-ky', [SignupController::class, 'start'])->name('signup.store');
                // «Tiếp tục với Google», and «Tạo tài khoản» and «Dùng email khác» on the card it leads to
                Route::post('/dang-ky/google', [GoogleSignupController::class, 'start'])->name('signup.google');
                Route::post('/dang-ky/google/hoan-tat', [GoogleSignupController::class, 'complete'])->name('signup.google.complete');
                Route::post('/dang-ky/google/email-khac', [GoogleSignupController::class, 'other'])->name('signup.google.other');
                Route::post('/dang-ky/xac-minh', [SignupController::class, 'verify'])->name('signup.verify');
                Route::post('/dang-ky/gui-lai-ma', [SignupController::class, 'resend'])->name('signup.resend');
                Route::post('/dang-ky/doi-email', [SignupController::class, 'changeEmail'])->name('signup.change-email');
                Route::post('/dang-ky/lam-lai', [SignupController::class, 'restart'])->name('signup.restart');
                // step 3 «Website đầu tiên», and «Thử lại» and «Mở trang quản trị» on step 4
                Route::post('/dang-ky/website', [SignupWebsiteController::class, 'complete'])->name('signup.website');
                Route::post('/dang-ky/thu-lai', [SignupWebsiteController::class, 'retry'])->name('signup.retry');
                Route::post('/dang-ky/vao-quan-tri', [SignupWebsiteController::class, 'handoff'])->name('signup.handoff');
                Route::post('/bao-lam-dung', [AbuseReportController::class, 'send'])->name('signup.report.send');
            });
            // «Báo lạm dụng» on a free-trial website's footer line (Theme's TrialNotices builds the link)
            Route::get('/bao-lam-dung', [AbuseReportController::class, 'show'])->name('signup.report');
            // «Đăng xuất» and «Đăng nhập tài khoản khác» on step 4: never refused by the count of posts, it only forgets
            Route::post('/dang-ky/dang-xuat', [SignupWebsiteController::class, 'leave'])->name('signup.leave');
            // back from Google (oauth.callback sends the browser here, with a single-use token or nothing)
            Route::get('/dang-ky/google/tro-ve', [GoogleSignupController::class, 'back'])->name('signup.google.return');
            // step 4, the website being made (its page, or JSON for signup.js), for the account made in this browser only
            Route::get('/dang-ky/tien-do', [SignupWebsiteController::class, 'progress'])->name('signup.progress');
            // «Địa chỉ xem thử» checked while typing, at step 3 or 4 only (counted per network)
            Route::get('/dang-ky/kiem-dia-chi', [SignupWebsiteController::class, 'address'])->name('signup.address');
        });
}

// ── Tenant admin — getting one's own account back with a mailed link: no address limit and no state of the
//    website stops these two pages (AccountRecoveryPages says why, and lets their updates through). ─────
Route::prefix(config('admin.prefix', 'admin'))
    ->middleware([OwnSpeculationRules::class, 'web', SetCurrentSite::class, EnforceSupportSession::class, SetLocale::class])
    ->group(function (): void {
        Route::get('/reset-password', ResetPassword::class)->name('admin.password.reset');
        Route::get('/email/not-me', NotMe::class)->middleware([SecretLinkPage::class, 'throttle:30,1,not-me'])->name('admin.email.not-me');
    });

// ── Tenant admin — login (guest, tenant context). A free trial paused as idle keeps its sign-in pages
//    (site.active:paused): its owner or an admin signing in opens it again (ResumePausedSite, below).
//    The invitation and support links stay closed on it (their own site.active). A session whose screen is locked
//    gets the lock box in place of a sign-in page (RequireUnlockedScreen); a guest is never locked. ──────────────
Route::prefix(config('admin.prefix', 'admin'))
    ->middleware([OwnSpeculationRules::class, 'web', SetCurrentSite::class, EnforceSupportSession::class, RestrictAdminAddress::class, 'site.active:paused', SetLocale::class])
    ->group(function (): void {
        Route::get('/login', Login::class)->middleware(RequireUnlockedScreen::class)->name('admin.login');
        Route::get('/forgot-password', ForgotPassword::class)->middleware(RequireUnlockedScreen::class)->name('admin.password.request');
        Route::get('/two-factor/challenge', TwoFactorChallenge::class)->middleware(RequireUnlockedScreen::class)->name('admin.two-factor.challenge');
        // "Phiên làm việc đã hết" — where a request refused for an ended session lands.
        Route::get('/session-expired', [SessionController::class, 'expired'])->name('admin.session.expired');
        // «Xoá và thoát» asks at the moment of the exit whether the session is still signed in (no redirect for a guest);
        // «Khóa màn hình» asks for the form token when the page's own is an old one.
        Route::get('/session/state', [SessionController::class, 'state'])->middleware('throttle:60,1,session-state')->name('admin.session.state');
        Route::get('/otp/challenge', EmailOtpChallenge::class)->middleware(RequireUnlockedScreen::class)->name('admin.otp.challenge');

        // Member invitation link (mailed). Open to guests AND signed-in users: the page itself
        // decides the road (join · sign in · create the account). The token is 64 random chars.
        Route::get('/invitations/{token}', AcceptInvitation::class)
            ->where('token', '[A-Za-z0-9]{64}')
            ->middleware(['site.active', 'throttle:30,1', RequireUnlockedScreen::class])
            ->name('admin.invitations.accept');

        // OAuth2 redirect endpoints (social login + email-sender connect). Guest-reachable
        // (login needs them pre-auth); the 'email' and 'connect' purposes enforce auth in
        // OAuthController. A signed-in session passes the same checks as on the admin pages first
        // (password changed elsewhere, signed out from another device): both act on the account.
        Route::get('/oauth/{provider}/start', [OAuthController::class, 'start'])
            ->middleware(['auth.session', TrackSignedInDevice::class, RequireUnlockedScreen::class])
            ->name('admin.oauth.start');
        // Social-login session completes here (origin host) via a single-use token from the
        // centralized callback — see the global oauth.callback route below.
        Route::get('/oauth/finish', [OAuthController::class, 'finish'])->name('admin.oauth.finish');

        // Linking a sign-in account or connecting the site's mailbox ends here, on the website's own
        // host, after the same checks of the signed-in session as its start: the controller stores the
        // provider's answer only for the member and the browser that began.
        Route::get('/oauth/return', [OAuthController::class, 'finishOnSite'])
            ->middleware(['auth.session', TrackSignedInDevice::class, RequireUnlockedScreen::class, 'throttle:30,1,oauth-return'])
            ->name('admin.oauth.return');

        // A pick of pictures in Google Drive ends here, on the website's own host, after the same checks of the
        // signed-in session: the controller exchanges Google's code only for the member, the browser and the
        // session that began it, and only while the member may add pictures (admin.media.sources.drive, below).
        Route::get('/media/sources/return', [GoogleDrivePickController::class, 'finish'])
            ->middleware(['auth.session', TrackSignedInDevice::class, RequireUnlockedScreen::class, 'throttle:30,1,media-pick-return'])
            ->name('admin.media.sources.return');

        // Support sign-in: the console's single-use link lands here (a GET — CSP form-action 'self'
        // forbids a cross-host form post) and signs the staff member in as the chosen member.
        // Not behind the address limit: the link is single-use, bound to this website and to the
        // support desk browser, and support is how a locked-out owner gets back in. Nor behind the
        // check that ends a support session: an earlier, finished one must not stop a new one.
        Route::get('/support/enter', [SupportSignInController::class, 'enter'])
            ->withoutMiddleware([EnforceSupportSession::class, RestrictAdminAddress::class])
            ->middleware(['site.active', 'throttle:30,1'])
            ->name('admin.support.enter');

        // Sign-up hand-off: the sign-up host's one-time link lands here (a GET, like support sign-in)
        // and signs the new owner in once. Not behind the address limit: a website made a minute ago
        // has none its owner could have set.
        Route::get('/signup/enter', [SignupHandoffController::class, 'enter'])
            ->withoutMiddleware([RestrictAdminAddress::class])
            ->middleware(['site.active', 'throttle:30,1'])
            ->name('admin.signup.enter');

        // Email verification link target (signed, no auth — verification happens BEFORE the
        // email+password login is allowed to complete).
        Route::get('/email/verify/{id}/{hash}', function (Request $request, string $id, string $hash) {
            // the signature first: an unsigned request never reaches the users table
            abort_unless($request->hasValidSignature(), 403);
            $user = User::fromVerifyLink($id);

            if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
                abort(403);
            }

            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                event(new Verified($user));
            }

            return redirect()->route('admin.login')->with('status', __('auth.email_verified'));
        })->name('admin.verification.verify');

        // Switch UI locale (the language switcher links here); same guard as on the console.
        Route::get('/locale', LocaleSwitchController::class)
            ->middleware(['auth.session', TrackSignedInDevice::class])->name('admin.locale');
    });

// ── Tenant admin plane — protected (auth + tenant context + site membership). A free trial paused as
//    idle is let through site.active:paused to ResumePausedSite, which opens it for its owner or an admin
//    and refuses everyone else; RecordAdminVisit notes a member's visit (at most once a day).
//    While the website asks its members for the authenticator app, one without it reaches only the account
//    page, what it uses and the list of their own websites (RequireWebsiteAuthenticator, also on /livewire/update).
//    A session whose screen is locked gets only the lock box (RequireUnlockedScreen, there too). ─────
Route::prefix(config('admin.prefix', 'admin'))
    ->middleware([AddServerTiming::class, OwnSpeculationRules::class, 'web', KeepFlashOnNavWarm::class, SetCurrentSite::class, EnforceSupportSession::class, RestrictAdminAddress::class, 'site.active:paused', 'auth', 'auth.session', 'tenant.member', ResumePausedSite::class, SetLocale::class, TrackSignedInDevice::class, RequireUnlockedScreen::class, RecordAdminVisit::class, RequireWebsiteAuthenticator::class])
    ->group(function (): void {
        Route::get('/', Dashboard::class)->name('admin.dashboard');
        // "Thông báo": the reader's own notifications on this site (the bell's "Xem tất cả thông báo").
        Route::get('/notifications', Notifications::class)->name('admin.notifications');
        // "Tài khoản của tôi": the signed-in member's own account, one tab at a time (?tab=…). Every
        // member reaches it; the component scopes every read and write to auth()->user().
        Route::get('/account', Account::class)->name('admin.account');
        // Settings: the first section the member may open (the list of sections on phones), or their
        // own «Bảo mật» when they manage no site-wide setting. The older security address lands there.
        Route::get('/settings', fn () => redirect()->to(SettingsMenu::entryUrlForMember()))->name('admin.settings');
        Route::get('/settings/security', fn () => redirect()->route('admin.account', ['tab' => 'security']))->name('admin.settings.security');
        // Site-wide settings — only roles with `settings.manage` (owner/admin/super_admin).
        // The Livewire components ALSO guard in boot() because the livewire/update endpoint
        // does not pass through this route middleware.
        Route::get('/settings/general', GeneralSettings::class)->middleware('can:settings.manage')->name('admin.settings.general');
        // «Địa điểm & chi nhánh»: the offices, shops and factories other than the head office, under «Thông tin chung».
        Route::get('/settings/places', Places::class)->middleware('can:settings.manage')->name('admin.settings.places');
        Route::get('/settings/seo', SeoSettings::class)->middleware('can:settings.manage')->name('admin.settings.seo');
        Route::get('/settings/email', EmailSettings::class)->middleware('can:settings.manage')->name('admin.settings.email');
        Route::get('/settings/social', SocialSettings::class)->middleware('can:settings.manage')->name('admin.settings.social');
        // «Gói & mức dùng»: the website's plan, what it uses of it and the AI words left. Read-only.
        Route::get('/settings/plan-usage', PlanUsage::class)->middleware('can:settings.manage')->name('admin.settings.plan-usage');
        Route::get('/settings/plan-usage/log', PlanUsageLog::class)->middleware('can:settings.manage')->name('admin.settings.plan-usage.log');
        // «Thanh toán & hóa đơn»: the website's orders, invoice details and e-invoices. No `can:` here: the pages ask
        // CustomerBillingPolicy themselves and tell a member without `billing.manage` whom to ask for it.
        Route::get('/settings/billing', BillingSettings::class)->name('admin.billing.index');
        Route::get('/settings/billing/orders/{code}', BillingOrder::class)->where('code', '[A-Za-z0-9]{6,16}')->name('admin.billing.order');
        // «Tạo website mới»: the account owner orders a further website on a paid plan. No `can:` here: the page asks
        // CustomerBillingPolicy and who the account owner is by itself, and tells anyone else whom to ask.
        Route::get('/websites/new', NewWebsite::class)->name('admin.websites.new');
        // The website switcher's rows, asked for when its panel opens: any member, their own websites alone. The one
        // read a paused website answers without being reopened (ResumePausedSite).
        Route::get('/websites/mine', MemberWebsitesController::class)->middleware('throttle:60,1,member-websites')->name('admin.websites.mine');
        // Header, top bar and footer words: the platform's super admins only, on a website through a
        // support session; checked by the component (anyone else gets the no-permission card).
        Route::get('/settings/header-footer', SiteChromeSettings::class)->name('admin.settings.chrome');
        // Its preview frame: the website's header and footer drawn from the screen's UNSAVED draft, for whoever
        // may open the screen (checked by the controller); writes nothing, every refusal a small page.
        Route::post('/settings/header-footer/preview', ChromePreviewController::class)
            ->middleware('throttle:'.ChromePreviewController::LIMITER)
            ->name(ChromePreviewController::ROUTE);
        Route::get('/settings/appearance', WebsiteAppearanceSettings::class)->middleware('can:settings.manage')->name('admin.settings.appearance');
        Route::get('/settings/admin-ui', AdminUiSettings::class)->middleware('can:settings.manage')->name('admin.settings.admin-ui');
        Route::get('/settings/languages', LanguageSettings::class)->middleware('can:settings.manage')->name('admin.settings.languages');
        Route::get('/settings/catalog', CatalogSettings::class)->middleware('can:settings.manage')->name('admin.settings.catalog');
        // «Văn phong thương hiệu»: how AI writes for the website. 404 while the website may not have AI write and has nothing stored.
        Route::get('/settings/ai-voice', AiVoiceSettings::class)->middleware('can:settings.manage')->name('admin.settings.ai-voice');
        Route::get('/settings/integrations', IntegrationsSettings::class)->middleware('can:settings.manage')->name('admin.settings.integrations');
        // «Xem trước trên website» of the cookie notice: the home page with the bar in the member's unsaved
        // words, inert (no choice sent or kept). settings.manage, like the words themselves.
        Route::get('/settings/integrations/consent-preview', ConsentNoticePreviewController::class)->middleware('can:settings.manage')->name('admin.settings.integrations.consent-preview');
        Route::get('/settings/floating-contact', FloatingContactSettings::class)->middleware('can:settings.manage')->name('admin.settings.floating-contact');
        // Maintenance mode and the other owner-only switches: every holder of settings.manage may open
        // it, only the website's owner may change it (the component checks that on every action).
        Route::get('/settings/advanced', AdvancedSettings::class)->middleware('can:settings.manage')->name('admin.settings.advanced');
        // What visitors see while the website is under maintenance (a signed-in member sees the site).
        Route::get('/settings/advanced/preview', MaintenancePreviewController::class)->middleware('can:settings.manage')->name('admin.settings.advanced.preview');
        // «Dữ liệu & Phục hồi»: the website's own content taken out as a file. The component and the download ask
        // for the rest of SiteExportAccess, so a member who lacks it reads why.
        Route::get('/settings/backup', DataExport::class)->middleware('can:settings.manage')->name('admin.settings.backup');
        Route::get('/settings/backup/download/{ulid}', SiteExportDownloadController::class)
            ->where('ulid', '[0-9A-Za-z]{26}')->middleware(['can:settings.manage', 'throttle:30,1,backup-download'])
            ->name('admin.settings.backup.download');
        // The address format of pages, posts and products. settings.manage, checked by the component
        // itself (no route gate: a member without it gets the board's no-permission card).
        Route::get('/settings/permalinks', PermalinkSettings::class)->name('admin.settings.permalinks');
        // The site's redirects (old address → new one). settings.manage, checked by the component
        // itself (no route gate: a member without it gets the board's no-permission card).
        Route::get('/settings/redirects', RedirectSettings::class)->name('admin.settings.redirects');
        // The site's domain names: whoever holds domains.view may look, domains.manage may change.
        // The component checks both itself (no route gate: a viewer gets the no-permission card).
        Route::get('/settings/domains', DomainSettings::class)->name('admin.settings.domains');
        // The approval-workflow switchboard moved to the platform console: the older address sends an
        // operator to this website's «Quy trình duyệt» tab there. The gate stays (no tenant role template
        // grants the permission; super_admin passes via Gate::before), so a member learns nothing. 302,
        // not 301: the target depends on the website and must not be cached by the browser.
        Route::get('/settings/workflows', fn () => redirect()->route('platform.sites.show', [
            'ulid' => Site::query()->whereKey(app(CurrentSite::class)->id())->value('ulid'),
            'tab' => 'quy-trinh',
        ]))->middleware('can:platform.workflows.manage')->name('admin.settings.workflows');

        // Per-user Customizer persistence (fetch/JSON) — any authenticated member, own prefs only.
        Route::post('/theme-preference', [ThemePreferenceController::class, 'store'])->name('admin.theme.save');
        Route::delete('/theme-preference', [ThemePreferenceController::class, 'destroy'])->name('admin.theme.reset');
        // A first-time explanation the member put away with "Đã hiểu" — any member, own preferences only.
        Route::post('/hint-preference', [HintPreferenceController::class, 'store'])->name('admin.hint.dismiss');
        // "Tiếp tục làm việc" in the session-ending dialog: a signed-in request keeps the session.
        Route::post('/session/ping', [SessionController::class, 'ping'])->name('admin.session.ping');
        // «Khóa màn hình» and «Mở khóa»: what a locked session may still ask for.
        Route::post('/session/lock', [ScreenLockController::class, 'lock'])->name('admin.session.lock');
        Route::post('/session/unlock', [ScreenLockController::class, 'unlock'])->name('admin.session.unlock');
        // The top-bar search's quick results (JSON): any member; each group asks its own right and module.
        Route::get('/search/quick', [QuickSearchController::class, 'quick'])->middleware('throttle:'.QuickSearchController::LIMITER)->name('admin.search.quick');
        // «Kết quả tìm kiếm», the full results of the same search: any member; each group asks its own right and module.
        Route::get('/search', SearchResults::class)->name('admin.search');
        // "Nhờ cấp quyền" on the no-permission page: any member, for a screen their roles cannot open
        // (AccessRequests reads the permission again from that screen's own route, and limits how often).
        Route::post('/access-requests', [AccessRequestController::class, 'store'])->middleware('throttle:20,1')->name('admin.access.request');

        // Site members + their roles. Invite/change/remove go through the guarded InviteMember /
        // AssignRole / RevokeRole actions, so the role hierarchy is enforced server-side. No `can:`
        // here: a member without users.manage sees the screen's own no-permission card.
        Route::get('/users', UsersIndex::class)->name('admin.users.index');

        // The website's roles, read-only: what each may do, who holds it. No `can:` here either: a
        // member without roles.manage sees the screen's own no-permission card.
        Route::get('/roles', RolesIndex::class)->name('admin.roles.index');

        // «Nhật ký hoạt động»: who did what on this website. No `can:` here either: a member without
        // activity.view sees the screen's own no-permission card, and the component asks again on every
        // later request. Its file (CSV) asks activity.view and "not a support session" itself.
        Route::get('/activity', ActivityIndex::class)->name('admin.activity.index');
        Route::get('/activity/export', [AuditExportController::class, 'site'])->middleware('throttle:10,1')->name('admin.activity.export');

        // Dev-only design-system showcase (component mount() aborts in production).
        Route::get('/_gallery', ComponentGallery::class)->name('admin.gallery');

        // Content CRUD (W4 + post collections). One section-driven set of routes for
        // every entry type (?section=… picks the type); addressed by ulid (D2).
        // no `can:` on the list: a member without entries.view sees the screen's own no-permission card,
        // drawn from the same ability the component checks again on every later request (hydrate)
        Route::get('/content', EntriesIndex::class)->name('admin.entries.index');
        // no `can:` here: a member without catalog.view sees the screen's own no-permission card
        Route::get('/catalog', CatalogIndex::class)->name('admin.catalog.index');
        // no `can:` either: the editor shows the plan and no-permission cards itself, a member who may
        // only see products reads the product («Chỉ được xem»), and every write checks on the server
        Route::get('/catalog/create', CatalogEditor::class)->name('admin.catalog.create');
        Route::get('/catalog/{ulid}/edit', CatalogEditor::class)->name('admin.catalog.edit');
        // The real storefront page of a product of this site, whatever its status, for whoever may
        // manage products: never cached or indexed, its forms switched off (ProductPreviewController).
        Route::get('/catalog/{ulid}/preview', ProductPreviewController::class)->middleware('can:catalog.manage')->name('admin.catalog.preview');
        // Review inbox — for people who APPROVE: gated on the review ability, never on edit
        // rights, so an approve-only role has a place to work (the component re-checks).
        Route::get('/content/review', ReviewInbox::class)->middleware('can:review,App\\Modules\\Cms\\Models\\Entry')->name('admin.entries.review');
        Route::get('/content/create', Editor::class)->middleware('can:entries.create')->name('admin.entries.create');
        Route::get('/content/{ulid}/edit', Editor::class)->name('admin.entries.edit');
        // «Xem trước»: the real storefront page of a page or post of this site, whatever its status, for
        // whoever may open it (EntryPolicy::preview): never cached or indexed, its forms switched off.
        Route::get('/content/{ulid}/preview', [StorefrontController::class, 'preview'])->middleware('can:entries.view')->name('admin.entries.preview');
        // The page builder's preview frame: the same page drawn from the editor's UNSAVED blocks (a
        // multipart form posted into the frame), for whoever may edit the entry; writes nothing, at most
        // BuilderPreviewController::PER_MINUTE a minute per member and site, every refusal a small page
        // the frame's script reports to the editor.
        Route::post('/content/{ulid}/builder-preview', BuilderPreviewController::class)
            ->middleware('throttle:'.BuilderPreviewController::LIMITER)
            ->name(BuilderPreviewController::ROUTE);

        // An open editor's sign of life and its goodbye (EditPresence): the item by kind and ulid in the
        // body. The controller asks for the right to change that item itself, on every beat.
        Route::middleware('throttle:'.EditPresenceController::LIMITER)->group(function (): void {
            Route::post('/edit-presence', [EditPresenceController::class, 'beat'])->name('admin.edit-presence.beat');
            Route::post('/edit-presence/leave', [EditPresenceController::class, 'leave'])->name('admin.edit-presence.leave');
        });

        // Chuyên mục (?section=…): the component re-checks taxonomies.manage on every request (boot) and per method.
        Route::get('/taxonomies', CategoriesIndex::class)->middleware('can:taxonomies.manage')->name('admin.taxonomies.index');
        // «Sửa trong Trình dựng trang» of a band around a category's list: the component re-checks taxonomies.manage
        // on every request (boot) and the category policy per method.
        Route::get('/taxonomies/{ulid}/bands/{slot}', CategoryBandEditor::class)->middleware('can:taxonomies.manage')->name('admin.taxonomies.band');
        // Trình đơn: the component re-checks menus.manage on every request (boot) and per method.
        Route::get('/menus', MenusIndex::class)->middleware('can:menus.manage')->name('admin.menus.index');
        // Thư viện khối: both screens re-check the plan's module and ContentBlockPolicy on every request (boot).
        Route::get('/blocks', BlockLibrary::class)->middleware('can:create,'.ContentBlock::class)->name('admin.blocks.index');
        Route::get('/blocks/{ulid}/edit', BlockEditor::class)->middleware('can:create,'.ContentBlock::class)->name('admin.blocks.edit');

        // Khách liên hệ (contacts module): the list and the lead being read on one screen; the old
        // detail address opens that lead. No `can:` here: a member without forms.view sees the
        // screen's own no-permission card; the component asks forms.view / forms.manage on every
        // request (the livewire/update endpoint bypasses route middleware). Addressed by ulid (D2).
        Route::get('/forms', FormsInbox::class)->name('admin.forms.index');
        // «Tải danh sách về máy»: the CSV, behind the one-time ticket the dialog issued once the
        // member typed their password or code again. The controller asks the plan, forms.manage and
        // "not a support session" itself; the ticket is bound to the member, the site and the filter.
        Route::get('/forms/export/{token}', LeadExportController::class)
            ->where('token', LeadExportTicket::PATTERN)
            ->middleware('throttle:20,1')
            ->name('admin.forms.export');
        // «Tải về» of a file a visitor sent with a lead: by the file's ulid (D2), for a member given
        // forms.files, never in a support session; audited, then a 60-second signed link to the
        // private disk that the browser saves (LeadFileDownloadController).
        Route::get('/forms/files/{ulid}', LeadFileDownloadController::class)
            ->where('ulid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
            ->middleware('throttle:60,1')
            ->name('admin.forms.file');
        Route::get('/forms/{ulid}', FormsInbox::class)->name('admin.forms.show');
        // Biểu mẫu (the forms themselves, contacts module): no `can:` here either — the screens show
        // the plan and no-permission cards themselves and ask FormPolicy on every request and write.
        Route::get('/form-builder', FormList::class)->name('admin.form-builder.index');
        Route::get('/form-builder/create/{purpose}', FormEditor::class)->name('admin.form-builder.create');
        Route::get('/form-builder/{ulid}/edit', FormEditor::class)->name('admin.form-builder.edit');

        // Media library (DAM). Read gated by media.view; upload/delete re-gate media.upload/.delete
        // inside the component (the livewire/update endpoint bypasses this route middleware).
        Route::get('/media', MediaLibrary::class)->middleware('can:media.view')->name('admin.media.index');
        // «Tải xuống» in the library's file drawer: by the file's ulid (D2), media.view, this
        // website's live files only; a 60-second signed link that saves it (MediaFileDownloadController).
        Route::get('/media/files/{ulid}/download', MediaFileDownloadController::class)
            ->where('ulid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
            ->middleware(['can:media.view', 'throttle:60,1'])
            ->name('admin.media.download');

        // Upload endpoints (DAM): presign issues an R2 PUT URL, register finalizes (browser PUTs
        // straight to R2 — no PHP upload limit / Livewire-temp / proxy); upload is the local-disk
        // fallback. All re-gate media.upload.
        Route::post('/media/presign', [MediaUploadController::class, 'presign'])->middleware(['can:media.upload', 'throttle:300,1'])->name('admin.media.presign');
        Route::post('/media/register', [MediaUploadController::class, 'register'])->middleware('can:media.upload')->name('admin.media.register');
        Route::post('/media/upload', [MediaUploadController::class, 'upload'])->middleware('can:media.upload')->name('admin.media.upload');
        // Google Drive as a picture source: a form post that leads to Google (404 while the platform has no
        // app ready for it). Counted per member, apart from their uploads.
        Route::post('/media/sources/drive', [GoogleDrivePickController::class, 'start'])->middleware(['can:media.upload', 'throttle:10,1,media-pick'])->name('admin.media.sources.drive');
        // What came of the pick, asked by the picker; the pick code travels in the body. Each has a count of its
        // own per member: the state every 2 seconds in two tabs, and a full pick with its busy files tried again.
        Route::post('/media/sources/status', [GoogleDriveImportController::class, 'status'])->middleware(['can:media.upload', 'throttle:70,1,media-pick-status'])->name('admin.media.sources.status');
        Route::post('/media/sources/files', [GoogleDriveImportController::class, 'files'])->middleware(['can:media.upload', 'throttle:60,1,media-pick-files'])->name('admin.media.sources.files');
        Route::post('/media/sources/import', [GoogleDriveImportController::class, 'import'])->middleware(['can:media.upload', 'throttle:150,1,media-pick-import'])->name('admin.media.sources.import');
        // one part of a large picture, up to 50 each: a browser over the limit waits and goes on
        Route::post('/media/sources/picture', [GoogleDriveImportController::class, 'picture'])->middleware(['can:media.upload', 'throttle:600,1,media-pick-picture'])->name('admin.media.sources.picture');
        Route::post('/media/sources/forget', [GoogleDriveImportController::class, 'forget'])->middleware(['can:media.upload', 'throttle:30,1,media-pick-forget'])->name('admin.media.sources.forget');

        Route::post('/support/leave', [SupportSignInController::class, 'leave'])->name('admin.support.leave');
    });

// ── Tenant admin — sign-out. Anyone signed in on this host may sign out, member of this website or
//    not (a role removed while signed in, a session «Xoá và thoát» finds still signed in): it needs
//    only `auth` and the form token. It runs in the website's context (SetCurrentSite: the support
//    session's end is recorded there), still ends a support session that is over and still drops this
//    device's entry (TrackSignedInDevice), but no address limit, no state of the website (paused,
//    suspended) and no membership stops it, and it resumes or records nothing. ─────────────────────
Route::prefix(config('admin.prefix', 'admin'))
    ->middleware([AddServerTiming::class, OwnSpeculationRules::class, 'web', SetCurrentSite::class, EnforceSupportSession::class, 'auth', 'auth.session', SetLocale::class, TrackSignedInDevice::class])
    ->group(function (): void {
        Route::post('/logout', function () {
            if (app(SupportSession::class)->active()) {
                Audit::record('support.session.ended', ['meta' => ['why' => 'logged_out']]);
            }
            Auth::logout();
            request()->session()->invalidate();
            request()->session()->regenerateToken();

            return redirect()->route('admin.login');
        })->name('admin.logout');
    });

// Centralized OAuth2 callback — the ONE canonical redirect URI (project main domain) shared
// by all tenants + the platform. No tenant context: the controller resolves the origin from
// single-use state, enters that tenant, exchanges the code and bounces back to the website, which
// finishes there (a console link is finished here: the console is this host; the code of a pick of
// pictures is handed to the website unexchanged).
Route::get('/oauth/callback', [OAuthController::class, 'callback'])
    ->middleware('web')
    ->name('oauth.callback');

// Meta's data-deletion callback for the platform's shared Facebook app (no tenant context, like the
// callback above). Posted by Meta's servers: no session token, so it is exempt from CSRF in
// bootstrap/app.php and proven by its signature instead; it starts no session and sets no cookie.
// The status page shows the confirmation code. Both share one per-IP limit.
Route::post('/oauth/facebook/data-deletion', [FacebookDataDeletionController::class, 'request'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware('throttle:'.FacebookDataDeletionController::LIMITER)
    ->name('oauth.facebook.deletion');
Route::get('/oauth/facebook/data-deletion/{code}', [FacebookDataDeletionController::class, 'status'])
    ->where('code', '[a-z0-9]{32}')
    ->middleware(['web', 'throttle:'.FacebookDataDeletionController::LIMITER])
    ->name('oauth.facebook.deletion.status');

// ── Auth redirect target (stub until a P1 UI; precedes the catch-all) ─
Route::get('/login', fn () => response()->json(['message' => 'Authentication required.'], 401))
    ->name('login');

// No gate sends anyone here (the console's authenticator gate opens the account page instead); kept
// because it keeps «/two-factor/…» a system address on every website (RedirectRules).
Route::get('/two-factor/setup', fn () => response()->json(['message' => 'Two-factor authentication setup required.'], 423))
    ->name('two-factor.setup');

// ── Caddy on_demand_tls ask-endpoint (infra). KHÔNG auth, KHÔNG tenant context:
//    Caddy nội bộ gọi để hỏi "có nên xin cert cho host này?". Fail-closed, chỉ kiểm
//    domains table. Để trong nhóm web mặc định — các middleware web (ShareErrors…)
//    phụ thuộc session nên không strip; tần suất gọi cực thấp (chỉ lúc cấp cert). ─
Route::get('/caddy/ask', CaddyAskController::class)->name('caddy.ask');

// ── The admin's empty speculation rules (OwnSpeculationRules): admin and console pages name this
//    address so Cloudflare Speed Brain stops prefetching their links. Same answer on every host; no
//    session, no cookie, no tenant; the browser requires this exact content type. ──
Route::get(OwnSpeculationRules::PATH, fn () => response('{}', 200, [
    'Content-Type' => 'application/speculationrules+json',
    'Cache-Control' => 'public, max-age=86400',
]))
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('admin.speculation-rules');

// ── Storefront lead capture (public) — POST /forms/{key}. Registered BEFORE the fallback;
//    CSRF-exempt (bootstrap/app.php): a session-less public endpoint guarded by Turnstile +
//    honeypot + rate-limit, and storefront HTML is edge/full-page cacheable so a per-session
//    CSRF token can't ride along. Resolves the form by key in the host's site context (RLS). ──
Route::post('/forms/{key}', FormSubmissionController::class)
    ->middleware([SetCurrentSite::class, 'site.active'])
    ->name('storefront.forms.submit');

// ── Background bot check — GET /_check/{contact|login}, asked by the page's own script when a visitor
//    starts on a contact form or a sign-in page: one signed challenge as JSON, never stored. No
//    session, no cookie; per-address rate limit. On a website's host it is bound to that website (a
//    paused one too: its people still sign in); the platform console's host, first here, has none. ──
Route::domain((string) config('tenancy.platform_host'))
    ->get(IssueBotCheck::PATH.'/{scope}', IssueBotCheck::class)
    ->whereIn('scope', ['login'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('platform.bot-check');
Route::get(IssueBotCheck::PATH.'/{scope}', IssueBotCheck::class)
    ->whereIn('scope', ['contact', 'login'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware([SetCurrentSite::class, 'site.active:paused'])
    ->name('storefront.bot-check');

// ── Storefront page views — POST /_view/{entry ulid} for a page or post, POST /_view for the website's
//    other pages (lists, tags, products), sent by the visitor's browser (sf-view.js) so a page served
//    from the edge is counted too. Public like the lead form: no session, no
//    cookie, no CSRF token (it records a tally, acts as nobody); one per-IP rate limit for both, bots and
//    posts another website sends ignored.
Route::post('/_view/{entry}', RecordEntryView::class)
    ->where('entry', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware([SetCurrentSite::class, 'site.active'])
    ->name('storefront.views.record');
Route::post(RecordPageView::PATH, RecordPageView::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware([SetCurrentSite::class, 'site.active'])
    ->name('storefront.views.record-page');

// ── Storefront contact button taps — POST /_click, sent by the visitor's browser (sendBeacon) when a
//    contact button is tapped. Public like the page views: no session, no cookie, no CSRF token; the
//    website is the host's, never one named in the body; per-IP rate limit, bots ignored. ──
Route::post('/_click', RecordContactClick::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware([SetCurrentSite::class, 'site.active'])
    ->name('storefront.contact-clicks.record');

// ── Storefront consent choices — POST /_consent, sent by the website's own script when a visitor
//    chooses on the consent banner, changes or withdraws a choice. Public like the taps: no session,
//    no cookie, no CSRF token; the website is the host's; per-address limits, body capped, the
//    choice must answer the website's current notice; no address is stored. ──
Route::post(RecordConsent::PATH, RecordConsent::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware([SetCurrentSite::class, 'site.active'])
    ->name('storefront.consent.record');

// ── Storefront policy reports — POST /_csp-report, sent by the visitor's browser when the page's
//    Content-Security-Policy-Report-Only (the tracking tags' exact hosts, Storefront\Support\PageCsp)
//    would have blocked something. Public like the taps: no session, no cookie, no CSRF token; per-IP
//    rate limit, body capped; logged as one compact line, never stored. ──
Route::post(RecordCspReport::PATH, RecordCspReport::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware([SetCurrentSite::class, 'site.active'])
    ->name('storefront.csp-reports.record');

// ── Public pages (sitemap, robots, the storefront) — no session for a visitor who brings no
//    session cookie, so the edge may keep the page (StorefrontSession, EdgeCacheHeaders); the web
//    group's session, shared errors and forgery check come off (a GET changes nothing). Early
//    Hints: the stylesheets, font and scripts the page's head loads go out as Link headers too. ─────────────
$storefrontSessionless = [StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class];
$storefrontPage = [
    StorefrontSession::class, ServeOnPrimaryDomain::class, SetCurrentSite::class, 'site.active',
    ConditionalGet::class, CountAiToolReads::class, PreloadHeadAssets::class, ServePageFormat::class, EdgeCacheHeaders::class,
];
// The same with the state page of a site that is not open (ShowSiteStatePage) in place of a bare refusal.
$storefrontSearch = [
    StorefrontSession::class, ServeOnPrimaryDomain::class, SetCurrentSite::class, ShowSiteStatePage::class,
    ConditionalGet::class, CountAiToolReads::class, PreloadHeadAssets::class, ServePageFormat::class, EdgeCacheHeaders::class,
];

// ── Per-tenant sitemap + robots (same middleware as storefront; registered BEFORE the
//    fallback so these explicit routes win). public/robots.txt is deleted; this route
//    emits the dynamic per-host Sitemap: line instead. ─────────────────────────────
Route::get('/sitemap.xml', SitemapController::class)
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontPage);

// Numbered pages of a site over the 50,000-URL limit, listed by /sitemap.xml's <sitemapindex>.
// {page} is a position (1, 2, …), never a route id; a leading zero falls through to a 404.
Route::get('/sitemap-{page}.xml', [SitemapController::class, 'page'])
    ->where('page', '[1-9][0-9]{0,5}')
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontPage);

// The body follows the site's search settings (SiteSeo): hidden from Google = everything
// disallowed; otherwise the custom text or the safe default, with the Sitemap: line while the
// sitemap is served. Plain text, never sniffed as anything else.
Route::get('/robots.txt', function (Request $request, SiteSeo $seo) {
    $sitemap = $request->getScheme().'://'.$request->getHost().'/sitemap.xml';

    return response($seo->robotsTxt($sitemap), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
})->withoutMiddleware($storefrontSessionless)->middleware($storefrontPage);

// The website's index for AI tools (LlmsTxtController): the default language unprefixed, every other
// public language under its prefix, like the search page's addresses. Before the catch-all page route,
// which refuses any address with a dot in it. It names the website's pages, so while the website is not open
// (maintenance too) it answers like them.
Route::get(PageFormat::INDEX_PATH, LlmsTxtController::class)
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontSearch);
Route::get('/{locale}'.PageFormat::INDEX_PATH, LlmsTxtController::class)
    ->where('locale', '[A-Za-z]{2}(-[A-Za-z0-9]{2,8})?')
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontSearch);

// The website's IndexNow key, read by the search engines to check that an announcement of its pages
// (AnnounceSitePages) comes from it. Only this website's own key answers; any other name of that shape
// is an ordinary address (a stored redirect, else the 404), as it is without this route.
Route::get('/{key}.txt', function (Request $request, CurrentSite $site, string $key) {
    if (! hash_equals(IndexNowKey::of($site->id()), $key)) {
        return app(StorefrontController::class)($request);
    }

    return response($key, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
})->where('key', IndexNowKey::PATTERN)->withoutMiddleware($storefrontSessionless)->middleware($storefrontPage);

// ── Addresses that are no admin screen (design board 25: "địa chỉ lạ về Tổng quan + thông báo").
//    Fallback routes: every other route (a package's too) is tried first, so an existing screen
//    always wins; the console host's comes first so /admin/… there stays the console's. A signed-in
//    member who opened the address goes back to the plane's first page with a notice (a request the
//    browser makes on its own gets "not found"); a guest gets "not found" on both planes (a mistyped
//    link is no reason to ask for a sign-in). The controller runs the plane's own membership check. ──
Route::domain((string) config('tenancy.platform_host'))
    ->middleware(['web', 'auth.session', SetLocale::class])
    ->group(function (): void {
        Route::get('/{any}', [SessionController::class, 'unknownOnPlatform'])->where('any', '.*')->fallback()->name('platform.unknown');
    });
Route::prefix(config('admin.prefix', 'admin'))
    ->middleware(['web', SetCurrentSite::class, EnforceSupportSession::class, RestrictAdminAddress::class, 'site.active', 'auth.session', SetLocale::class, RequireUnlockedScreen::class])
    ->group(function (): void {
        Route::get('/{any}', [SessionController::class, 'unknownOnSite'])->where('any', '.*')->fallback()->name('admin.unknown');
    });

// ── The site search page (SearchController): the default language unprefixed, every other public
//    language under its prefix (the default's prefix a 301 to the unprefixed address; a first part that
//    is no public language is an ordinary address the storefront serves, e.g. a post under /tv/). The storefront's own middleware, so a site that is not open shows its state
//    page here too; its slug is reserved, so no content can take the address (PathBuilder). ─────────
Route::get(PathBuilder::SEARCH_PATH, SearchController::class)
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontSearch);
Route::get('/{locale}'.PathBuilder::SEARCH_PATH, SearchController::class)
    ->where('locale', '[A-Za-z]{2}(-[A-Za-z0-9]{2,8})?')
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontSearch);

// ── The files of an official document (LegalDocumentFileController): the default language unprefixed, every
//    other public language under its prefix, then the document's own path. The storefront's own middleware,
//    so a site that is not open shows its state page here too, and a file nobody may read answers like any
//    address with no page. The answer is a redirect to a signed link: no cache keeps it. ─────────
foreach (['', '/{locale}'] as $documentFilePrefix) {
    Route::get($documentFilePrefix.PathBuilder::FILE_PREFIX.'/{file}/{path}', LegalDocumentFileController::class)
        ->where(['locale' => '[A-Za-z]{2}(-[A-Za-z0-9]{2,8})?', 'file' => '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}', 'path' => '[^.]+'])
        ->withoutMiddleware($storefrontSessionless)->middleware($storefrontSearch);
}

// ── The suggestions under a search box while the visitor types (SearchSuggestController): JSON, in the
//    same languages and addresses as the search page. A site that is not open is refused by
//    site.active (no state page: the box simply shows no suggestion); never indexed. No session: the
//    answer is the same for every visitor, so the edge may keep it a short while (EdgeCacheHeaders'
//    suggest rules: the typed words are the only query key it keeps); under maintenance only a listed
//    network address is answered, and never kept. ───
$storefrontSuggest = [ServeOnPrimaryDomain::class, SetCurrentSite::class, 'site.active', EdgeCacheHeaders::class.':suggest'];
Route::get(PathBuilder::SUGGEST_PATH, SearchSuggestController::class)
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontSuggest);
Route::get('/{locale}'.PathBuilder::SUGGEST_PATH, SearchSuggestController::class)
    ->where('locale', '[A-Za-z]{2}(-[A-Za-z0-9]{2,8})?')
    ->withoutMiddleware($storefrontSessionless)->middleware($storefrontSuggest);

// ── Storefront plane — public, tenant context. A fallback so it never shadows a
//    defined route; resolves dynamic content for any other path (404 if none). A site that is
//    not open (being set up, suspended, closed) answers its pages with its state page instead of
//    the bare 403 of `site.active` (ShowSiteStatePage takes that middleware's place here). ─────
Route::fallback(StorefrontController::class)
    ->withoutMiddleware($storefrontSessionless)
    ->middleware([
        StorefrontSession::class, ServeOnPrimaryDomain::class, SetCurrentSite::class, ShowSiteStatePage::class,
        ConditionalGet::class, CountAiToolReads::class, PreloadHeadAssets::class, ServePageFormat::class, EdgeCacheHeaders::class,
    ]);
