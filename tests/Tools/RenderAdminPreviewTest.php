<?php

/*
 * Admin preview renderer — a TOOL, not a test of behaviour.
 *
 * It renders a set of admin screens to storage/app/admin-preview/*.html as a freshly seeded site
 * owner, so a reviewer (or Claude, checking a theme/contrast/layout change) can screenshot the admin
 * WITHOUT logging into any real environment: no production, no 2FA, no bypass route, no real tenant
 * data. Authentication is Pest's actingAs() against an ephemeral test-database owner; every request
 * is a GET, so nothing is mutated.
 *
 * It lives in tests/Tools/, which is outside the four configured PHPUnit suites (Unit, Feature, Arch,
 * Concurrency in phpunit.xml), so `composer qa` and CI never run it. Run it explicitly — normally
 * through scripts/admin-preview/run.sh, or directly:
 *
 *   docker compose run --rm --no-deps app vendor/bin/pest tests/Tools/RenderAdminPreviewTest.php
 *
 * Output goes to storage/app/admin-preview/. Override the target with ADMIN_PREVIEW_DIR.
 *
 * Unlike the real suites, this file opts Vite back IN (TestCase disables it): the whole point is to
 * render with the real compiled CSS/JS, so build the front end first (pnpm run build).
 */

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\Blocks\Library as BlockLibrary;
use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Catalog\Index;
use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\EmailTemplates;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Livewire\Entries\AiTextUpgrade;
use App\Modules\Admin\Livewire\Entries\ReviewChanges;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Admin\Livewire\Forms\FormList;
use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Admin\Livewire\LanguageSettings;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Livewire\NotificationBell;
use App\Modules\Admin\Livewire\Platform\Ai\Index as AiConsoleIndex;
use App\Modules\Admin\Livewire\Platform\Audit\CleanupDialog;
use App\Modules\Admin\Livewire\Platform\Payments\Index as PaymentsIndex;
use App\Modules\Admin\Livewire\Platform\Payments\Invoices as PaymentsInvoices;
use App\Modules\Admin\Livewire\Platform\Pricing\Index as PricingIndex;
use App\Modules\Admin\Livewire\Platform\Promotions\Edit as PromotionForm;
use App\Modules\Admin\Livewire\Platform\Sites\ConnectionsDialog;
use App\Modules\Admin\Livewire\Platform\Sites\Create as SiteCreate;
use App\Modules\Admin\Livewire\Platform\Sites\Features as SiteFeaturesTab;
use App\Modules\Admin\Livewire\Platform\Sites\ReopenDialog;
use App\Modules\Admin\Livewire\Platform\Staff\Index as PlatformStaffIndex;
use App\Modules\Admin\Livewire\Platform\Support\StartDialog;
use App\Modules\Admin\Livewire\Roles\Index as RolesIndex;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Admin\Livewire\Settings\AiVoice;
use App\Modules\Admin\Livewire\Settings\Billing as CustomerBillingPage;
use App\Modules\Admin\Livewire\Settings\Domains as DomainSettings;
use App\Modules\Admin\Livewire\Settings\Permalinks as PermalinkSettings;
use App\Modules\Admin\Livewire\Settings\PlanUsage;
use App\Modules\Admin\Livewire\Settings\PlanUsageLog;
use App\Modules\Admin\Livewire\Settings\Redirects as RedirectSettings;
use App\Modules\Admin\Livewire\Users\Index as MembersIndex;
use App\Modules\Admin\Livewire\Websites\Create as NewWebsitePage;
use App\Modules\Admin\Livewire\WorkflowSettings;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiTextOffer;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiUsageLog;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Builder\BuilderClipboard;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Admin\Support\Plans\AskToUpgrade;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Admin\Support\PlatformLogo;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\Settings\SetBrandImages;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\Staff\PlatformStaffInvitationMail;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Actions\SaveLegalDocument;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Cms\Support\EntryTags;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Forms\Actions\StoreLeadFile;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\LeadRetention;
use App\Modules\Forms\Support\LeadTrash;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Sites\PaymentRequest;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Storefront\Models\ContactClickDaily;
use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\ModuleNotEnabled;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Theming\AiCrawlerCheck;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Carbon\CarbonImmutable;
use Database\Seeders\AiCatalogSeeder;
use Database\Seeders\BillingCatalogSeeder;
use Dom\HTMLDocument;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;
use Tests\TestCase;

uses(TestCase::class);

/** The admin screens worth a look after a chrome/theme change: dashboard, a list, a form, the kit. */
const ADMIN_PREVIEW_SCREENS = [
    'dashboard' => '/admin',
    'list' => '/admin/content',
    'form' => '/admin/settings/email',
    'email-sign' => '/admin/settings/email?tab=sign',
    'gallery' => '/admin/_gallery',
    'menus' => '/admin/menus',
    'account' => '/admin/account',
    'account-security' => '/admin/account?tab=security',
    'account-sessions' => '/admin/account?tab=sessions',
    'account-linked' => '/admin/account?tab=linked',
    'account-prefs' => '/admin/account?tab=prefs',
];

const ADMIN_PREVIEW_HOST = 'preview.platform.test';

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, site_profile_translations, site_profiles, site_settings,
         platform_settings, site_locales, site_modules, content_sections, domains, sites, tenants,
         tenant_users, users restart identity cascade'
    );
    truncateRbac();

    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Preview', siteName: 'Công ty Demo', hostname: ADMIN_PREVIEW_HOST,
        ownerEmail: 'owner@'.ADMIN_PREVIEW_HOST, ownerName: 'Nguyễn Văn Demo',
        ownerPassword: 'a-strong-password', locales: ['vi', 'en'], modules: ['cms', 'media', 'contacts'],
    ));
});

it('renders the admin screens to HTML for screenshotting', function (): void {
    // Belt for the "someone ran the whole suite" case: this tool needs the built front end, and the
    // CI/`composer qa` pest job never builds it. tests/Tools sits outside the configured suites so it
    // is not collected there anyway — but if it ever were, skip instead of failing on a missing Vite
    // manifest.
    if (! is_file(public_path('build/manifest.json'))) {
        $this->markTestSkipped('admin preview tool: run `pnpm run build` first (needs the compiled assets).');
    }

    $this->withVite(); // render with the real built assets, not the test stub

    $owner = User::query()->where('email', 'owner@'.ADMIN_PREVIEW_HOST)->firstOrFail();

    // «Thư gần đây» with a sent and a failed mail of today and yesterday, and today's count of the
    // shared outbox («Còn N thư hôm nay»). mail_logs has no foreign key to sites: cleared here.
    $mailDb = DB::connection('pgsql_admin');
    $mailDb->statement('truncate mail_logs, mail_daily restart identity cascade');
    foreach ([[0, 'lead', 'nguyenvanb@congty.vn', 'sent', null], [1, 'password_reset', 'thuha@vidu.vn', 'sent', null], [2, 'invitation', 'sai@dia-chi', 'failed', 'rejected']] as [$days, $kind, $to, $state, $why]) {
        $at = now('UTC')->subDays(min(1, $days))->subMinutes(5 + $days * 20);
        $mailDb->statement('select public.mail_log_month_create(?::date)', [$at->copy()->startOfMonth()->toDateString()]);
        $mailDb->table('mail_logs')->insert(['site_id' => 1, 'kind' => $kind, 'via' => 'platform', 'recipient_count' => 1, 'to_first' => $to, 'status' => $state, 'reason_code' => $why, 'created_at' => $at]);
    }
    $mailDb->table('mail_daily')->insert(['site_id' => 1, 'day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'via' => 'platform', 'sent' => 7, 'failed' => 1, 'held' => 0]);

    // A few entries in mixed states so the list screen shows real rows, not an empty state; the site
    // has two languages and one page is translated, so the rows show both language-chip states.
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $pages = [];
        foreach ([['Trang chủ', 'trang-chu', 'published'], ['Giới thiệu', 'gioi-thieu', 'published'], ['Liên hệ', 'lien-he', 'draft'], ['Tuyển dụng', 'tuyen-dung', 'scheduled']] as [$title, $slug, $status]) {
            $entry = Entry::query()->create(['type' => 'page', 'status' => $status, 'author_id' => $owner->id]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
            $pages[$slug] = $entry;
            if ($slug === 'gioi-thieu') {
                $entry->translations()->create(['locale' => 'en', 'title' => 'About us', 'slug' => 'about-us', 'status' => 'draft', 'body' => ['blocks' => []]]);
            }
        }

        // The Trình đơn screen: a main menu in the header (nested, a link with a badge, a page not
        // published yet) and a footer menu, so the tree, the areas and the preview show real rows.
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $footer = app(SaveMenu::class)->handle(null, 'Menu chân trang');
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);
        MenuAssignment::query()->updateOrCreate(['region_key' => 'footer', 'locale' => 'vi'], ['menu_id' => $footer->id, 'same_as_region' => null]);
        $add = function (Menu $in, ?MenuItem $parent, array $link, string $label = '', array $meta = []) use (&$position): MenuItem {
            $item = MenuItem::query()->create(['menu_id' => $in->id, 'parent_id' => $parent?->id, 'position' => $position++, 'meta' => $meta, ...$link]);
            if ($label !== '') {
                $item->translations()->create(['locale' => 'vi', 'label' => $label]);
            }

            return $item;
        };
        $position = 0;
        $entry = fn (string $slug): array => ['link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => $pages[$slug]->id];
        $add($menu, null, ['link_type' => 'dynamic', 'dynamic_key' => 'home']);
        $about = $add($menu, null, $entry('gioi-thieu'), 'Về chúng tôi');
        $add($menu, $about, $entry('tuyen-dung'));
        $add($menu, $about, $entry('lien-he'), 'Liên hệ');
        $add($menu, null, ['link_type' => 'url', 'url' => '/bang-gia'], 'Bảng giá', ['badge' => ['kind' => 'new']]);
        $add($footer, null, $entry('lien-he'), 'Liên hệ');
        // A page that moved after it was linked ("Đã tự sửa đường dẫn"), a page with its own short
        // text ("Lấy từ mô tả trang") and two links whose pages are gone ("Gỡ 2 mục không còn").
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/ve-chung-toi', 'to_path' => '/gioi-thieu', 'entry_id' => $pages['gioi-thieu']->id,
            'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute()]);
        $pages['tuyen-dung']->translations()->where('locale', 'vi')->update(['excerpt' => 'Việc làm kỹ thuật cơ khí chính xác, đào tạo nghề tại xưởng']);
        $add($menu, null, ['link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => 999998], 'Khuyến mãi cũ');
        $add($menu, null, ['link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => 999999], 'Tin cũ');
    });

    $dir = env('ADMIN_PREVIEW_DIR', storage_path('app/admin-preview'));
    @mkdir($dir, 0777, true);
    array_map('unlink', glob($dir.'/*.html') ?: []);

    foreach (ADMIN_PREVIEW_SCREENS as $name => $path) {
        // Each screen is its own request, as Octane serves it: Livewire forgets the @assets it
        // already put in an earlier page's head (the account tabs each link the account styles).
        app('livewire')->flushState();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // «Lượt xem website» with numbers (the plain dashboard above shows it before the first view): 7 days, then
    // the year, a website that began to count four days ago and a range without a view. A press's card is put in place of the page's own.
    $viewsDay = fn (int $ago): string => now('Asia/Ho_Chi_Minh')->subDays($ago)->toDateString();
    app(Tenancy::class)->enter(1, function () use ($viewsDay): void {
        foreach (range(0, 380) as $ago) {
            PageViewDaily::query()->create(['day' => $viewsDay($ago), 'views' => 2600 + ($ago * 7919) % 1900]);
        }
    });
    app('livewire')->flushState();
    $viewsPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
    expect($viewsPage)->toContain('data-bs-lazy="bsViewsChart"');
    file_put_contents($dir.'/dashboard-views.html', $viewsPage);
    renderSiteSwitcherPreview($dir, $owner);
    $viewsCard = '~<section[^>]*data-views-chart>.*?</section>~s';
    foreach (['dashboard-views-30d' => '30d', 'dashboard-views-year' => 'year', 'dashboard-views-since' => '7d', 'dashboard-views-none' => '7d'] as $name => $range) {
        if ($name === 'dashboard-views-none') {
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->update(['views' => 0]));
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->create(['day' => $viewsDay(20), 'views' => 3]));
        }
        if ($name === 'dashboard-views-since') {
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->where('day', '<', $viewsDay(4))->delete());
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->update(['views' => DB::raw('views % 4')]));
        }
        $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Dashboard::class)->call('setViewsRange', $range)->html());
        expect(preg_match($viewsCard, $html, $card))->toBe(1);
        file_put_contents($dir.'/'.$name.'.html', (string) preg_replace_callback($viewsCard, fn (): string => $card[0], $viewsPage));
    }
    // The year of a website counted since the middle of a month, and the card when its numbers cannot be read.
    app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->delete());
    $viewsSince = now('Asia/Ho_Chi_Minh')->startOfMonth()->subMonths(3)->addDays(14);
    app(Tenancy::class)->enter(1, function () use ($viewsSince): void {
        for ($day = $viewsSince->copy(); $day <= now('Asia/Ho_Chi_Minh'); $day = $day->copy()->addDay()) {
            PageViewDaily::query()->create(['day' => $day->toDateString(), 'views' => 100]);
        }
    });
    $viewsLost = false;
    DB::listen(function ($query) use (&$viewsLost): void {
        if ($viewsLost && str_contains($query->sql, 'page_view_daily')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });
    foreach (['dashboard-views-first-month' => 'Đếm từ ngày', 'dashboard-views-error' => __('dash.ch_error')] as $name => $says) {
        $viewsLost = $name === 'dashboard-views-error';
        $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Dashboard::class)->call('setViewsRange', 'year')->html());
        expect(preg_match($viewsCard, $html, $card))->toBe(1)->and($card[0])->toContain($says);
        file_put_contents($dir.'/'.$name.'.html', (string) preg_replace_callback($viewsCard, fn (): string => $card[0], $viewsPage));
    }
    $viewsLost = false;
    app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->delete());

    // The Tùy chọn tab with the owner's own high contrast on: <html data-contrast="high"> from the
    // server, the switch on. Taken off again so every other screen renders with the defaults.
    UserPreferences::set($owner, ['theme', 'contrast'], 'high');
    UserPreferences::reload($owner);
    app('livewire')->flushState();
    $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/account?tab=prefs')->assertOk()->getContent();
    expect($html)->toContain('data-contrast="high"');
    file_put_contents($dir.'/account-prefs-hc.html', $html);
    UserPreferences::forget($owner, ['theme', 'contrast']);
    UserPreferences::reload($owner);

    // Sign-in step two for a member who holds a passkey on this host, signed out and waiting there
    // as Login leaves them: the passkey button first, the code below; with an emailed code, the
    // code waits for «Gửi mã 6 số tới …».
    foreach (['two-factor-passkey' => ['/admin/two-factor/challenge', now()], 'otp-passkey' => ['/admin/otp/challenge', null]] as $name => [$path, $app]) {
        $member = User::factory()->create(['email' => $name.'@'.ADMIN_PREVIEW_HOST, 'two_factor_confirmed_at' => $app]);
        $service = app(PasskeyService::class);
        $service->register($member, ADMIN_PREVIEW_HOST, (new SoftPasskey(ADMIN_PREVIEW_HOST))->create($service->registrationOptions($member, ADMIN_PREVIEW_HOST)), 'Điện thoại');
        app('auth')->forgetGuards();
        app('livewire')->flushState();
        stageSecondStep($member, ADMIN_PREVIEW_HOST);
        $html = (string) $this->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain(__('auth.step2_pk_use'));
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // The Trang list as a page tree three levels deep (each row with its grip and the move items), and
    // the same list searched, where a drag and «Chuyển lên / xuống» are locked with their reason.
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $under = function (?Entry $parent, string $title, string $slug, int $position) use ($owner): Entry {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'author_id' => $owner->id, 'parent_id' => $parent?->id, 'position' => $position]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);

            return $entry;
        };
        $services = $under(null, 'Dịch vụ', 'dich-vu', 1);
        $cnc = $under($services, 'Gia công CNC', 'gia-cong-cnc', 0);
        $under($cnc, 'Phay CNC 5 trục', 'phay-cnc-5-truc', 0);
        $under($cnc, 'Tiện CNC', 'tien-cnc', 1);
        $under($services, 'Xử lý bề mặt', 'xu-ly-be-mat', 1);
        $under(Entry::query()->whereHas('translations', fn ($q) => $q->where('slug', 'gioi-thieu'))->first(), 'Đội ngũ', 'doi-ngu', 0);
    });
    foreach (['list-tree' => '/admin/content', 'list-tree-search' => '/admin/content?q=CNC'] as $name => $path) {
        app('livewire')->flushState();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // The page editor with blocks carrying looks, so the "Trình bày" panel under each block shows its
    // chosen, joined and split states; its buttons show "Khi bấm nút" with an older address sorted
    // into a kind, a new button searching for its page, an unsafe link's problem and a call.
    $page = app(Tenancy::class)->enter(1, function () use ($owner): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Dịch vụ', 'slug' => 'dich-vu', 'status' => 'draft', 'body' => ['blocks' => [
            ['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác', 'motion' => 'fade', 'cta_label' => 'Nhận báo giá', 'cta_url' => '#nang-luc', 'cta2_label' => 'Xem dịch vụ']],
            ['type' => 'cta', 'props' => ['heading' => 'Liên hệ', 'button_label' => 'Gửi yêu cầu', 'button_url_do' => ['k' => 'url', 'url' => 'javascript:alert(1)', 'blank' => true]]],
            ['type' => 'quick_links', 'props' => ['items' => [['icon' => 'phone', 'label' => 'Gọi ngay', 'url_do' => ['k' => 'tel', 'phone' => '0915 668 383']]]]],
            ['type' => 'richtext', 'props' => ['heading' => 'Năng lực', 'scheme' => 'brand', 'bg' => 'scheme', 'spacing_top' => 'l', 'spacing_bottom' => 'l', 'corner' => 'soft', 'anchor_id' => 'nang-luc']],
            ['type' => 'richtext', 'props' => ['heading' => 'Quy trình', 'scheme' => 'brand', 'bg' => 'scheme', 'spacing_top' => 's', 'spacing_bottom' => 'xl', 'motion' => 'rise']],
            // two formatted-text blocks, so the builder's «Soạn thảo» view draws its cards
            ['type' => 'richtext_html', 'props' => ['html' => '<p>Chúng tôi gia công <strong>chính xác</strong> theo bản vẽ của khách.</p>']],
            ['type' => 'richtext_html', 'props' => ['html' => '<ul><li>Phay CNC 5 trục</li><li>Tiện CNC</li></ul>']],
        ]]]);

        return $entry;
    });
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/edit')->assertOk()->getContent();
    file_put_contents($dir.'/editor.html', $html);
    // «Trình dựng» over the same page (board 27): its layer is drawn with the editor and opened by its own
    // script, so axe reads it in the editor's screen; beside it the frame's page for those blocks, which
    // scripts/admin/builder-check.mjs answers the frame's form with (the static copy has no back end).
    expect($html)->toContain('data-pb-host', 'aria-labelledby="pb-h1"', 'data-pb-open', 'data-ref-open="rail"');
    // (the unsafe link the editor shows a problem for would be refused, as a save refuses it: a safe one here)
    $pageBlocks = app(Tenancy::class)->enter(1, fn (): array => $page->translations()->where('locale', 'vi')->firstOrFail()->body['blocks']);
    $pageBlocks[1]['props']['button_url_do'] = ['k' => 'url', 'url' => 'https://example.com/lien-he', 'blank' => true];
    $frame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Dịch vụ', 'blocks' => json_encode($pageBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent();
    expect($frame)->toContain('data-pb-i="4"', 'name="bs-pb"');
    file_put_contents($dir.'/editor-builder-frame.html', $frame);
    // pages of 20 and 100 blocks (the most a page takes), each with its frame's page: builder-check
    // measures each press's first answer on screen with them
    foreach ([20, 100] as $many) {
        $long = app(Tenancy::class)->enter(1, function () use ($owner, $many): Entry {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
            $blocks = array_map(fn (int $k): array => ['type' => $k % 2 === 0 ? 'richtext' : 'cta', 'props' => ['heading' => 'Khối số '.($k + 1)]], range(0, $many - 1));
            $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang '.$many.' khối', 'slug' => 'trang-'.$many.'-khoi', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

            return $entry;
        });
        app('livewire')->flushState();
        $longHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$long->ulid.'/edit')->assertOk()->getContent();
        expect($longHtml)->toContain('data-pb-pick="'.($many - 1).'"');
        file_put_contents($dir.'/editor-'.$many.'.html', $longHtml);
        $longBlocks = app(Tenancy::class)->enter(1, fn (): array => $long->translations()->where('locale', 'vi')->firstOrFail()->body['blocks']);
        $longFrame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$long->ulid.'/builder-preview', [
            'locale' => 'vi', 'title' => 'Trang '.$many.' khối', 'blocks' => json_encode($longBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
        ])->assertOk()->getContent();
        expect($longFrame)->toContain('data-pb-i="'.($many - 1).'"');
        file_put_contents($dir.'/editor-builder-frame-'.$long->ulid.'.html', $longFrame);
        if ($many === 20) {
            // a page whose blocks hold no formatted text, the builder open: «Soạn thảo» from the bar shows «Chưa
            // có nội dung văn bản» (scripts: browser checks)
            $wordless = app(Tenancy::class)->enter(1, function () use ($owner): Entry {
                $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
                $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang không có đoạn văn', 'slug' => 'trang-khong-co-doan-van', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]]]]);

                return $entry;
            });
            app('livewire')->flushState();
            $empty = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$wordless->ulid.'/edit?builder=1')->assertOk()->getContent();
            expect($empty)->toContain('data-pb-tab="prose"', e(__('entries.pb.pv_empty_title')))->not->toContain('data-pv-card');
            file_put_contents($dir.'/editor-prose-empty.html', $empty);
        }
    }
    // words typed on the page itself (board 27, .pb3-ie): one-line and several-line texts, a question, the same
    // words twice in a list, cards the website fills by itself from one category, and words the theme says for
    // a plan with no price, which an undrawn button's label repeats; the builder open, so its forms are drawn
    // (scripts/admin/builder-check.mjs)
    [$typeCategory, $typePost] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin xưởng', 'slug' => 'tin-xuong-go-chu']);
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'author_id' => $owner->id, 'published_at' => now()->subDay()]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Máy mới về xưởng', 'slug' => 'may-moi-ve-xuong-go-chu', 'status' => 'published', 'body' => ['blocks' => []]]);
        $post->taxonomies()->attach($category->id, ['position' => 0, 'site_id' => 1]);

        return [$category->fresh() ?? $category, $post];
    });
    $typeBlocks = [
        ['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác', 'subheading' => 'Giao đúng hẹn', 'cta_label' => 'Nhận báo giá', 'cta_url' => '#a']],
        ['type' => 'features', 'props' => ['heading' => 'Năng lực', 'items' => [
            ['title' => 'Xem thêm', 'text' => "Phay CNC\nTiện CNC"], ['title' => 'Xem thêm', 'text' => 'Hàn TIG'],
        ]]],
        ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Bao lâu có báo giá?', 'a' => 'Trong ngày.']]]],
        ['type' => 'entry_grid', 'props' => ['heading' => 'Bài mới', 'variant' => 'news-cards', 'taxonomy_key' => $typeCategory->ulid]],
        ['type' => 'pricing', 'props' => ['heading' => 'Bảng giá', 'plans' => [
            ['name' => 'Gói lẻ', 'cta_label' => (string) __('storefront.pricing_contact')], ['name' => 'Gói lô', 'price' => 500000, 'unit' => 'lô'],
        ]]],
    ];
    $typed = app(Tenancy::class)->enter(1, function () use ($owner, $typeBlocks): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Gõ trên trang', 'slug' => 'go-tren-trang', 'status' => 'draft', 'body' => ['blocks' => $typeBlocks]]);

        return $entry;
    });

    // an «about us» page with the builder open, so the right panel's forms and the rows of «Bố cục» are drawn
    // as a member has them: a page band without a photo, figures drawn over it, texts, two lists, a call; the
    // website's contact buttons and phone bar are on, which the frame leaves out. builder-check measures both
    // panels and the frame on it
    $aboutBlocks = [
        ['type' => 'page_header', 'props' => ['title' => 'Giới thiệu công ty', 'subtitle' => 'Thiết kế, chế tạo đồ gá, khuôn mẫu và gia công CNC tại Hà Nội từ năm 2019']],
        ['type' => 'stats', 'props' => ['variant' => 'floating', 'items' => [
            ['kind' => 'years', 'value' => 2019, 'suffix' => '+', 'label' => 'Năm kinh nghiệm'],
            ['kind' => 'number', 'value' => 3, 'suffix' => '', 'label' => 'Nhà máy sản xuất'],
            ['kind' => 'number', 'value' => 7300, 'suffix' => 'm²', 'label' => 'Diện tích nhà xưởng'],
            ['kind' => 'number', 'value' => 120, 'suffix' => '+', 'label' => 'Kỹ sư & công nhân'],
        ]]],
        ['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'paragraphs' => ['Xưởng cơ khí chính xác phục vụ các nhà máy phía Bắc.', 'Mỗi chi tiết được kiểm tra trước khi giao.']]],
        ['type' => 'features', 'props' => ['heading' => 'Tầm nhìn và sứ mệnh', 'items' => [['title' => 'Tầm nhìn', 'text' => 'Đơn vị gia công chính xác hàng đầu.'], ['title' => 'Sứ mệnh', 'text' => 'Giao đúng hẹn, đúng bản vẽ.']]]],
        ['type' => 'features', 'props' => ['heading' => 'Giá trị cốt lõi', 'variant' => 'icon-cards', 'items' => [['title' => 'Chính xác', 'text' => 'Dung sai nhỏ.', 'icon' => 'check'], ['title' => 'Tận tâm', 'text' => 'Đồng hành cùng khách.', 'icon' => 'check']]]],
        ['type' => 'about', 'props' => ['heading' => 'Nhà máy', 'variant' => 'showcase', 'paragraphs' => ['Ba nhà xưởng với máy phay 5 trục.']]],
        ['type' => 'about', 'props' => ['heading' => 'Thư ngỏ', 'variant' => 'letter', 'paragraphs' => ['Cảm ơn quý khách đã tin tưởng.']]],
        ['type' => 'cta', 'props' => ['heading' => 'Cần báo giá?', 'text' => 'Gửi bản vẽ, nhận báo giá trong ngày.', 'button_label' => 'Gửi yêu cầu', 'button_url_do' => ['k' => 'url', 'url' => 'https://example.com/lien-he', 'blank' => true]]],
    ];
    $about = app(Tenancy::class)->enter(1, function () use ($owner, $aboutBlocks): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu-xuong', 'status' => 'draft', 'body' => ['blocks' => $aboutBlocks]]);

        return $entry;
    });
    app('livewire')->flushState();
    $typeHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$typed->ulid.'/edit?builder=1')->assertOk()->getContent();
    expect($typeHtml)->toContain('data-pb-forms="1"', 'data-pb-pop-source');
    file_put_contents($dir.'/editor-type.html', $typeHtml);
    app('livewire')->flushState();
    $typeFrame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$typed->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Gõ trên trang', 'blocks' => json_encode($typeBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent();
    expect($typeFrame)->toContain('data-pb-i="4"', 'Bao lâu có báo giá?')
        // the list has a card to press
        ->toMatch('/data-pb-i="3".*<li>.*Máy mới về xưởng.*data-pb-i="4"/s');
    file_put_contents($dir.'/editor-builder-frame-'.$typed->ulid.'.html', $typeFrame);
    // a page of blocks with something to add on the page itself: banners with no picture and no second button, a
    // slider, places for a picture with none in them, plans with room for more lines, a block hidden from visitors
    $addBlocks = [
        ['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác', 'subheading' => 'Giao đúng hẹn', 'cta_label' => 'Nhận báo giá', 'cta_url' => '/bao-gia']],
        ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Máy phay 5 trục', 'subheading' => 'Dung sai nhỏ'], ['heading' => 'Tiện CNC', 'cta_label' => 'Xem máy', 'cta_url' => '/may']]]],
        ['type' => 'page_header', 'props' => ['title' => 'Giới thiệu công ty', 'subtitle' => 'Thiết kế, chế tạo đồ gá và gia công CNC']],
        ['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'paragraphs' => ['Xưởng cơ khí chính xác phục vụ các nhà máy phía Bắc.']]],
        ['type' => 'team', 'props' => ['heading' => 'Đội ngũ', 'members' => [['name' => 'Nguyễn Lan', 'role' => 'Kỹ sư'], ['name' => 'Trần Minh', 'role' => 'Quản đốc']]]],
        ['type' => 'testimonial', 'props' => ['heading' => 'Khách nói', 'items' => [['quote' => 'Giao đúng hẹn, đúng bản vẽ.', 'name' => 'Anh Hải']]]],
        ['type' => 'pricing', 'props' => ['heading' => 'Bảng giá', 'plans' => [
            ['name' => 'Gói lẻ', 'features' => "Một chi tiết\nBáo giá trong ngày", 'cta_label' => 'Chọn gói', 'cta_url' => '/lien-he'], ['name' => 'Gói lô', 'price' => 500000],
        ]]],
        ['type' => 'hero', 'disabled' => true, 'props' => ['heading' => 'Băng đang ẩn']],
    ];
    $adds = app(Tenancy::class)->enter(1, function () use ($owner, $addBlocks): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Thêm trên trang', 'slug' => 'them-tren-trang', 'status' => 'draft', 'body' => ['blocks' => $addBlocks]]);

        return $entry;
    });
    app('livewire')->flushState();
    file_put_contents($dir.'/editor-add.html', $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$adds->ulid.'/edit?builder=1')->assertOk()->getContent());
    app('livewire')->flushState();
    file_put_contents($dir.'/editor-builder-frame-'.$adds->ulid.'.html', $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$adds->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Thêm trên trang', 'blocks' => json_encode($addBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent());
    // the post and its category are for these two screens only
    app(Tenancy::class)->enter(1, function () use ($typeCategory, $typePost): void {
        $typePost->taxonomies()->detach();
        $typePost->forceDelete();
        $typeCategory->delete();
    });

    $aboutHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$about->ulid.'/edit?builder=1')->assertOk()->getContent();
    expect($aboutHtml)->toContain('data-pb-pick="7"', 'id="pb-sel-7"', 'block-look__schemes');
    file_put_contents($dir.'/editor-builder-panel.html', $aboutHtml);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'], ['value' => [
        'theme' => 'horizontal', 'layout' => 'combo', 'enabled' => true, 'position' => 'right', 'offset_x' => 20, 'offset_y' => 24,
        'channels' => [['key' => 'phone', 'on' => true, 'value' => '0912345678'], ['key' => 'zalo', 'on' => true, 'value' => '0912345678']],
    ]]));
    $aboutFrame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$about->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Giới thiệu', 'blocks' => json_encode($aboutBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent();
    expect($aboutFrame)->toContain('data-pb-i="7"', 'sf-stats--floating', 'class="sf-preview"', 'data-fc-root', 'sf-fc-bar', 'class="site-header"');
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'floating_contact')->first()?->delete());
    file_put_contents($dir.'/editor-builder-frame-'.$about->ulid.'.html', $aboutFrame);
    // «Dán khối đã sao chép» (board 27): the same page while the member has a block copied (kept on the
    // server), drawn with the builder open so each block's «Sao chép khối» is there too; builder-check
    // presses them and drags rows on this screen
    $this->actingAs($owner);
    app(Tenancy::class)->enter(1, fn (): bool => app(BuilderClipboard::class)->putBlock(['type' => 'cta', 'props' => ['heading' => 'Liên hệ báo giá']], (string) __('entries.block.cta')));
    app('livewire')->flushState();
    $clipHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/edit?builder=1')->assertOk()->getContent();
    expect($clipHtml)->toContain('data-pb-paste', 'data-pb-copy="0"', 'x-sort:item="\'4\'"', 'data-drop="'.e(__('entries.pb.drop_here')).'"');
    file_put_contents($dir.'/editor-clip.html', $clipHtml);
    app(Tenancy::class)->enter(1, fn (): bool => Cache::forget((string) app(BuilderClipboard::class)->key(BuilderClipboard::BLOCK)));
    // «Mẫu trang dựng sẵn» (board 27): the template dialog is drawn while the builder is open; its markup,
    // taken from the open builder, goes into the editor screen so axe reads the dialog on its own.
    app('livewire')->flushState();
    $open = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/edit?builder=1')->assertOk()->getContent();
    // the same page with the builder open: «Soạn thảo»'s cards are drawn only then (scripts: browser checks)
    file_put_contents($dir.'/editor-prose.html', $open);
    $openDoc = HTMLDocument::createFromString($open, LIBXML_NOERROR);
    // the paths the repeated icons of that answer point at (CompactListHtml) go with each part taken from it
    preg_match_all('/<svg\b[^>]*wire:key="lmi-[^"]*"[^>]*>.*?<\/svg>/s', (string) $open, $iconPaths);
    $iconPaths = implode('', $iconPaths[0]);
    expect($iconPaths)->toContain('id="lmi-');
    $picker = $openDoc->querySelector('[data-tpl-picker]');
    expect($picker)->not->toBeNull()
        ->and($html)->toContain('data-tpl-open');
    file_put_contents($dir.'/editor-templates.html', str_replace('</body>', $openDoc->saveHtml($picker).$iconPaths.'</body>', $html));
    // the question a template asks on a page that has blocks (board 27), on its own, its words filled
    // as the dialog's script fills them from the editor's numbers (here: the page's blocks, a nine-block template)
    $ask = $openDoc->querySelector('[data-tpl-picker] [data-tpl-ask]');
    expect($ask)->not->toBeNull()
        ->and($openDoc->saveHtml($ask))->toContain('role="alertdialog"', 'data-tpl-append', e(__('entries.tpl.ask_append')));
    $askWords = [':name' => 'Trang chủ', ':page' => 'Dịch vụ', ':n' => (string) count($pageBlocks), ':m' => '9'];
    $ask->querySelector('h2')->textContent = strtr(__('entries.tpl.ask_title'), $askWords);
    $ask->querySelector('[x-text="ask ? ask.text : \'\'"]')->textContent = strtr(__('entries.tpl.ask_text'), $askWords);
    foreach ($ask->querySelectorAll('[role="alertdialog"] button span[x-text]') as $askOk) {
        $askOk->textContent = strtr(__('entries.tpl.ask_replace'), $askWords);
    }
    file_put_contents($dir.'/editor-templates-ask.html', str_replace('</body>', $openDoc->saveHtml($ask).$iconPaths.'</body>', $html));
    // «Chọn khối để chèn» (board 27), opened from the frame's «Chèn khối vào đây»: the same way.
    $insert = $openDoc->querySelector('[data-ins-picker]');
    expect($insert)->not->toBeNull()
        ->and($openDoc->saveHtml($insert))->toContain('data-ins-type="hero"', 'data-ins-preset=', e(__('entries.ins.ready')));
    file_put_contents($dir.'/editor-insert.html', str_replace('</body>', $openDoc->saveHtml($insert).$iconPaths.'</body>', $html));
    // «Kiểm tra trước khi đăng» atop «Bố cục» (board 27): drawn while the builder is open, in a pane its own
    // script shows; the same way, so axe reads its items and the count on the tab.
    $preflight = $openDoc->querySelector('.pb-pf');
    $badge = $openDoc->querySelector('.pb-pf-badge');
    expect($preflight)->not->toBeNull()
        ->and($badge)->not->toBeNull()
        ->and($openDoc->saveHtml($preflight))->toContain('data-pf-item=');
    file_put_contents($dir.'/editor-preflight.html', str_replace('</body>', '<div class="w-[340px] p-3">'.$openDoc->saveHtml($preflight).'<p>'.$openDoc->saveHtml($badge).'</p></div>'.$iconPaths.'</body>', $html));

    // Khách liên hệ: the inbox and one quote lead, whose answers sit under the form's labels and
    // whose ticked consent box shows the sentence stored with the lead.
    $lead = app(Tenancy::class)->enter(1, function (): FormSubmission {
        $form = Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);
        $form->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
            ['key' => 'phone', 'type' => 'tel', 'label' => ['vi' => 'Số điện thoại'], 'sort_order' => 2],
            ['key' => 'company', 'type' => 'text', 'label' => ['vi' => 'Công ty'], 'sort_order' => 3],
            ['key' => 'service', 'type' => 'select', 'label' => ['vi' => 'Nhu cầu'], 'sort_order' => 4,
                'options' => ['choices' => [['value' => 'cnc', 'label' => ['vi' => 'Gia công CNC']]]]],
            ['key' => 'details', 'type' => 'textarea', 'label' => ['vi' => 'Nội dung cần báo giá'], 'sort_order' => 5],
            ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Bản vẽ kèm theo'], 'sort_order' => 6,
                'options' => ['accept' => 'cad'], 'validation' => ['max_files' => 3]],
            ['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý cho website lưu thông tin liên hệ.'], 'is_required' => true, 'sort_order' => 7],
        ]);
        $form->submissions()->create(['data' => ['name' => 'Trần Minh Khoa', 'phone' => '0903 112 233'], 'name' => 'Trần Minh Khoa', 'phone' => '0903 112 233', 'status' => 'new']);
        $form->submissions()->create(['data' => ['name' => 'Nhận vay nhanh', 'details' => 'Vay tiền trực tuyến duyệt trong 5 phút.'], 'name' => 'Nhận vay nhanh', 'email' => 'vaynhanh247@mail.ru', 'status' => 'spam', 'is_spam' => true]);

        $lead = $form->submissions()->create(['status' => 'read', 'name' => 'Phạm Thị Lan', 'phone' => '0915 668 383', 'source_url' => 'https://'.ADMIN_PREVIEW_HOST.'/lien-he', 'data' => [
            'name' => 'Phạm Thị Lan', 'phone' => '0915 668 383', 'company' => 'Công ty TNHH Cơ khí Bình Minh', 'service' => 'cnc',
            'details' => "Trục inox 304, 40 cái.\nCần giao trong tháng 12.", 'consent' => 'Tôi đồng ý cho website lưu thông tin liên hệ.',
        ]]);
        // «Tệp đính kèm»: two drawings kept, a file whose bytes are not what its name says, and a CV with the day it goes
        Storage::fake('leads');
        $store = app(StoreLeadFile::class);
        $store->handle($lead, 'drawing', 'cad', UploadedFile::fake()->createWithContent('truc-inox-304.step', "ISO-10303-21;\n".str_repeat('x', 2_500_000)));
        $store->handle($lead, 'drawing', 'cad', UploadedFile::fake()->createWithContent('ban-ve-lap-rap.pdf', "%PDF-1.4\n".str_repeat('x', 880_000)));
        $store->handle($lead, 'drawing', 'cad', UploadedFile::fake()->createWithContent('bang-gia.dwg', 'MZ'));
        $store->handle($lead, 'drawing', 'cv', UploadedFile::fake()->createWithContent('cv-pham-thi-lan.pdf', "%PDF-1.4\n".str_repeat('x', 420_000)), 6);

        return $lead;
    });
    foreach (['leads' => '/admin/forms', 'lead-detail' => '/admin/forms/'.$lead->ulid, 'leads-spam' => '/admin/forms?status=spam'] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // «Xóa theo yêu cầu của khách» on the lead being read: the question naming the visitor.
    $leadPage = (string) file_get_contents($dir.'/lead-detail.html');
    $erase = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Inbox::class, ['ulid' => $lead->ulid])
        ->call('askErase', $lead->ulid)->assertSet('eraseOpen', true)->html());
    expect($erase)->toContain('role="alertdialog"', e(__('leads.erase_title', ['name' => 'Phạm Thị Lan'])));
    expect($leadPage)->toContain(e(__('leads.files_title', ['n' => 4])), 'truc-inox-304.step', e(__('leads.file_bad')), e(__('leads.file_download')),
        e(__('leads.file_delete_ask')), e(__('leads.file_delete_aria', ['name' => 'cv-pham-thi-lan.pdf'])));
    file_put_contents($dir.'/lead-erase.html', str_replace('</body>', $erase.'</body>', $leadPage));
    // «Chuyển vào Thùng rác» on the lead being read: the message with «Hoàn tác»; then the Trash tab
    // (each row with its days left) and a lead in it, with its band and «Khôi phục».
    $moved = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Inbox::class, ['ulid' => $lead->ulid])
        ->call('moveToTrash', $lead->ulid)->assertSet('toastMsg', __('leads.toast_trashed'))->html());
    file_put_contents($dir.'/lead-trashed-toast.html', str_replace('</body>', $moved.'</body>', (string) file_get_contents($dir.'/leads.html')));
    app(Tenancy::class)->enter(1, function () use ($lead): void {
        $lead->form->submissions()->create(['status' => 'archived', 'name' => 'Lê Văn Tùng', 'email' => 'tung.le@example.test', 'data' => ['name' => 'Lê Văn Tùng', 'details' => 'Hỏi giá bánh răng côn.']])
            ->forceFill(['deleted_at' => now()->subDays(12)])->save();
    });
    foreach (['leads-trash' => '/admin/forms?status=trash', 'lead-trash-detail' => '/admin/forms?status=trash&lead='.$lead->ulid] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain(e(__('leads.st_trash')));
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereKey($lead->id)->update(['deleted_at' => null]));

    // Biểu mẫu: the list (the quote form above, with its leads and one recipient), its editor and a
    // new form from the «Đăng ký tư vấn» starting point.
    $quote = app(Tenancy::class)->enter(1, function (): Form {
        $form = Form::query()->where('key', 'bao-gia')->firstOrFail();
        $form->update(['notify_emails' => ['kinhdoanh@anvinh.vn']]);

        return $form;
    });
    enableFormAttachments(1); // a plan that takes drawings and pictures: the editor offers every kind
    app()->forgetScopedInstances(); // the next pages read the website's plan again
    foreach (['form-builder' => '/admin/form-builder', 'form-builder-edit' => '/admin/form-builder/'.$quote->ulid.'/edit', 'form-builder-new' => '/admin/form-builder/create/consult'] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // A file field open in the editor: its kinds, its number of files and the size note.
    $fileField = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(FormEditor::class, ['ulid' => $quote->ulid])
        ->call('addField', 'file')->html());
    expect($fileField)->toContain(e(__('form_builder.file_accept')), e(__('form_builder.file_bigger')));
    file_put_contents($dir.'/form-builder-file.html', str_replace('</body>', $fileField.'</body>', (string) file_get_contents($dir.'/form-builder-edit.html')));
    // A field that takes CVs, saved without the keeping period it asks for: the select with its message.
    $kinds = config('forms.file_kinds');
    config(['forms.file_kinds' => ['cad', 'cv', 'img']]);
    $cvField = app(Tenancy::class)->enter(1, function () use ($owner, $quote): string {
        $page = Livewire::actingAs($owner)->test(FormEditor::class, ['ulid' => $quote->ulid])->call('addField', 'file');
        $i = count($page->get('fields')) - 1;

        return $page->set("fields.{$i}.label", 'CV của bạn')->set("fields.{$i}.accept", 'cv')->call('save')->html();
    });
    config(['forms.file_kinds' => $kinds]);
    expect($cvField)->toContain(e(__('form_builder.cv_keep_label')), e(__('form_builder.cv_keep_error')), e(__('form_builder.cv_kept_none')));
    file_put_contents($dir.'/form-builder-cv.html', str_replace('</body>', $cvField.'</body>', (string) file_get_contents($dir.'/form-builder-edit.html')));
    // «Xóa» on the quote form: the question with its leads and «Tắt biểu mẫu» instead.
    $formsPage = (string) file_get_contents($dir.'/form-builder.html');
    $ask = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(FormList::class)
        ->call('askDelete', $quote->ulid)->assertSet('confirmOpen', true)->html());
    expect($ask)->toContain('role="alertdialog"', __('form_builder.del_off'));
    file_put_contents($dir.'/form-builder-delete.html', str_replace('</body>', $ask.'</body>', $formsPage));
    // The leads inbox while the website's contact form is switched off: the band with «Bật lại».
    $contact = app(Tenancy::class)->enter(1, fn (): Form => Form::query()->where('key', Form::SYSTEM_KEY)->firstOrFail());
    app(Tenancy::class)->enter(1, fn () => $contact->update(['status' => 'disabled']));
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/forms')->assertOk()->getContent();
    expect($html)->toContain('data-state="form-off"');
    file_put_contents($dir.'/leads-form-off.html', $html);
    app(Tenancy::class)->enter(1, fn () => $contact->update(['status' => 'active']));
    // The trial strip (board 16) on the free trial with the upgrade invitation on: 47 of the month's 50 lead emails
    // sent («Sắp hết», info), then a cap of 47 («Đã hết», warning). The leads above that count this month (the
    // trashed one only while its day is in this month) are read first and topped up to 47, so every day of the
    // month renders the same two strips.
    $admin = DB::connection('pgsql_admin');
    $sitePlan = $admin->table('sites')->where('id', 1)->value('plan_id');
    $upsellWas = app(UpgradeInvitation::class)->isOn();
    $trialPlan = (int) $admin->table('plans')->insertGetId(['key' => 'preview-trial-strip', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    foreach (['trial.products_max' => 30, 'media.storage_mb' => 300] as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $trialPlan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $extra = [];
    try {
        $admin->table('sites')->where('id', 1)->update(['plan_id' => $trialPlan]);
        app(UpgradeInvitation::class)->set(true);
        $setCap = fn (int $cap) => $admin->table('site_features')->updateOrInsert(['site_id' => 1, 'feature_key' => 'trial.form_submissions_monthly'], ['value' => (string) $cap, 'created_at' => now(), 'updated_at' => now()]);
        $setCap(50);
        [$counted, $monthNo] = app(Tenancy::class)->enter(1, fn (): array => [app(TrialLeadMails::class)->thisMonth()['used'] ?? 0, app(SiteTime::class)->now()->month]);
        expect($counted)->toBeLessThan(47);
        $extra = app(Tenancy::class)->enter(1, fn (): array => array_map(fn (int $i): int => $contact->submissions()->create(['data' => ['name' => "Khách {$i}"], 'name' => "Khách {$i}", 'status' => 'read'])->id, range(1, 47 - $counted)));
        foreach (['leads-trial-near' => [50, 'near', 'bg-admin-info/10', "Đã gửi 47/50 thư báo miễn phí của tháng {$monthNo}."], 'leads-trial-out' => [47, 'out', 'bg-admin-warning/10', "Đã dùng hết 47 thư báo miễn phí của tháng {$monthNo}."]] as $name => [$cap, $kind, $tone, $title]) {
            $setCap($cap);
            $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/forms')->assertOk()->getContent();
            expect(preg_match('/<div[^>]*data-state="trial-mail"[^>]*>/', $html, $strip))->toBe(1)
                ->and($strip[0])->toContain('data-k="'.$kind.'"', $tone)
                ->and($html)->toContain($title, 'data-plan-lock-cta');
            file_put_contents($dir.'/'.$name.'.html', $html);
        }
        // The trial card on "Tổng quan" (board 02): pages and posts near their limit, then none left.
        $held = app(Tenancy::class)->enter(1, fn (): int => app(EntryCap::class)->held(100000));
        foreach (['dashboard-trial-near' => [intdiv($held * 10, 9) + 1, 'warn'], 'dashboard-trial-full' => [$held, 'full']] as $name => [$cap, $state]) {
            $admin->table('site_features')->updateOrInsert(['site_id' => 1, 'feature_key' => 'trial.entries_max'], ['value' => (string) $cap, 'created_at' => now(), 'updated_at' => now()]);
            $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
            expect(preg_match('/data-meter="entries" data-k="'.$state.'"/', $html))->toBe(1)
                ->and($html)->toContain('data-meter="products"', 'data-meter="storage"', 'data-plan-lock-cta');
            file_put_contents($dir.'/'.$name.'.html', $html);
        }
        // The same trial website paused (board 02 «Tạm dừng»): its owner while another trial of theirs is open,
        // another member, its owner when it cannot be opened, then «Tổng quan» once it is open again.
        $admin->table('site_features')->where('site_id', 1)->where('feature_key', 'trial.entries_max')->delete();
        $customer = $admin->table('tenants')->where('id', $admin->table('sites')->where('id', 1)->value('tenant_id'))->first(['id', 'owner_user_id']);
        $sibling = (int) $admin->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => $customer->id, 'plan_id' => $trialPlan, 'name' => 'Website dùng thử khác', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $pause = AuditLog::query()->create(['action' => PauseIdleTrialSites::AUDIT, 'actor_label' => 'console', 'site_id' => 1]);
        $member = User::factory()->create(['name' => 'Phạm Biên Tập']);
        app(Tenancy::class)->enter(1, fn () => grantRole($member, 'preview-paused-member', ['entries.view']));
        $claimKeys = config('billing.trial_claim_keys');
        $phone = config('support.phone');
        config(['support.phone' => '0900 000 111']);
        $admin->table('sites')->where('id', 1)->update(['status' => 'paused']);
        $admin->table('tenants')->where('id', $customer->id)->update(['owner_user_id' => $owner->id]);
        foreach (['error-paused-trial' => [$owner, 'paused-trial'], 'error-paused-member' => [$member, 'paused-member'], 'error-paused-failed' => [$owner, 'paused-failed']] as $name => [$who, $key]) {
            if ($key === 'paused-failed') {
                $admin->table('sites')->where('id', $sibling)->delete();
                config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => 'short'], 'previous' => ['version' => 0, 'key' => '']]]);
            }
            $this->flushSession();
            $html = (string) $this->actingAs($who)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertForbidden()->getContent();
            expect($html)->toContain('data-te-page="'.$key.'"', 'href="tel:0900000111"', 'bsSession(');
            if ($key === 'paused-trial') {
                expect($html)->toContain(e(__('errors.paused.other_owner', ['max' => 1])));
            }
            file_put_contents($dir.'/'.$name.'.html', $html);
        }
        $admin->table('sites')->where('id', 1)->update(['status' => 'active']);
        $this->flushSession();
        $html = (string) $this->actingAs($owner)->withSession(['admin.site_reopened.1' => true])->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
        expect($html)->toContain('data-state="site-reopened"', e(__('dash.reopened_idle', ['days' => 60])));
        file_put_contents($dir.'/dashboard-reopened.html', $html);
        config(['billing.trial_claim_keys' => $claimKeys, 'support.phone' => $phone]);
        $admin->table('tenants')->where('id', $customer->id)->update(['owner_user_id' => $customer->owner_user_id]);
        $admin->table('audit_logs')->where('id', $pause->id)->delete();
        $admin->table('model_has_roles')->where('model_type', User::class)->where('model_id', $member->id)->delete();
        $admin->table('roles')->where('site_id', 1)->where('name', 'preview-paused-member')->delete();
        $admin->table('users')->where('id', $member->id)->delete();
    } finally {
        $admin->table('site_features')->where('site_id', 1)->whereIn('feature_key', ['trial.form_submissions_monthly', 'trial.entries_max'])->delete();
        $admin->table('sites')->where('id', 1)->update(['plan_id' => $sitePlan]);
        $admin->table('plans')->where('id', $trialPlan)->delete();
        app(UpgradeInvitation::class)->set($upsellWas);
        app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereIn('id', $extra)->delete());
    }

    // Khối dùng chung: three blocks in three regions, the block editor of the footer, and «Xóa» asked on it.
    $footerBlock = app(Tenancy::class)->enter(1, function (): ContentBlock {
        ContentBlock::query()->create(['key' => 'cta-khuyen-mai', 'name' => 'CTA khuyến mãi tháng 12', 'region' => 'inline']);
        ContentBlock::query()->create(['key' => 'bang-lon-san-pham', 'name' => 'Bảng lớn sản phẩm', 'region' => 'menu']);

        return ContentBlock::query()->create(['key' => 'chan-trang', 'name' => 'Chân trang chung', 'region' => 'footer', 'status' => 'published']);
    });
    foreach (['blocks' => '/admin/blocks', 'blocks-edit' => '/admin/blocks/'.$footerBlock->ulid.'/edit'] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    $blocksPage = (string) file_get_contents($dir.'/blocks.html');
    $askBlock = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(BlockLibrary::class)
        ->call('askDelete', $footerBlock->ulid)->assertSet('confirmOpen', true)->html());
    expect($askBlock)->toContain('role="alertdialog"', __('blocks.del_title'));
    file_put_contents($dir.'/blocks-delete.html', str_replace('</body>', $askBlock.'</body>', $blocksPage));
    // Trình đơn with a large panel built from a shared block still in draft: the row's «Khối tự dựng»
    // chip, the editor's two ways and block list, the preview box and the self-check line.
    app(Tenancy::class)->enter(1, function (): void {
        $panel = ContentBlock::query()->where('key', 'bang-lon-san-pham')->firstOrFail();
        MenuItem::query()->whereHas('translations', fn ($q) => $q->where('label', 'Về chúng tôi'))
            ->update(['meta' => json_encode(['mega' => ['type' => 'block', 'block' => $panel->ulid]])]);
    });
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/menus')->assertOk()->getContent();
    expect($html)->toContain(e(__('menus.ui_mega_kind_block')), e(__('menus.ui_blocks_open')));
    file_put_contents($dir.'/menus-block.html', $html);

    // «Khối dùng chung» in «Trình dựng» of a page (board 27): a page placing a published block, a draft
    // and a block since deleted from the library (each its own card), and what «Chèn khối dùng chung»
    // reads when it opens (the browser draws the list from it; saved next to the screens for the checks).
    $refPage = app(Tenancy::class)->enter(1, function () use ($owner): Entry {
        $contactBlock = ContentBlock::query()->create(['key' => 'thong-tin-lien-he', 'name' => 'Thông tin liên hệ', 'region' => 'inline', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $contactBlock->id, 'locale' => 'vi', 'body' => ['blocks' => []]]);
        $gone = ContentBlock::query()->create(['key' => 'khoi-da-xoa', 'name' => 'Khối đã xóa', 'region' => 'inline', 'status' => 'published']);
        $gone->delete();
        $draft = ContentBlock::query()->where('key', 'cta-khuyen-mai')->firstOrFail();
        $ref = fn (string $ulid): array => ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => strtoupper($ulid)]];
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Bảng giá dịch vụ', 'slug' => 'bang-gia-dich-vu', 'status' => 'draft', 'body' => ['blocks' => [
            ['type' => 'cta', 'props' => ['heading' => 'Nhận báo giá trong 24 giờ']],
            $ref($contactBlock->ulid), $ref($draft->ulid), $ref($gone->ulid),
        ]]]);

        return $entry;
    });
    app('livewire')->flushState();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$refPage->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-ref-card="ok"', 'data-ref-card="draft"', 'data-ref-card="gone"', 'data-ref-picker');
    file_put_contents($dir.'/editor-shared-blocks.html', $html);
    $choices = app(Tenancy::class)->enter(1, function () use ($owner, $refPage): mixed {
        $out = null;
        Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $refPage->ulid])
            ->call('sharedBlockChoices')->assertReturned(function ($value) use (&$out): bool {
                $out = $value;

                return is_array($value);
            });

        return $out;
    });
    file_put_contents($dir.'/editor-shared-blocks-choices.json', (string) json_encode($choices, JSON_UNESCAPED_UNICODE));

    // The platform Audit log, as a support operator, with a member's row and a support sign-in row.
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful(); // the platform roles
    $operator = User::factory()->withAuthenticatorApp()->create(['name' => 'Lê Hoàng Phúc']);
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $agent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36';
    AuditLog::query()->create(['action' => 'rbac.role.assigned', 'actor_id' => $owner->id, 'actor_label' => $owner->email, 'site_id' => 1,
        'ip_address' => '113.161.72.18', 'user_agent' => $agent, 'meta' => ['role' => 'Biên tập viên']]);
    $support = AuditLog::query()->create(['action' => 'cms.menu.saved', 'actor_id' => $owner->id, 'actor_label' => $owner->email, 'site_id' => 1,
        'impersonator_id' => $operator->id, 'impersonator_label' => $operator->email, 'ip_address' => '14.232.10.5', 'user_agent' => $agent,
        'meta' => ['name' => 'Trình đơn chính']]);
    $this->flushSession(); // the owner's session would sign the operator out (session guard)
    $platform = 'http://'.config('tenancy.platform_host');
    foreach (['audit' => '/audit', 'audit-detail' => '/audit?open='.$support->ulid] as $name => $path) {
        $html = $this->actingAs($operator)->get($platform.$path)->assertOk()->getContent();
        // served by serve.mjs like the other screens, which rewrites only the preview host
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }

    // The website's own log over the same rows: the list, a row's panel, and the card of a member without the right.
    $reader = User::factory()->create(['name' => 'Đỗ Minh Khôi']);
    app(Tenancy::class)->enter(1, fn () => $reader->assignRole(Role::findByName('viewer', PermissionRegistry::GUARD)));
    foreach (['activity' => [$owner, ''], 'activity-detail' => [$owner, '?open='.$support->ulid], 'activity-noperm' => [$reader, '']] as $name => [$who, $query]) {
        $this->flushSession();
        $html = $this->actingAs($who)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/activity'.$query)->assertOk()->getContent();
        expect($html)->toContain(__($name === 'activity-noperm' ? 'admin.activity.noperm_title' : 'admin.activity.title'));
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // «Tổng quan» with the newest of those rows on its card «Hoạt động gần đây»
    $this->flushSession();
    $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
    expect($html)->toContain('id="tq-h-act"', 'Lê Hoàng Phúc', '«Trình đơn chính»');
    file_put_contents($dir.'/dashboard-activity.html', $html);
    $this->flushSession();
    app(Tenancy::class)->enter(1, fn () => $reader->removeRole('viewer')); // leaves the plan's places to the people below

    // The same log as the platform super-admin, who also gets "Dọn nhật ký" in the tool row.
    $top = User::factory()->withAuthenticatorApp()->create(['name' => 'Trần Thu Hà']);
    app(PlatformAccess::class)->onPlatform(fn () => $top->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $this->flushSession();
    $auditHtml = $this->actingAs($top)->get($platform.'/audit')->assertOk()->getContent();
    file_put_contents($dir.'/audit-cleanup.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $auditHtml));

    // «Giá & bán hàng» on the starting catalog: each tab, then the page with the plan price dialog and
    // the AI pack dialog open (the component, rendered with its dialog open, swapped into the page)
    $this->seed(BillingCatalogSeeder::class);
    foreach (PricingIndex::TABS as $tab) {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.'/pricing'.($tab === 'feats' ? '' : '?tab='.$tab))->assertOk()->getContent();
        file_put_contents($dir.'/pricing-'.$tab.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    $planCode = (string) DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'plan')
        ->whereExists(fn ($q) => $q->from('billing_item_prices')->whereColumn('billing_item_prices.item_id', 'billing_items.id')->where('price_vnd', '>', 0))
        ->orderBy('sort_order')->value('code');
    $packCode = (string) DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'ai_pack')->orderBy('sort_order')->value('code');
    $open = [
        'pricing-dialog-plan' => ['prices', Livewire::actingAs($top)->withQueryParams(['tab' => 'prices'])->test(PricingIndex::class)->call('openPlanPrice', $planCode)],
        'pricing-dialog-addon' => ['addons', Livewire::actingAs($top)->withQueryParams(['tab' => 'addons'])->test(PricingIndex::class)->call('openAddon', $packCode)],
        'pricing-dialog-tiers' => ['feats', Livewire::actingAs($top)->test(PricingIndex::class)->call('openTiers', 'feature.lang')],
        // a price typed below the tier: the row's chip, and the dialog on the tier to put right
        'pricing-dialog-tiers-below' => ['feats', Livewire::actingAs($top)->test(PricingIndex::class)->set('featPrice.feature:lang', '120000')->call('openTiers', 'feature.lang')],
    ];
    // after a call the component is drawn without its snapshot, and without one its dialogs do not open in a browser
    $swapIn = function (string $name, string $base, string $key, Testable $component) use ($dir): void {
        $snapshot = $component->snapshot;
        $drawn = (string) preg_replace('/^\s*<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $component->html(), 1);
        expect($drawn)->toContain('wire:snapshot=');
        $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/'.$base.'.html'), LIBXML_NOERROR);
        $part = HTMLDocument::createFromString('<!doctype html><body>'.$drawn, LIBXML_NOERROR);
        $was = null;
        foreach ($page->getElementsByTagName('div') as $div) {
            if (str_contains((string) $div->getAttribute('wire:snapshot'), '"name":"'.$key.'"')) {
                $was = $div;
                break;
            }
        }
        $now = $part->body?->firstElementChild;
        expect($was)->not->toBeNull()->and($now)->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    };
    foreach ($open as $name => [$tab, $component]) {
        $swapIn($name, 'pricing-'.$tab, 'admin.platform.pricing.index', $component);
    }

    // «Tạo website mới»: ordering not open, the details, the plans, the confirmation, a refusal, a run under way
    // and the order to pay
    $newDb = DB::connection('pgsql_admin');
    $newClosed = $newDb->table('plans')->where('is_active', false)->pluck('id')->all();
    $newOwnerWas = $newDb->table('tenants')->where('id', 1)->value('owner_user_id');
    $newDb->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    $newPage = function (string $name) use ($owner, $dir): void {
        $this->flushSession();
        file_put_contents($dir.'/'.$name.'.html', (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/websites/new')->assertOk()->getContent());
    };
    $newPage('new-website-closed');
    $newDb->table('plans')->whereIn('id', $newClosed)->update(['is_active' => true]);
    $newDb->table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => 'checkout_enabled'], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BSW')->save();
    // two websites whose look can be copied, whatever the preview made so far
    $newOther = $newDb->table('sites')->where('tenant_id', 1)->whereNull('deleted_at')->whereIn('status', ['active', 'paused'])->count() > 1 ? null
        : (int) $newDb->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => 1, 'name' => 'Bảo Sơn Xây dựng', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $newPage('new-website-1');
    expect(substr_count((string) file_get_contents($dir.'/new-website-1.html'), 'Giống website «'))->toBeGreaterThanOrEqual(2);
    if ($newOther !== null) {
        $newDb->table('sites')->where('id', $newOther)->delete();
    }
    $newOrder = new PaidWebsiteOrder(website: (string) Str::ulid(), name: 'Chi nhánh Đà Nẵng', address: 'chi-nhanh-da-nang.'.config('tenancy.primary_base'), order: (string) Str::ulid(),
        code: 'K7M2QX9P', cycle: 'monthly', labels: ['Website doanh nghiệp'], netVnd: 299_000, vatVnd: 29_900, amountVnd: 328_900, expiresAt: now()->addDays(7)->toImmutable(), late: false,
        websiteOpen: true, standing: 'waiting', lateUntil: now()->addDays(14)->toImmutable(), renewable: false, title: 'Mua gói Website doanh nghiệp',
        transfer: new TransferInstructions('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 328_900, 'BSW K7M2QX9P'), qrText: 'x', qrSvg: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><path d="M0 0h3v3H0zM6 0h3v3H6zM0 6h3v3H0z"/></svg>');
    foreach (['new-website-2' => null, 'new-website-2-custom' => null, 'new-website-3' => null, 'new-website-3-custom' => null, 'new-website-refused' => PaidWebsiteRun::FAILED, 'new-website-running' => PaidWebsiteRun::MAKING, 'new-website-pay' => PaidWebsiteRun::DONE] as $name => $state) {
        $starter = Mockery::mock(PaidWebsiteStarter::class);
        $starter->allows('waiting')->andReturnUsing(static fn ($user, ?string $order = null): ?PaidWebsiteOrder => $order === null ? null : $newOrder);
        $newRun = new PaidWebsiteRun((string) Str::ulid(), $state ?? PaidWebsiteRun::WAITING, $newOrder->order, $state === PaidWebsiteRun::FAILED ? PaidWebsiteRefused::ERROR : null);
        $starter->allows('start')->andReturn($newRun);
        $starter->allows('run')->andReturn($newRun);
        $starter->allows('trialRefusal')->with(Mockery::any(), 'chi-nhanh-da-nang.'.config('tenancy.primary_base'))->andReturn(null);
        app()->instance(PaidWebsiteStarter::class, $starter);
        $drawn = app(Tenancy::class)->enter(1, function () use ($owner, $name, $state): Testable {
            $page = Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)->set('name', 'Chi nhánh Đà Nẵng')->call('next');
            // plan.biz without its projects: a reduction, and the tip that leads back to it
            $page = str_ends_with($name, '-custom') ? $page->set('planCode', 'plan.biz')->set('choice.feature:proj', 0)->assertSet('own', true) : $page;
            $page = str_starts_with($name, 'new-website-2') ? $page : $page->call('next')->set('company', true)->set('companyName', 'Công ty TNHH Bảo Sơn')
                ->set('companyTax', '0101234567')->set('companyAddress', 'Số 1 Tràng Tiền, Hà Nội')->set('companyEmail', 'ketoan@baoson.test');

            return $state === null ? $page : $page->call('press');
        });
        $swapIn($name, 'new-website-1', 'admin.websites.create', $drawn);
    }
    // the payment request: twelve lines, a promotion, and long names that wrap, the buyer's too
    $paperLines = array_map(static fn (int $n): array => ['label' => $n === 1 ? 'Website doanh nghiệp nhiều trang, có tin tức, tuyển dụng và danh mục sản phẩm theo từng ngành hàng' : "Tính năng thêm số {$n}", 'amount' => 100_000 * $n], range(1, 12));
    $paperOrder = new PaidWebsiteOrder(website: (string) Str::ulid(), name: 'Công ty Cổ phần Đầu tư Xây dựng và Thương mại Dịch vụ Kỹ thuật Miền Trung, chi nhánh Đà Nẵng', address: null, order: $newOrder->order,
        code: 'K7M2QX9P', cycle: 'monthly', labels: array_column($paperLines, 'label'), netVnd: 7_500_000, vatVnd: 750_000, amountVnd: 8_250_000, expiresAt: now()->addDays(7)->toImmutable(), late: false,
        websiteOpen: false, standing: 'waiting', lateUntil: now()->addDays(14)->toImmutable(), renewable: false, title: 'Mua gói tùy chỉnh',
        transfer: new TransferInstructions('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 8_250_000, 'BSW K7M2QX9P'), qrText: 'x', qrSvg: $newOrder->qrSvg,
        request: new PaymentRequest('Công ty Trách nhiệm hữu hạn Một thành viên Thử Nghiệm Giải pháp Công nghệ và Truyền thông', '0109999999-001', 'Tầng 12, Tòa nhà Thử Nghiệm, số 123 Đường Mẫu Kéo Dài, Phường Ví Dụ, Quận Minh Họa, Thành phố Hồ Chí Minh', now()->toImmutable(), $paperLines, 300_000, 1000,
            ['name' => 'Công ty Trách nhiệm hữu hạn Sản xuất Thương mại và Dịch vụ Xuất nhập khẩu Khách Hàng Thử', 'tax_code' => '0108888888-002', 'address' => 'Lô 45, Đường số 6, Khu công nghiệp Minh Họa mở rộng, Xã Ví Dụ, Huyện Mẫu, Tỉnh Bà Rịa - Vũng Tàu']));
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('waiting')->andReturn($paperOrder);
    app()->instance(PaidWebsiteStarter::class, $starter);
    $swapIn('new-website-print', 'new-website-1', 'admin.websites.create', app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)->call('openSheet')->assertSeeHtml('data-print-sheet')));
    // the free plan: picked, used up, confirmed, and its website made
    foreach (['new-website-2-free' => null, 'new-website-2-free-used' => PaidWebsiteRefused::TRIAL_USED, 'new-website-3-free' => null, 'new-website-free-made' => null] as $name => $off) {
        $starter = Mockery::mock(PaidWebsiteStarter::class);
        $starter->allows('waiting')->andReturn(null);
        $starter->allows('trialRefusal')->with(Mockery::any(), 'chi-nhanh-da-nang.'.config('tenancy.primary_base'))->andReturn($off);
        $newRun = new PaidWebsiteRun((string) Str::ulid(), PaidWebsiteRun::DONE, name: 'Chi nhánh Đà Nẵng', address: 'chi-nhanh-da-nang.'.config('tenancy.primary_base'));
        $starter->allows('start')->andReturn($newRun);
        $starter->allows('run')->andReturn($newRun);
        app()->instance(PaidWebsiteStarter::class, $starter);
        $drawn = app(Tenancy::class)->enter(1, function () use ($owner, $name, $off): Testable {
            $page = Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)->set('name', 'Chi nhánh Đà Nẵng')->call('next');
            $page = $off === null ? $page->set('planCode', 'plan.free') : $page->assertSeeHtml('data-nw-off="trial_used"');
            $page = str_starts_with($name, 'new-website-2') ? $page : $page->call('next')->assertSeeHtml('data-nw-free');

            return $name === 'new-website-free-made' ? $page->call('press')->assertSeeHtml('data-nw-opened') : $page;
        });
        $swapIn($name, 'new-website-1', 'admin.websites.create', $drawn);
    }
    app()->forgetInstance(PaidWebsiteStarter::class);
    // the services under the plans, two of them ticked
    $newServices = app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)
        ->set('name', 'Chi nhánh Đà Nẵng')->call('next')->set('services', ['service.write', 'service.domain'])->assertSee('Dịch vụ thêm'));
    $swapIn('new-website-2-services', 'new-website-1', 'admin.websites.create', $newServices);
    // a member who may not order, with the request to the account owner
    $newMember = blockLibraryUser(1, 'editor');
    $newGate = app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($newMember)->test(NewWebsitePage::class)->assertSeeHtml('data-nw-ask'));
    $swapIn('new-website-gate-ask', 'new-website-1', 'admin.websites.create', $newGate);
    // gone again: a website holds a limited number of people, and later states invite more
    $newDb->table('model_has_roles')->where('model_type', User::class)->where('model_id', $newMember->id)->delete();
    $newDb->table('plans')->whereIn('id', $newClosed)->update(['is_active' => false]);
    $newDb->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['checkout_enabled', TransferAccount::KEY])->delete();
    $newDb->table('tenants')->where('id', 1)->update(['owner_user_id' => $newOwnerWas]);

    // «Xác nhận tiền đã về»: nothing waiting, the queue (due in days, today, late), nothing found, a member who
    // only reads, then what waits for staff, each dialog with its refusals, and what a recorded payment did
    $payments = function (string $name, User $who, string $query = '') use ($platform, $dir): void {
        $this->flushSession();
        $html = $this->actingAs($who)->get($platform.'/payments'.$query)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $payments('payments-empty', $top);
    $payments('payments-review-empty', $top, '?tab=review');
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BSW')->save();
    $service = (int) DB::table('billing_items')->insertGetId(['code' => 'preview.setup', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $orders = [];
    foreach (['P9ZD3KEV' => 11, 'H4TR8WNA' => 7, 'Q2WN6HTA' => 1, 'M3XF7Q2B' => 1, 'K7M2QX9P' => 0] as $code => $days) {
        $orders[$code] = (string) Str::ulid();
        $made = now()->subDays($days)->subMinutes(5);
        DB::transaction(function () use ($service, $orders, $code): void {
            $checkout = (int) DB::table('billing_checkouts')->insertGetId([
                'ulid' => $orders[$code], 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service', 'net_vnd' => 2_400_000, 'vat_vnd' => 240_000,
                'amount_vnd' => 2_640_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(7),
            ]);
            DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'item_id' => $service, 'label' => 'Dịch vụ', 'quantity' => 1,
                'unit_price_vnd' => 2_400_000, 'net_vnd' => 2_400_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
        });
        backdateCheckout($orders[$code], $made, $made->copy()->addDays(7));
    }
    app(CancelCheckout::class)->handle($top, $orders['Q2WN6HTA']);
    app(ConfirmPayment::class)->handle($top, $orders['Q2WN6HTA'], 299_000, 'FT26357M1B', now());
    app(ConfirmPayment::class)->handle($top, $orders['M3XF7Q2B'], 2_700_000, 'FT26357M2C', now());
    $payments('payments', $top);
    $payments('payments-none-found', $top, '?q=2.650.000');
    $payments('payments-closed', $top, '?tab=closed');
    $payments('payments-review', $top, '?tab=review');
    $payments('payments-read-only', $operator);
    $desk = fn (): Testable => Livewire::actingAs($top)->test(PaymentsIndex::class);
    $typed = fn (string $amount, string $reference): Testable => $desk()->call('openRecord', $orders['K7M2QX9P'])
        ->set('receivedAt', now('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'))->set('amount', $amount)->set('reference', $reference)->call('record');
    foreach ([
        'payments-record' => $desk()->call('openRecord', $orders['K7M2QX9P']),
        'payments-record-errors' => $typed('0', 'ghi chú')->assertHasErrors(['amount', 'reference']),
        'payments-record-less' => $typed('2.520.000', 'FT1')->assertSee(__('admin.payments.result_under', ['amount' => '2.640.000 ₫'])),
        'payments-settle' => $desk()->call('openSettle', 'item:'.DB::table('billing_attention_items')->where('kind', 'transfer')->value('ulid'))->set('way', 'dismiss')->call('settle')->assertHasErrors('note'),
        'payments-recorded' => $typed('2.700.000', 'FT2')->assertSet('recording', false),
    ] as $name => $component) {
        $swapIn($name, 'payments', 'admin.platform.payments.index', $component);
    }
    // the other three: money moved to an order of the same customer due exactly that, an excess, invoice details refused
    $orders['R5KT8MWD'] = (string) Str::ulid();
    DB::transaction(function () use ($service, $orders): void {
        $checkout = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $orders['R5KT8MWD'], 'code' => 'R5KT8MWD', 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service', 'net_vnd' => 271_818, 'vat_vnd' => 27_182,
            'amount_vnd' => 299_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(5),
        ]);
        DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'item_id' => $service, 'label' => 'Dịch vụ', 'quantity' => 1,
            'unit_price_vnd' => 271_818, 'net_vnd' => 271_818, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
    });
    $waits = fn (string $kind): string => 'item:'.DB::table('billing_attention_items')->where('kind', $kind)->whereNull('resolved_at')->value('ulid');
    foreach ([
        'payments-move' => $desk()->call('openSettle', $waits('transfer'))->set('way', 'move')->call('settle')->assertHasErrors('receivedAt'),
        'payments-overpaid' => $desk()->call('openSettle', 'order:'.$orders['M3XF7Q2B'])->assertSee(__('admin.payments.over_only')),
        'payments-buyer' => $desk()->call('openBuyer', $waits('buyer_details'))->set('buyer.buyer_kind', 'company')->set('buyer.tax_code', '010123456')->call('saveBuyer')->assertHasErrors('buyer.tax_code'),
    ] as $name => $component) {
        $swapIn($name, 'payments', 'admin.platform.payments.index', $component);
    }

    // the tab «Hóa đơn»: nothing waiting, then an original, one that failed, an adjustment that may be issued and one
    // that waits its turn; the two dialogs with their refusals, and what recording one did
    DB::connection('pgsql_admin')->statement('truncate einvoices cascade');
    $payments('payments-invoices-empty', $top, '?tab=invoices');
    $invoice = function (string $code, int $hours, array $more = [], string $buyer = 'Công ty TNHH An Vinh'): string {
        DB::table('einvoices')->insert($more + [
            'ulid' => $ulid = (string) Str::ulid(), 'checkout_id' => DB::table('billing_checkouts')->where('code', $code)->value('id'), 'kind' => 'original', 'provider' => 'bkav',
            'status' => 'requested', 'created_at' => now()->subHours($hours),
            'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => $buyer, 'invoice_email' => 'ketoan@preview.test'], JSON_UNESCAPED_UNICODE),
        ]);

        return $ulid;
    };
    foreach (['C8VJ4MRT', 'T6PW2KXN', 'Y9HD5ZBA', 'Q5RB8MZH'] as $code) {
        $order = DB::transaction(function () use ($service, $code): int {
            $checkout = (int) DB::table('billing_checkouts')->insertGetId(['ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
                'net_vnd' => 2_400_000, 'vat_vnd' => 240_000, 'amount_vnd' => 2_640_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(7)]);
            DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'item_id' => $service, 'label' => 'Dịch vụ', 'quantity' => 1,
                'unit_price_vnd' => 2_400_000, 'net_vnd' => 2_400_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);

            return $checkout;
        });
        DB::update("update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?", ['FT'.$code, $order]);
    }
    $issued = $invoice('C8VJ4MRT', 0);
    app(RecordInvoiceIssued::class)->handle($top, $issued, '1C26TBS', 1234, CarbonImmutable::now());
    $of = ['kind' => 'adjustment', 'replaces_id' => DB::table('einvoices')->where('ulid', $issued)->value('id')];
    $waiting = $invoice('T6PW2KXN', 49);
    DB::table('einvoices')->where('ulid', $invoice('Y9HD5ZBA', 26, buyer: 'Nguyễn Minh Thư'))->update(['status' => 'failed']);
    $adjusted = $invoice('C8VJ4MRT', 0, [...$of, 'adjust_net_vnd' => 100_000, 'adjust_vat_vnd' => 10_000]);
    $invoice('C8VJ4MRT', 0, [...$of, 'adjust_net_vnd' => -100_000, 'adjust_vat_vnd' => -10_000]);
    $payments('payments-invoices', $top, '?tab=invoices');
    $payments('payments-invoices-read-only', $operator, '?tab=invoices');
    $payments('payments-invoices-issued', $top, '?tab=invoices&group=issued');
    $payments('payments-invoices-withdrawn-empty', $top, '?tab=invoices&group=withdrawn');
    $queue = fn (): Testable => Livewire::actingAs($top)->test(PaymentsInvoices::class);
    $entered = fn (string $series, string $at): Testable => $queue()->call('openIssue', $waiting)->set('series', $series)->set('number', '00001301')
        ->set('issuedAt', $at)->set('lookupUrl', $series === '1C26TBS' ? '' : 'http://tracuu.bkav.test')->call('record');
    // the dialogs of an issued invoice: one with no lookup value, no adjustment and no replacement yet
    $plain = $invoice('Q5RB8MZH', 30, buyer: 'Nguyễn Minh Thư');
    app(RecordInvoiceIssued::class)->handle($top, $plain, '1C26TBS', 1233, CarbonImmutable::now());
    // the buyer of the invoice that waits is changed by someone else while its number is being entered
    $changed = function () use ($queue, $waiting): Testable {
        $open = $queue()->call('openIssue', $waiting)->set('series', '1C26TBS')->set('number', '00001301')->set('issuedAt', now('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'));
        $queue()->call('openBuyer', $waiting)->set('buyer.buyer_kind', 'company')->set('buyer.buyer_name', 'Công ty Cổ phần Cơ khí Chính xác Hải Long')->set('buyer.tax_code', '0101234567')
            ->set('buyer.address', 'Số 8 Lê Văn Lương, Thanh Xuân, Hà Nội')->set('buyer.invoice_email', 'ketoan@preview.test')->call('saveBuyer')->assertHasNoErrors();

        return $open->call('record')->assertSet('failure.reason', 'changed');
    };
    $row = fn (string $open): Testable => $queue()->set('group', PaymentsInvoices::ISSUED)->call($open, $plain);
    foreach ([
        'payments-invoices-issue' => $queue()->call('openIssue', $adjusted)->assertSet('issuing', true),
        'payments-invoices-issue-errors' => $entered('1C26 TBS-XYZ12345', now('Asia/Ho_Chi_Minh')->addHour()->format('Y-m-d\TH:i'))->assertHasErrors(['series', 'issuedAt', 'lookupUrl']),
        'payments-invoices-withdraw' => $queue()->call('openWithdraw', $adjusted)->call('withdraw')->assertHasErrors('reason'),
        'payments-invoices-not-found' => $queue()->set('group', PaymentsInvoices::ISSUED)->set('search', '00009999')->assertSee(__('admin.payments.inv_search_clear')),
        'payments-invoices-fill' => $row('openFill')->call('fillLookup')->assertSet('failure.reason', 'nothing_to_fill'),
        'payments-invoices-correct' => $row('openCorrect')->call('correct')->assertSet('failure.reason', 'nothing_to_correct'),
        'payments-invoices-adjust' => $row('openAdjust')->set('direction', 'up')->set('net', '100.000')->call('adjust')->assertHasErrors('vat'),
        'payments-invoices-replace' => $row('openReplace')->assertSet('replacing', true),
        'payments-invoices-buyer' => $queue()->call('openBuyer', $waiting)->set('buyer.buyer_kind', 'company')->set('buyer.tax_code', '010123456')->call('saveBuyer')->assertHasErrors('buyer.tax_code'),
        'payments-invoices-issue-buyer-changed' => $changed(),
        'payments-invoices-recorded' => $entered('1C26TBS', now('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'))->assertSet('issuing', false),
    ] as $name => $component) {
        $swapIn($name, 'payments-invoices', 'admin.platform.payments.invoices', $component);
    }
    // read as a page of its own: the menu of its row can be opened in the picture
    $queue()->call('openWithdraw', $adjusted)->set('reason', 'Nhập nhầm, trùng với yêu cầu tăng trước đó.')->call('withdraw')->assertSet('withdrawing', false);
    $payments('payments-invoices-withdrawn', $top, '?tab=invoices&group=withdrawn');

    // «Khuyến mại»: the list, one waiting for this super admin above the ceiling, one running (its «Dừng» dialog is in
    // the page, with a use), and the form for chosen customers with a search open and its fields refused, swapped into its page
    $seller = User::factory()->withAuthenticatorApp()->create(['name' => 'Phạm Quốc Bảo']);
    app(PlatformAccess::class)->onPlatform(fn () => $seller->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::connection('pgsql_admin')->table('billing_accounts')->insertOrIgnore([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => trim((string) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid')),
        'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@preview.test',
    ]);
    if (DB::table('billing_items')->where('code', 'service.preview')->doesntExist()) {
        $service = (int) DB::table('billing_items')->insertGetId(['code' => 'service.preview', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
        DB::table('billing_item_prices')->insert(['item_id' => $service, 'effective_from' => now(), 'price_vnd' => 2_580_000]);
        DB::table('billing_item_translations')->insert(['item_id' => $service, 'locale' => 'vi', 'name' => 'Chuyển và tối ưu website cũ', 'status' => 'source']);
    }
    $promotions = [];
    foreach (['pending' => ['TET60', 6_000, Promotion::EVERYONE], 'running' => ['CHAOHE', 1_000, Promotion::ACCOUNTS], 'form' => ['NHAPTHU', 1_000, Promotion::ACCOUNTS]] as $state => [$code, $percent, $audience]) {
        $promotions[$state] = app(SavePromotion::class)->handle($seller, null, PromotionTerms::from('Chương trình '.$code, $audience, now()->subDay(),
            maxUses: 200, budgetVnd: 30_000_000, code: $code, benefits: [['item' => null, 'percent_bp' => $percent], ...($state === 'running' ? [['item' => 'service.preview', 'percent_bp' => 2_000]] : [])]));
        if ($audience === Promotion::ACCOUNTS) {
            app(AddPromotionAccounts::class)->handle($seller, $promotions[$state], [trim((string) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid'))]);
        }
        if ($state !== 'form') {
            app(SubmitPromotion::class)->handle($seller, $promotions[$state], Promotion::query()->where('ulid', $promotions[$state])->firstOrFail()->updated_at);
        }
    }
    app(OpenCheckout::class)->services($seller, trim((string) DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->orderBy('id')->value('ulid')),
        ['service.preview' => 1], null, 'https://a.test/admin/thanh-toan', promotionCode: 'CHAOHE');
    foreach (['promotions' => '', 'promotions-nomatch' => '?q=khong-co-ai', 'promotions-pending' => '/'.$promotions['pending'], 'promotions-running' => '/'.$promotions['running'], 'promotions-form' => '/'.$promotions['form'].'/edit'] as $name => $path) {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.'/promotions'.$path)->assertOk()->getContent();
        expect($html)->toContain(...match ($name) {
            'promotions' => ['TET60', 'CHAOHE', 'NHAPTHU'], 'promotions-nomatch' => [e(__('admin.promo_clear_search'))], 'promotions-pending' => ['id="km-basis"', e(__('admin.promo_approve'))],
            'promotions-running' => ['aria-modal="true"', 'id="km-customers-h"', 'id="km-uses-h"', e(__('admin.promo_order_unpaid'))], default => ['id="km-b0-i"', 'id="km-customer-search"'],
        });
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    $form = Livewire::actingAs($top)->test(PromotionForm::class, ['promotion' => $promotions['form']])
        ->set('name', '')->set('benefits.0.value', '')->call('addBenefit')->set('customerSearch', 'khong-co-ai')->call('submit');
    $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/promotions-form.html'), LIBXML_NOERROR);
    $was = $page->getElementById('km-name')?->closest('[wire\\:snapshot]');
    $now = HTMLDocument::createFromString('<!doctype html><body>'.$form->html(), LIBXML_NOERROR)->body?->firstElementChild;
    expect($was)->not->toBeNull()->and($now)->not->toBeNull();
    $was?->replaceWith($page->importNode($now, true));
    $html = (string) $page->saveHtml();
    expect($html)->toContain('id="km-name-e"', 'aria-describedby="km-b1-e"', e(__('admin.promo_customer_none')));
    file_put_contents($dir.'/promotions-form-errors.html', $html);

    // «Điều phối AI»: no provider yet, then the starting catalog with a month of cost (the shared connection's,
    // a provider's and what the split cannot place): each tab, and figures that did not load
    $aiConsoleWipe = fn () => DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_eval_runs, ai_task_routes, ai_model_prices, ai_model_channels, ai_models, ai_provider_keys, ai_providers restart identity cascade');
    $aiConsoleShot = function (string $name, string $tab, string $expect) use ($dir, $platform, $top): void {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.'/ai'.($tab === AiConsoleAccess::OVERVIEW ? '' : '?tab='.$tab))->assertOk()->getContent();
        expect($html)->toContain(e(__($expect)));
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $aiConsoleWipe();
    $aiConsoleShot('ai-console-empty', AiConsoleAccess::OVERVIEW, 'admin.aic.empty_title');
    $this->seed(AiCatalogSeeder::class);
    $aiConsoleChannel = AiModelChannel::query()->where('model_ref', 'claude-haiku-4-5-20251001')->sole();
    foreach ([$aiConsoleChannel->model_id, AiModelChannel::query()->where('model_ref', 'gemini-3.6-flash')->sole()->model_id] as $i => $modelId) {
        AiTaskRoute::query()->create(['task' => 'translate', 'position' => $i + 1, 'model_id' => $modelId, 'params' => ['max_tokens' => 1000]]);
    }
    $aiConsoleMonth = CarbonImmutable::now(AiQuotaBook::TIMEZONE)->startOfMonth()->toDateString();
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->insert(['tenant_id' => 1, 'period' => $aiConsoleMonth, 'cost_micro_usd' => 2_000_000, 'calls' => 3, 'created_at' => now(), 'updated_at' => now()]);
    foreach ([[AiQuotaBook::ENV_CHANNEL, 'translate', 1_200_000], [$aiConsoleChannel->id, 'seo_pair', 300_000]] as [$channelId, $task, $micro]) {
        DB::connection('pgsql_admin')->table('ai_usage_daily')->insert(['day' => $aiConsoleMonth, 'channel_id' => $channelId, 'task' => $task, 'stripe' => 0, 'calls' => 1, 'cost_micro_usd' => $micro]);
    }
    $aiConsoleShot('ai-console', AiConsoleAccess::OVERVIEW, 'admin.aic.split_rest');
    $aiConsoleShot('ai-console-providers', AiConsoleAccess::PROVIDERS, 'admin.aic.keys_note');
    // the dialog open on a provider that runs without its commitments, then the question before a pause
    $aiConsoleProvider = $aiConsoleChannel->provider;
    $aiConsoleDraft = [
        'pvOpen' => true, 'pvUlid' => $aiConsoleProvider->ulid, 'pvName' => $aiConsoleProvider->name, 'pvOrg' => '',
        'pvSeen' => ['name' => $aiConsoleProvider->name, 'no_training' => false, 'dpa' => false, 'status' => 'active', 'base_url' => null, 'keys' => []],
        'pvKeys' => [
            ['ulid' => str_repeat('A', 26), 'label' => 'Website — khách đang chờ', 'last4' => 'a1f3', 'on' => true, 'added' => false, 'checked' => true],
            ['ulid' => str_repeat('B', 26), 'label' => 'Khoá cũ', 'last4' => '71dd', 'on' => false, 'added' => false, 'checked' => false],
        ],
    ];
    $aiConsoleStates = [
        'ai-console-provider-edit' => $aiConsoleDraft,
        'ai-console-provider-first-key' => ['pvKeys' => [], 'pvServerKey' => true] + $aiConsoleDraft,
        'ai-console-provider-pause' => ['pauseOpen' => true, 'pauseUlid' => $aiConsoleProvider->ulid, 'pauseName' => $aiConsoleProvider->name, 'pauseJobs' => ['translate', 'post']],
        'ai-console-provider-undo' => ['toast' => __('admin.aic.pv_paused_toast', ['name' => $aiConsoleProvider->name]), 'toastSeq' => 1, 'undo' => []],
    ];
    foreach ($aiConsoleStates as $name => $state) {
        $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/ai-console-providers.html'), LIBXML_NOERROR);
        $now = HTMLDocument::createFromString('<!doctype html><body>'.Livewire::withQueryParams(['tab' => AiConsoleAccess::PROVIDERS])->actingAs($top)->test(AiConsoleIndex::class, $state)->html(), LIBXML_NOERROR)->body?->firstElementChild;
        $was = null;
        foreach ($page->getElementsByTagName('div') as $div) {
            if (str_contains((string) $div->getAttribute('wire:snapshot'), '"name":"admin.platform.ai.index"')) {
                $was = $div;
                break;
            }
        }
        expect($was)->not->toBeNull()->and($now?->querySelector('#ai-p-name'))->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    }
    $aiConsoleShot('ai-console-models', AiConsoleAccess::MODELS, 'admin.aic.price_note');
    $aiConsoleShot('ai-console-routes', AiConsoleAccess::ROUTES, 'admin.aic.no_eval');
    $aiConsoleShot('ai-console-log-empty', AiConsoleAccess::LOG, 'admin.aic.log_none');
    DB::connection('pgsql_admin')->statement('select public.ai_usage_months_ensure()');
    foreach (['ok', 'fallback', 'failed', 'refused', 'skipped', ...array_fill(0, 18, 'ok')] as $i => $status) {
        DB::connection('pgsql_admin')->table('ai_usage_events')->insert([
            'ulid' => str_pad((string) $i, 26, '0', STR_PAD_LEFT), 'site_id' => 1, 'tenant_id' => 1, 'request_ulid' => str_pad((string) $i, 26, '0', STR_PAD_LEFT),
            'attempt' => 1, 'task' => $i % 2 === 0 ? 'translate' : 'image_generate', 'channel_id' => $i % 3 === 0 ? 0 : $aiConsoleChannel->id, 'status' => $status,
            'book' => $i % 2 === 0 ? 'words' : 'images', 'units_charged' => $status === 'ok' ? 2 : 0, 'cost_micro_usd' => 6_200, 'latency_ms' => 2_100, 'created_at' => now()->subSeconds($i),
        ]);
    }
    $aiConsoleShot('ai-console-log', AiConsoleAccess::LOG, 'admin.aic.log_cost');
    $aiConsoleFails = true;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$aiConsoleFails): void {
        if ($aiConsoleFails && str_contains($query, 'ai_usage_monthly')) {
            throw new QueryException('pgsql', $query, $bindings, new PDOException('server closed the connection'));
        }
    });
    $aiConsoleShot('ai-console-error', AiConsoleAccess::OVERVIEW, 'admin.aic.error_title');
    $aiConsoleFails = false;
    $aiConsoleWipe();

    // «Nhân sự vận hành»: only yourself, then with people and invitations, nobody matching, what another
    // operator reads, each dialog and the undo message; then the invitation page's roads
    $people = DB::connection('pgsql_admin')->table('model_has_roles')->where('site_id', PermissionRegistry::PLATFORM_TEAM_ID)->where('model_id', '<>', $top->id);
    $kept = (clone $people)->get()->map(fn ($row): array => (array) $row)->all();
    $people->delete();
    app(PlatformAccess::class)->forgetMemo();
    $staffShot = function (string $name, User $as, string $path = '/staff') use ($dir, $platform): void {
        $this->flushSession();
        $html = $this->actingAs($as)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $staffShot('staff-alone', $top);
    DB::connection('pgsql_admin')->table('model_has_roles')->insert($kept);
    foreach ([['Lê Hoàng Nam', 'nam.le', 'support'], ['Đỗ Thị Kim Oanh', 'oanh.do', 'billing'], ['Nguyễn Trần Bảo Khánh Phương Linh', 'nguyen.tran.bao.khanh.phuong.linh', 'support']] as [$name, $box, $role]) {
        $person = User::factory()->withAuthenticatorApp()->create(['name' => $name, 'email' => $box.'@preview.test']);
        app(PlatformStaffRoster::class)->setRole($person, $role);
    }
    app(PlatformAccess::class)->forgetMemo();
    $staffInvite = fn (string $email, string $role) => app(InvitePlatformStaff::class)->handle($top, $email, $role, null);
    $late = $staffInvite('minh.dinh@preview.test', 'billing')->invitation;
    DB::connection('pgsql_admin')->table('platform_invitations')->where('id', $late->id)->update(['expires_at' => now()->subDay()]);
    $toNew = $staffInvite('nhung.vo@preview.test', 'support');
    $staffShot('staff', $top);
    $staffShot('staff-nomatch', $top, '/staff?q=khong-co-ai');
    $staffShot('staff-noperm', $person);
    // drawn from their first state, which keeps the page's component data (a later call's answer leaves it out)
    $staffOpen = fn (array $state = []) => Livewire::actingAs($top)->test(PlatformStaffIndex::class, $state);
    $about = ['target' => $person->ulid, 'targetName' => $person->name, 'targetRole' => 'support'];
    $staffDialogs = [
        'staff-dialog-invite' => $staffOpen(['inviteOpen' => true]),
        'staff-dialog-invite-error' => $staffOpen()->call('openInvite')->set('inviteEmail', 'nhung'),
        'staff-dialog-group' => $staffOpen([...$about, 'groupOpen' => true, 'newRole' => 'billing']),
        'staff-dialog-remove' => $staffOpen([...$about, 'removeOpen' => true]),
        'staff-toast-undo' => $staffOpen(['toast' => __('staff.moved_toast', ['name' => $person->name, 'group' => __('rbac.role.billing')]), 'toastSeq' => 1, 'undoTarget' => $person->ulid]),
    ];
    foreach ($staffDialogs as $name => $component) {
        $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/staff.html'), LIBXML_NOERROR);
        $now = HTMLDocument::createFromString('<!doctype html><body>'.$component->html(), LIBXML_NOERROR)->body?->firstElementChild;
        $was = null;
        foreach ($page->getElementsByTagName('div') as $div) {
            if (str_contains((string) $div->getAttribute('wire:snapshot'), '"name":"admin.platform.staff.index"')) {
                $was = $div;
                break;
            }
        }
        expect($was)->not->toBeNull()->and($now)->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    }
    $acceptShot = function (string $name, string $token, ?User $as) use ($dir, $platform): void {
        $this->flushSession();
        $as === null ? auth()->logout() : $this->actingAs($as);
        $html = $this->get(PlatformStaffInvitationMail::url($token))->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $acceptShot('staff-accept-create', $toNew->token, null);
    $acceptShot('staff-accept-wrong-account', $toNew->token, $top);
    $acceptShot('staff-accept-closed', str_repeat('x', 64), null);
    $known = User::factory()->create(['name' => 'Phạm Văn Toàn', 'email' => 'toan.pham@preview.test']);
    $toKnown = $staffInvite($known->email, 'billing');
    $acceptShot('staff-accept-join-signed-out', $toKnown->token, null);
    $acceptShot('staff-accept-join', $toKnown->token, $known);
    expect(file_get_contents($dir.'/staff.html'))->toContain('nhung.vo@preview.test', e(__('staff.status_expired')), e(__('staff.lock_self_change')))
        ->and(file_get_contents($dir.'/staff-alone.html'))->toContain(e(__('staff.alone_title')))
        ->and(file_get_contents($dir.'/staff-toast-undo.html'))->toContain('undoGroup')
        ->and(file_get_contents($dir.'/staff-accept-join.html'))->toContain(e(__('staff.accept_join')));

    // «Website nền tảng»: the list, one website's overview, its «Tên miền» tab (the console's domain screen inside it)
    // and its «Tính năng» tab
    $siteUlid = trim((string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('ulid'));
    foreach (['sites' => '/sites', 'site-detail' => '/sites/'.$siteUlid, 'site-domains' => '/sites/'.$siteUlid.'?tab=ten-mien', 'site-features' => '/sites/'.$siteUlid.'?tab=tinh-nang'] as $name => $path) {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    // «Ghi đè “…”» open on a limit after a save with a lower value and no reason: the warning that what is
    // there stays, and the reason's error, put in place of the tab on its page (it opens from the browser)
    $this->flushSession();
    $override = Livewire::actingAs($top)->test(SiteFeaturesTab::class, ['ulid' => $siteUlid])
        ->call('edit', 'locales.max')->set('value', '1')->call('save')->assertSet('tried', true);
    $featuresPage = (string) file_get_contents($dir.'/site-features.html');
    expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*platform\.sites\.features/', $featuresPage, $found, PREG_OFFSET_CAPTURE))->toBe(1);
    $from = $found[0][1];
    preg_match_all('~<div\b|</div>~', $featuresPage, $tags, PREG_OFFSET_CAPTURE, $from);
    $depth = 0;
    $to = null;
    foreach ($tags[0] as [$tag, $at]) {
        $depth += $tag === '</div>' ? -1 : 1;
        if ($depth === 0) {
            $to = $at + 6;
            break;
        }
    }
    expect($to)->not->toBeNull();
    // and «Hoàn tác» that could not put the value back: the error message, which stays until it is closed
    $this->flushSession();
    $refused = Livewire::actingAs($top)->test(SiteFeaturesTab::class, [
        'ulid' => $siteUlid,
        'undo' => ['key' => 'locales.max', 'value' => true, 'was' => ['reason' => null, 'by' => null, 'at' => '2026-12-01T03:00:00+00:00']],
    ])->call('undoClear')->assertSet('toastTone', 'error');
    // a tested component's markup with its state put back, so it boots in the browser as it stands
    $withState = function ($component): string {
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($component);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $component->html(), 1);
        expect($root)->toContain('wire:snapshot=');

        return $root;
    };
    foreach (['site-features-edit' => $override, 'site-features-undo-refused' => $refused] as $name => $component) {
        $root = $withState($component);
        file_put_contents($dir.'/'.$name.'.html', substr($featuresPage, 0, $from).$root.substr($featuresPage, (int) $to));
    }
    // «Kết nối Claude Code (MCP)» of the website: its card, and its dialog on the list, on the question before one is
    // stopped, and without a connection
    $admin = DB::connection('pgsql_admin');
    $this->flushSession();
    $connections = fn () => Livewire::actingAs($top)->test(ConnectionsDialog::class, ['ulid' => $siteUlid, 'name' => 'Website'])->call('open')->assertSet('list', 'ready');
    $dialogs = ['site-connections-none' => $withState($connections()->assertSet('rows', []))];
    $applications = [];
    try {
        foreach ([[], ['last_used_at' => now()->subHour()], ['last_used_at' => now()->subDays(2)], ['revoked_at' => now()->subDay(), 'revoked_by_id' => $top->id]] as $n => $grant) {
            $applications[] = $application = (string) str()->uuid7();
            $admin->table('oauth_clients')->insert(['id' => $application, 'name' => 'Claude Code', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => isset($grant['revoked_at'])]);
            $admin->table('oauth_access_tokens')->insert(['id' => str()->random(80), 'user_id' => $top->id, 'client_id' => $application, 'revoked' => isset($grant['revoked_at']), 'expires_at' => $n === 2 ? now()->subDay() : now()->addHour()]);
            $admin->table('mcp_grants')->insert(['ulid' => (string) str()->ulid(), 'site_id' => 1, 'user_id' => $top->id, 'oauth_client_id' => $application, 'scopes' => '{mcp:read,mcp:import,mcp:redirects}', 'created_at' => now()->subDays(3), ...$grant]);
        }
        $connected = str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, (string) $this->actingAs($top)->get($platform.'/sites/'.$siteUlid)->assertOk()->assertSee(trans_choice('admin.psites.mc_count', 2))->getContent());
        $dialogs['site-connections'] = $withState($listed = $connections()->assertSee(__('admin.psites.mc_expired')));
        $dialogs['site-connections-ask'] = $withState($listed->call('ask', $listed->get('rows')[0]['ulid'])->assertSee(__('admin.psites.mc_ask_title')));
        foreach ($dialogs as $name => $open) {
            file_put_contents($dir.'/'.$name.'.html', str_replace('</body>', $open.'</body>', $connected));
        }
    } finally {
        $admin->table('mcp_grants')->whereIn('oauth_client_id', $applications)->delete();
        $admin->table('oauth_clients')->whereIn('id', $applications)->delete();
    }

    // A paused free trial: its group of the list, its page (since when and why), and «Mở lại» open on that page:
    // ready, after a try that failed, and refused because another trial of the customer takes the place
    $admin = DB::connection('pgsql_admin');
    $siteWas = $admin->table('sites')->where('id', 1)->first(['tenant_id', 'plan_id', 'last_admin_seen_at']);
    $ownerWas = $admin->table('tenants')->where('id', $siteWas->tenant_id)->value('owner_user_id');
    $freePlan = (int) $admin->table('plans')->insertGetId(['key' => 'preview-paused', 'name' => 'Dùng thử', 'is_active' => false, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 1)->update(['status' => 'paused', 'plan_id' => $freePlan, 'last_admin_seen_at' => now()->subDays(63)]);
    $pausedOn = AuditLog::query()->create(['action' => PauseIdleTrialSites::AUDIT, 'actor_label' => 'console', 'site_id' => 1, 'meta' => ['days' => 60]]);
    $trialKeys = config('billing.trial_claim_keys');
    $trialSibling = 0;
    // a deleted website seen earlier, so the page names this one's last visit
    $seenEarlier = (int) $admin->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => $siteWas->tenant_id, 'name' => 'Website đã xoá', 'status' => 'archived', 'last_admin_seen_at' => now()->subDays(90), 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    try {
        foreach (['sites-paused' => '/sites?status=paused', 'site-detail-paused' => '/sites/'.$siteUlid] as $name => $path) {
            $this->flushSession();
            $html = (string) $this->actingAs($top)->get($platform.$path)->assertOk()->assertSee(__('admin.psites.reopen'))->getContent();
            file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
        }
        $pausedHtml = (string) file_get_contents($dir.'/site-detail-paused.html');
        $this->flushSession();
        $admin->table('tenants')->where('id', $siteWas->tenant_id)->update(['owner_user_id' => $top->id]);
        config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => 'short'], 'previous' => ['version' => 0, 'key' => '']]]);
        $opened = fn () => Livewire::actingAs($top)->test(ReopenDialog::class)->call('open', $siteUlid)->assertSet('isOpen', true);
        $reopens = ['site-reopen' => $withState($opened()->assertSet('failure', ''))];
        $reopens['site-reopen-failed'] = $withState($opened()->set('reason', 'Khách gọi nhờ mở lại để sửa tiếp')->call('submit')->assertSet('failure', 'failed'));
        $trialSibling = (int) $admin->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => $siteWas->tenant_id, 'plan_id' => $freePlan, 'name' => 'Website dùng thử khác', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $reopens['site-reopen-blocked'] = $withState($opened()->assertSet('blocked', 'over_limit'));
        foreach ($reopens as $name => $open) {
            file_put_contents($dir.'/'.$name.'.html', str_replace('</body>', $open.'</body>', $pausedHtml));
        }
    } finally {
        config(['billing.trial_claim_keys' => $trialKeys]);
        $admin->table('sites')->whereIn('id', [$trialSibling, $seenEarlier])->delete();
        $admin->table('tenants')->where('id', $siteWas->tenant_id)->update(['owner_user_id' => $ownerWas]);
        $admin->table('sites')->where('id', 1)->update(['status' => 'active', 'plan_id' => $siteWas->plan_id, 'last_admin_seen_at' => $siteWas->last_admin_seen_at]);
        $admin->table('plans')->where('id', $freePlan)->delete();
        $admin->table('audit_logs')->where('id', $pausedOn->id)->delete();
    }

    // «Đăng nhập hỗ trợ» open on the list (it opens from the browser, never from a URL): ready,
    // back from the website with what went wrong, and locked while the website is paused
    $sitesHtml = (string) file_get_contents($dir.'/sites.html');
    $this->flushSession();
    $ready = Livewire::actingAs($top)->test(StartDialog::class)->call('open', $siteUlid)->assertSet('lock', '');
    expect($ready->get('members'))->not->toBeEmpty();
    $firstMember = (string) $ready->get('member');
    session()->put(StartDialog::PENDING, ['site' => $siteUlid, 'member' => $firstMember, 'reason' => 'Khách nhờ sửa menu chính', 'minutes' => 30, 'until' => now()->addMinutes(5)->getTimestamp()]);
    session()->flash(StartDialog::BACK, 'link_invalid');
    $back = Livewire::actingAs($top)->test(StartDialog::class)->assertSet('failure', 'link_invalid');
    $this->flushSession();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    $locked = Livewire::actingAs($top)->test(StartDialog::class)->call('open', $siteUlid)->assertSet('lock', 'site_inactive');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    foreach (['support-start' => $ready->html(), 'support-start-back' => $back->html(), 'support-start-locked' => $locked->html()] as $name => $open) {
        file_put_contents($dir.'/'.$name.'.html', str_replace('</body>', $open.'</body>', $sitesHtml));
    }

    // «Tạo website mới»: the first step as it opens; then, the wizard's part rendered in each later state and put in
    // place of the first step's part on that page (its steps are answers kept in the component, not URLs): a new
    // customer with its errors, the name and address, the review, the website made, and the screen of a member
    // who may only look
    // the starting catalog's plans are not on sale yet: on sale here, so a new customer has plans to start on
    $unsold = DB::connection('pgsql_admin')->table('plans')->where('is_active', false)->pluck('id')->all();
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $unsold)->update(['is_active' => true]);
    $this->flushSession();
    $wizardHtml = $this->actingAs($top)->get($platform.'/sites/new')->assertOk()->getContent();
    file_put_contents($dir.'/site-create.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $wizardHtml));
    $wizardPage = (string) file_get_contents($dir.'/site-create.html');
    expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*platform\.sites\.create/', $wizardPage, $found, PREG_OFFSET_CAPTURE))->toBe(1);
    $from = $found[0][1];
    preg_match_all('~<div\b|</div>~', $wizardPage, $tags, PREG_OFFSET_CAPTURE, $from);
    $depth = 0;
    $to = null;
    foreach ($tags[0] as [$tag, $at]) {
        $depth += $tag === '</div>' ? -1 : 1;
        if ($depth === 0) {
            $to = $at + 6;
            break;
        }
    }
    expect($to)->not->toBeNull();
    $customerUlid = (string) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid');
    $wizardStates = [
        'site-create-new' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickMode', 'new')->call('next')->assertSet('step', 1),
        'site-create-name' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickCustomer', $customerUlid)
            ->set('step', 3)->set('name', 'Nha khoa Tâm Đức')->assertSet('sub', 'nha-khoa-tam-duc'),
        'site-create-review' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')
            ->set('newPhone', '0901 234 567')->set('name', 'Nha khoa Tâm Đức')->set('email', 'chu.website@tamduc.vn')->set('ownerName', 'Nguyễn Văn Đức')->set('step', 6),
        'site-create-done' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')
            ->set('name', 'Nha khoa Tâm Đức')->set('email', 'chu.website@tamduc.vn')->set('step', 6)->call('createSite')->assertSet('done.host', 'nha-khoa-tam-duc.'.config('tenancy.primary_base')),
    ];
    foreach ($wizardStates as $name => $make) {
        $this->flushSession();
        $state = $make();
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($state);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $state->html(), 1);
        expect($root)->toContain('wire:snapshot=');
        file_put_contents($dir.'/'.$name.'.html', substr($wizardPage, 0, $from).$root.substr($wizardPage, (int) $to));
    }
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $unsold)->update(['is_active' => false]);

    // «Đăng nhập nhanh»: the platform's face with Google connected and Facebook not yet (its policy
    // addresses configured), then a website's face on the same shared apps.
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef'),
        'oauth.legal.privacy_url' => 'https://baoson.net/chinh-sach-bao-mat', 'oauth.legal.terms_url' => 'https://baoson.net/dieu-khoan']);
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => '812734-abcxyz.apps.googleusercontent.com',
        'client_secret' => SecretCipher::encrypt('GOCSPX-preview-only'), 'enabled' => true, 'status' => 'ok', 'checked_at' => now()->toIso8601String()]);
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/social')->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.sl.providers_platform')))->not->toContain('GOCSPX-preview-only');
    file_put_contents($dir.'/system-social.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the platform's «Thông tin»
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/general')->assertOk()->getContent();
    expect($html)->toContain('id="platform-sidebar"', 'data-guide-support');
    file_put_contents($dir.'/system-info.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the platform's «Thương hiệu trắng»
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/branding')->assertOk()->getContent();
    expect($html)->toContain('id="platform-sidebar"', 'name="wl-color"');
    file_put_contents($dir.'/branding.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the same page and the others that draw the platform's logo, with a wide and a square one uploaded (drawn
    // here: a mark and the word LOGO); the picture is written into the page, so the preview needs no media host
    foreach (['wide' => [900, 200], 'square' => [400, 400]] as $shape => [$logoWidth, $logoHeight]) {
        $canvas = imagecreatetruecolor($logoWidth, $logoHeight);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        $ink = (int) imagecolorallocate($canvas, 176, 58, 46);
        imagefilledellipse($canvas, intdiv($logoHeight, 2), intdiv($logoHeight, 2), $logoHeight - 20, $logoHeight - 20, $ink);
        $word = imagecreatetruecolor(38, 12);
        imagealphablending($word, false);
        imagefill($word, 0, 0, (int) imagecolorallocatealpha($word, 0, 0, 0, 127));
        imagestring($word, 5, 1, -2, 'LOGO', $shape === 'wide' ? $ink : (int) imagecolorallocate($word, 255, 255, 255));
        $shape === 'wide' ? imagecopyresized($canvas, $word, 230, 20, 0, 0, 640, 170, 38, 12) : imagecopyresized($canvas, $word, 60, 150, 0, 0, 280, 100, 38, 12);
        ob_start();
        imagepng($canvas);
        $png = (string) PlatformLogo::redraw((string) ob_get_clean());
        app(PlatformBrandSettings::class)->save(['logo' => PlatformLogo::key($png)]);
        app()->forgetInstance(PlatformBrand::class);
        $address = e((string) PlatformLogo::url());
        foreach (['branding-logo' => [$platform.'/settings/branding', $top], 'console-logo' => [$platform.'/tenants', $top], 'login-logo' => [$platform.'/login', null], 'error-logo' => [$platform.'/khong-co-trang-nay', null]] as $screen => [$url, $member]) {
            $this->flushSession();
            auth()->forgetGuards();
            $html = (string) ($member === null ? $this->get($url) : $this->actingAs($member)->get($url))->getContent();
            expect($html)->toContain($address);
            file_put_contents($dir.'/'.$screen.'-'.$shape.'.html', str_replace([$platform, $address], ['http://'.ADMIN_PREVIEW_HOST, 'data:image/png;base64,'.base64_encode($png)], $html));
        }
        app(PlatformBrandSettings::class)->save(['logo' => '']);
        app()->forgetInstance(PlatformBrand::class);
    }
    // the console's «Email hệ thống»: the console frame, its own wording
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/email')->assertOk()->getContent();
    expect($html)->toContain('id="platform-sidebar"')->not->toContain('id="admin-sidebar"');
    file_put_contents($dir.'/system-email.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the console's «Tổng quan»: names waiting, failing and stopped beside the system email not set up; nothing
    // to do; a platform with no customer; every part refused by the database
    $admin = DB::connection('pgsql_admin');
    $mailKept = $admin->table('platform_settings')->where('group_name', 'email')->get()->map(fn (object $row): array => (array) $row)->all();
    $overviewShot = function (string $name) use ($dir, $platform, $top): string {
        Cache::forget('admin:overview:domains:v2');
        Cache::forget('admin:overview:near:v2');
        $this->flushSession();
        $html = (string) $this->actingAs($top)->get($platform.'/')->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));

        return $html;
    };
    $admin->table('platform_settings')->where('group_name', 'email')->delete();
    $names = [];
    foreach (['cho-tro.example' => [null, null, 2], 'dang-hong.example' => [40, 3, 40], 'da-ngung.example' => [null, 31, 60]] as $host => [$verified, $failing, $made]) {
        $site = $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $admin->table('tenants')->min('id'), 'code' => 'zv'.str_pad((string) $made, 4, '0'),
            'name' => 'Website '.$host, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $names[] = $site;
        $admin->table('domains')->insert(['site_id' => $site, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => true, 'created_at' => now()->subDays($made), 'updated_at' => now(),
            'verified_at' => $verified === null ? null : now()->subDays($verified), 'failing_since' => $failing === null ? null : now()->subDays($failing)]);
    }
    expect($overviewShot('overview-never-measured'))->toContain('data-ov-group="near-never"');
    foreach ([['media.storage_mb', 1650, 2000], ['locales.max', 4, 5], ['custom_domains.max', 2, 2]] as $i => [$key, $used, $limit]) {
        $admin->table('site_near_limits')->insert(['site_id' => $names[$i], 'feature_key' => $key, 'used' => $used, 'limit_value' => $limit]);
    }
    app(PlatformSettings::class)->put('site_limits', 'measured', ['at' => now()->toIso8601String()]);
    expect($overviewShot('overview'))->toContain('data-ov-group="wait"')->toContain('data-ov-group="broken"')->toContain('data-ov-group="stopped"')->toContain('data-ov-group="near"')->toContain('data-ov-group="mail"');
    // more websites near a limit than one group lists, a very long name among them
    for ($i = 1; $i <= 24; $i++) {
        $site = $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $admin->table('tenants')->min('id'), 'code' => 'zn'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'name' => $i === 24 ? 'Hoàng Long Miền Trung — Thiết bị công nghiệp, vật tư kỹ thuật và dịch vụ bảo trì nhà xưởng' : 'Website '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $names[] = $site;
        $admin->table('site_near_limits')->insert(['site_id' => $site, 'feature_key' => 'media.storage_mb', 'used' => 1600 + 20 * $i, 'limit_value' => 2000]);
    }
    expect($overviewShot('overview-near-many'))->toContain('data-ov-group="near"')->toContain('data-ov-meta')->toContain('Hoàng Long Miền Trung');
    $admin->table('sites')->whereIn('id', $names)->delete();
    $ownNames = $admin->table('domains')->where('kind', 'custom')->get()->map(fn (object $row): array => (array) $row)->all();
    $admin->table('domains')->where('kind', 'custom')->delete();
    app(PlatformSettings::class)->put('email', 'config', ['provider' => 'gmail', 'method' => 'oauth', 'oauth' => ['provider' => 'google', 'refresh_token' => 'preview']]);
    expect($overviewShot('overview-ok'))->toContain(__('admin.overview.all_ok'));
    $admin->table('domains')->insert($ownNames);
    $admin->table('platform_settings')->where('group_name', 'email')->delete();
    $admin->table('platform_settings')->insert($mailKept);
    $admin->table('platform_settings')->where('group_name', 'site_limits')->delete();
    Cache::put('admin:customers:base-counts:v1', ['all' => 0, 'active' => 0, 'suspended' => 0], 30);
    expect($overviewShot('overview-empty'))->toContain(__('admin.overview.empty_title'));
    Cache::forget('admin:customers:base-counts:v1');
    app()->instance(BoundedRead::class, new class extends BoundedRead
    {
        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            throw new QueryException('pgsql', 'select 1', [], new PDOException('stopped'));
        }
    });
    expect($overviewShot('overview-error'))->toContain(__('admin.overview.error_title'));
    app()->forgetInstance(BoundedRead::class);
    Cache::forget('admin:overview:domains:v2');
    Cache::forget('admin:overview:near:v2');
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/social')->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.sl.providers_site')));
    file_put_contents($dir.'/social.html', $html);
    // «Gói & mức dùng»: the plan card and, with an AI provider set up, the words left
    $this->flushSession();
    config(['ai.providers.anthropic.key' => 'preview-placeholder-not-a-key']);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/plan-usage')->assertOk()->getContent();
    expect($html)->toContain('data-pu-limit="storage"')->toContain('data-pu-words="ok"');
    file_put_contents($dir.'/plan-usage.html', $html);
    // the same on a named plan, nearly out of words and then out of them; the plan and the use are taken back after
    $puPlans = DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->pluck('plan_id', 'id')->all();
    $puPlan = DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'preview-usage', 'name' => 'Khởi nghiệp', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    foreach (['ai.words_monthly' => 20000, 'workflow.editorial' => true, 'locales.max' => 5] as $key => $value) {
        DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $puPlan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->update(['plan_id' => $puPlan]);
    foreach (['low' => 0.85, 'out' => 0.15] as $state => $part) {
        app(Tenancy::class)->enter(1, function () use ($part): void {
            $quota = app(AiWordQuota::class);
            $limit = $quota->state()['limit'];
            $ulid = (string) Str::ulid();
            app(AiUsageLedger::class)->settle(new AiAttempt(ulid: $ulid, requestUlid: $ulid, attempt: 1, task: 'translate', channelId: 0,
                keyId: null, status: 'ok', period: $quota->period(), book: 'words', units: (int) ceil($limit * $part), limit: $limit));
        });
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/plan-usage')->assertOk()->getContent();
        expect($html)->toContain('data-pu-words="'.$state.'"');
        file_put_contents($dir.'/plan-usage-'.$state.'.html', $html);
    }
    // what is read after the first paint (the component swapped into its page), the notices, a block that
    // cannot be read, and the log with two pages, then with a filter nothing matches
    $puSwap = function (string $name, string $path, Closure $component) use ($dir, $owner): void {
        $this->flushSession();
        $page = HTMLDocument::createFromString((string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent(), LIBXML_NOERROR);
        $part = HTMLDocument::createFromString('<!doctype html><body>'.app(Tenancy::class)->enter(1, function () use ($component): string {
            $screen = $component();
            $snapshot = (fn () => $this->lastState->getSnapshot())->call($screen);

            return (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $screen->html(), 1);
        }), LIBXML_NOERROR);
        $was = null;
        foreach ($page->querySelectorAll('div') as $div) {
            if (preg_match('/"name":"[^"]*plan-usage(-log)?"/', (string) $div->getAttribute('wire:snapshot')) === 1) {
                $was = $div;
                break;
            }
        }
        $now = $part->body?->firstElementChild;
        expect($was)->not->toBeNull()->and($now)->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    };
    $puRuns = static function (int $units, string $task, int $times): void {
        foreach (range(1, $times) as $n) {
            DB::connection('pgsql_admin')->table('ai_usage_events')->insert(['ulid' => $ulid = (string) Str::ulid(), 'site_id' => 1, 'tenant_id' => 1, 'request_ulid' => $ulid,
                'attempt' => 1, 'task' => $task, 'channel_id' => 0, 'status' => 'ok', 'book' => 'words', 'units_charged' => $units + $n, 'created_at' => now()->subMinutes(7 * $n)]);
        }
    };
    $puLoaded = static fn (): Testable => Livewire::actingAs($owner)->test(PlanUsage::class)->call('load');
    $puUnsold = DB::connection('pgsql_admin')->table('plans')->where('is_active', false)->pluck('id')->all();
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $puUnsold)->update(['is_active' => true]);
    DB::connection('pgsql_admin')->table('plan_features')->where('plan_id', $puPlan)->where('feature_key', 'ai.words_monthly')->update(['value' => '15000']);
    $puSwap('plan-usage-over', '/admin/settings/plan-usage', $puLoaded);
    resetAiLedger();
    $puSwap('plan-usage-empty', '/admin/settings/plan-usage', $puLoaded);
    $puRuns(1010, 'translate', 3);
    $puRuns(28, 'seo_pair', 21);
    $puRuns(12, 'label', 1);
    $puSwap('plan-usage-loaded', '/admin/settings/plan-usage', $puLoaded);
    $puSwap('plan-usage-log', '/admin/settings/plan-usage/log', static fn (): Testable => Livewire::actingAs($owner)->test(PlanUsageLog::class));
    DB::connection('pgsql_admin')->table('ai_usage_events')->where('task', 'seo_pair')->delete();
    $puSwap('plan-usage-log-empty', '/admin/settings/plan-usage/log', static fn (): Testable => Livewire::actingAs($owner)->test(PlanUsageLog::class)->call('pick', 'seo_pair'));
    app()->bind(AiUsageLog::class, static fn (): never => throw new RuntimeException('preview: the usage log cannot be read'));
    $puSwap('plan-usage-failed', '/admin/settings/plan-usage', $puLoaded);
    app()->offsetUnset(AiUsageLog::class);
    DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->update(['plan_id' => null]);
    $puTenantPlan = DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('plan_id');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    config(['bs-ai.words_monthly' => 0]);
    $puSwap('plan-usage-none', '/admin/settings/plan-usage', $puLoaded);
    config(['bs-ai.words_monthly' => 20000]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $puTenantPlan]);
    // on the free plan, for the account owner while a further website may be ordered: the button in the websites' row
    $puTenant = DB::connection('pgsql_admin')->table('tenants')->where('id', 1);
    $puOwner = (clone $puTenant)->value('owner_user_id');
    $puOrdering = DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY);
    $puSwitch = (clone $puOrdering)->value('value');
    $puFree = (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'pu-new-website', 'name' => 'Dùng thử', 'is_active' => false, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $puFree, 'feature_key' => 'sites.max', 'value' => '50']);
    (clone $puTenant)->update(['plan_id' => $puFree, 'owner_user_id' => $owner->id]);
    DB::connection('pgsql_admin')->table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $puSwap('plan-usage-new-website', '/admin/settings/plan-usage', $puLoaded);
    // on a paid plan: a row of its own, for the account owner and for any other
    (clone $puTenant)->update(['plan_id' => $puPlan]);
    $puSwap('plan-usage-further', '/admin/settings/plan-usage', $puLoaded);
    $puOther = User::factory()->create();
    (clone $puTenant)->update(['owner_user_id' => $puOther->id]);
    $puSwap('plan-usage-further-ask', '/admin/settings/plan-usage', $puLoaded);
    (clone $puTenant)->update(['plan_id' => $puTenantPlan, 'owner_user_id' => $puOwner]);
    DB::connection('pgsql_admin')->table('users')->where('id', $puOther->id)->delete();
    $puSwitch === null ? (clone $puOrdering)->delete() : (clone $puOrdering)->update(['value' => $puSwitch]);
    DB::connection('pgsql_admin')->table('plan_features')->where('plan_id', $puFree)->delete();
    DB::connection('pgsql_admin')->table('plans')->where('id', $puFree)->delete();
    foreach (['over' => 'data-pu-notice="over"', 'empty' => 'data-pu-uses-empty', 'loaded' => 'data-pu-use="other"', 'log' => 'data-pu-older', 'log-empty' => 'data-pu-empty',
        'failed' => 'data-pu-notice="failed-uses"', 'none' => 'data-pu-notice="none"', 'new-website' => 'data-pu-new-website', 'further' => 'data-pu-further="order"', 'further-ask' => 'data-pu-further="owner_only"'] as $state => $mark) {
        expect((string) file_get_contents($dir.'/plan-usage-'.$state.'.html'))->toContain($mark);
    }
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $puUnsold)->update(['is_active' => false]);
    foreach ($puPlans as $id => $planId) {
        DB::connection('pgsql_admin')->table('sites')->where('id', $id)->update(['plan_id' => $planId]);
    }
    DB::connection('pgsql_admin')->table('plans')->where('id', $puPlan)->delete();
    resetAiLedger();
    config(['ai.providers.anthropic.key' => null]);
    // the post writer's panel, open over a page: the brief, no writer in the plan, the outline, a post being
    // written, one written out, and one that stopped at a fault
    config(['ai.providers.anthropic.key' => 'preview-only', 'bs-ai.write_post.enabled' => true]);
    $awBrief = new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Cách chọn thép làm khung nhà xưởng', language: 'vi');
    $awOutline = new PostOutline([
        new PostOutlineRow('Tóm tắt nhanh', '', [], 60, PostExtra::Summary),
        new PostOutlineRow('Vì sao nên chọn thép hình cho nhịp lớn?', 'Thép hình hợp với nhịp nào?', ['Khả năng chịu tải', 'Giá theo tấn'], 220),
        new PostOutlineRow('Bảng so sánh', '', [], 120, PostExtra::Table),
    ]);
    $awTexts = [
        new WrittenSection([new PostBlock(PostBlockKind::Summary, items: ['Thép hình hợp với nhịp trên 18 m.', 'Thép hộp nhẹ và rẻ hơn cho nhà xưởng nhỏ.'])], []),
        new WrittenSection([new PostBlock(PostBlockKind::Definition, 'Thép hình giữ độ cứng trên nhịp dài nên khung ít võng.'), new PostBlock(PostBlockKind::Paragraph, 'Giá khoảng 18.500 đồng mỗi kg, tùy mác thép.')], [new PostFigure(FigureKind::Price, '18.500 đồng', 1)]),
        new WrittenSection([new PostBlock(PostBlockKind::Table, head: ['Loại', 'Nhịp', 'Bảo trì'], rows: [['Thép hình', 'Trên 18 m', '5 năm'], ['Thép hộp', 'Dưới 12 m', '3 năm']])], []),
    ];
    // $then: what is pressed once the draft is open
    $awShot = function (string $state, string $mark, ?AiPostDraftStatus $status = null, int $written = 0, ?Closure $then = null, ?User $by = null) use ($dir, $owner, $awBrief, $awOutline, $awTexts): void {
        DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
        DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
        DB::connection('pgsql_admin')->table('site_features')->upsert([['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => json_encode(! str_starts_with($state, 'plan')), 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
        app()->forgetScopedInstances();
        $this->flushSession();
        $page = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content')->assertOk()->getContent();
        $panel = app(Tenancy::class)->enter(1, function () use ($owner, $by, $status, $written, $then, $awBrief, $awOutline, $awTexts): string {
            if ($status !== null) {
                $outline = $awOutline->toStorage();
                (new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $owner->id, 'entry_id' => null, 'locale' => 'vi']))->put([
                    'status' => $status, 'run' => 1, 'step' => $written < 3 ? 'row:'.$written : 'finish', 'step_started_at' => $status->isActive() ? now()->toImmutable() : null,
                    'error_code' => $status === AiPostDraftStatus::Failed ? 'answer' : null, 'words_charged' => 120 + $written * 700, 'brief' => $awBrief->toStorage(),
                    'outline_written' => ['outline' => $outline, 'to_read' => []], 'outline' => $outline,
                    'sections' => array_map(static fn (WrittenSection $text): array => $text->toStorage(), array_slice($awTexts, 0, $written)),
                    'finish' => $written < 3 ? null : (new WrittenFinish(['Chọn thép làm khung nhà xưởng: 5 điều cần biết', 'Thép hình hay thép hộp?', 'Khung nhà xưởng bền 30 năm'], 'So sánh thép hình và thép hộp theo nhịp, giá và bảo trì.'))->toStorage(),
                ]);
            }
            $screen = Livewire::actingAs($by ?? $owner)->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => 'Cách chọn thép làm khung nhà xưởng', 'category' => null, 'filled' => []])->call('open');
            $screen = $status === null ? $screen : $screen->call('resumeDraft');
            $screen = $then === null ? $screen : $then($screen);
            $snapshot = (fn () => $this->lastState->getSnapshot())->call($screen);

            return (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $screen->html(), 1);
        });
        expect($panel)->toContain($mark);
        file_put_contents($dir.'/ai-writer-'.$state.'.html', str_replace('</main>', $panel.'</main>', $page));
    };
    $awShot('brief', 'id="aw-topic"');
    $awShot('plan', 'data-aw-card="plan"');
    $awWriter = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($awWriter, 'writer-preview', ['entries.view', 'entries.create', 'entries.edit.any']));
    $awShot('plan-ask', 'data-aw-ask-plan', then: static fn (Testable $screen): Testable => $screen->call('askForPlan')->assertSet('told', true), by: $awWriter);
    // the screens after this one have the members, the log and the bell they had
    DB::connection('pgsql_admin')->table('audit_logs')->where('actor_id', $awWriter->id)->delete();
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_type', User::class)->where('model_id', $awWriter->id)->delete();
    DB::connection('pgsql_admin')->table('roles')->where('site_id', 1)->where('name', 'writer-preview')->delete();
    DB::connection('pgsql_admin')->table('site_notifications')->where('kind', AskToUpgrade::KIND)->delete();
    DB::connection('pgsql_admin')->table('users')->where('id', $awWriter->id)->delete();
    $awShot('outline', 'data-aw-row', AiPostDraftStatus::Outlined);
    $awShot('writing', 'data-aw-state="writing"', AiPostDraftStatus::Writing, 2);
    $awShot('done', 'data-aw-main', AiPostDraftStatus::Done, 3);
    $awShot('fault', 'data-aw-state="fault"', AiPostDraftStatus::Failed, 1);
    // the checks: the free question under way, answered, and one that could not be looked at. Its job is never run.
    Queue::fake([EditTextStep::class]);
    config(['bs-ai.rewrite.enabled' => true, 'bs-ai.check.enabled' => true]);
    $awCheck = static fn (?array $answer): Closure => static function (Testable $screen) use ($answer): Testable {
        $screen->call('openCheck', $screen->get('seen'));
        if ($answer !== null) {
            DB::table('ai_text_runs')->where('site_id', 1)->update($answer);   // the run stands in this same transaction
            $screen->call('poll');
        }

        return $screen;
    };
    $awShot('check-looking', 'data-aw-is="looking"', AiPostDraftStatus::Done, 3, $awCheck(null));
    $awShot('check-done', 'data-aw-criterion="intent" data-aw-is="ok"', AiPostDraftStatus::Done, 3, $awCheck(['status' => 'done', 'results' => json_encode([['unanswered' => [], 'strays' => [], 'call' => 'real', 'call_passage' => null]])]));
    $awShot('check-mixed', 'data-aw-criterion="intent" data-aw-is="failed"', AiPostDraftStatus::Done, 3, $awCheck(['status' => 'failed', 'error_code' => 'answer']));
    DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
    config(['bs-ai.rewrite.enabled' => false, 'bs-ai.check.enabled' => false]);
    // the post editor with the writer's button, and after its draft went into the form: «Hoàn tác bản AI» at each part
    $awPost = app(Tenancy::class)->enter(1, function (): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Thép nhà xưởng', 'slug' => 'thep-nha-xuong-ai', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry->ulid;
    });
    $awShot('done', 'data-aw-main', AiPostDraftStatus::Done, 3);
    $awEditor = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$awPost.'/edit')->assertOk()->getContent();
    expect($awEditor)->toContain('id="entry-ai-write"');
    file_put_contents($dir.'/post-editor-ai-writer.html', $awEditor);
    $awFilled = app(Tenancy::class)->enter(1, function () use ($owner, $awPost): string {
        $entry = Entry::query()->where('ulid', $awPost)->firstOrFail();
        $draft = AiPostDraft::query()->where('user_id', $owner->id)->firstOrFail();
        $draft->put(['entry_id' => $entry->id]);

        $editor = Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $awPost])->call('openWriter');

        return $editor
            ->dispatch('ai-writer-insert', no: 1, draft: ['ulid' => $draft->ulid, 'run' => 1, 'status' => 'done', 'words_charged' => 2220],
                parts: ['title' => ['mode' => 'replace', 'at' => 0], 'excerpt' => ['mode' => 'replace'], 'body' => ['mode' => 'replace']], saw: $editor->viewData('aiWriter')['marks'])->html();
    });
    expect($awFilled)->toContain('data-ai-undo="title"', 'data-ai-undo="excerpt"', 'data-ai-undo="body"');
    file_put_contents($dir.'/post-editor-ai-writer-inserted.html', (string) preg_replace('~<main\b([^>]*)>.*</main>~s', '<main$1>'.str_replace(['\\', '$'], ['\\\\', '\\$'], $awFilled).'</main>', $awEditor, 1));
    app(Tenancy::class)->enter(1, fn () => Entry::query()->where('ulid', $awPost)->firstOrFail()->forceDelete());
    DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->delete();
    app()->forgetScopedInstances();
    // the box that improves a text, over the editor of a post with one: its choice, a run waiting, under way, done, with a
    // job that failed and a passage typed over since, found again when it ended while the box was closed, and without the plan
    config(['bs-ai.rewrite.enabled' => true]);
    $upFeature = static function (bool $on): void {
        DB::connection('pgsql_admin')->table('site_features')->upsert([['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
        app()->forgetScopedInstances();
    };
    $upFeature(true);
    $upOld = 'Bể tự hoại nên được hút định kỳ để tránh đầy tràn, nghẹt đường ống và mùi hôi quay ngược vào nhà vệ sinh của gia đình trong những ngày mưa.';
    $upNew = 'Nhà vệ sinh thoát chậm, có mùi ngược? Đó là lúc bể tự hoại cần được hút.';
    $upHtml = '<p>'.$upOld.'</p><h2>Khi nào cần hút</h2><p>Khi bồn cầu thoát chậm, có mùi hoặc nước dâng lên, bạn nên gọi thợ kiểm tra bể trong tuần, đừng chờ tới lúc tràn.</p><p>Gia đình bốn người nên hút ba năm một lần.</p>';
    $upPost = app(Tenancy::class)->enter(1, function () use ($upHtml): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Hút bể tự hoại', 'slug' => 'hut-be-tu-hoai-ai', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => $upHtml]]]]]);

        return $entry->ulid;
    });
    $upPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$upPost.'/edit')->assertOk()->getContent();
    expect($upPage)->toContain('wire:click="openBodyAi"');
    $upPart = static fn (string $state, int $charged = 0): array => ['read' => [], 'change' => [1], 'words' => 40, 'held' => 240, 'state' => $state, 'error' => $state === 'failed' ? 'answer' : null, 'charged' => $charged];
    $upJob = static fn (string $key, string $state, int $charged = 0): array => ['key' => $key, 'ask' => ['instruction' => $key], 'parts' => [$upPart($state, $charged)], 'too_long' => []];
    $upChange = static fn (string $job, string $was, string $now, string $place, string $action = 'replace', string $mark = 'x'): array => ['job' => $job, 'action' => $action, 'place' => $place, 'mark' => $mark, 'heading' => false, 'was' => $was, 'now' => $now, 'text' => $now, 'markup' => false, 'words' => 16, 'to_read' => [], 'lost' => [], 'kept' => true];
    $upShot = function (string $state, string $mark, ?string $status = null, array $jobs = [], array $changes = [], array $answer = []) use ($dir, $owner, $upPost, $upPage, $upHtml, $upFeature): void {
        DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
        $upFeature($state !== 'plan');
        $this->flushSession();
        $box = app(Tenancy::class)->enter(1, function () use ($owner, $upPost, $upHtml, $state, $status, $jobs, $changes, $answer): string {
            $at = $status === null ? null : ['ulid' => (string) Str::ulid(), 'run' => 1, 'status' => $status, 'words_charged' => array_sum(array_map(static fn (array $job): int => $job['parts'][0]['charged'], $jobs))];
            if ($at !== null) {
                (new AiTextRun(['site_id' => 1, 'user_id' => $owner->id, 'entry_id' => Entry::query()->where('ulid', $upPost)->value('id'), 'draft_id' => null, 'locale' => 'vi', 'kind' => 'edit']))->put([
                    ...$at, 'draft_ulid' => null, 'step' => $state === 'stopping' ? 1 : 0, 'step_started_at' => $status === 'stopped' && $state !== 'stopping' ? null : now()->toImmutable(), 'error_code' => null,
                    'source' => ['shape' => 'written', 'content' => $upHtml], 'jobs' => $jobs, 'results' => $changes,
                ]);
            }
            $offer = AiTextOffer::of(AiTextSource::written($upHtml), 'vi', 'post');
            $screen = Livewire::actingAs($owner)->test(AiTextUpgrade::class, ['ulid' => $upPost, 'locale' => 'vi', 'type' => 'post',
                'answer' => ['on' => true, 'no' => 1, 'code' => '', 'said' => '', 'offer' => $offer, 'clash' => [], 'there' => [], 'state' => $at, 'settled' => false, 'passed' => null, 'in' => [], ...$answer]])->call('open');
            // seen while it ran, a run that ends says nothing of a closed box
            $screen = $status === 'done' && $state !== 'back' ? $screen->call('answered') : $screen;
            $snapshot = (fn () => $this->lastState->getSnapshot())->call($screen);

            return (string) preg_replace('/^\s*<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $screen->html(), 1);
        });
        expect($box)->toContain('data-up-view="'.$mark.'"');
        file_put_contents($dir.'/ai-upgrade-'.$state.'.html', str_replace('</main>', $box.'</main>', $upPage));
    };
    $upDone = [$upChange('intro', $upOld, $upNew, '0'), $upChange('polish', 'Gia đình bốn người nên hút ba năm một lần.', 'Nhà bốn người nên hút bể ba năm một lần.', '3'), $upChange('outro', '', 'Cần hút bể trong hôm nay? Gọi cho chúng tôi, thợ có mặt trong hai giờ.', '3', 'after')];
    $upShot('pick', 'pick');
    $upShot('text', 'pick', answer: ['code' => 'text', 'said' => AiTextOffer::sentence('text', 'post')]);
    $upShot('waiting', 'run', 'queued', [$upJob('intro', 'waits'), $upJob('outro', 'waits')]);
    $upShot('running', 'run', 'running', [$upJob('intro', 'done', 96), $upJob('polish', 'waits'), $upJob('outro', 'waits')], [$upDone[0]]);
    $upShot('done', 'done', 'done', [$upJob('intro', 'done', 96), $upJob('polish', 'done', 54), $upJob('outro', 'done', 90)], $upDone);
    $upShot('fault', 'done', 'done', [$upJob('intro', 'done', 96), $upJob('polish', 'done', 54), $upJob('outro', 'failed')], [$upDone[0], $upDone[1]], ['clash' => ['1']]);
    $upShot('stopped', 'done', 'stopped', [$upJob('intro', 'done', 96), $upJob('polish', 'left')], [$upDone[0]]);
    // stopped while a part was being written: it still comes in
    $upShot('stopping', 'done', 'stopped', [$upJob('intro', 'done', 96), $upJob('polish', 'left'), $upJob('outro', 'left')], [$upDone[0]]);
    $upShot('back', 'done', 'done', [$upJob('intro', 'done', 96), $upJob('polish', 'done', 54)], [$upDone[0], $upDone[1]]);
    $upShot('plan', 'locked');
    app(Tenancy::class)->enter(1, fn () => Entry::query()->where('ulid', $upPost)->firstOrFail()->forceDelete());
    DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->delete();
    app()->forgetScopedInstances();
    config(['ai.providers.anthropic.key' => null, 'bs-ai.write_post.enabled' => false, 'bs-ai.rewrite.enabled' => false]);
    // «Email» → «Nhà cung cấp khác»: «Chọn dịch vụ» on SendGrid not set up yet, then Amazon SES with
    // its key saved and checked (with two notice addresses); then a signed-in Google mailbox, whose
    // sending address is locked
    foreach ([
        'email-other' => ['provider' => 'other', 'method' => 'smtp_password', 'relay' => 'sendgrid'],
        'email-other-saved' => ['provider' => 'other', 'method' => 'smtp_password', 'relay' => 'ses', 'relay_region' => 'eu-west-1',
            'send_domain' => 'congtydemo.vn', 'checked_at' => now()->toIso8601String(), 'from_address' => 'lienhe@congtydemo.vn',
            'smtp' => ['host' => 'email-smtp.eu-west-1.amazonaws.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'AKIAPREVIEWONLY00000', 'password' => SecretCipher::encrypt('preview-only')]],
        'email-google' => ['provider' => 'google', 'method' => 'oauth2', 'from_name' => 'Công ty Demo',
            'oauth' => ['provider' => 'google', 'client_id' => 'preview-client', 'client_secret' => SecretCipher::encrypt('preview-only'), 'refresh_token' => SecretCipher::encrypt('preview-only'), 'email' => 'hop@congtydemo.vn']],
    ] as $shot => $cfg) {
        app(Tenancy::class)->enter(1, function () use ($cfg, $shot): void {
            app(SettingsRepository::class)->put('email', 'config', $cfg);
            app(SettingsRepository::class)->put('email', 'notify_to', ['emails' => $shot === 'email-other' ? [] : ['kinhdoanh@congtydemo.vn', 'giamdoc@congtydemo.vn']]);
        });
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email')->assertOk()->getContent();
        expect($html)->toContain($shot === 'email-google' ? 'data-from-locked' : e(__('admin.em_prov_title')))->not->toContain('preview-only');
        file_put_contents($dir.'/'.$shot.'.html', $html);
    }
    // «Nâng cao — các dòng xác thực tên miền» as a check left it: all verified (SendGrid); waiting
    // for the domain, re-checking (Mailgun: SPF without its include, DKIM not checkable, no DMARC);
    // stopped after the day with records still missing (Resend)
    $key = ['host' => '', 'port' => 587, 'encryption' => 'tls', 'password' => SecretCipher::encrypt('preview-only')];
    $now = now()->utc();
    foreach ([
        'email-dns-ok' => [['relay' => 'sendgrid', 'smtp' => ['host' => 'smtp.sendgrid.net', 'username' => 'apikey'] + $key],
            ['spf' => ['code' => 'ok', 'host' => 'congtydemo.vn'], 'dkim' => ['code' => 'ok', 'host' => 's1._domainkey.congtydemo.vn'], 'dmarc' => ['code' => 'ok', 'host' => '_dmarc.congtydemo.vn']], null],
        'email-dns-pending' => [['relay' => 'mailgun', 'relay_region' => 'us', 'smtp' => ['host' => 'smtp.mailgun.org', 'username' => 'postmaster@congtydemo.vn'] + $key],
            ['spf' => ['code' => 'not_allowed', 'host' => 'congtydemo.vn'], 'dkim' => ['code' => 'unchecked', 'why' => 'unknown_selector'], 'dmarc' => ['code' => 'missing', 'host' => '_dmarc.congtydemo.vn']], $now->addMinutes(4)],
        'email-dns-failed' => [['relay' => 'resend', 'smtp' => ['host' => 'smtp.resend.com', 'username' => 'resend'] + $key],
            ['spf' => ['code' => 'missing', 'host' => 'send.congtydemo.vn'], 'dkim' => ['code' => 'ok', 'host' => 'resend._domainkey.congtydemo.vn'], 'dmarc' => ['code' => 'missing', 'host' => '_dmarc.congtydemo.vn']], null],
    ] as $shot => [$relay, $rows, $next]) {
        app(Tenancy::class)->enter(1, function () use ($relay, $rows, $next, $now): void {
            app(SettingsRepository::class)->put('email', 'config', ['provider' => 'other', 'method' => 'smtp_password', 'send_domain' => 'congtydemo.vn',
                'checked_at' => $now->toIso8601String(), 'from_address' => 'lienhe@congtydemo.vn', ...$relay]);
            app(SettingsRepository::class)->put('email', 'dns', ['token' => 'PREVIEW', 'domain' => 'congtydemo.vn', 'provider' => $relay['relay'],
                'started_at' => $now->subHours(2)->toIso8601String(), 'until' => $now->addHours(22)->toIso8601String(), 'running' => false,
                'checked_at' => $now->subMinute()->toIso8601String(), 'next_at' => $next?->toIso8601String(), 'rows' => $rows]);
        });
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email')->assertOk()->getContent();
        expect($html)->toContain('data-dns-box')->toContain(e(__('admin.em_dns_state_'.['email-dns-ok' => 'ok', 'email-dns-pending' => 'pending', 'email-dns-failed' => 'failed'][$shot])))->not->toContain('preview-only');
        file_put_contents($dir.'/'.$shot.'.html', $html);
    }
    // «Email» → «Mẫu thư»: the list with one template edited and one turned off; the editor open on the
    // password-changed notice the website reworded; a «Hệ thống» template, which the website only reads
    app(Tenancy::class)->enter(1, function (): void {
        app(MailTemplateStore::class)->put('pwchanged', 'vi', 'Mật khẩu tại {site_name} vừa được đổi', '<p>Chào {customer_name},</p><p>Mật khẩu của bạn vừa được đổi lúc {change_time}, từ địa chỉ {change_ip}.</p><p>Nếu không phải bạn, hãy gọi {hotline} hoặc viết tới {contact_email} ngay.</p>');
        app(MailTemplateStore::class)->put('welcome', 'vi', 'Chào mừng đến {site_name}', '<p>Chào {customer_name}</p>');
        app(MailTemplateStore::class)->setOff('welcome', true);
    });
    // the board's catalog has 21 templates, so its search box shows; the built one has fewer
    config(['admin.mail_template_search_from' => 3]);
    $tplPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email?tab=tpl')->assertOk()->getContent();
    expect($tplPage)->toContain(e(__('admin.mt_n_pwchanged')))->toContain(e(__('admin.mt_b_edited')));
    file_put_contents($dir.'/email-tpl.html', $tplPage);
    // a template open in the editor (in $lang when given), put in place of the page's own list
    $tplEditor = function (string $shot, string $key, ?string $lang = null) use ($owner, $dir, $tplPage): string {
        $lw = app(Tenancy::class)->enter(1, function () use ($owner, $key, $lang) {
            $c = Livewire::actingAs($owner)->test(EmailTemplates::class, ['fromName' => 'Công ty Demo', 'fromAddress' => 'hop@congtydemo.vn'])
                ->call('open', $key)->assertSet('editing', $key);

            return $lang === null ? $c : $c->call('pickLang', $lang)->assertSet('lang', $lang);
        });
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($lw);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $lw->html(), 1);
        expect($root)->toContain('wire:snapshot=')->toContain('data-bs-lazy="bsEmailTpl"');
        expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*admin\.email-templates/', $tplPage, $found, PREG_OFFSET_CAPTURE))->toBe(1);
        $from = $found[0][1];
        preg_match_all('~<div\b|</div>~', $tplPage, $tags, PREG_OFFSET_CAPTURE, $from);
        $depth = 0;
        $to = null;
        foreach ($tags[0] as [$tag, $at]) {
            $depth += $tag === '</div>' ? -1 : 1;
            if ($depth === 0) {
                $to = $at + 6;
                break;
            }
        }
        expect($to)->not->toBeNull();
        file_put_contents($dir.'/'.$shot.'.html', substr($tplPage, 0, $from).$root.substr($tplPage, (int) $to));

        return $root;
    };
    // the same tab on a website in two languages with AI on, words left and used up: the chip and «Dịch N mẫu còn thiếu»
    $tplDb = DB::connection('pgsql_admin');
    $tplPlans = [$tplDb->table('tenants')->where('id', 1)->value('plan_id'), $tplDb->table('sites')->where('tenant_id', 1)->pluck('plan_id', 'id')->all()];
    $tplKey = config('ai.providers.anthropic.key');
    $tplEnglish = $tplDb->table('site_locales')->where('site_id', 1)->where('locale', 'en')->doesntExist();
    try {
        if ($tplEnglish) {
            $tplDb->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(Tenancy::class)->enter(1, fn () => app(App\Modules\Tenancy\Context\SiteLocale::class)->forget());
        config(['ai.providers.anthropic.key' => 'preview-not-a-key']);
        foreach (['email-tpl-ai' => 20000, 'email-tpl-ai-out' => 0] as $shot => $words) {
            aiWordsPlan($words);
            $aiPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email?tab=tpl')->assertOk()->getContent();
            expect($aiPage)->toContain(e(__($words > 0 ? 'entries.ai.quota' : 'entries.ai.quota_out', ['left' => number_format($words, 0, ',', '.')])))->toContain('data-mt-ai');
            file_put_contents($dir.'/'.$shot.'.html', $aiPage);
        }
        // one mail lacks its English copy: the button off with the reason under it, the run on its way, what it could
        // not save (the browser's own states, set where the page starts them), then the copy an AI wrote, marked
        app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->put('contact', 'vi', 'Cảm ơn {customer_name}', '<p>Chào {customer_name}, chúng tôi đã nhận được lời nhắn.</p>'));
        $tplList = fn (): string => (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email?tab=tpl')->assertOk()->getContent();
        $tplState = function (string $page, string $state): string {
            $start = 'aiBusy: false, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: null,';
            expect(substr_count($page, $start))->toBe(1);

            return str_replace($start, $state, $page);
        };
        aiWordsPlan(0);
        $blocked = $tplList();
        expect($blocked)->toContain(e(__('admin.mt_ai_fill', ['count' => 1])))->toMatch('/id="mt-ai-tip"[^>]*x-show[^>]*>'.preg_quote(e(__('admin.mt_ai_out')), '/').'/');
        file_put_contents($dir.'/email-tpl-ai-blocked.html', $blocked);
        aiWordsPlan(20000);
        $ready = $tplList();
        file_put_contents($dir.'/email-tpl-ai-running.html', $tplState($ready, 'aiBusy: true, aiStop: false, aiDone: 3, aiTotal: 8, aiRes: null,'));
        $lines = array_map(fn (string $line, string $key): string => (string) __('admin.'.$line, ['name' => __('admin.mt_n_'.$key), 'lang' => 'English']), ['mt_ai_lost', 'mt_ai_same'], ['contact', 'welcome']);
        file_put_contents($dir.'/email-tpl-ai-result.html', $tplState($ready, 'aiBusy: false, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: '.e((string) json_encode([
            'kind' => 'warn', 'title' => __('admin.mt_ai_res_done', ['count' => 6, 'words' => '720']).' '.__('admin.mt_ai_res_missing', ['count' => 2]), 'lines' => $lines,
        ], JSON_UNESCAPED_UNICODE)).','));
        // the same row stands above a mail that has no translate button of its own
        expect($tplEditor('email-tpl-ai-running-system', 'reset'))->toContain('data-mt-ai-stop')->not->toMatch('/\sdata-mt-ai(?=[\s=])/');
        $opened = $dir.'/email-tpl-ai-running-system.html';
        file_put_contents($opened, $tplState((string) file_get_contents($opened), 'aiBusy: true, aiStop: false, aiDone: 3, aiTotal: 8, aiRes: null,'));
        // the same run started from the template's own editor: its note under the languages, on the way and when it is done
        foreach (['email-tpl-ai-note-run' => ['aiBusy: true, aiStop: false, aiDone: 0, aiTotal: 1, aiRes: null,', 'null'], 'email-tpl-ai-note-done' => ['aiBusy: false, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: null,', e((string) json_encode([
            'kind' => 'ok', 'title' => __('admin.mt_ai_ed_done', ['count' => 1, 'words' => '120', 'left' => '19.880']), 'lines' => [], 'version' => 1,
        ], JSON_UNESCAPED_UNICODE))]] as $shot => [$state, $note]) {
            expect($tplEditor($shot, 'contact'))->toContain('data-mt-ai-note')->toContain('data-mt-ai-ed-stop')->toContain('aiKey: null, aiNote: null, aiParts: 0,');
            $opened = $dir.'/'.$shot.'.html';
            file_put_contents($opened, str_replace('aiKey: null, aiNote: null, aiParts: 0,', "aiKey: 'contact', aiNote: ".$note.', aiParts: 1,', $tplState((string) file_get_contents($opened), $state)));
        }
        app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->add('contact', 'en', 'Thank you {customer_name}', '<p>Hello {customer_name}, we received your message.</p>', true));
        $marked = $tplList();
        expect($marked)->toContain('data-mt-ai-mark');
        file_put_contents($dir.'/email-tpl-ai-mark.html', $marked);
        expect($tplEditor('email-tpl-ai-mark-edit', 'contact', 'en'))->toContain('data-mt-ai-mark')->toContain('data-mt-lang-note');
    } finally {
        config(['ai.providers.anthropic.key' => $tplKey]);
        $tplDb->table('tenants')->where('id', 1)->update(['plan_id' => $tplPlans[0]]);
        foreach ($tplPlans[1] as $siteId => $planId) {
            $tplDb->table('sites')->where('id', $siteId)->update(['plan_id' => $planId]);
        }
        $tplDb->table('plans')->where('name', 'like', 'AI words %')->delete();
        if ($tplEnglish) {
            $tplDb->table('site_locales')->where('site_id', 1)->where('locale', 'en')->delete();
        }
        app(Tenancy::class)->enter(1, fn () => app(App\Modules\Tenancy\Context\SiteLocale::class)->forget());
    }
    foreach (['email-tpl-edit' => 'pwchanged', 'email-tpl-system' => 'ntf_contact'] as $shot => $key) {
        $tplEditor($shot, $key);
    }
    DB::connection('pgsql_admin')->table('mail_templates')->delete();
    DB::connection('pgsql_admin')->table('site_settings')->where('group_name', 'email')->delete();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'oauth_social')->delete();
    $this->flushSession();

    // Its dialog open on each step, put into that page (it opens from the browser, never from a URL).
    $old = now()->utc()->startOfMonth()->subMonths(13)->format('Y-m');
    DB::connection('pgsql_admin')->statement('select public.audit_log_month_create(?::date)', [$old.'-01']);
    $dialog = Livewire::actingAs($top)->test(CleanupDialog::class)->call('openDialog')->call('loadMonths');
    $pick = $dialog->html();
    $dialog->set('month', $old)->call('next')->call('countRows')->assertSet('step', 'confirm');
    expect($dialog->get('exact'))->not->toBeNull();
    $steps = ['audit-cleanup-pick' => $pick, 'audit-cleanup-confirm' => $dialog->html()];
    foreach ($steps as $name => $open) {
        file_put_contents($dir.'/'.$name.'.html', str_replace([$platform, '</body>'], ['http://'.ADMIN_PREVIEW_HOST, $open.'</body>'], $auditHtml));
    }

    // "Gói & tính năng": three plans (one with a customer on it) as the platform super-admin, who
    // also sees the website types; the same list as a billing operator; and the plan editor.
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate tenant_history restart identity cascade');
    $admin->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    $billing = User::factory()->withAuthenticatorApp()->create(['name' => 'Phạm Minh Châu']);
    app(PlatformAccess::class)->onPlatform(fn () => $billing->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    $plans = app(PlatformPlans::class);
    $planKeys = [];
    foreach ([
        ['Cơ bản', true, ['sites.max' => 1, 'locales.max' => 1, 'custom_domains.max' => 0]],
        ['Chuyên nghiệp', true, ['workflow.editorial' => true, 'sites.max' => 3, 'locales.max' => 3, 'custom_domains.max' => 1, 'rbac.custom_roles' => true]],
        ['Doanh nghiệp', false, ['workflow.editorial' => true, 'sites.max' => 10, 'rbac.custom_roles' => true, 'rbac.category_scopes' => true]],
    ] as [$planName, $sold, $grants]) {
        $plans->setFeatures($billing, $made = $plans->create($billing, $planName, $sold), $grants);
        $planKeys[] = $made->key;
    }
    $admin->table('tenants')->update(['plan_id' => Plan::query()->where('key', $planKeys[0])->value('id')]);
    $this->flushSession();
    foreach (['plans' => [$top, '/plans'], 'plans-edit' => [$top, '/plans/'.$planKeys[1]]] as $name => [$who, $path]) {
        app(PlatformAccess::class)->forgetMemo();
        $html = $this->actingAs($who)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    $this->flushSession();
    app(PlatformAccess::class)->forgetMemo();
    $html = $this->actingAs($billing)->get($platform.'/plans')->assertOk()->getContent();
    file_put_contents($dir.'/plans-billing.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    $admin->table('tenants')->update(['plan_id' => null]); // the screens below show the site's own limits, not the plan's

    // The approval workflow settings of one website, one collection on and one off, as the platform
    // super-admin on the console: the stand-alone screen and the website page's «Quy trình duyệt» tab.
    // The console enters the website's context itself, so the page is driven outside any context.
    foreach ([['pv-news', 'Dự án', 'du-an-pv', true], ['pv-jobs', 'Tuyển dụng', 'tuyen-dung-pv', false]] as [$key, $label, $slug, $on]) {
        app(Tenancy::class)->enter(1, function () use ($key, $label, $slug): void {
            $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
            $category->translations()->create(['locale' => 'vi', 'name' => $label, 'slug' => $slug]);
            ContentSection::query()->create(['key' => $key, 'label' => $label, 'entry_type' => 'post', 'taxonomy_id' => $category->id,
                'permission_prefix' => 'entries', 'sort_order' => 1]);
        });
        Livewire::actingAs($top)->test(WorkflowSettings::class, ['ulid' => $siteUlid])
            ->call('save', [['key' => $key, 'template' => 'admin_approval', 'active' => $on, 'from' => ['template' => null, 'active' => false]]])->assertReturned(true);
    }
    foreach (['workflows' => '/sites/'.$siteUlid.'/workflows', 'site-workflow' => '/sites/'.$siteUlid.'?tab=quy-trinh'] as $name => $path) {
        $this->flushSession();
        app(PlatformAccess::class)->forgetMemo();
        $html = $this->actingAs($top)->get($platform.$path)->assertOk()->getContent();
        // every collection's row carries its switch (shown once it has a flow); only "Dự án" is on
        expect(substr_count($html, 'role="switch"'))->toBeGreaterThanOrEqual(2)
            ->and(substr_count($html, 'aria-checked="true"'))->toBe(1)
            ->and($html)->toContain('Dự án', 'Tuyển dụng');
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    expect(file_get_contents($dir.'/site-workflow.html'))->toContain(e(__('admin.psites.wf_save_region')), e(__('admin.psites.wf_lang_note', ['lang' => 'Tiếng Việt'])));

    // The domain screen with its "add a name" dialog open on the first step (the www switch).
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/domains')->assertOk()->getContent();
    $open = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(DomainSettings::class)
        ->call('openAdd')->set('addName', 'congtydemo.vn')->assertSet('addOpen', true)->html());
    expect($open)->toContain('role="switch"');
    file_put_contents($dir.'/domains-add.html', str_replace('</body>', $open.'</body>', $page));

    // The top bar's bell with its list already read (design 01 "Thông báo"): the page's bell is swapped
    // for the component after load(), so a click on the bell opens the drawn panel with no server. The
    // plain pages keep the bell unread-but-not-loaded: a click there shows the "Thử lại" card.
    $swapBell = function (string $page, string $bell): string {
        $start = strrpos(substr($page, 0, (int) strpos($page, 'wire:name="admin.notification-bell"')), '<div');
        expect($start)->not->toBeFalse();
        $depth = 0;
        $at = (int) $start;
        do {
            preg_match('~<div[\s>]|</div>~', $page, $tag, PREG_OFFSET_CAPTURE, $at);
            $depth += str_starts_with($tag[0][0], '</') ? -1 : 1;
            $at = $tag[0][1] + strlen($tag[0][0]);
        } while ($depth > 0);

        return substr($page, 0, (int) $start).$bell.substr($page, $at);
    };
    DB::connection('pgsql_admin')->statement('truncate site_notifications restart identity cascade');
    $this->flushSession();
    $bellPage = fn (): string => $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
    // A call's answer carries the component's state beside the HTML: put it back on the root, as the
    // first page does, so Livewire starts the part in the browser.
    $bellLoaded = function () use ($owner): string {
        $bell = app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($owner)->test(NotificationBell::class)->call('load'));

        return (string) preg_replace('~^<div ~', '<div wire:snapshot="'.e((string) json_encode($bell->snapshot)).'" wire:effects="[]" ', trim($bell->html()), 1);
    };
    file_put_contents($dir.'/bell-empty.html', $swapBell($bellPage(), $bellLoaded()));
    $entryUlid = app(Tenancy::class)->enter(1, fn (): mixed => Entry::query()->value('ulid'));
    $notices = [
        ['lead.new', ['name' => 'Trần Văn Hùng (Công ty Cơ khí Hưng Phát)', 'submission' => (string) str()->ulid()], 12, false],
        ['workflow.pending_review', ['entry' => $entryUlid, 'title' => 'Gia công CNC cho linh kiện ô tô', 'actor' => 'Chị Lan', 'change' => true], 35, false],
        ['system.domain_problem', ['sentence' => 'failing', 'domains' => 'anvinh.vn và www.anvinh.vn', 'until' => '14/10/2026'], 70, false],
        ['workflow.assigned', ['entry' => $entryUlid, 'title' => 'An Vinh đầu tư máy phay 5 trục mới', 'actor' => 'Anh Nam'], 150, false],
        ['workflow.returned', ['entry' => $entryUlid, 'title' => 'Sai số gia công: hiểu đúng để đặt hàng đúng', 'actor' => 'Chị Hà', 'note' => 'Thêm bảng dung sai và một ảnh chi tiết sau gia công.'], 60 * 22, false],
        ['security.two_factor_disabled', ['at' => '08:12 12/11/2026'], 60 * 26, false],
        ['workflow.published', ['entry' => $entryUlid, 'title' => '5 lưu ý khi chọn xưởng gia công CNC', 'actor' => 'Chị Hà'], 60 * 30, true],
        ['security.support_sign_in', ['staff' => 'Lê Hoàng Phúc', 'platform' => 'Bảo Sơn', 'member' => 'Nguyễn Ngọc Anh', 'at' => '10:05 11/11/2026', 'reason' => 'Khách nhờ sửa trình đơn đầu trang'], 60 * 50, true],
    ];
    foreach (array_reverse($notices) as [$kind, $facts, $minutes, $read]) { // oldest first, as they arrive
        DB::connection('pgsql_admin')->table('site_notifications')->insert([
            'ulid' => (string) str()->ulid(), 'site_id' => 1, 'user_id' => $owner->id, 'kind' => $kind, 'data' => json_encode($facts),
            'read_at' => $read ? now() : null, 'created_at' => now()->subMinutes($minutes),
        ]);
    }
    $this->flushSession();
    file_put_contents($dir.'/bell.html', $swapBell($bellPage(), $bellLoaded()));

    // "Thông báo": the same notices on their page (design c-thong-bao), and the console's empty copy.
    $this->flushSession();
    file_put_contents($dir.'/notifications.html', $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/notifications')->assertOk()->getContent());
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/notifications')->assertOk()->getContent();
    file_put_contents($dir.'/notifications-platform.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));

    // «Kết quả tìm kiếm» (board c-ket-qua-tim-kiem): its start, the groups found (the site has two languages,
    // so the language chips show) and nothing found.
    foreach (['search-start' => '', 'search-results' => '?q=trang', 'search-empty' => '?q=zzqx'] as $name => $query) {
        $this->flushSession();
        file_put_contents($dir.'/'.$name.'.html', $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/search'.$query)->assertOk()->getContent());
    }

    // The same page on the console: a customer, a website (found by its domain, with its status) and the
    // staff whose address holds the word, and its start.
    foreach (['search-platform' => '?q=preview', 'search-platform-start' => ''] as $name => $query) {
        $this->flushSession();
        $html = (string) $this->actingAs($top)->get($platform.'/search'.$query)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
        if ($query !== '') {
            expect($html)->toContain('ksg-customers-', 'ksg-sites-', 'ksg-staff-', __('admin.search_page.site_active'));
        }
    }

    // «Tài khoản của tôi» on the console (board 23, plane «Nền tảng»): the profile, and Tùy chọn with
    // the console's note in place of the notification table. Drawn for staff who have not turned the
    // authenticator app on yet: the page they land on, under the board's warning.
    $newcomer = User::factory()->create(['name' => 'Trần Thu Hà']);
    app(PlatformAccess::class)->onPlatform(fn () => $newcomer->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    foreach (['account-platform' => '/account', 'account-platform-prefs' => '/account?tab=prefs'] as $name => $path) {
        $this->flushSession();
        $html = $this->actingAs($newcomer)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }

    // The floating contact buttons: round buttons with a channel of the site's own, then the phone
    // bottom bar with the "Mua hàng" button (the site has two languages, so the language bar shows).
    // SMS is switched on but not filled in: the preview draws its place as an unfinished slot.
    $channels = [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678', 'tips' => ['vi' => 'Gọi ngay']],
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678'],
        ['key' => 'messenger', 'on' => true, 'value' => 'congtydemo'],
        ['key' => 'email', 'on' => false, 'value' => ''],
        ['key' => 'sms', 'on' => true, 'value' => ''],
        ['key' => 'c1', 'on' => true, 'value' => '/lien-he', 'icon' => 'ri-chat-3-line', 'name' => 'Đặt lịch', 'tips' => []],
    ];
    // Then the combined layout (round buttons on a computer, the bar on a phone, "Mua hàng" on) with a few
    // taps counted, "Mua hàng" among them.
    $looks = [
        'floating-contact' => ['theme' => 'vertical', 'layout' => 'vertical'],
        'floating-contact-bar' => ['theme' => 'horizontal', 'layout' => 'horizontal', 'buy' => ['enabled' => true, 'color' => '#f7b84b']],
        'floating-contact-combo' => ['theme' => 'horizontal', 'layout' => 'combo', 'buy' => ['enabled' => true, 'color' => '#f7b84b']],
    ];
    foreach ($looks as $name => $look) {
        if ($name === 'floating-contact-combo') {
            app(Tenancy::class)->enter(1, function (): void {
                ContactClickDaily::query()->create(['day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'channel' => 'zalo', 'placement' => 'bar', 'clicks' => 18]);
                ContactClickDaily::query()->create(['day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'channel' => 'phone', 'placement' => 'floating', 'clicks' => 7]);
                ContactClickDaily::query()->create(['day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'channel' => 'buy', 'placement' => 'bar', 'clicks' => 5]);
            });
        }
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'],
            ['value' => $look + ['enabled' => true, 'position' => 'right', 'offset_x' => 20, 'offset_y' => 24, 'channels' => $channels]]));
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/floating-contact')->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // "Tích hợp & Theo dõi": Google verified, Bing switched on but empty, Facebook off.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'verification'], ['value' => [
        'google' => ['on' => true, 'token' => 'abcDEF1234567890abcdEF-_xyz'],
        'bing' => ['on' => true, 'token' => ''],
        'facebook' => ['on' => false, 'token' => ''],
    ]]));
    // and Google Analytics 4 connected, so its «Gửi sự kiện thử» is drawn
    app(Tenancy::class)->enter(1, function (): void {
        SiteIntegration::query()->updateOrCreate(['provider' => 'ga4'], ['enabled' => true, 'public_id' => 'G-8XY2AVML7Q', 'load_strategy' => 'idle']);
        // both live chats: the second one's row says that only one shows
        SiteIntegration::query()->updateOrCreate(['provider' => 'tawk'], ['enabled' => true, 'public_id' => '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', 'load_strategy' => 'facade']);
        SiteIntegration::query()->updateOrCreate(['provider' => 'zalo_oa'], ['enabled' => true, 'public_id' => '1234567890', 'load_strategy' => 'facade']);
        // the webhook with a saved address, so its signing key block is drawn
        SiteIntegration::query()->updateOrCreate(['provider' => 'webhook'], ['enabled' => true, 'secret_last4' => '.com', 'secret_enc' => app(SecretBox::class)->encrypt(
            json_encode(['url' => 'https://hooks.example.com/catch/abc', 'key' => str_repeat('0123456789abcdef', 4)], JSON_THROW_ON_ERROR),
        )]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]);
    });
    // first on a plan without the tools (the saved ones paused, «Xem gói nâng cấp» for the owner), then with them
    $upsellWas = app(UpgradeInvitation::class)->isOn();
    $mailboxWas = config('support.mailbox');
    try {
        config(['support.mailbox' => 'support@example.test']);
        app(UpgradeInvitation::class)->set(true);
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/integrations')->assertOk()->getContent();
        expect($html)->toContain('data-state="plan-paused"', 'data-paused-chip', 'data-server-lock')->not->toContain('wire:click="sendTest(\'ga4\')"')
            ->and(Str::before(Str::after($html, 'data-state="plan-paused"'), e(__('admin.int.hero_title'))))->toContain('data-plan-lock-cta');
        file_put_contents($dir.'/integrations-paused.html', $html);
    } finally {
        app(UpgradeInvitation::class)->set($upsellWas);
        config(['support.mailbox' => $mailboxWas]);
    }
    enableTrackingIntegrations(1);
    // the privacy page still says no tracking tool is used, so the screen asks to correct it
    $privacy = app(Tenancy::class)->enter(1, function (): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Chính sách bảo mật', 'slug' => 'chinh-sach-bao-mat', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Cookie', 'paragraphs' => ['Website không dùng công cụ theo dõi.']]]]]]);

        return $entry;
    });
    try {
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/integrations')->assertOk()->getContent();
        expect($html)->toContain('Xác minh &amp; Công cụ', 'wire:model.live.blur="tokens.google"', 'wire:click="sendTest(\'ga4\')"', 'data-int-policy-note', 'data-int-chat="both"', '•••• •••• •••• cdef')->not->toContain(str_repeat('0123456789abcdef', 4));
        file_put_contents($dir.'/integrations.html', $html);
    } finally {
        app(Tenancy::class)->enter(1, fn () => $privacy->forceDelete());
        DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', 'tracking.integrations')->delete();
    }

    // "Bảo mật & Nâng cao": maintenance on with words in both languages and a reopen time ahead, as
    // the owner sees it; then the same page «Chỉ xem» for the website's admin.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => [
        'on' => true,
        'messages' => ['vi' => 'Chúng tôi đang cập nhật chuyên mục sản phẩm để phục vụ bạn tốt hơn.', 'en' => 'We are updating our product pages to serve you better.'],
        'reopens_at' => now()->addDays(2)->startOfHour()->utc()->toIso8601ZuluString(),
    ]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
    expect($html)->toContain('Chế độ bảo trì', 'wire:model.live.blur="messages.en"', 'Website đang bảo trì');
    file_put_contents($dir.'/advanced.html', $html);
    // the storefront's maintenance page, as «Xem trang khách sẽ thấy» opens it
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced/preview')->assertOk()->getContent();
    expect($html)->toContain('Website đang bảo trì', 'Chúng tôi đang cập nhật chuyên mục sản phẩm', 'sf-404__when');
    file_put_contents($dir.'/advanced-visitor.html', $html);
    // «Mã nhúng thêm»: the question before the first save that turns code on, then the code saved and
    // running (the four boxes, the chip «Đang chạy trên website»), which the admin then sees «Chỉ xem».
    enableTrackingIntegrations(1); // the embed code needs the tools' key, as a paid plan gives
    $asking = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleCode')->set('code.foot', '<script async src="https://chat.example.vn/widget.js"></script>')
        ->call('save')->assertSet('askCode', true));
    // the harness leaves the snapshot off the root once an action ran: put it back so the browser boots
    // the component, and swap it for the page's own root (from the div carrying its snapshot to the div closing it)
    $advancedWith = function (mixed $lw) use ($owner): string {
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($lw);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $lw->html(), 1);
        expect($root)->toContain('wire:snapshot=');
        $page = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
        expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*advanced-settings/', $page, $found, PREG_OFFSET_CAPTURE))->toBe(1);
        $from = $found[0][1];
        preg_match_all('~<div\b|</div>~', $page, $tags, PREG_OFFSET_CAPTURE, $from);
        $depth = 0;
        $to = null;
        foreach ($tags[0] as [$tag, $at]) {
            $depth += $tag === '</div>' ? -1 : 1;
            if ($depth === 0) {
                $to = $at + 6;
                break;
            }
        }
        expect($to)->not->toBeNull();

        return substr($page, 0, $from).$root.substr($page, (int) $to);
    };
    $ask = $advancedWith($asking);
    expect($ask)->toContain('role="alertdialog"', 'Bật mã nhúng thêm cho website?', 'data-adv-ask-ok');
    file_put_contents($dir.'/advanced-code-ask.html', $ask);
    // «Giới hạn nơi được vào trang quản trị»: a row left with a wrong address, then a save refused
    // because the list would lock the owner out (the preview's requests come from 127.0.0.1)
    $html = $advancedWith(app(Tenancy::class)->enter(1, function () use ($owner): mixed {
        $lw = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleIp')->call('addIpRow');
        $id = $lw->get('ips.1.id');

        return $lw->set('ips.1.address', '113.161.42')->set('ips.1.note', 'Văn phòng Đà Nẵng')->call('touchIp', $id);
    }));
    expect($html)->toContain('chưa đúng dạng địa chỉ mạng', 'Có địa chỉ bạn đang dùng');
    file_put_contents($dir.'/advanced-ip-bad.html', $html);
    $html = $advancedWith(app(Tenancy::class)->enter(1, fn (): mixed => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')->set('ips.0.address', '198.51.100.0/24')->set('ips.0.note', 'Văn phòng Đà Nẵng')->call('save')));
    expect($html)->toContain('Chưa lưu: danh sách này sẽ chặn chính bạn.', 'Thêm địa chỉ đang dùng');
    file_put_contents($dir.'/advanced-ip-lock.html', $html);
    // saved and on (127.0.0.1 listed, so the preview itself still gets in): advanced-code and
    // advanced-ro below show it as the owner and, «Chỉ xem», as the website's admin
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'admin_access', 'key' => 'ip_limit'], ['value' => [
        'on' => true,
        'entries' => [
            ['address' => '203.0.113.0/24', 'note' => 'Văn phòng Đà Nẵng'],
            ['address' => '127.0.0.1', 'note' => 'Máy bạn đang dùng'],
            ['address' => '2001:db8:1234:5678::/64', 'note' => 'Mạng IPv6 của văn phòng'],
        ],
    ]]));
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'embed_code'], ['value' => [
        'on' => true,
        'code' => [
            'head' => '',
            'body_top' => '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-ABC123" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>',
            'body_end' => '',
            'foot' => "<script async src=\"https://chat.example.vn/widget.js\"></script>\n<script>window.chatId = 'av-01';</script>",
        ],
        'acknowledged_at' => now()->subDay()->utc()->toIso8601ZuluString(),
        'acknowledged_by' => $owner->id,
    ]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
    expect($html)->toContain('Đang chạy trên website', 'data-adv-code-box="head"', 'data-adv-code-box="foot"', 'Khuyên dùng', 'Đang giới hạn', 'data-adv-ip-row="3"')
        ->not->toContain('<script>window.chatId');
    file_put_contents($dir.'/advanced-code.html', $html);
    $siteAdmin = blockLibraryUser(1, 'admin');
    // «Thanh toán & hóa đơn»: its three tabs empty and with orders, one order in each state, the invoice
    // details refused and being saved, and what a member without the right reads.
    renderCustomerBillingPreview($dir, $owner, $siteAdmin);
    $this->flushSession();
    $html = $this->actingAs($siteAdmin)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
    expect($html)->toContain('Chỉ xem', 'nên chỉ xem được', 'data-adv-code-box="foot"', 'readonly', 'data-adv-ip-row="3"')->not->toContain('data-adv-ip-remove');
    file_put_contents($dir.'/advanced-ro.html', $html);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'admin_access')->first()?->delete());
    app(Tenancy::class)->enter(1, fn () => $siteAdmin->removeRole('admin')); // the members screens below list the site's own people only
    $this->flushSession();

    // "Chuyển hướng": rows the system made and rows added by hand, a temporary one, a loop pair and a
    // long address; the add dialog open with a field error; and the Trash with one row.
    app(Tenancy::class)->enter(1, function (): void {
        $page = Entry::query()->where('type', 'page')->firstOrFail();
        foreach ([
            ['/san-pham/do-ga-phay-cnc-5-truc-cho-chi-tiet-hang-khong-va-y-te', '/san-pham/do-ga-cnc-5-truc', 301, 'manual', null],
            ['/tin-tuc/khai-truong-xuong-moi', '/tin-tuc/xuong-moi-tai-phu-nghia', 301, 'auto', $page->id],
            ['/khuyen-mai-tet', '/bang-gia', 302, 'manual', null],
            ['/vong-a', '/vong-b', 301, 'manual', null],
            ['/vong-b', '/vong-a', 301, 'manual', null],
            // another website's address, with the website's switch off: listed with its host, marked not running
            ['/doi-tac', 'https://doitac.example/gioi-thieu', 302, 'manual', null],
        ] as [$from, $to, $code, $source, $entryId]) {
            Redirect::query()->create(['locale' => 'vi', 'from_path' => $from, 'to_path' => $to, 'status_code' => $code, 'source' => $source, 'entry_id' => $entryId]);
        }
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/trang-cu-da-xoa', 'to_path' => '/lien-he', 'status_code' => 301, 'source' => 'manual'])->delete();
    });
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/redirects')->assertOk()->getContent();
    expect($page)->toContain('/khuyen-mai-tet', 'Chuyển tạm', 'Đi tới website khác: doitac.example');
    file_put_contents($dir.'/redirects.html', $page);
    $open = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(RedirectSettings::class)
        ->call('openAdd')->set('edFrom', '/gioi-thieu-cu')->set('edTo', 'https://trang-khac.example/x')->assertHasErrors(['edTo'])->html());
    file_put_contents($dir.'/redirects-add.html', str_replace('</body>', $open.'</body>', $page));
    $this->flushSession();
    $trash = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/redirects?tab=trash')->assertOk()->getContent();
    expect($trash)->toContain('/trang-cu-da-xoa');
    file_put_contents($dir.'/redirects-trash.html', $trash);

    // "Đường dẫn": the cards as stored; a drafted change with its preview of the addresses that move;
    // a change still being applied (read-only cards, the notice that refreshes itself); and the
    // addresses a finished run could not move, each with what to do, «Thử lại» and «Đã hiểu».
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/permalinks')->assertOk()->getContent();
    expect($page)->toContain('Khuyên dùng', 'Phẳng');
    file_put_contents($dir.'/permalinks.html', $page);
    $draft = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(PermalinkSettings::class)
        ->set('draft.pages.pattern', 'base')->set('draft.pages.base', 'trang-moi')->html());
    expect($draft)->toContain('/trang-moi/lien-he');
    file_put_contents($dir.'/permalinks-change.html', str_replace('</body>', $draft.'</body>', $page));
    app(Tenancy::class)->enter(1, fn () => app(PermalinkConfig::class)->stage(['pages' => ['pattern' => 'base', 'base' => 'trang']], now()->utc()->toIso8601String()));
    $this->flushSession();
    $pending = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/permalinks')->assertOk()->getContent();
    expect($pending)->toContain('Đang đổi đường dẫn');
    file_put_contents($dir.'/permalinks-pending.html', $pending);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'permalinks')->delete());
    app(Tenancy::class)->enter(1, fn () => app(PermalinkConfig::class)->saveRun([
        'phase' => PermalinkConfig::RUN_DONE, 'sections' => ['pages'], 'kind' => 1, 'after' => 0, 'beat' => now()->utc()->toIso8601String(), 'failed' => 1,
        'failures' => [['section' => 'pages', 'type' => 'page', 'title' => 'Chính sách bảo hành và đổi trả sản phẩm', 'locale' => 'vi', 'old' => '/chinh-sach-bao-hanh-va-doi-tra-san-pham', 'new' => '/trang/chinh-sach-bao-hanh-va-doi-tra-san-pham', 'reason' => 'too_long']],
    ]));
    $this->flushSession();
    $failedRun = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/permalinks')->assertOk()->getContent();
    expect($failedRun)->toContain('1 địa chỉ chưa đổi được', 'Đã hiểu');
    file_put_contents($dir.'/permalinks-failed.html', $failedRun);
    app(Tenancy::class)->enter(1, fn () => app(PermalinkConfig::class)->saveRun(null));
    app(PermalinkConfig::class)->flush();

    // "Thông tin chung" filled from the older brand setting, as a site has it before its first save
    // (long names, so a clipped label or a sideways scroll shows up).
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => [
        'name' => 'Công ty Demo', 'legal_name' => 'Công ty Trách nhiệm Hữu hạn Cơ khí Chính xác Demo Việt Nam',
        'address' => 'Lô CN-07, Khu công nghiệp Phú Nghĩa, Chương Mỹ, Hà Nội', 'phone' => '0912 345 678',
        'email' => 'lienhe@congtydemo.vn', 'tax_id' => '0109876543', 'license' => '0109876543',
    ]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/general')->assertOk()->getContent();
    expect($html)->toContain('Tên pháp lý đầy đủ (theo giấy phép)', 'wire:model.live.blur="form.legalName"');   // the values ride in the Livewire snapshot
    file_put_contents($dir.'/general.html', $html);

    // "Sản phẩm" as a site that presents its products and as one that sells them (the fields differ); the
    // mode goes back afterwards, the screens below read it.
    foreach (['brochure' => 'settings-catalog', 'commerce' => 'settings-catalog-selling'] as $mode => $screen) {
        $before = app(Tenancy::class)->enter(1, function () use ($mode): ?array {
            $row = SiteSetting::query()->where('group_name', 'catalog')->where('key', 'mode')->first();
            SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => $mode]]);

            return $row?->value;
        });
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/catalog')->assertOk()->getContent();
        expect($html)->toContain(__('catalog.contact_label_label'), __($mode === 'commerce' ? 'catalog.out_of_stock_label' : 'catalog.reference_price_label'));
        file_put_contents($dir.'/'.$screen.'.html', $html);
        app(Tenancy::class)->enter(1, function () use ($before): void {
            $row = SiteSetting::query()->where('group_name', 'catalog')->where('key', 'mode')->firstOrFail();
            $before === null ? $row->delete() : $row->update(['value' => $before]);
        });
    }

    renderBrandVoicePreview($dir, $owner);

    // "Google & mạng xã hội" with long default texts and a custom robots.txt (the Google
    // preview shows where it cuts), and again with the "hide from Google" question open.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'seo', 'key' => 'config'], ['value' => [
        'titles' => ['vi' => 'Công ty Demo — gia công cơ khí chính xác CNC 5 trục cho ngành ô tô, điện tử và khuôn mẫu'],
        'descriptions' => ['vi' => 'Gia công CNC 5 trục, tiện, phay, mài chính xác đến 0,005 mm cho khách hàng trong nước và xuất khẩu sang Nhật Bản, Hàn Quốc, châu Âu. Giao hàng đúng hẹn, báo giá trong 24 giờ.'],
        'template' => '%tieu-de% | %ten-website%', 'robots' => "User-agent: *\nDisallow: /gio-hang\nDisallow: /tim-kiem",
    ]]));
    // Its AI bot card reads a kept check: no request leaves the machine (the site answers through
    // Http::fake, the check is queued nowhere). This text blocks some pages for every bot, so the
    // card says so and the note under robots.txt names them.
    Queue::fake();
    app()->instance(SafeHttp::class, new SafeHttp(static fn (string $host): array => ['93.184.216.34']));
    $served = "User-agent: *\nDisallow:";
    Http::fake(static function (Request $request) use (&$served) {
        return str_ends_with($request->url(), '/robots.txt') ? Http::response($served, 200) : Http::response('<!doctype html><title>Trang chủ</title>', 200);
    });
    app(AiCrawlerCheck::class)->run(1);
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/seo')->assertOk()->getContent();
    expect($page)->toContain('wire:model.live.blur="form.template"', 'data-template-insert', 'data-share-change', 'bsSeoFields(', 'data-ai-check', 'data-robots-note');
    file_put_contents($dir.'/seo.html', $page);
    $open = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(SeoSettings::class)
        ->call('toggleIndexable')->assertSet('confirmHide', true)->html());
    expect($open)->toContain('role="alertdialog"', 'Google sẽ gỡ website');
    file_put_contents($dir.'/seo-hide.html', str_replace('</body>', $open.'</body>', $page));

    // The card in its other states, the robots.txt text cleared: all clear; a check under way; and
    // a service in front adding a block, just checked (the button waits for the minute).
    app(Tenancy::class)->enter(1, function (): void {
        $seo = SiteSetting::query()->where('group_name', 'seo')->where('key', 'config')->firstOrFail();
        $seo->update(['value' => ['robots' => ''] + (array) $seo->value]);
    });
    $aiShot = function (string $name, string $expect) use ($owner, $dir): void {
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/seo')->assertOk()->getContent();
        expect($html)->toContain($expect)->not->toContain('data-robots-note');
        file_put_contents($dir.'/'.$name.'.html', $html);
    };
    $aiShot('seo-ai-ok', 'data-tone="done"');
    app(AiCrawlerCheck::class)->markRunning(1);
    $aiShot('seo-ai-busy', 'data-tone="wait"');
    app(AiCrawlerCheck::class)->clearRunning(1);
    $served = "User-agent: *\nDisallow:\n\nUser-agent: GPTBot\nDisallow: /\n\nUser-agent: ClaudeBot\nDisallow: /";
    app(AiCrawlerCheck::class)->run(1);
    RateLimiter::hit('seo-ai-check:1', 60);
    $aiShot('seo-ai-warn', 'Mỗi phút chỉ kiểm được 1 lần.');

    // The share image slot holding a picture from the library, its long file name wrapped, never clipped.
    $shareHash = hash('sha256', random_bytes(16));
    $share = app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => 'anh-chia-se', 'hash' => $shareHash,
        'original_filename' => 'anh-chia-se-facebook-zalo-nha-xuong-gia-cong-co-khi-chinh-xac-phu-nghia-2026.jpg',
        'storage_key' => 's/library/anh-chia-se-'.substr($shareHash, 0, 12).'.jpg',
        'mime' => 'image/jpeg', 'size' => 182_000, 'width' => 1200, 'height' => 630,
    ]));
    app(Tenancy::class)->enter(1, fn () => app(SetBrandImages::class)->handle(['og_image' => $share->storage_key]));
    $aiShot('seo-image', 'aria-label="Gỡ ảnh"');

    // «Đưa website lên Google» with its four tasks: for these two shots the website has its own
    // primary domain (the platform address is never on Google) and a Google code; first one main task
    // done, then all three (with «Ẩn danh sách này»). Everything is put back afterwards.
    $ggDb = DB::connection('pgsql_admin');
    $ggPrimary = $ggDb->table('domains')->where('site_id', 1)->where('is_primary', true)->pluck('id')->all();
    $ggDb->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    $ggDomain = $ggDb->table('domains')->insertGetId(['site_id' => 1, 'hostname' => 'congtydemo-google.vn', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $ggCodes = app(Tenancy::class)->enter(1, fn (): mixed => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'verification')->first()?->value);
    $ggSet = fn (string $group, string $key, array $value) => app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => $group, 'key' => $key], ['value' => $value]));
    $ggSet('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    $aiShot('seo-gg', 'data-google-step="s" data-done="false"');
    $ggSet('seo', 'google_steps', ['marks' => ['s' => true, 'g' => true], 'hidden' => false]);
    $aiShot('seo-gg-done', 'Ẩn danh sách này');
    app(Tenancy::class)->enter(1, function () use ($ggCodes): void {
        SiteSetting::query()->where('group_name', 'seo')->where('key', 'google_steps')->delete();
        $codes = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'verification')->first();
        if (is_array($ggCodes)) {
            $codes?->update(['value' => $ggCodes]);
        } else {
            $codes?->delete();
        }
    });
    $ggDb->table('domains')->where('id', $ggDomain)->delete();
    $ggDb->table('domains')->whereIn('id', $ggPrimary)->update(['is_primary' => true]);

    // "Giao diện website": a logo from the library with a long file name (wrapped, never clipped),
    // the dark logo and the favicon still empty, and the row saying who saved last.
    $logoHash = hash('sha256', random_bytes(16));
    $logo = app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => 'logo-cong-ty', 'hash' => $logoHash,
        'original_filename' => 'logo-cong-ty-co-khi-chinh-xac-demo-viet-nam-ban-ngang-nen-trong-suot-2026.png',
        'storage_key' => 's/library/logo-cong-ty-'.substr($logoHash, 0, 12).'.png',
        'mime' => 'image/png', 'size' => 24_000, 'width' => 640, 'height' => 160,
    ]));
    $this->actingAs($owner);
    app(Tenancy::class)->enter(1, fn () => app(SetBrandImages::class)->handle(['logo' => $logo->storage_key]));
    // A header setting, so the phone menu card is drawn too (tone dark, brand accent: the swatch shows).
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['drawer_tone' => 'dark', 'drawer_accent' => 'brand']]));
    // The notice bar switched on, so its text field is drawn too.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'notice'], ['value' => ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ 2/9: nhận yêu cầu báo giá, trả lời từ ngày 3/9.']]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/appearance')->assertOk()->getContent();
    expect($html)->toContain('data-look-slot="logo"', 'data-set-stamp', 'data-look-share', 'Cập nhật lần cuối', 'Màu nhấn của menu', 'data-look-search', 'Có tìm kiếm');
    file_put_contents($dir.'/appearance.html', $html);

    // "Ngôn ngữ website": Vietnamese the default, English public, Japanese written but hidden (its
    // sub-line names the /ja/ address), the rest off; then the question before changing the default.
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->updateOrCreate(['locale' => 'ja'], ['enabled' => true, 'is_public' => false, 'is_default' => false]));
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/languages')->assertOk()->getContent();
    expect($page)->toContain('data-lng-row="vi"', 'data-lng-row="ja"', 'role="switch"', 'Chỉ soạn nội bộ');
    file_put_contents($dir.'/langs.html', $page);
    $ask = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(LanguageSettings::class)
        ->call('chooseDefault', 'en')->assertSet('asking', true)->html());
    expect($ask)->toContain('role="alertdialog"', 'Đổi ngôn ngữ mặc định sang English?');
    file_put_contents($dir.'/langs-ask.html', str_replace('</body>', $ask.'</body>', $page));

    // The post editor with its short description and Google title and description filled, long
    // enough that the meters show their bands and the Google preview shows where it cuts the text; a
    // featured image with its «Mô tả ảnh» under it.
    $post = app(Tenancy::class)->enter(1, function () use ($owner, $logo): Entry {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'cover_media_id' => $logo->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Khánh thành nhà xưởng gia công cơ khí chính xác mới tại Khu công nghiệp Phú Nghĩa', 'slug' => 'khanh-thanh-nha-xuong', 'status' => 'draft',
            'excerpt' => 'Nhà xưởng mới rộng 5.000 m² với dây chuyền CNC 5 trục giúp rút ngắn thời gian giao hàng còn một nửa cho khách hàng trong nước và xuất khẩu.',
            'seo_title' => 'Khánh thành nhà xưởng cơ khí chính xác mới tại Phú Nghĩa, Hà Nội năm 2026',
            'seo_description' => 'Nhà xưởng mới rộng 5.000 m² với dây chuyền CNC 5 trục, rút ngắn thời gian giao hàng còn một nửa cho khách hàng trong nước và xuất khẩu sang Nhật Bản, Hàn Quốc.',
            'cover_alt' => 'Thợ đứng máy phay CNC 5 trục trong nhà xưởng mới',
            'body' => ['blocks' => []]]);
        // «Thẻ» (board 07): two tags, so «Thêm tùy chọn» opens on its cards
        app(EntryTags::class)->assign($entry, 'vi', ['Máy phay 5 trục', 'CNC']);

        return $entry;
    });
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$post->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-seo-fields', 'wire:model="excerpt"', 'id="entry-cover-alt"', 'data-post-tags', 'Bỏ thẻ CNC');
    file_put_contents($dir.'/post-editor.html', $html);
    // The language bar (board 07) on the English version: written in part (title, link and short
    // description), Japanese not written yet (switched on above: the test's app keeps the site's
    // languages read before that), Vietnamese the source.
    app(Tenancy::class)->enter(1, fn () => app(App\Modules\Tenancy\Context\SiteLocale::class)->forget());
    app(Tenancy::class)->enter(1, fn () => $post->translations()->create(['locale' => 'en', 'title' => 'New precision machining plant opens in Phu Nghia Industrial Park',
        'slug' => 'new-precision-plant', 'status' => 'draft', 'excerpt' => 'A 5,000 m² plant with 5-axis CNC lines halves delivery times.', 'body' => ['blocks' => []]]));
    $en = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$post->ulid.'/edit?locale=en')->assertOk()->getContent();
    file_put_contents($dir.'/post-editor-en.html', $en);
    expect($html)->toContain('data-lang-bar', 'data-lb-pill="en"')
        ->and($en)->toContain('data-lang-bar', 'data-current="en"', 'data-lb-pill="ja" data-k="empty"', 'data-lb-pill="en" data-k="partial"');
    // «Ảnh đại diện» (board 07): «Đổi ảnh» opens the shared «Chọn ảnh» dialog for one picture, and
    // «Bỏ ảnh» says «Đã gỡ ảnh đại diện» with «Hoàn tác».
    expect($html)->toContain('aria-controls="entry-cover-where"', e(__('entries.ed.cover_change')));
    $coverPick = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $post->ulid])
        ->call('openCoverPicker')->assertSet('imagePickerMode', 'single')->html());
    expect($coverPick)->toContain('role="dialog"', e(__('media.picker_note_cover')));
    file_put_contents($dir.'/post-editor-cover-picker.html', str_replace('</body>', $coverPick.'</body>', $html));
    // «Chụp ảnh» (board 13): one camera state shows at a time and the rest carry `hidden`, which axe
    // skips; the dump shows every state, the failed-send line and the taken photos at once.
    $camera = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $post->ulid])
        ->call('openCoverPicker')->call('setPickerTab', 'upload')->call('openPickerSource', 'camera')->assertSet('pickerSource', 'camera')->html());
    $cameraDoc = HTMLDocument::createFromString(str_replace('</body>', $camera.'</body>', $html), LIBXML_NOERROR);
    $cameraPane = $cameraDoc->querySelector('[data-picker-camera]');
    expect($cameraPane)->not->toBeNull();
    $cameraStates = [];
    foreach ($cameraPane->querySelectorAll('[data-cam-state]') as $state) {
        $cameraStates[] = $state->getAttribute('data-cam-state');
    }
    foreach ($cameraPane->querySelectorAll('[hidden]') as $part) {
        $part->removeAttribute('hidden');
    }
    expect($cameraStates)->toBe(['live', 'shot', 'denied', 'busy', 'none'])
        ->and($cameraPane->querySelector('[data-cam-send-err][role="alert"]'))->not->toBeNull()
        ->and($cameraPane->querySelector('[hidden]'))->toBeNull();
    file_put_contents($dir.'/media-picker-camera.html', $cameraDoc->saveHtml());
    $coverGone = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $post->ulid])
        ->call('clearCover')->html());
    expect($coverGone)->toContain(e(__('entries.ed.cover_removed')), 'wire:click="undoCoverRemoval"', 'border-dashed');
    file_put_contents($dir.'/post-editor-cover-removed.html', str_replace('</body>', $coverGone.'</body>', $html));
    // A new post: the frame's header says «Thêm mới», Xem trước waits for the first save, no Trash.
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/create?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-child-screen', 'data-guide="preview"')->not->toContain('wire:click="trash"');
    file_put_contents($dir.'/post-new.html', $html);

    // "Chuyên mục" of the news section: a small tree as deep as it may go (three levels), one category translated,
    // long enough names that a clipped name or a sideways scroll shows up. «Tin công ty» keeps blocks of its own
    // above its list and the website has a default below every list (the drawer's «Khối trên / dưới danh sách»).
    $company = app(Tenancy::class)->enter(1, function (): Taxonomy {
        $root = Taxonomy::query()->whereKey(ContentSection::query()->where('key', 'posts')->value('taxonomy_id'))->firstOrFail();
        $make = fn (string $name, ?Taxonomy $parent, array $names = []): Taxonomy => app(CreateTaxonomy::class)
            ->handle('post_cat', $parent, new TaxonomyData(names: ['vi' => $name] + $names));
        $company = $make('Tin công ty', $root, ['en' => 'Company news']);
        $make('Sự kiện và hội chợ triển lãm ngành cơ khí chính xác', $company);
        $make('Hội chợ Mechanical Expo', $company);
        $know = $make('Kiến thức', $root);
        $make('Gia công CNC', $know);
        $make('Khuyến mãi', $root);
        Taxonomy::query()->whereKey($company->id)->update(['meta' => ['layout_blocks' => ['before_list' => ['vi' => ['blocks' => [
            ['type' => 'features', 'props' => ['heading' => 'Vì sao khách hàng chọn chúng tôi?']],
            ['type' => 'cta', 'props' => ['heading' => 'Đăng ký nhận bản tin hằng tháng']],
        ]]]]]]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'layout_blocks'], ['value' => [
            'after_list' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Cần tư vấn thêm? Gọi cho chúng tôi']]]]],
        ]]);

        return $company;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-bs-lazy="bsCategories"', 'Gia công CNC', 'data-cover-filled', e(__('categories.ui_drop_cover_title')));
    file_put_contents($dir.'/categories.html', $html);
    // the same with «Dịch» in the drawer (the month's words and the button), and locked on a plan without AI words
    [$aiKey, $aiWords, $upsellWas] = [config('ai.providers.anthropic.key'), config('bs-ai.words_monthly'), app(UpgradeInvitation::class)->isOn()];
    config(['ai.providers.anthropic.key' => 'preview-only-not-a-key']);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-ai-quota', 'data-ai-translate');
    file_put_contents($dir.'/categories-ai.html', $html);
    config(['bs-ai.words_monthly' => 0]);
    app(UpgradeInvitation::class)->set(true);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-ai-locked', 'data-plan-lock-cta');
    file_put_contents($dir.'/categories-ai-lock.html', $html);
    app(UpgradeInvitation::class)->set($upsellWas);
    config(['ai.providers.anthropic.key' => $aiKey, 'bs-ai.words_monthly' => $aiWords]);
    // «Sửa trong Trình dựng trang» on its band above the list: the category's own blocks in the builder.
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies/'.$company->ulid.'/bands/before_list')->assertOk()->getContent();
    expect($html)->toContain('Vì sao khách hàng chọn chúng tôi?', e(__('blocks.editor_save_back')));
    file_put_contents($dir.'/categories-band.html', $html);
    // The same tree while support staff are signed in for the owner: it only looks.
    $staff = User::factory()->withAuthenticatorApp()->create(['name' => 'Lê Hoàng Phúc']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $html = $this->withSession(['support_session' => [
        'staff_id' => $staff->id, 'staff_label' => 'Lê Hoàng Phúc', 'member_id' => $owner->id, 'reason' => 'Khách nhờ xếp lại chuyên mục',
        'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null,
    ]])->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain(e(__('categories.ui_support_banner')));
    file_put_contents($dir.'/categories-support.html', $html);
    $this->flushSession();

    // The post editor's «Chuyên mục» card (board 07): a post filed under two categories of its section and
    // one of another (that section's name beside it), «Chuyên mục chính» under the list, «Thêm chuyên mục
    // mới» for the owner. The post and the category made for it are taken away again: the screens
    // below count their own.
    $tech = null;
    $filed = app(Tenancy::class)->enter(1, function () use ($owner, &$tech): Entry {
        $jobs = Taxonomy::query()->whereKey(ContentSection::query()->where('key', 'pv-jobs')->value('taxonomy_id'))->firstOrFail();
        $tech = app(CreateTaxonomy::class)->handle('post_cat', $jobs, new TaxonomyData(names: ['vi' => 'Kỹ thuật viên']));
        $id = fn (string $name): int => (int) Taxonomy::query()->where('vocabulary', 'post_cat')
            ->whereHas('translations', fn ($q) => $q->where('name', $name))->value('id');
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Tuyển kỹ thuật viên vận hành máy CNC', 'slug' => 'tuyen-ky-thuat-vien-cnc',
            'status' => 'draft', 'body' => ['blocks' => []]]);
        $entry->assignCategories([$id('Tin công ty'), $id('Gia công CNC'), $tech->id]);

        return $entry;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$filed->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('id="entry-cat-main"', 'Kỹ thuật viên', 'Tuyển dụng', __('entries.ed.cat_add'));
    file_put_contents($dir.'/post-editor-categories.html', $html);
    app(Tenancy::class)->enter(1, function () use ($filed, $tech): void {
        $filed->forceDelete();
        $tech?->translations()->delete();
        $tech?->delete();
    });

    // «Thông tin tuyển dụng» (board 07): a post filed under a category that lists jobs, with three boxes (one
    // «Nổi bật»), «Hạn nộp» and «Nhãn trên thẻ», so the four boxes are used: the suggestions wait and say why.
    // Taken away again, as above.
    [$jobPost, $jobList] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $list = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Việc làm kỹ thuật']));
        Taxonomy::query()->whereKey($list->id)->update(['list_template' => 'grid-job']);
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => [
            'facts' => [
                ['text' => ['vi' => 'Nhà máy 2 – Thạch Thất'], 'tone' => 'plain'],
                ['text' => ['vi' => 'Toàn thời gian · SL: 3'], 'tone' => 'plain'],
                ['text' => ['vi' => 'Lương: 9 – 14 triệu/tháng'], 'tone' => 'accent'],
                ['text' => ['vi' => 'Hạn nộp: 15/12/2026', 'en' => 'Apply by: 15/12/2026'], 'tone' => 'plain'],
            ],
            'badge' => ['vi' => 'Tuyển gấp'],
        ]]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Kỹ thuật viên vận hành máy CNC', 'slug' => 'ky-thuat-vien-van-hanh-cnc',
            'status' => 'draft', 'body' => ['blocks' => []]]);
        $entry->assignCategories([$list->id]);

        return [$entry, $list];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$jobPost->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-entry-job', 'data-more-open', e(__('entries.ed.job_full', ['max' => 4])), 'Hạn nộp: 15/12/2026', 'Tuyển gấp');
    file_put_contents($dir.'/post-editor-job.html', $html);
    app(Tenancy::class)->enter(1, function () use ($jobPost, $jobList): void {
        $jobPost->forceDelete();
        $jobList->translations()->delete();
        $jobList->delete();
    });

    // The news list (Tin tức): posts in the categories above, with cover pictures, several statuses
    // and two authors, as the posts variant of the list board shows them. A cover is the picture's
    // row (cover_media_id: a key in meta is no cover); here two rows whose address is swapped below for
    // an image the preview server has, and one post in three has none (the placeholder).
    $mediaConfig = config('media');
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'http://'.ADMIN_PREVIEW_HOST]);
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $writer = User::query()->create(['name' => 'Trần Thị Lan', 'email' => 'lan@'.ADMIN_PREVIEW_HOST, 'password' => 'a-strong-password']);
        $cat = fn (string $name): int => (int) Taxonomy::query()->where('vocabulary', 'post_cat')
            ->whereHas('translations', fn ($q) => $q->where('name', $name))->value('id');
        $covers = array_map(fn (string $file): int => Media::query()->create(['collection' => 'library', 'slug' => $file, 'hash' => hash('sha256', $file),
            'original_filename' => $file.'.png', 'storage_key' => 's/library/'.$file.'-'.substr(hash('sha256', $file), 0, 12).'.png', 'mime' => 'image/png', 'size' => 4_000])->id, ['logo-sm', 'logo-light']);
        $rows = [
            ['Khánh thành nhà xưởng gia công cơ khí chính xác mới tại Phú Nghĩa', 'khanh-thanh-nha-xuong-moi', 'published', 'Tin công ty', 0],
            ['Những điều nên biết trước khi đặt gia công CNC', 'dieu-nen-biet-truoc-khi-dat-gia-cong', 'published', 'Gia công CNC', 1],
            ['Thông báo lịch nghỉ Tết Nguyên đán 2027', 'lich-nghi-tet-2027', 'scheduled', 'Tin công ty', 0],
            ['Chọn vật liệu thép cho chi tiết chịu mài mòn', 'chon-vat-lieu-thep', 'draft', 'Kiến thức', 1],
            ['Ưu đãi 10% cho đơn gia công đầu tiên', 'uu-dai-don-dau-tien', 'draft', 'Khuyến mãi', 0],
            ['Tham gia Hội chợ Mechanical Expo 2026', 'hoi-cho-mechanical-expo-2026', 'archived', 'Hội chợ Mechanical Expo', 1],
        ];
        foreach ($rows as $i => [$title, $slug, $status, $category, $byWriter]) {
            $hash = hash('sha256', $slug);
            Media::query()->create(['collection' => 'library', 'slug' => 'anh-'.$slug, 'hash' => $hash,
                'original_filename' => 'anh-'.$slug.'.jpg', 'storage_key' => 's/library/anh-'.$slug.'-'.substr($hash, 0, 12).'.jpg',
                'mime' => 'image/jpeg', 'size' => 120_000, 'width' => 1200, 'height' => 800]);
            $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'author_id' => $byWriter ? $writer->id : $owner->id,
                'view_count' => [1240, 860, 0, 0, 35, 410][$i],
                'cover_media_id' => $i % 3 === 2 ? null : $covers[$i % 2], 'meta' => [],
                'published_at' => $status === 'scheduled' ? now()->addDays(20) : ($status === 'draft' ? null : now()->subDays($i + 1))]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
            if ($i === 0) {
                $entry->translations()->create(['locale' => 'en', 'title' => 'New precision machining workshop opens', 'slug' => 'new-workshop-opens', 'status' => 'draft', 'body' => ['blocks' => []]]);
            }
            if (($id = $cat($category)) > 0) {
                $entry->taxonomies()->attach($id, ['position' => 0, 'site_id' => 1]);
            }
        }
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section=posts')->assertOk()->getContent();
    expect($html)->toContain('Khánh thành nhà xưởng gia công', 'data-role-note', 'Kiến thức › Gia công CNC', 'loading="lazy"', 'data-img="0"');
    // No file stands behind the two cover rows: the page names the preview server's pictures instead.
    $swap = static fn (string $page): string => (string) preg_replace('~s/library/(logo-sm|logo-light)-[0-9a-f]{12}\.png~', 'images/admin/$1.png', $page);
    // Both cover rows are drawn, each by its own stored address (the sidebar logo holds the swapped path
    // without a width, so that path alone would prove nothing).
    expect($html)->toContain('s/library/logo-sm-', 's/library/logo-light-');
    $html = $swap($html);
    expect($html)->toContain('/images/admin/logo-sm.png?w=', '/images/admin/logo-light.png?w=')
        ->not->toContain('s/library/logo-sm-')
        ->not->toContain('s/library/logo-light-');
    file_put_contents($dir.'/post-list.html', $html);

    // The same list's other states for axe: a search that matches nothing («Bỏ lọc»), and the
    // Trash with one post in it (each row tells the days it has left).
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section=posts&q=khong-co-bai-nao-khop')->assertOk()->getContent();
    file_put_contents($dir.'/post-list-nomatch.html', $swap($html));
    app(Tenancy::class)->enter(1, fn () => Entry::query()->where('type', 'post')->where('status', 'archived')->firstOrFail()->delete());
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section=posts&tab=trash')->assertOk()->getContent();
    expect($html)->toContain('Tham gia Hội chợ Mechanical Expo 2026');
    file_put_contents($dir.'/post-list-trash.html', $swap($html));
    config(['media' => $mediaConfig]);

    // The product editor with the same shared Google part (no short description: a product has
    // none). The catalog is switched on only now, so the screens above keep their menus.
    $product = app(Tenancy::class)->enter(1, function (): Product {
        SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
        $product = Product::query()->create(['status' => 'draft', 'sku' => 'DG-CNC-001', 'price' => 12500000]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá kẹp phôi CNC 5 trục', 'slug' => 'do-ga-kep-phoi-cnc-5-truc',
            'seo_title' => 'Đồ gá kẹp phôi CNC 5 trục', 'seo_description' => '']);

        return $product;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$product->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-seo-fields')->not->toContain('wire:model="excerpt"');
    file_put_contents($dir.'/product-editor.html', $html);
    // The picture strip with two pictures and videos (one with a long title), for the strip's screenshots.
    $withVideos = app(Tenancy::class)->enter(1, function (): Product {
        $item = Product::query()->create(['status' => 'draft', 'price' => 9000, 'meta' => ['videos' => [
            ['yt' => 'dQw4w9WgXcQ', 'title' => 'Cắt thử thép'], ['yt' => 'aaaaaaaaaaa', 'title' => ''],
            ['yt' => 'bbbbbbbbbbb', 'title' => 'Một tiêu đề video rất dài để thử việc cắt chữ và xuống dòng trong ô nhỏ'],
        ]]]);
        $item->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan có video', 'slug' => 'mui-khoan-co-video']);
        foreach ([0, 1] as $position) {
            $media = Media::query()->create(['collection' => 'library', 'slug' => "strip-{$position}", 'hash' => hash('sha256', "strip{$position}"), 'storage_key' => "s/library/strip-{$position}.png",
                'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024, 'original_filename' => "anh-{$position}.png"]);
            $item->images()->create(['media_id' => $media->id, 'position' => $position]);
        }

        return $item;
    });
    $this->flushSession();
    $strip = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$withVideos->ulid.'/edit')->assertOk()->getContent();
    expect($strip)->toContain('data-vid-i="2"', 'ped-yt');
    file_put_contents($dir.'/product-editor-videos.html', $strip);
    // The language bar (board 09) on the English version: the name and link written, Japanese not yet,
    // Vietnamese the source; the product's own cards locked with «Chung».
    app(Tenancy::class)->enter(1, fn () => $product->translations()->create(['locale' => 'en', 'name' => '5-axis CNC workholding fixture', 'slug' => 'cnc-5-axis-fixture']));
    $en = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$product->ulid.'/edit?locale=en')->assertOk()->getContent();
    file_put_contents($dir.'/product-editor-en.html', $en);
    expect($html)->toContain('data-lang-bar', 'data-lb-pill="en"')->not->toContain('data-shared-chip')
        ->and($en)->toContain('data-lang-bar', 'data-current="en"', 'data-lb-pill="ja" data-k="empty"', 'data-lb-pill="en" data-k="partial"', 'data-shared-chip');
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/create')->assertOk()->getContent();
    expect($html)->toContain('data-child-screen', 'ped-child-mi')->not->toContain('wire:click="trash"');
    file_put_contents($dir.'/product-new.html', $html);

    // Trình đơn on a selling site: a products section with one category and a header setting, so the
    // phone menu area shows its note about the products tab.
    app(Tenancy::class)->enter(1, function (): void {
        $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $root->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm', 'slug' => 'san-pham-xem-truoc']);
        ContentSection::query()->updateOrCreate(['key' => 'products'], ['label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $root->id]);
        app(CreateTaxonomy::class)->handle('post_cat', $root->fresh() ?? $root, new TaxonomyData(names: ['vi' => 'Đồ gá']));
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['top_bar' => ['items' => []], 'text_size' => false, 'sticky' => true]]);
    });
    // What a request reads once (modules, products section) is read again by this new request.
    app()->forgetInstance(Entitlement::class);
    app()->forgetInstance(ProductIndexLink::class);
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/menus')->assertOk()->getContent();
    expect($html)->toContain('\u0022productsTab\u0022:{\u0022note\u0022:true');
    file_put_contents($dir.'/menus-shop.html', $html);

    // The same screen while support staff are signed in for the owner: it only looks (banner, locked notes,
    // greyed changes), signed in by the same support staff member as the categories render above.
    $this->flushSession();
    $html = $this->withSession(['support_session' => [
        'staff_id' => $staff->id, 'staff_label' => 'Lê Hoàng Phúc', 'member_id' => $owner->id, 'reason' => 'Khách nhờ sửa trình đơn',
        'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null,
    ]])->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/menus')->assertOk()->getContent();
    expect($html)->toContain(__('menus.ui_support_banner'));
    file_put_contents($dir.'/menus-support.html', $html);
    $this->flushSession();

    // The products list on a selling site, with a realistic set: two languages, short and very long names, every
    // price shape (none, plain, one thousand million, on sale with an end date), every stock kind, labels, a
    // three-level category and some products without the English translation. GET-only, like the other screens.
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => 'commerce']]);
        $cat = fn (string $name, ?Taxonomy $parent, string $en): Taxonomy => app(CreateTaxonomy::class)
            ->handle('product_cat', $parent, new TaxonomyData(names: ['vi' => $name, 'en' => $en]));
        $machines = $cat('Máy gia công', null, 'Machines');
        $milling = $cat('Máy phay', $machines, 'Milling');
        $fiveAxis = $cat('Máy phay CNC năm trục liên động', $milling, 'Five-axis CNC milling');
        $tools = $cat('Dụng cụ cắt', null, 'Cutting tools');

        $long = 'Mũi khoan thép gió dài HSS đường kính 10 mm, chuôi trụ, mài chính xác, phủ titan nitrua cho gia công cơ khí chính xác';
        $rows = [
            ['Mũi khoan HSS 10', 'mui-khoan-hss-10', 'MK-HSS-10', 480000, null, null, 6, [], $tools, true],
            [$long, 'mui-khoan-hss-dai', 'MK-HSS-DAI', 1090000000, null, null, 1234, ['featured'], $fiveAxis, true],
            ['Bộ dao phay ngón', 'bo-dao-phay-ngon', null, null, null, null, null, [], null, true],
            ['Đồ gá kẹp phôi CNC 5 trục', 'do-ga-kep-phoi', 'DG-CNC-002', 12500000, 9900000, '2026-12-31 16:59:00', 3, ['best'], $milling, true],
            ['Dao tiện ngoài', 'dao-tien-ngoai', 'DT-01', 250000, null, null, 0, ['featured', 'best'], $tools, false],
            ['Ê tô máy phay', 'e-to-may-phay', 'ET-02', 3200000, 2800000, null, 6, [], $machines, false],
            ['Mũi taro M8', 'mui-taro-m8', 'MT-08', 95000, null, null, 1234, [], $tools, true],
            ['Máy phay CNC năm trục liên động độ chính xác cao', 'may-phay-5-truc', 'MP-5T', 850000000, null, null, 3, ['featured'], $fiveAxis, true],
            ['Đầu kẹp dao ER32', 'dau-kep-er32', 'ER-32', 180000, null, null, null, [], $tools, false],
            ['Dầu cắt gọt tổng hợp 20 lít', 'dau-cat-got', 'DC-20', 1450000, null, null, 0, [], null, true],
            ['Thước cặp điện tử 150 mm', 'thuoc-cap', 'TC-150', 790000, 690000, '2026-11-30 16:59:00', 6, ['best'], $tools, false],
            ['Phôi thép S45C', 'phoi-thep', 'S45C', 42000, null, null, 1234, [], null, true],
        ];
        foreach ($rows as [$name, $slug, $sku, $price, $sale, $saleEnd, $stock, $tags, $category, $hasEn]) {
            $product = Product::query()->create(['status' => $stock === 0 ? 'archived' : 'published', 'sku' => $sku, 'price' => $price, 'stock' => $stock,
                'sale_price' => $sale, 'sale_ends_at' => $saleEnd, 'is_featured' => in_array('featured', $tags, true), 'is_bestseller' => in_array('best', $tags, true)]);
            $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);
            if ($hasEn) {
                $product->translations()->create(['locale' => 'en', 'name' => 'Product '.$slug, 'slug' => 'en-'.$slug]);
            }
            if ($category !== null) {
                $product->assignCategories([$category->id]);
            }
        }
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog')->assertOk()->getContent();
    expect($html)->toContain('Mũi khoan thép gió dài', 'Bộ dao phay ngón', 'list-langs2');
    file_put_contents($dir.'/product-list.html', $html);

    // The same list with 3 rows ticked (the sticky bar and its one skip sentence), and with the "Đổi chuyên mục chính"
    // dialog open for 2 products over about 15 categories (one of them three levels deep). The component is rendered
    // by the Livewire test harness and put in place of the list's own root, so the page keeps its real shell.
    $ulids = app(Tenancy::class)->enter(1, function (): array {
        $cat = fn (string $name, ?Taxonomy $parent): Taxonomy => app(CreateTaxonomy::class)
            ->handle('product_cat', $parent, new TaxonomyData(names: ['vi' => $name, 'en' => $name]));
        $machines = Taxonomy::query()->where('vocabulary', 'product_cat')->whereHas('translations', fn ($q) => $q->where('name', 'Máy gia công'))->firstOrFail();
        $names = ['Phụ kiện máy', 'Đồ gá và kẹp', 'Dụng cụ đo kiểm', 'Vật tư tiêu hao', 'Dầu và chất làm mát', 'Thiết bị an toàn lao động',
            'Máy tiện CNC', 'Máy mài', 'Máy cắt dây', 'Máy khoan đứng'];
        foreach ($names as $name) {
            $cat($name, str_starts_with($name, 'Máy') ? $machines : null);
        }

        return Product::query()->whereIn('sku', ['MK-HSS-10', 'DT-01', 'DG-CNC-002'])->orderBy('sku')->pluck('ulid')->all();
    });
    expect($ulids)->toHaveCount(3);
    $mount = fn () => Livewire::actingAs($owner)->test(Index::class);
    // the harness leaves the snapshot off the root once an action ran; put it back so the browser can boot the component
    $withSnapshot = function ($test): string {
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($test);

        return (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $test->html(), 1);
    };
    $swap = function (string $page, string $component, string $name = 'admin\\.catalog\\.index'): string {
        // the list's own root: the div that carries its snapshot (after its key, when it is a child), up to the div that closes it
        expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*'.$name.'/', $page, $m, PREG_OFFSET_CAPTURE))->toBe(1);
        $from = $m[0][1];
        preg_match_all('#<div\b|</div>#', $page, $tags, PREG_OFFSET_CAPTURE, $from);
        $depth = 0;
        $to = null;
        foreach ($tags[0] as [$tag, $at]) {
            $depth += $tag === '</div>' ? -1 : 1;
            if ($depth === 0) {
                $to = $at + 6;
                break;
            }
        }
        expect($to)->not->toBeNull();

        return substr($page, 0, $from).$component.substr($page, $to);
    };
    $ticked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($mount()->call('toggleSelect', $ulids)));
    expect($ticked)->toContain('role="region"', 'Bỏ chọn');
    file_put_contents($dir.'/product-list-selected.html', $swap($html, $ticked));
    $dialog = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($mount()->call('toggleSelect', [$ulids[0], $ulids[1]])->call('openCategory')));
    file_put_contents($dir.'/product-list-category.html', $swap($html, $dialog));

    // The product editor on a selling site: the price card open with a sale running and both labels, a
    // new product's empty card, and the card after a save its sale price stopped (the editor's root put in
    // place of the page's own, as above).
    $priced = app(Tenancy::class)->enter(1, function (): Product {
        $product = Product::query()->create(['status' => 'draft', 'sku' => 'DG-CNC-004', 'price' => 12500000, 'sale_price' => 9900000,
            'sale_starts_at' => '2026-11-01 01:00:00', 'stock' => 3, 'is_featured' => true, 'is_bestseller' => true]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá kẹp phôi CNC 4 trục', 'slug' => 'do-ga-kep-phoi-cnc-4-truc']);

        return $product;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$priced->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('Giá &amp; tồn kho', '9.900.000')->not->toContain('Mở khối giá');
    file_put_contents($dir.'/product-editor-price.html', $html);
    $failed = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $priced->ulid])
        ->set('salePrice', '12.500.000')->call('save')));
    expect($failed)->toContain('Giá khuyến mãi cần thấp hơn giá bán');
    file_put_contents($dir.'/product-editor-price-error.html', $swap($html, $failed, 'admin\\.catalog\\.editor'));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/create')->assertOk()->getContent();
    expect($html)->toContain('Giá &amp; tồn kho');
    file_put_contents($dir.'/product-new-price.html', $html);

    // The product editor with three categories (the first the main one) and a strip of three pictures, and a
    // product opened from the Trash (the same product read only is drawn at the end: the plan's member limit).
    [$filed, $binned] = app(Tenancy::class)->enter(1, function () use ($priced): array {
        $priced->assignCategories(array_map(intval(...), Taxonomy::query()->where('vocabulary', 'product_cat')->orderBy('id')->limit(3)->pluck('id')->all()));
        foreach (array_values(Media::query()->where('collection', 'library')->orderBy('id')->limit(3)->pluck('id')->all()) as $i => $id) {
            $priced->images()->create(['media_id' => (int) $id, 'position' => $i]);
        }
        $binned = Product::query()->create(['status' => 'published', 'published_at' => now(), 'sku' => 'DG-CNC-005']);
        $binned->translations()->create(['locale' => 'vi', 'name' => 'Bàn gá phay đa năng', 'slug' => 'ban-ga-phay-da-nang']);
        $binned->delete();

        return [$priced->ulid, $binned->ulid];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$filed.'/edit')->assertOk()->getContent();
    expect($html)->toContain('ped-strip', 'Mục chính', 'Đặt làm ảnh đại diện');
    file_put_contents($dir.'/product-editor-full.html', $html);
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$binned.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-state="trash"', 'wire:click="restore"');
    file_put_contents($dir.'/product-editor-trash.html', $html);

    // The page editor's «Hẹn giờ đăng» on a scheduled page, then with a changed time that has passed (the
    // reason under the field); and the Home page, whose link is the website's root and locked.
    $planned = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $at = Entry::query()->create(['type' => 'page', 'status' => 'scheduled', 'author_id' => $owner->id, 'published_at' => now()->addDays(3)->setTime(2, 30)]);
        $at->translations()->create(['locale' => 'vi', 'title' => 'Tuyển dụng', 'slug' => 'tuyen-dung', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $home = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $home->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'home', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return [$at, $home];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$planned[0]->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('id="entry-sched-at"', 'data-sched-band', 'data-status-btn');
    file_put_contents($dir.'/editor-scheduled.html', $html);
    $past = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $planned[0]->ulid])
        ->set('scheduleAt', now()->subDay()->format('Y-m-d\TH:i'))));
    expect($past)->toContain(e(__('entries.sched_err_past')));
    file_put_contents($dir.'/editor-scheduled-error.html', $swap($html, $past, 'admin\\.entries\\.editor'));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$planned[1]->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain(e(__('entries.ed.slug_home_hint')));
    file_put_contents($dir.'/editor-home.html', $html);
    // A new page: «Bắt đầu từ mẫu» over its empty body, and «Thứ tự» (the last place) in «Thuộc tính trang».
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/create')->assertOk()->getContent();
    expect($html)->toContain('data-page-start', e(__('entries.ed.start_title')), 'id="entry-ord"');
    file_put_contents($dir.'/editor-new-page.html', $html);

    // «Lịch sử phiên bản» on a live page with a few versions (published, edited, restored, one older than
    // history): the card's region, the full list, one version beside the form, the question before a
    // restore with unsaved changes, and the question when the restore is refused.
    [$livePage, $oldest] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu công ty', 'slug' => 'gioi-thieu-cong-ty', 'status' => 'draft', 'excerpt' => 'Về An Vinh',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác']]]]]);
        app(PublishEntry::class)->handle($entry->fresh(), 'vi', $owner);
        $oldest = EntryRevision::query()->where('entry_id', $entry->id)->sole();
        $oldest->forceFill(['created_at' => now()->subDays(6)])->save();
        EntryRevision::query()->create(['entry_id' => $entry->id, 'locale' => 'vi', 'kind' => RevisionKind::Baseline,
            'snapshot' => $oldest->snapshot, 'created_at' => now()->subDays(9)]);
        $translation = $entry->translationFor('vi');
        $translation->update(['title' => 'Về An Vinh', 'excerpt' => 'Hơn 20 năm gia công cơ khí',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Chào mừng đến An Vinh']], ['type' => 'richtext', 'props' => ['heading' => 'Năng lực']]]]]);
        app(RecordEntryRevision::class)->forLocale($entry->fresh(), $translation->fresh(), RevisionKind::Edit, $owner);

        return [$entry->fresh(), $oldest];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$livePage->ulid.'/edit')->assertOk()->getContent();
    $history = fn () => Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $livePage->ulid])->call('loadRevisions');
    foreach ([
        'editor-revisions' => fn () => $history(),
        'editor-revisions-all' => fn () => $history()->set('revAllOpen', true),
        'editor-revisions-view' => fn () => $history()->call('viewRevision', $oldest->ulid),
        'editor-revisions-ask' => fn () => $history()->set('excerpt', 'Đang gõ dở')->call('askRestore', $oldest->ulid),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }
    expect(file_get_contents($dir.'/editor-revisions-ask.html'))->toContain(e(__('entries.rev.ask_dirty')));
    $refused = app(Tenancy::class)->enter(1, function () use ($history, $withSnapshot, $oldest, $livePage): string {
        $test = $history()->call('askRestore', $oldest->ulid);
        $livePage->delete();
        $part = $withSnapshot($test->call('restoreRevision'));
        $livePage->restore();

        return $part;
    });
    expect($refused)->toContain(e(__('entries.revision_err_entry_trashed')));
    file_put_contents($dir.'/editor-revisions-refused.html', $swap($html, $refused, 'admin\\.entries\\.editor'));

    // The members screen with a realistic team: several roles, one member in two of them, a very long name and
    // email, a member at the owner's level (no buttons, says why). Then the roles panel and the invite dialog open.
    $people = app(Tenancy::class)->enter(1, function (): array {
        $made = [];
        foreach ([
            ['Trần Thị Thu Hà', 'ha.tran@congtydemo.vn', ['editor', 'author']],
            ['Lê Văn Đức', 'duc.le@congtydemo.vn', ['admin']],
            ['Phạm Minh Tâm', 'tam.pham@congtydemo.vn', ['viewer']],
            ['Nguyễn Hoàng Bảo Ngọc Phương Thảo Trịnh Thị Minh Nguyệt', 'nguyet.trinh.thi.minh.phong.kinh.doanh@congtydemo.vn', ['contributor']],
            ['Võ Quốc Việt', 'viet.vo@congtydemo.vn', ['owner']],
        ] as [$name, $email, $roles]) {
            $user = User::factory()->create(['name' => $name, 'email' => $email]);
            foreach ($roles as $role) {
                $user->assignRole(Role::findByName($role, PermissionRegistry::GUARD));
            }
            $made[$name] = $user->ulid;
        }

        return $made;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/users')->assertOk()->getContent();
    expect($html)->toContain('Trần Thị Thu Hà', __('admin.members.why_level'));
    file_put_contents($dir.'/members.html', $html);
    $members = fn () => Livewire::actingAs($owner)->test(MembersIndex::class);
    $panel = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openPanel', $people['Trần Thị Thu Hà'])->set('panelRoles', ['editor'])));
    expect($panel)->toContain(__('admin.members.panel_title', ['name' => 'Trần Thị Thu Hà']));
    file_put_contents($dir.'/members-panel.html', $swap($html, $panel, 'admin\\.users\\.index'));
    $invite = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openInvite')));
    file_put_contents($dir.'/members-invite.html', $swap($html, $invite, 'admin\\.users\\.index'));
    // «Nhóm này làm được gì?» over the roles panel (opened from «Xem chi tiết»), and a message about a role gone
    // meanwhile with its «Tải lại».
    $explain = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openPanel', $people['Trần Thị Thu Hà'])->call('openExplain', 'editor')));
    expect($explain)->toContain(e(__('admin.members.x_title', ['role' => __('rbac.role.editor')])));
    file_put_contents($dir.'/members-explain.html', $swap($html, $explain, 'admin\\.users\\.index'));
    $gone = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openExplain', 'nhom-da-xoa')));
    expect($gone)->toContain(__('admin.members.x_gone'), __('admin.members.reload'));
    file_put_contents($dir.'/members-stale.html', $swap($html, $gone, 'admin\\.users\\.index'));
    // The ticked members with the bulk bar, then the bulk roles panel for the ones the owner may change.
    $bulk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()
        ->call('togglePick', [$people['Trần Thị Thu Hà'], $people['Phạm Minh Tâm'], $people['Võ Quốc Việt']])->call('openBulkPanel')->set('panelRoles', ['author'])));
    expect($bulk)->toContain(__('admin.members.panel_title_many', ['n' => 2]));
    file_put_contents($dir.'/members-bulk.html', $swap($html, $bulk, 'admin\\.users\\.index'));
    // "Phạm vi làm việc" on both axes: a member limited to a post and a product category, their panel
    // with the product tree open, and the invite dialog with an editor ticked and products on "only"
    // (the plan's feature switched on for the site from here on).
    [$scopePanel, $scopeInvite] = app(Tenancy::class)->enter(1, function () use ($members, $people, $withSnapshot): array {
        $member = (int) User::query()->where('ulid', $people['Trần Thị Thu Hà'])->value('id');
        $post = (int) Taxonomy::query()->where('vocabulary', 'post_cat')->orderBy('id')->value('id');
        $products = Taxonomy::query()->where('vocabulary', 'product_cat')->orderBy('id')->limit(2)->get(['id', 'ulid']);
        foreach ([$post, (int) $products[0]->id] as $taxonomyId) {
            DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $member, 'taxonomy_id' => $taxonomyId]);
        }
        SiteFeature::query()->updateOrCreate(['feature_key' => 'rbac.category_scopes'], ['value' => true]);
        app(CategoryScopes::class)->forget();

        return [
            $withSnapshot($members()->call('openPanel', $people['Trần Thị Thu Hà'])->set('panelCategories.product_cat', [$products[0]->ulid, $products[1]->ulid])),
            $withSnapshot($members()->call('openInvite')->set('inviteRoles', ['editor'])->set('inviteScope.product_cat', 'only')),
        ];
    });
    file_put_contents($dir.'/members-panel-scope.html', $swap($html, $scopePanel, 'admin\\.users\\.index'));
    file_put_contents($dir.'/members-invite-scope.html', $swap($html, $scopeInvite, 'admin\\.users\\.index'));
    expect($scopePanel)->toContain(__('admin.members.sc_pr_only'))
        ->and($scopeInvite)->toContain(__('admin.members.sc_pr_tree'));

    // The invitations: one waiting with a message, one about to expire, one carrying a role at the
    // owner's level (says why it cannot be re-sent), one withdrawn.
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $invite = app(InviteMember::class);
        $role = fn (string $name): Role => Role::findByName($name, PermissionRegistry::GUARD);
        $invite->handle($owner, 'tam.ngo@gmail.com', [$role('author')], 'Chị Tâm phụ trách mục Tin tức và Sự kiện giúp em nhé.');
        $invite->handle($owner, 'khanhlinh.tonnu.hoangphuongthao@gmail.com', [$role('viewer')]);
        $invite->handle($owner, 'minh.chau@anvinh.vn', [$role('editor'), $role('author')]);
        $invite->handle($owner, 'dat.vo@gmail.com', [$role('author')]);
        Invitation::query()->where('email', 'khanhlinh.tonnu.hoangphuongthao@gmail.com')->update(['expires_at' => now()->addHours(20), 'sent_at' => now()->subDays(6)]);
        Invitation::query()->where('email', 'dat.vo@gmail.com')->update(['revoked_at' => now()]);
    });
    $this->flushSession();
    $invitations = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/users?xem=loi-moi')->assertOk()->getContent();
    expect($invitations)->toContain('tam.ngo@', __('admin.members.inv_resend_note', ['days' => InviteMember::VALID_DAYS]));
    file_put_contents($dir.'/members-invitations.html', $invitations);

    // The same address, and the roles screen, on a website whose plan has everything but that one module: the
    // locked card in the usual menu. The website's own modules come back whatever happens in between.
    $without = function (string $module, Closure $page): string {
        $db = DB::connection('pgsql_admin');
        $site = $db->table('sites')->where('id', 1);
        $modules = $db->table('site_modules')->where('site_id', 1);
        $type = (clone $site)->value('site_type_id');
        $own = (clone $modules)->get()->map(fn (object $row): array => (array) $row)->all();
        try {
            // a website type grants all of its modules, so every other one is switched on by itself instead
            (clone $site)->update(['site_type_id' => null]);
            (clone $modules)->delete();
            (clone $modules)->insert(array_map(fn (string $key): array => ['site_id' => 1, 'module_key' => $key, 'enabled' => $key !== $module, 'created_at' => now(), 'updated_at' => now()],
                ModuleCatalog::modulesFor('corporate')));
            app()->forgetInstance(Entitlement::class);   // it remembers its answer for one request, and the test is one process
            $this->flushSession();

            return (string) $page();
        } finally {
            (clone $site)->update(['site_type_id' => $type]);
            (clone $modules)->delete();
            (clone $modules)->insert($own);
            app()->forgetInstance(Entitlement::class);
        }
    };
    $open = fn (User $as, string $path): Closure => fn (): string => (string) $this->actingAs($as)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
    // a manager reads the card alone; the website's owner also has what can still be tidied up under it
    $manager = User::factory()->create(['name' => 'Lê Minh Quản']);
    app(Tenancy::class)->enter(1, function () use ($manager): void {
        $role = Role::findOrCreate('admin', PermissionRegistry::GUARD);
        if ($role->permissions()->doesntExist()) {
            $role->forceFill(['level' => 70, 'is_system' => true])->save();
            $role->syncPermissions(array_diff(PermissionRegistry::TENANT_PERMISSIONS, PermissionRegistry::ADMIN_EXCLUDED));
        }
        $manager->assignRole($role);
    });
    $html = $without('users', $open($manager, '/admin/users'));
    expect($html)->toContain('data-state="plan"', route('admin.roles.index'))->not->toContain('members-clean-h');
    file_put_contents($dir.'/members-plan.html', $html);
    $html = $without('roles', $open($manager, '/admin/roles'));
    expect($html)->toContain('data-state="plan"', route('admin.users.index'))->not->toContain('roles-clean-h');
    file_put_contents($dir.'/roles-plan.html', $html);
    app(Tenancy::class)->enter(1, fn () => $manager->syncRoles([]));
    $cleanUp = $without('users', $open($owner, '/admin/users'));
    expect($cleanUp)->toContain('members-clean-h', e(__('admin.members.clean_remove')), e(__('admin.members.rv_ok')));
    file_put_contents($dir.'/members-cleanup.html', $cleanUp);
    // more members and invitations than one page of each part holds, and the question before a removal there
    [$long, $remove] = json_decode($without('users', fn (): string => app(Tenancy::class)->enter(1, function () use ($owner, $manager, $withSnapshot): string {
        DB::beginTransaction();
        try {
            $viewer = Role::findByName('viewer', PermissionRegistry::GUARD);
            foreach (['Nguyễn Văn An', 'Trần Thị Bích', 'Lê Minh Châu', 'Phạm Quốc Dũng', 'Hoàng Thu Hà', 'Vũ Đức Khánh', 'Đặng Thảo Linh', 'Bùi Ngọc Mai', 'Đỗ Tuấn Nam', 'Ngô Phương Oanh', 'Dương Hữu Phúc'] as $n => $name) {
                $member = User::factory()->create(['name' => $name]);
                DB::table('model_has_roles')->insert(['role_id' => $viewer->getKey(), 'model_type' => User::class, 'model_id' => $member->id, 'site_id' => 1]);
                Invitation::query()->create(['email' => "ctv{$n}@congty.vn", 'token_hash' => hash('sha256', "ctv{$n}"), 'invited_by' => $manager->id, 'sent_at' => now(), 'expires_at' => now()->addDays(7)])
                    ->roles()->attach($viewer->getKey(), ['site_id' => 1]);
            }
            $page = Livewire::actingAs($owner)->test(MembersIndex::class);
            $long = $withSnapshot($page);
            $member = collect($page->viewData('cleanUp')['members'])->firstWhere('why', null)['ulid'];

            return json_encode([$long, $withSnapshot($page->call('askRemove', $member))], JSON_THROW_ON_ERROR);
        } finally {
            DB::rollBack();
        }
    })), true, flags: JSON_THROW_ON_ERROR);
    expect($long)->toContain('members-clean-m', 'members-clean-i', '1–10 / ')
        ->and($remove)->toContain(e(__('admin.members.rm_l3_off')), 'wire:click="confirmRemove"');
    file_put_contents($dir.'/members-cleanup-long.html', $swap($cleanUp, $long, 'admin\\.users\\.index'));
    file_put_contents($dir.'/members-cleanup-remove.html', $swap($cleanUp, $remove, 'admin\\.users\\.index'));
    // opened from the roles screen for one role: the filter line, and each count against all of its part
    $filtered = $without('users', $open($owner, '/admin/users?nhom%5B0%5D=viewer'));
    expect($filtered)->toContain('wire:click="showAllCleanUp"', e(__('admin.members.clean_filtered', ['role' => __('rbac.role.viewer')])));
    file_put_contents($dir.'/members-cleanup-filtered.html', $filtered);
    // the same website with its owner alone, for this one page
    $alone = $without('users', fn (): string => app(Tenancy::class)->enter(1, function () use ($owner, $withSnapshot): string {
        DB::beginTransaction();
        try {
            DB::table('model_has_roles')->where('site_id', 1)->where('model_id', '<>', $owner->id)->delete();
            DB::table('invitations')->where('site_id', 1)->update(['revoked_at' => now()]);

            return $withSnapshot(Livewire::actingAs($owner)->test(MembersIndex::class));
        } finally {
            DB::rollBack();
        }
    }));
    expect($alone)->toContain(e(__('admin.members.clean_empty')));
    file_put_contents($dir.'/members-cleanup-empty.html', $swap($cleanUp, $alone, 'admin\\.users\\.index'));

    // The roles screen (board «Nhóm quyền»): the system roles of the team above and one of the website's own,
    // then one role read-only and «Nhóm này làm được gì?» in the side panel.
    app(Tenancy::class)->enter(1, function (): void {
        $own = Role::findOrCreate('Duyệt tin tức và sự kiện của công ty', PermissionRegistry::GUARD);
        $own->forceFill(['level' => 40, 'is_system' => false])->save();
        $own->syncPermissions(['entries.view', 'entries.review', 'entries.approve', 'forms.view']);
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles')->assertOk()->getContent();
    expect($html)->toContain(e('Duyệt tin tức và sự kiện của công ty'), __('admin.roles.chip_cust'));
    file_put_contents($dir.'/roles.html', $html);
    $this->flushSession();
    $view = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles?nhom=editor&che=xem')->assertOk()->getContent();
    expect($view)->toContain(e(__('admin.roles.ro_title', ['role' => __('rbac.role.editor')])), e(__('admin.roles.ro_system')));
    file_put_contents($dir.'/roles-view.html', $view);
    $rolesExplain = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(RolesIndex::class)->call('openExplain', 'author')));
    expect($rolesExplain)->toContain(e(__('admin.members.x_title', ['role' => __('rbac.role.author')])));
    file_put_contents($dir.'/roles-explain.html', $swap($html, $rolesExplain, 'admin\\.roles\\.index'));

    // The write side: the editor of the website's own role, a new role started from «Biên tập» (with
    // custom roles in the plan), and the list just after a delete, «Hoàn tác» in its message.
    $ownName = 'Duyệt tin tức và sự kiện của công ty';
    $this->flushSession();
    $edit = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles?'.http_build_query(['nhom' => $ownName, 'che' => 'sua']))->assertOk()->getContent();
    expect($edit)->toContain(e(__('admin.roles.edit_title', ['role' => $ownName])), e(__('admin.roles.pv_title')), e(__('admin.roles.save')));
    file_put_contents($dir.'/roles-edit.html', $edit);
    // the plan without the roles screen, for the website's owner: the roles that can go, and «Bớt quyền»
    $cleanUp = $without('roles', $open($owner, '/admin/roles'));
    expect($cleanUp)->toContain('roles-clean-h', e(__('admin.roles.trim_aria', ['role' => $ownName])));
    file_put_contents($dir.'/roles-cleanup.html', $cleanUp);
    $trim = $without('roles', fn (): string => app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(RolesIndex::class)->call('openTrim', $ownName))));
    expect($trim)->toContain(e(__('admin.roles.trim_title', ['role' => $ownName])), 'readonly');
    file_put_contents($dir.'/roles-trim.html', $swap($cleanUp, $trim, 'admin\\.roles\\.index'));
    // the plan without the members screen: a role someone holds stays; the owner is led to the clean-up list, a manager only closes
    $holder = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($holder, $manager, $ownName): void {
        $holder->assignRole($ownName);
        $manager->syncRoles(['admin']);
    });
    $inUse = fn (User $as): string => $without('users', fn (): string => app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($as->fresh())->test(RolesIndex::class)->call('askDelete', $ownName))));
    $forOwner = $inUse($owner);
    $forManager = $inUse($manager);
    app(Tenancy::class)->enter(1, function () use ($holder, $manager): void {
        $holder->syncRoles([]);
        $manager->syncRoles([]);
    });
    expect($forOwner)->toContain(e(__('admin.roles.inuse_title')), 'wire:click="confirmAsk"')
        ->and($forManager)->toContain(e(__('admin.roles.inuse_title')))->not->toContain('wire:click="confirmAsk"');
    file_put_contents($dir.'/roles-delete-nomembers.html', $swap((string) file_get_contents($dir.'/roles.html'), $forOwner, 'admin\\.roles\\.index'));
    file_put_contents($dir.'/roles-delete-nomembers-manager.html', $swap((string) file_get_contents($dir.'/roles.html'), $forManager, 'admin\\.roles\\.index'));
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'rbac.custom_roles'], ['value' => true]));
    $this->flushSession();
    $new = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles?nhom=editor&che=moi')->assertOk()->getContent();
    expect($new)->toContain(e(__('admin.roles.from', ['role' => __('rbac.role.editor')])), e(__('admin.roles.save_new')));
    file_put_contents($dir.'/roles-new.html', $new);
    $rolesDeleted = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(RolesIndex::class)->call('askDelete', $ownName)));
    expect($rolesDeleted)->toContain(e(__('admin.roles.deleted', ['role' => $ownName])), __('admin.undo'));
    file_put_contents($dir.'/roles-deleted.html', $swap($html, $rolesDeleted, 'admin\\.roles\\.index'));
    app(Tenancy::class)->enter(1, function () use ($ownName): void {
        Role::onlyTrashed()->where('site_id', 1)->where('name', $ownName)->restore();
        SiteFeature::query()->where('feature_key', 'rbac.custom_roles')->delete();
    });

    // The admin's error pages (design board 25): in the frame for a member — no permission, not
    // found, a fault with its reference, too many requests — and on a page of their own: the
    // session that ended, a website that is not open. Faults come from preview-only routes.
    config(['app.debug' => false, 'support.phone' => '0900 000 111', 'support.zalo' => '0900000111']);
    Route::middleware(['web', SetCurrentSite::class, 'site.active', 'auth', 'auth.session', 'tenant.member'])
        ->prefix('admin/_preview-fault')->group(function (): void {
            Route::get('/boom', fn () => throw new RuntimeException('preview fault'));
            Route::get('/busy', fn () => throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 30]));
            Route::get('/locked', fn () => throw new ModuleNotEnabled('catalog'));
        });
    $viewer = User::factory()->create(['name' => 'Lê Văn Xem']);
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'media-viewer', ['media.view']));
    $errors = [
        'error-noperm' => [$viewer, '/admin/menus', 403],
        'error-notfound' => [$owner, '/admin/content/01JZZZZZZZZZZZZZZZZZZZZZZZ/edit', 404],
        'error-e500' => [$owner, '/admin/_preview-fault/boom', 500],
        'error-rate' => [$owner, '/admin/_preview-fault/busy', 429],
    ];
    foreach ($errors as $name => [$who, $path, $status]) {
        $this->flushSession(); // a new member each time: their own session, as in a browser
        $html = $this->actingAs($who)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertStatus($status)->getContent();
        expect($html)->toContain('data-te-page=');
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // A section outside the plan while the platform invites upgrades: the lock, its benefit and «Xem gói nâng cấp»
    $invited = app(UpgradeInvitation::class)->isOn();
    $mailbox = config('support.mailbox');
    try {
        app(UpgradeInvitation::class)->set(true);
        config(['support.mailbox' => 'help@example.test']);
        $this->flushSession();
        $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/_preview-fault/locked')->assertForbidden()->getContent();
        expect($html)->toContain('data-te-page="lock"', e(__('admin.plan_lock.cta')));
        file_put_contents($dir.'/error-lock-offer.html', $html);
    } finally {
        app(UpgradeInvitation::class)->set($invited);
        config(['support.mailbox' => $mailbox]);
    }
    // "Nhờ cấp quyền" pressed: the button reads "Đã gửi yêu cầu" and the green line says who was told
    $this->flushSession();
    $this->actingAs($viewer)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/access-requests', ['screen' => 'admin.settings.general', 'back' => '/admin/settings/general'])->assertStatus(303);
    $html = $this->actingAs($viewer)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/general')->assertForbidden()->getContent();
    expect($html)->toContain('class="te-ok"');
    file_put_contents($dir.'/error-noperm-sent.html', $html);
    // The content list for a member whose role may not see it: the screen's own no-permission card, not a 403
    $this->flushSession();
    $html = $this->actingAs($viewer)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content')->assertOk()->getContent();
    expect($html)->toContain('data-state="noperm"');
    file_put_contents($dir.'/list-noperm.html', $html);
    // The platform's websites list for the billing group, which may not see websites: the console card
    $billing = User::factory()->withAuthenticatorApp()->create(['name' => 'Phạm Thu Ngân']);
    app(PlatformAccess::class)->onPlatform(fn () => $billing->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    $this->flushSession();
    $platform = 'http://'.config('tenancy.platform_host');
    $html = $this->actingAs($billing)->get($platform.'/sites')->assertOk()->getContent();
    expect($html)->toContain('data-state="noperm"');
    file_put_contents($dir.'/sites-noperm.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // «Tạo website mới» for the support group, which may see websites but not create one: the locked card
    $support = User::factory()->withAuthenticatorApp()->create(['name' => 'Lê Minh Hỗ']);
    app(PlatformAccess::class)->onPlatform(fn () => $support->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $this->flushSession();
    $html = $this->actingAs($support)->get($platform.'/sites/new')->assertOk()->getContent();
    expect($html)->toContain('data-state="noperm"');
    file_put_contents($dir.'/site-create-noperm.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // The product editor read only, for a member who may only see products (no new member: the plan's limit).
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'cat-viewer', ['catalog.view']));
    $this->flushSession();
    $html = $this->actingAs($viewer)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$filed.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-state="readonly"', 'ped-strip')->not->toContain('wire:click="publish"');
    file_put_contents($dir.'/product-editor-readonly.html', $html);
    // The product list, the editor and the news section's categories on a plan that gives neither products
    // nor the news section: the «Chỉ xem» strip, for the owner. The website's own values are put back.
    app('auth')->forgetGuards();
    $this->flushSession();
    config(['tenancy.writes_by_plan' => true]);
    $features = ['module.catalog', 'sections.news'];
    $before = app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->whereIn('feature_key', $features)->pluck('value', 'feature_key')->all());
    app(Tenancy::class)->enter(1, function () use ($features): void {
        foreach ($features as $feature) {
            SiteFeature::query()->updateOrCreate(['feature_key' => $feature], ['value' => false]);
        }
    });
    foreach (['product-list-plan' => '/admin/catalog', 'product-editor-plan' => '/admin/catalog/'.$filed.'/edit', 'categories-plan' => '/admin/taxonomies?section=posts'] as $name => $path) {
        app()->forgetScopedInstances();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain('data-read-only-strip');
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    app(Tenancy::class)->enter(1, function () use ($features, $before): void {
        foreach ($features as $feature) {
            array_key_exists($feature, $before)
                ? SiteFeature::query()->updateOrCreate(['feature_key' => $feature], ['value' => $before[$feature]])
                : SiteFeature::query()->where('feature_key', $feature)->delete();
        }
    });
    config(['tenancy.writes_by_plan' => false]);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->flushSession();
    $html = $this->get('http://'.ADMIN_PREVIEW_HOST.'/admin/session-expired')->assertOk()->getContent();
    file_put_contents($dir.'/error-expired.html', $html);
    // Its states on a device that keeps unsaved text, as admin-session.js (expiredExit) shows them: the
    // page is drawn with them hidden, so each is opened here by its `hidden` attribute alone.
    $show = static function (string $html, array $open, array $close = []): string {
        foreach ($open as $marker) {
            $at = strpos($html, $marker);
            expect($at)->not->toBeFalse();
            $end = (int) strpos($html, '>', (int) $at);
            $html = substr($html, 0, (int) $at).str_replace([' hidden="hidden"', ' hidden'], '', substr($html, (int) $at, $end - (int) $at)).substr($html, $end);
        }
        foreach ($close as $marker) {
            $html = preg_replace('/(<[^<>]*'.preg_quote($marker, '/').'[^<>]*)>/', '$1 hidden>', $html, 1) ?? $html;
        }

        return $html;
    };
    $kept = $show($html, ['data-te-exit-ask', 'data-te-restore']);
    file_put_contents($dir.'/error-expired-kept.html', $kept);
    file_put_contents($dir.'/error-expired-ask.html', $show($kept, ['data-te-ask'], ['data-te-login', 'data-te-exit-ask']));
    // the red line waits in a <template>, inserted on a failure: here it takes the template's place
    $failed = (string) preg_replace('#<template data-te-ask-err>(.*?)</template>#s', '$1', $show($kept, ['data-te-ask'], ['data-te-login', 'data-te-exit-ask']), 1);
    file_put_contents($dir.'/error-expired-failed.html', $failed);
    file_put_contents($dir.'/error-expired-wiped.html', $show($html, ['data-te-open-login', 'data-te-wiped'], ['data-te-login']));
    expect(file_get_contents($dir.'/error-expired-failed.html'))->not->toContain('data-te-ask-err')->toContain('<p class="te-werr" role="alert">')
        ->not->toMatch('/<[^<>]*data-te-ask[ "=][^<>]*hidden/')
        ->toMatch('/<[^<>]*data-te-login[^<>]*hidden/')
        ->and(file_get_contents($dir.'/error-expired-wiped.html'))->not->toMatch('/<[^<>]*data-te-open-login[^<>]*hidden/')->not->toMatch('/<[^<>]*data-te-wiped[^<>]*hidden/')
        ->and(file_get_contents($dir.'/error-expired-kept.html'))->not->toMatch('/<[^<>]*data-te-exit-ask[^<>]*hidden/')->not->toMatch('/<[^<>]*data-te-restore[ "=][^<>]*hidden/');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    $html = $this->get('http://'.ADMIN_PREVIEW_HOST.'/admin/login')->assertForbidden()->getContent();
    expect($html)->toContain('data-te-page="suspended"');
    file_put_contents($dir.'/error-suspended.html', $html);
    // the website's admin limited to an office network, opened from elsewhere: the page on its own
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'admin_access', 'key' => 'ip_limit'], ['value' => ['on' => true, 'entries' => [['address' => '203.0.113.0/24', 'note' => '']]]]));
    $html = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->get('http://'.ADMIN_PREVIEW_HOST.'/admin/login')->assertForbidden()->getContent();
    expect($html)->toContain('data-te-page="ipblock"')->not->toContain('203.0.113');
    file_put_contents($dir.'/error-ipblock.html', $html);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'admin_access')->first()?->delete());
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

    // The media library's folder column (design board 12): three folders and a sub-folder, the open one
    // with its ⋮ menu, the same folder being renamed in place, the question asked before deleting a
    // folder that holds files and one that holds a sub-folder, «Thư mục con mới» and «Chuyển thư mục…». The component is put in place of the page's own root, as for the product list.
    $mediaConfig = config('media');
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'http://'.ADMIN_PREVIEW_HOST]);
    // two people uploaded them (so «Người tạo» shows) and the first product picture is used in the site's layout slots («Dùng ở 1 nơi»)
    $colleague = User::factory()->create(['name' => 'Minh Châu']);
    app(Tenancy::class)->enter(1, function () use ($owner, $colleague): void {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
        foreach ([['Ảnh xưởng', 'anh-xuong', 4], ['Sản phẩm', 'san-pham', 2], ['Hồ sơ công ty', 'ho-so-cong-ty', 0]] as $i => [$name, $slug, $files]) {
            $folder = MediaFolder::query()->create(['name' => $name, 'slug' => $slug, 'position' => $i + 1]);
            for ($n = 1; $n <= $files; $n++) {
                $hash = hash('sha256', $slug.$n);
                $file = Media::query()->create(['collection' => 'library', 'slug' => $slug.'-'.$n, 'hash' => $hash, 'folder_id' => $folder->id,
                    'original_filename' => $slug.'-'.$n.'.jpg', 'storage_key' => 's/library/'.$slug.'-'.$n.'-'.substr($hash, 0, 12).'.jpg',
                    'mime' => 'image/jpeg', 'size' => 98_000, 'width' => 1200, 'height' => 800, 'created_by' => $n % 2 === 1 ? $owner->id : $colleague->id]);
                $setting = SiteSetting::query()->value('id');
                if ($i === 1 && $n === 1 && $setting !== null) {
                    Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'site_setting', 'mediable_id' => $setting,
                        'collection' => BlockMediaUsage::COLLECTION]);
                }
            }
        }
        $kid = MediaFolder::query()->create(['name' => 'Bao bì', 'slug' => 'bao-bi', 'position' => 1,
            'parent_id' => MediaFolder::query()->where('slug', 'san-pham')->value('id')]);
        $hash = hash('sha256', 'bao-bi1');
        Media::query()->create(['collection' => 'library', 'slug' => 'bao-bi-1', 'hash' => $hash, 'folder_id' => $kid->id,
            'original_filename' => 'bao-bi-1.jpg', 'storage_key' => 's/library/bao-bi-1-'.substr($hash, 0, 12).'.jpg',
            'mime' => 'image/jpeg', 'size' => 98_000, 'width' => 1200, 'height' => 800]);
    });
    $this->flushSession();
    app('livewire')->flushState();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/media')->assertOk()->getContent();
    expect($html)->toContain('Ảnh xưởng', 'Hồ sơ công ty');
    file_put_contents($dir.'/media-folders.html', $html);
    // «Dung lượng đã dùng»: «Sắp đầy» at 450 of 500 MB with «Mở Thùng rác», then, with the storage switch on,
    // «Đã hết dung lượng» (the card's alert, the greyed upload button) and the upload panel's box
    $addBytes = fn (int $mb) => app(Tenancy::class)->enter(1, fn () => app(SiteCounters::class)
        ->addMany([MediaStorage::BYTES => $mb * 1048576, MediaStorage::TRASH => intdiv($mb, 10) * 1048576]));
    $addBytes(450);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/media')->assertOk()->getContent();
    expect($html)->toContain('data-lv="warn"', e(__('media.lib.st_open_trash')));
    file_put_contents($dir.'/media-storage-warn.html', $html);
    config(['media.storage_enforce' => true]);
    $addBytes(50);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/media')->assertOk()->getContent();
    expect($html)->toContain('data-lv="full"', 'id="tv-full"');
    file_put_contents($dir.'/media-storage-full.html', $html);
    $fullBox = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)->call('openUpload')));
    expect($fullBox)->toContain(e(__('media.lib.st_full_title')));
    file_put_contents($dir.'/media-storage-full-upload.html', $swap($html, $fullBox, 'app\\.modules\\.admin\\.livewire\\.media\\.library'));
    config(['media.storage_enforce' => false]);
    $addBytes(-500);
    $library = fn () => Livewire::actingAs($owner)->test(Library::class)->call('setFolder', 'anh-xuong');
    $media = 'app\\.modules\\.admin\\.livewire\\.media\\.library';
    // the same page as a list, with its «Nơi dùng» column
    $asList = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)->call('setView', 'list')));
    expect($asList)->toContain(e(__('media.lib.col_use')));
    file_put_contents($dir.'/media-list.html', $swap($html, $asList, $media));
    $open = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()));
    expect($open)->toContain("openRename('anh-xuong')");
    file_put_contents($dir.'/media-folder-open.html', $swap($html, $open, $media));
    $rename = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openRename', 'anh-xuong')));
    expect($rename)->toContain('wire:model="renameName"');
    file_put_contents($dir.'/media-folder-rename.html', $swap($html, $rename, $media));
    $ask = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('askDeleteFolder', 'anh-xuong')));
    expect($ask)->toContain('4 tệp');
    file_put_contents($dir.'/media-folder-delete.html', $swap($html, $ask, $media));
    $askKids = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('askDeleteFolder', 'san-pham')));
    expect($askKids)->toContain('1 thư mục con');
    file_put_contents($dir.'/media-subfolder-delete.html', $swap($html, $askKids, $media));
    $newKid = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openNewFolder', 'anh-xuong')));
    expect($newKid)->toContain('wire:model="newFolderParent"');
    file_put_contents($dir.'/media-subfolder-new.html', $swap($html, $newKid, $media));
    $reparent = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openReparent', 'anh-xuong')));
    expect($reparent)->toContain('wire:model.live="reparentTo"');
    file_put_contents($dir.'/media-folder-reparent.html', $swap($html, $reparent, $media));
    // «Tải ảnh lên vào đây» of a folder's menu: the upload panel on that folder, and the filters open with each choice counted
    $upInto = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('uploadInto', 'anh-xuong')));
    expect($upInto)->toContain('data-upload-folder="anh-xuong"', e(__('media.lib.up_to_folder', ['name' => 'Ảnh xưởng'])));
    file_put_contents($dir.'/media-upload-into.html', $swap($html, $upInto, $media));
    $counted = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)->set('tally', true)));
    expect($counted)->toContain('wire:model.live="formats"');
    file_put_contents($dir.'/media-filter-counts.html', $swap($html, $counted, $media));
    // someone who may delete only the files they uploaded, with one of theirs and someone else's
    // chosen: the Trash button names theirs, a line says why the other stays, and the question
    $author = User::factory()->create(['name' => 'Ngọc Anh']);
    $authorRights = PermissionRegistry::tenantRoleTemplates('corporate')['author']['permissions'];
    [$mineUlid, $theirsUlid] = app(Tenancy::class)->enter(1, function () use ($author, $authorRights): array {
        grantRole($author, 'author', $authorRights === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $authorRights);
        Media::query()->where('slug', 'anh-xuong-1')->update(['created_by' => $author->id]);

        return [(string) Media::query()->where('slug', 'anh-xuong-1')->value('ulid'), (string) Media::query()->where('slug', 'anh-xuong-2')->value('ulid')];
    });
    $author = $author->fresh() ?? $author;
    $own = fn () => Livewire::actingAs($author)->test(Library::class)->call('setFolder', 'anh-xuong')->call('togglePick', $mineUlid)->call('togglePick', $theirsUlid);
    $ownBulk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($own()));
    expect($ownBulk)->toContain('Chuyển 1 tệp của bạn vào Thùng rác');
    file_put_contents($dir.'/media-trash-own.html', $swap($html, $ownBulk, $media));
    $ownAsk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($own()->call('trashPicked')));
    expect($ownAsk)->toContain('giữ nguyên');
    file_put_contents($dir.'/media-trash-own-ask.html', $swap($html, $ownAsk, $media));
    // the file detail drawer: a picture with its Vietnamese description and an English one still
    // missing, used as the cover of a post with a long title («Đang dùng ở» with a row that wraps),
    // and a file in the Trash with «Khôi phục» and its days left
    [$liveUlid, $trashUlid] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        Media::query()->where('slug', 'anh-xuong-3')->update(['alt' => json_encode(['vi' => 'Máy phay CNC 5 trục đang gia công khuôn nhôm']),
            'title' => json_encode(['vi' => 'Máy phay CNC 5 trục'])]);
        $covered = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id,
            'cover_media_id' => Media::query()->where('slug', 'anh-xuong-3')->value('id'), 'meta' => []]);
        $covered->translations()->create(['locale' => 'vi', 'title' => 'Lắp đặt dây chuyền gia công CNC cho nhà máy số 3 tại Khu công nghiệp Quang Minh, Mê Linh',
            'slug' => 'lap-dat-day-chuyen-cnc-nha-may-so-3', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $gone = Media::query()->where('slug', 'anh-xuong-4')->firstOrFail();
        $gone->delete();

        return [(string) Media::query()->where('slug', 'anh-xuong-3')->value('ulid'), $gone->ulid];
    });
    $detail = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openDetail', $liveUlid)));
    expect($detail)->toContain('data-bs-lazy="bsMediaDrawer"', 'wire:model="detailAlt.en"', 'Lắp đặt dây chuyền gia công CNC');
    file_put_contents($dir.'/media-detail.html', $swap($html, $detail, $media));
    // the same with «Dịch» on (the month's words and the button), and locked on a plan without AI words
    $aiKey = config('ai.providers.anthropic.key');
    config(['ai.providers.anthropic.key' => 'preview-only-not-a-key']);
    $aiOn = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openDetail', $liveUlid)));
    expect($aiOn)->toContain('data-ai-quota', 'data-ai-translate');
    file_put_contents($dir.'/media-detail-ai.html', $swap($html, $aiOn, $media));
    $aiWords = config('bs-ai.words_monthly');
    $upsellWas = app(UpgradeInvitation::class)->isOn();
    config(['bs-ai.words_monthly' => 0]);
    app(UpgradeInvitation::class)->set(true);
    $aiLocked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openDetail', $liveUlid)));
    expect($aiLocked)->toContain('data-ai-locked', 'data-plan-lock-cta');
    file_put_contents($dir.'/media-detail-ai-lock.html', $swap($html, $aiLocked, $media));
    app(UpgradeInvitation::class)->set($upsellWas);
    config(['ai.providers.anthropic.key' => $aiKey, 'bs-ai.words_monthly' => $aiWords]);
    $trashed = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)
        ->call('setFolder', '~trash')->call('openDetail', $trashUlid)));
    expect($trashed)->toContain('wire:click="restoreDetail"');
    file_put_contents($dir.'/media-detail-trash.html', $swap($html, $trashed, $media));
    config(['media' => $mediaConfig]);

    // Hộp duyệt (design board 17): three posts of «Dự án» waiting, two of them ticked with the bar
    // «Đã chọn 2 bài · Duyệt đăng 2 bài · Bỏ chọn», the reason dialog of «Trả lại» with «Giao cho»,
    // and «Chưa tải được hộp duyệt» when the queue cannot be read.
    $writer = User::factory()->create(['name' => 'Lê Văn Hùng']);
    $waiting = app(Tenancy::class)->enter(1, function () use ($writer): array {
        grantRole($writer, 'writer', ['entries.create', 'entries.edit.own', 'entries.submit']);
        $categoryId = (int) ContentSection::query()->where('key', 'pv-news')->value('taxonomy_id');
        $ulids = [];
        foreach ([['Lắp đặt dây chuyền CNC cho nhà máy Bình Dương', 'lap-dat-cnc'], ['Bảo trì hệ thống khí nén', 'bao-tri-khi-nen'], ['Gia công khuôn ép nhựa', 'gia-cong-khuon']] as [$title, $slug]) {
            $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $writer->id]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft',
                'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Dự án hoàn thành đúng tiến độ, bàn giao cho khách trong tháng 10.']]]]]]);
            $entry->assignCategories([$categoryId]);
            app(ApplyEntryWorkflowTransition::class)->handle($entry->fresh(), 'vi', $writer->fresh(), 'submit');
            $ulids[] = (string) $entry->ulid;
        }

        return $ulids;
    });
    // the inbox opens on «Giao cho tôi»: hand the three posts to the owner so that tab holds them
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereIn('ulid', $waiting)->update(['assigned_to' => $owner->id]));
    $this->flushSession();
    app('livewire')->flushState();
    $inboxPage = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/review')->assertOk()->getContent();
    expect($inboxPage)->toContain('Bảo trì hệ thống khí nén', 'data-inbox-pick');
    file_put_contents($dir.'/review-inbox.html', $inboxPage);
    $reviewInbox = 'review-inbox';
    $reading = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)->call('open', $waiting[0])));
    expect($reading)->toContain('data-inbox-track', 'data-inbox-progress');
    file_put_contents($dir.'/review-inbox-reading.html', $swap($inboxPage, $reading, $reviewInbox));
    $picked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)
        ->call('togglePick', $waiting[0])->call('togglePick', $waiting[1])));
    expect($picked)->toContain(e(__('admin.inbox.picked', ['count' => 2])), e(__('admin.inbox.bulk_ok', ['count' => 2])));
    file_put_contents($dir.'/review-inbox-bulk.html', $swap($inboxPage, $picked, $reviewInbox));
    $note = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)
        ->call('open', $waiting[1])->call('askNote', 'reject')->assertSet('noteOpen', true)));
    expect($note)->toContain('id="inbox-note"', 'Lê Văn Hùng');
    file_put_contents($dir.'/review-inbox-note.html', $swap($inboxPage, $note, $reviewInbox));
    $failRead = true;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$failRead): void {
        if ($failRead && str_contains($query, '"workflow_state" in')) {
            throw new QueryException('pgsql', $query, $bindings, new PDOException('server closed the connection'));
        }
    });
    $failed = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)));
    $failRead = false;
    expect($failed)->toContain(e(__('admin.inbox.err_load_title')));
    file_put_contents($dir.'/review-inbox-error.html', $swap($inboxPage, $failed, $reviewInbox));

    // «Trình sửa bài/trang» (design board 07) on a live post of «Dự án», whose edits wait in a pending
    // change: the writer's band before sending (with «Gửi duyệt thay đổi»), the question before
    // «Bỏ thay đổi»; then, once sent, the reviewer's band (approve / return, discard locked with its
    // reason), «So sánh», the question before «Duyệt đăng thay đổi» and the note of «Trả lại».
    $staleTab = null;
    $livePost = app(Tenancy::class)->enter(1, function () use ($owner, $writer, $waiting, &$staleTab): Entry {
        $entry = Entry::query()->where('ulid', $waiting[2])->firstOrFail();
        app(ApplyEntryWorkflowTransition::class)->handle($entry, 'vi', $owner, 'approve');
        // a tab opened before the change below was saved: its next save is refused as stale («Chưa làm được» with «Tải lại»)
        $staleTab = Livewire::actingAs($writer->fresh())->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $entry->ulid]);
        app(SaveEntryDraft::class)->handle($entry->fresh(), $writer->fresh(), 'vi', [
            'title' => 'Gia công khuôn ép nhựa cho ngành ô tô',
            'excerpt' => 'Khuôn 2 tầng, bàn giao tháng 11.',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Dự án hoàn thành sớm một tuần, khách nhận khuôn trong tháng 11.']]]]],
        ]);

        return $entry->fresh();
    });
    $this->flushSession();
    $html = $this->actingAs($writer->fresh())->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$livePost->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-change-band', 'wire:click="submitChange"');
    file_put_contents($dir.'/editor-change-draft.html', $html);
    $discardAsk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($writer->fresh())
        ->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $livePost->ulid])->call('askDiscardChange')));
    expect($discardAsk)->toContain(e(__('entries.chg.discard_title')));
    file_put_contents($dir.'/editor-change-discard.html', $swap($html, $discardAsk, 'admin\\.entries\\.editor'));
    app(Tenancy::class)->enter(1, function () use ($livePost, $writer): void {
        $change = EntryDraft::query()->where('entry_id', $livePost->id)->sole();
        app(ApplyEntryDraftTransition::class)->handle($livePost->fresh(), 'vi', $writer->fresh(), 'submit', $change->version());
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$livePost->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-change-band', e(__('entries.change_err_change_pending')));
    file_put_contents($dir.'/editor-change-sent.html', $html);
    $review = fn () => Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $livePost->ulid]);
    foreach ([
        'editor-change-diff' => fn () => $review()->call('openChangeDiff'),
        'editor-change-apply' => fn () => $review()->call('askApplyChange'),
        'editor-change-return' => fn () => $review()->call('openChangeReturn')->call('returnChange'),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }
    // «Chưa làm được»: the writer's save of the sent change (no «Tải lại»), and the stale tab's (with it)
    $locked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($writer->fresh())
        ->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $livePost->ulid])->set('excerpt', 'Gõ thêm sau khi gửi')->call('save')));
    expect($locked)->toContain('data-entry-refusal', e(__('entries.refuse.t_locked')), e(__('entries.change_err_change_locked')))->not->toContain('data-refusal-reload');
    file_put_contents($dir.'/editor-change-refused.html', $swap($html, $locked, 'admin\\.entries\\.editor'));
    $stale = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($staleTab->set('excerpt', 'Gõ ở tab cũ')->call('save')));
    expect($stale)->toContain('data-entry-refusal', e(__('entries.refuse.t_save')), e(__('entries.change_err_change_stale')), 'data-refusal-reload');
    file_put_contents($dir.'/editor-change-refused-stale.html', $swap($html, $stale, 'admin\\.entries\\.editor'));
    // «Tải lại» there, with the typed text: «Tải bản mới nhất?» names the field it would replace
    $ask = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($staleTab->call('reloadChange')));
    expect($ask)->toContain('data-entry-reload-ask', e(__('entries.refuse.reload_title')), e(__('entries.refuse.reload_ok')), e(__('entries.refuse.reload_stay')));
    file_put_contents($dir.'/editor-change-reload-ask.html', $swap($html, $ask, 'admin\\.entries\\.editor'));
    // «Chưa cập nhật được website» on a live page whose change would move its live sub-page to an address
    // other content holds (the page's own new link is free): the dialog names that address
    // pages nested under their parent's address, so the change's new link moves the sub-page (the request's memo forgotten)
    $permalinks = app(Tenancy::class)->enter(1, function (): mixed {
        $was = SiteSetting::query()->where('group_name', 'permalinks')->where('key', 'pages')->value('value');
        SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'pages'], ['value' => ['pattern' => 'nested']]);

        return $was;
    });
    app()->forgetScopedInstances();
    [$subPage, $subPageTeam, $subPageOther] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $live = function (string $title, string $slug, ?Entry $parent) use ($owner): Entry {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id, 'parent_id' => $parent?->id]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
            app(PublishEntry::class)->handle($entry->fresh(), 'vi', $owner);

            return $entry->fresh();
        };
        $plant = $live('Nhà máy', 'nha-may', null);
        $team = $live('Xưởng gia công CNC', 'xuong-gia-cong-cnc', $plant);
        app(SaveEntryDraft::class)->handle($plant, $owner, 'vi', ['slug' => 'gioi-thieu-nha-may']);
        $other = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/gioi-thieu-nha-may/xuong-gia-cong-cnc', 'entry_id' => $other->id]);

        return [$plant, $team, $other];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$subPage->ulid.'/edit')->assertOk()->getContent();
    $refusedSub = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)
        ->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $subPage->ulid])->call('askApplyChange')->call('applyChange')));
    expect($refusedSub)->toContain('data-entry-refusal', e(__('entries.refuse.t_apply')), e(__('entries.change_err_subpage_path_taken', ['path' => '/gioi-thieu-nha-may/xuong-gia-cong-cnc'])))
        ->not->toContain('data-refusal-reload');
    file_put_contents($dir.'/editor-change-refused-subpage.html', $swap($html, $refusedSub, 'admin\\.entries\\.editor'));
    // gone again, so the screens below (the review inbox's changes among them) stay as they were
    app(Tenancy::class)->enter(1, function () use ($permalinks, $subPage, $subPageTeam, $subPageOther): void {
        foreach ([$subPageOther, $subPageTeam, $subPage] as $page) {
            $page->forceDelete();
        }
        $setting = SiteSetting::query()->where('group_name', 'permalinks')->where('key', 'pages')->sole();
        $permalinks === null ? $setting->delete() : $setting->update(['value' => $permalinks]);
    });
    app()->forgetScopedInstances();
    expect(file_get_contents($dir.'/editor-change-diff.html'))->toContain('data-change-diff')
        ->and(file_get_contents($dir.'/editor-change-return.html'))->toContain(e(__('entries.chg.return_err')));

    // Hộp duyệt (design board 17) once that change is sent: «Thay đổi của bài đang đăng» above the
    // posts waiting, with «So sánh», the question before «Duyệt đăng thay đổi» and the note of «Trả lại»
    // left empty.
    $this->flushSession();
    app('livewire')->flushState();
    $inboxPage = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/review')->assertOk()->getContent();
    expect($inboxPage)->toContain('data-chg-card', 'Gia công khuôn ép nhựa cho ngành ô tô', 'data-inbox-pick');
    file_put_contents($dir.'/review-inbox-changes.html', $inboxPage);
    $changes = fn () => Livewire::actingAs($owner)->test(ReviewChanges::class);
    foreach ([
        'review-inbox-changes-diff' => fn () => $changes()->call('openChange', $livePost->ulid, 'view'),
        'review-inbox-changes-approve' => fn () => $changes()->call('openChange', $livePost->ulid, 'approve'),
        'review-inbox-changes-return' => fn () => $changes()->call('openChange', $livePost->ulid, 'return')->call('confirmChange'),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($inboxPage, $part, 'admin\\.entries\\.review-changes'));
    }
    expect(file_get_contents($dir.'/review-inbox-changes-diff.html'))->toContain('data-change-diff')
        ->and(file_get_contents($dir.'/review-inbox-changes-approve.html'))->toContain(e(__('entries.chg.ask_now')))
        ->and(file_get_contents($dir.'/review-inbox-changes-return.html'))->toContain(e(__('entries.chg.return_err')));

    // «Tải danh sách về máy» from the leads list's ⋮: the dialog asking for the password, the same
    // dialog after a wrong one, and the message naming the file once the password is right.
    $leadsPage = (string) file_get_contents($dir.'/leads.html');
    $inbox = fn () => Livewire::actingAs($owner)->test(Inbox::class)->call('openExport')->assertSet('exportOpen', true);
    foreach ([
        'leads-export' => fn () => $inbox(),
        'leads-export-error' => fn () => $inbox()->call('confirmExport', 'chua-dung')->assertSet('exportError', __('leads.export_pw_wrong')),
        'leads-export-done' => fn () => $inbox()->call('confirmExport', 'a-strong-password')->assertSet('exportOpen', false)->assertDispatched('leads-export-ready'),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($leadsPage, $part, 'app\\.modules\\.admin\\.livewire\\.forms\\.inbox'));
    }
    // «Thời hạn lưu giữ liên hệ» from the same ⋮: the dialog on the 24 months of a website that never
    // chose, the same with «Không tự xóa» picked (the law warning), and the message once saved.
    $retention = fn () => Livewire::actingAs($owner)->test(Inbox::class)->call('openRetention')->assertSet('retentionOpen', true);
    foreach ([
        'leads-retention' => fn () => $retention()->assertSet('retentionPick', '24'),
        'leads-retention-none' => fn () => $retention()->set('retentionPick', 'none'),
        'leads-retention-saved' => fn () => $retention()->set('retentionPick', '36')->call('saveRetention')->assertSet('retentionOpen', false),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($leadsPage, $part, 'app\\.modules\\.admin\\.livewire\\.forms\\.inbox'));
    }
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', LeadRetention::GROUP)->where('key', LeadRetention::KEY)->delete());
    expect(file_get_contents($dir.'/leads-retention.html'))->toContain('id="lr-opt-24"', e(__('leads.ret_spam')))
        ->and(file_get_contents($dir.'/leads-retention-none.html'))->toContain(e(__('leads.ret_none_warn_1')))
        ->and(file_get_contents($dir.'/leads-retention-saved.html'))->toContain(e(__('leads.ret_saved', ['months' => 36])));
    expect(file_get_contents($dir.'/leads-export.html'))->toContain('id="lx-pw"', e(__('leads.export_pw_hint')))
        ->and(file_get_contents($dir.'/leads-export-error.html'))->toContain('aria-invalid="true"', e(__('leads.export_pw_wrong')))
        ->and(file_get_contents($dir.'/leads-export-done.html'))->toContain('data-tone="success"');
    expect(file_get_contents($dir.'/lead-trashed-toast.html'))->toContain(e(__('leads.toast_trashed')), 'undoLast')
        ->and(file_get_contents($dir.'/leads-trash.html'))->toContain('Lê Văn Tùng', e(__('leads.trash_days_left', ['n' => LeadTrash::daysLeft(now()->subDays(12), now())])))
        ->and(file_get_contents($dir.'/lead-trash-detail.html'))->toContain('data-state="in-trash"', 'restoreLead(');
    // The posts list and its Trash, a post, the pages list at the plan's number of pages and the approval
    // inbox, as a plan that gives neither the news section nor another page shows them: for the owner.
    config(['tenancy.writes_by_plan' => true]);
    app('auth')->forgetGuards();
    $this->flushSession();
    [$newsPost, $newsWaiting] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        SiteFeature::query()->updateOrCreate(['feature_key' => 'sections.news'], ['value' => false]);
        SiteFeature::query()->updateOrCreate(['feature_key' => 'site.pages_max'], ['value' => 1]);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $category = ContentSection::query()->where('key', 'posts')->firstOrFail()->taxonomy_id;
        $written = [];
        foreach (['published' => 'Bài đã đăng', 'pending' => 'Bài đang chờ duyệt'] as $status => $title) {
            $post = Entry::query()->create(['type' => 'post', 'status' => $status, 'workflow_state' => $status, 'author_id' => $owner->id, 'meta' => [], 'published_at' => $status === 'published' ? now()->subDay() : null]);
            $post->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'bai-chi-xem-'.$status, 'status' => $status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []]]);
            $post->assignCategories([(int) $category]);
            $written[] = $post->ulid;
        }

        return $written;
    });
    app(Tenancy::class)->enter(1, fn () => Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => [], 'deleted_at' => now()->subHour()])
        ->assignCategories([(int) ContentSection::query()->where('key', 'posts')->firstOrFail()->taxonomy_id]));
    foreach ([
        'posts-plan' => '/admin/content?section=posts',
        'posts-trash-plan' => '/admin/content?section=posts&tab=trash',
        'pages-plan-full' => '/admin/content',
        'post-editor-plan' => '/admin/content/'.$newsPost.'/edit',
    ] as $name => $path) {
        app()->forgetScopedInstances();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain('data-read-only-strip');
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    app()->forgetScopedInstances();
    $reviewPage = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/review?tab=queue')->assertOk()->getContent();
    $inbox = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $newsWaiting)));
    expect($inbox)->toContain('data-inbox-read-only');
    file_put_contents($dir.'/review-inbox-plan.html', $swap($reviewPage, $inbox, 'app\\.modules\\.admin\\.livewire\\.entries\\.review-inbox'));
    config(['tenancy.writes_by_plan' => false]);

    // «Văn bản», switched on last so that no screen above has it in its menu: the list with every state of
    // validity, a draft with no day issued and a long title, and the screen of its types.
    DB::connection('pgsql_admin')->table('site_features')->updateOrInsert(['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    app()->forgetInstance(Entitlement::class);
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        app(OpenLegalDocumentSection::class)->handle();
        $kind = fn (string $name): Taxonomy => Taxonomy::query()->where('parent_id', ContentSection::query()->where('key', LegalDocumentSection::KEY)->value('taxonomy_id'))
            ->whereHas('translations', fn ($t) => $t->where('locale', 'vi')->where('name', $name))->firstOrFail();
        [$city, $company] = ['Ủy ban nhân dân Thành phố Hà Nội', 'Công ty Demo'];
        foreach ([
            ['Quy định về quản lý chất thải công nghiệp trên địa bàn Thành phố', 'Quyết định', '15/2026/QĐ-UBND', '2026-03-01', $city, '2026-04-15', LegalDocumentValidity::InForce],
            ['Quy chế làm việc của khối văn phòng', 'Quyết định', '08/2026/QĐ-CT', '2026-02-10', $company, '2099-01-01', LegalDocumentValidity::InForce],
            ['Định mức tiêu hao vật tư cho xưởng gia công cơ khí', 'Quyết định', '31/2025/QĐ-CT', '2025-11-20', $company, '2025-12-01', LegalDocumentValidity::Partial],
            ['Lịch cắt điện để bảo trì trạm biến áp', 'Thông báo', '04/TB-CT', '2025-06-02', $company, null, LegalDocumentValidity::Expired],
            ['Về việc hướng dẫn thực hiện các quy định về an toàn, vệ sinh lao động, phòng cháy và chữa cháy, ứng phó sự cố hóa chất tại các cơ sở sản xuất, kinh doanh, dịch vụ trên địa bàn Thành phố trong giai đoạn 2026–2030',
                'Thông báo', '127/TB-UBND', '2026-01-12', $city, null, LegalDocumentValidity::InForce],
            ['Nghỉ lễ Quốc khánh', 'Thông báo', '19/TB-CT', '2025-08-18', $company, null, LegalDocumentValidity::InForce],
            ['Thành lập tổ kiểm kê tài sản cuối năm', 'Quyết định', '44/2025/QĐ-CT', '2025-12-05', $company, '2025-12-05', LegalDocumentValidity::InForce],
            ['Nội quy ra vào cổng nhà máy', 'Quyết định', null, null, $company, null, LegalDocumentValidity::InForce],
        ] as $i => [$title, $type, $number, $issued, $issuer, $effective, $validity]) {
            $live = $issued !== null;
            $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'van-ban-'.$i, 'status' => 'draft', 'body' => ['blocks' => []]]);
            $entry->assignCategories([$kind($type)->id]);
            app(SaveLegalDocument::class)->handle($entry->fresh(), new LegalDocumentData($number, $live ? CarbonImmutable::parse($issued) : null, $issuer,
                $effective === null ? null : CarbonImmutable::parse($effective), $validity), $owner);
            if ($live) {
                $entry->update(['status' => 'published', 'published_at' => CarbonImmutable::parse($issued)]);
            }
        }
    });
    foreach ([
        'legal-documents-list' => ['/admin/content?section='.LegalDocumentSection::KEY, ['15/2026/QĐ-UBND', 'Nội quy ra vào cổng nhà máy', e(__('legal_documents.validity.not_yet')), e(__('legal_documents.validity.partial')), e(__('legal_documents.validity.expired'))]],
        'legal-documents-kinds' => ['/admin/taxonomies?section='.LegalDocumentSection::KEY, ['Quyết định', 'Thông báo', 'Thêm loại văn bản']],
    ] as $name => [$path, $shown]) {
        $this->flushSession();
        app('livewire')->flushState();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain(...$shown);
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // A document in the post editor: its facts with a main file and two annexes (one with a long name); a
    // publish stopped with what is missing named; a number another document has; and the cards only read, in
    // a language that is not the website's default.
    [$document, $unfinished] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $files = [];
        foreach ([
            ['quyet-dinh-15-2026-qd-ubnd', 'application/pdf', 2_450_000],
            ['phu-luc-1-danh-muc-chat-thai-cong-nghiep-phai-thu-gom-va-phan-loai-tai-nguon-tren-dia-ban-thanh-pho-ha-noi-giai-doan-2026-2030', 'application/pdf', 780_000],
            ['phu-luc-2-ban-do-diem-tap-ket', 'image/png', 1_200_000],
        ] as [$slug, $mime, $size]) {
            $ending = $mime === 'image/png' ? '.png' : '.pdf';
            $hash = hash('sha256', 'legal-document-'.$slug);
            $files[] = Media::query()->create(['collection' => 'library', 'slug' => $slug, 'hash' => $hash, 'original_filename' => $slug.$ending,
                'storage_key' => 's/library/'.$slug.'-'.substr($hash, 0, 12).$ending, 'disk' => 'r2', 'mime' => $mime, 'size' => $size])->ulid;
        }
        $ofNumber = fn (string $number): Entry => Entry::query()->whereKey(LegalDocumentDetail::query()->where('doc_number', $number)->value('entry_id'))->firstOrFail();
        $document = $ofNumber('08/2026/QĐ-CT');   // in force from a day still to come
        app(LegalDocumentFiles::class)->sync($document, $files, $owner);
        $document->translations()->create(['locale' => 'en', 'title' => 'Working rules of the office departments', 'slug' => 'office-working-rules', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return [$document, Entry::query()->whereHas('translations', fn ($t) => $t->where('slug', 'van-ban-7'))->firstOrFail()];
    });
    $documentPage = function (Entry $entry, string $query = '') use ($owner): string {
        $this->flushSession();
        app('livewire')->flushState();

        return (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$entry->ulid.'/edit'.$query)->assertOk()->getContent();
    };
    $html = $documentPage($document);
    expect($html)->toContain('data-legal-facts', trim((string) json_encode('08/2026/QĐ-CT'), '"'), 'phu-luc-2-ban-do-diem-tap-ket', e(__('legal_documents.ed.add_annex')))->not->toContain('id="entry-cover-h"');
    file_put_contents($dir.'/legal-document-editor.html', $html);
    $readOnly = $documentPage($document, '?locale=en');
    expect($readOnly)->toContain('data-legal-facts', 'id="entry-legal-ro"')->not->toContain('id="entry-legal-add"');
    file_put_contents($dir.'/legal-document-editor-read.html', $readOnly);
    $html = $documentPage($unfinished);
    $documentForm = fn (): Testable => Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $unfinished->ulid]);
    foreach ([
        'legal-document-editor-missing' => ['id="entry-legal-miss"', fn () => $documentForm()->call('publish')],
        'legal-document-editor-newer' => ['id="entry-legal-newer"', function () use ($documentForm, $unfinished, $owner) {
            $form = $documentForm();
            app(SaveLegalDocument::class)->handle($unfinished->fresh(), new LegalDocumentData('07/2026/TB', null, 'Phòng Hành chính', null, LegalDocumentValidity::InForce), $owner);

            return $form->set('legalIssuer', 'Ban Giám đốc')->call('save');
        }],
        'legal-document-editor-duplicate' => ['id="entry-legal-dup"', fn () => $documentForm()->set('legalNumber', '08/2026/QĐ-CT')->set('legalIssued', '2026-02-10')->set('legalIssuer', 'Công ty Demo')->call('save')],
    ] as $name => [$shown, $state]) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        expect($part)->toContain($shown);
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }

    // «Thư viện tài liệu»: its list with a PDF, a picture, a long name and a draft without a file, a search
    // that finds nothing, and the editor with the file, without it, just taken off, refused and only read.
    [$guide, $bare] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 90]);
        $root->translations()->create(['locale' => 'vi', 'name' => 'Thư viện tài liệu', 'slug' => 'thu-vien-tai-lieu']);
        ContentSection::query()->create(['key' => DocumentLibrary::KEY, 'label' => 'Thư viện tài liệu', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 90]);
        $groups = [];
        foreach (['Catalogue', 'Hồ sơ', 'Bảng kỹ thuật'] as $i => $name) {
            $groups[$name] = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => $i, 'parent_id' => $root->id]);
            $groups[$name]->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'tai-lieu-'.$i]);
        }
        $made = [];
        foreach ([
            ['Catalogue sản phẩm 2027', 'Catalogue', 'application/pdf', 8_808_038],
            ['Hồ sơ năng lực Công ty Demo', 'Hồ sơ', 'application/pdf', 5_347_737],
            ['Bảng dung sai gia công tiêu chuẩn cho chi tiết phay, tiện, khoan và mài bằng thép không gỉ, nhôm và đồng thau dùng trong xưởng cơ khí chính xác', 'Bảng kỹ thuật', 'image/png', 430_080],
            ['Bảng giá phụ tùng quý I/2027', 'Catalogue', null, 0],
        ] as $i => [$title, $group, $mime, $size]) {
            $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'tai-lieu-mau-'.$i, 'status' => 'draft', 'body' => ['blocks' => []]]);
            $entry->assignCategories([$groups[$group]->id]);
            if ($mime !== null) {
                $ending = $mime === 'image/png' ? '.png' : '.pdf';
                $hash = hash('sha256', 'document-library-'.$i);
                $file = Media::query()->create(['collection' => 'library', 'slug' => 'tai-lieu-mau-'.$i, 'hash' => $hash, 'original_filename' => 'tai-lieu-mau-'.$i.$ending,
                    'storage_key' => 's/library/tai-lieu-mau-'.$i.'-'.substr($hash, 0, 12).$ending, 'disk' => 'r2', 'mime' => $mime, 'size' => $size]);
                app(LegalDocumentFiles::class)->attachOne($entry->fresh(), $file->ulid, $owner);
                $entry->update(['status' => 'published', 'published_at' => CarbonImmutable::parse('2026-12-10')->addDays($i)]);
            }
            $made[] = $entry->fresh();
        }
        $made[0]->translations()->create(['locale' => 'en', 'title' => 'Product catalogue 2027', 'slug' => 'product-catalogue-2027', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return [$made[0], $made[3]];
    });
    foreach ([
        'document-library-list' => ['', ['Catalogue sản phẩm 2027', 'data-file', 'data-no-file']],
        'document-library-list-none' => ['&q=khongcotailieunao', ['khongcotailieunao']],
    ] as $name => [$query, $shown]) {
        $this->flushSession();
        app('livewire')->flushState();
        $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section='.DocumentLibrary::KEY.$query)->assertOk()->getContent();
        expect($html)->toContain(...$shown);
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    $html = $documentPage($guide);
    expect($html)->toContain('tai-lieu-mau-0.pdf', 'Nhóm tài liệu');
    file_put_contents($dir.'/document-library-editor.html', $html);
    $readOnly = $documentPage($guide, '?locale=en');
    expect($readOnly)->toContain('tai-lieu-mau-0.pdf')->not->toContain('id="entry-legal-add"');
    file_put_contents($dir.'/document-library-editor-read.html', $readOnly);
    $html = $documentPage($bare);
    foreach ([
        'document-library-editor-missing' => ['Chưa đăng được: tài liệu chưa có tệp', fn () => Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $bare->ulid])->call('publish')],
        'document-library-editor-dropped' => ['id="entry-legal-undo"', function () use ($guide, $owner) {
            $form = Livewire::actingAs($owner)->test(App\Modules\Admin\Livewire\Entries\Editor::class, ['ulid' => $guide->ulid]);

            return $form->call('dropLegalFile', $form->get('legalFiles')[0]);
        }],
    ] as $name => [$shown, $state]) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        expect($part)->toContain($shown);
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }

    // a floor, not the exact number: branches that each add a screen do not all have to edit this line
    expect(count(glob($dir.'/*.html') ?: []))->toBeGreaterThanOrEqual(261);
});

/** «Văn phong thương hiệu» of website 1 in its states, each to its file; its posts, its row and the switch go back as they were. */
function renderBrandVoicePreview(string $dir, User $owner): void
{
    $had = [];
    foreach (['ai.providers.anthropic.key', 'bs-ai.write_post.enabled', 'bs-ai.learn_voice.enabled'] as $key) {
        $had[$key] = config($key);
    }
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true, 'bs-ai.learn_voice.enabled' => true]);
    $features = DB::connection('pgsql_admin')->table('site_features');
    $feature = (clone $features)->where(['site_id' => 1, 'feature_key' => 'ai.write_post'])->value('value');
    (clone $features)->upsert([['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
    cache()->flush();
    $made = [];
    $post = function (string $title, int $words, string $status = 'published') use (&$made): string {
        return app(Tenancy::class)->enter(1, function () use ($title, $words, $status, &$made): string {
            $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => now()->subDays(count($made) + 1), 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'van-phong-mau-'.(count($made) + 1), 'status' => 'published',
                'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => [trim(str_repeat('chữ ', $words))]]]]]]);
            $made[] = $entry->id;

            return $entry->ulid;
        });
    };
    $three = [$post('5 dấu hiệu nước nhà bạn nhiễm phèn', 1240), $post('Câu chuyện khách hàng — quán cà phê Đo Đo', 860), $post('Hướng dẫn thay lõi lọc tại nhà', 1050)];
    $off = $post('Bảng giá lắp đặt cũ', 700, 'draft');
    $post('Thông báo lịch nghỉ Tết Dương lịch', 180);
    $row = ['on' => true, 'notes' => ['Xưng «chúng tôi», gọi khách là «anh/chị».', 'Câu ngắn, mỗi đoạn một ý; có ví dụ thật của công ty.', 'Không dùng «tốt nhất», «hàng đầu».'], 'from' => $three,
        'made_at' => null, 'made_by' => null, 'learned' => ['at' => now()->toIso8601String(), 'posts' => 3, 'manner' => [VoiceManner::ListsOften->value]]];
    $states = [
        '' => $row,
        '-none' => null,
        '-learning' => [...$row, 'run' => ['id' => (string) Str::ulid(), 'state' => 'learning', 'at' => now()->toIso8601String(), 'by' => $owner->id, 'posts' => $three]],
        '-gone' => [...$row, 'from' => [$three[0], $off, $three[1], (string) Str::ulid()]],
        '-picker' => $row,
    ];
    foreach ($states as $name => $value) {
        app(Tenancy::class)->enter(1, function () use ($value): void {
            SiteSetting::query()->where('group_name', 'ai')->where('key', 'voice')->delete();
            if ($value !== null) {
                SiteSetting::query()->create(['group_name' => 'ai', 'key' => 'voice', 'value' => $value]);
            }
        });
        test()->flushSession();
        $html = (string) test()->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/ai-voice')->assertOk()->getContent();
        expect($html)->toContain('data-ai-voice', $value === null ? 'id="sv-start"' : 'id="sv-relearn"');
        if ($name === '-picker') {
            // the list comes with a request of the browser: a still picture gets its rows here
            $list = app(Tenancy::class)->enter(1, function () use ($owner): array {
                test()->actingAs($owner);

                return Livewire::test(AiVoice::class)->instance()->posts();
            });
            $start = "pk: false, mode: 'load', q: '', list: [], sel: []";
            expect($html)->toContain($start);
            $html = str_replace($start, "pk: true, mode: 'list', q: '', list: ".e(json_encode($list['posts'])).', sel: '.e(json_encode($three)), $html);
        }
        file_put_contents($dir.'/settings-ai-voice'.$name.'.html', $html);
    }
    app(Tenancy::class)->enter(1, function () use ($made): void {
        SiteSetting::query()->where('group_name', 'ai')->where('key', 'voice')->delete();
        Entry::withTrashed()->whereIn('id', $made)->get()->each->forceDelete();
    });
    $feature === null
        ? (clone $features)->where(['site_id' => 1, 'feature_key' => 'ai.write_post'])->delete()
        : (clone $features)->where(['site_id' => 1, 'feature_key' => 'ai.write_post'])->update(['value' => $feature]);
    config($had);
    cache()->flush();
}

/** Orders, invoices and the switch of website 1 for «Thanh toán & hóa đơn», each state to its file; the tables are left empty. */
function renderCustomerBillingPreview(string $dir, User $owner, User $member): void
{
    $db = DB::connection('pgsql_admin');
    $clear = static function () use ($db): void {
        $db->statement('truncate billing_accounts, billing_checkouts, subscriptions, billing_items restart identity cascade');
        $db->table('platform_settings')->where('group_name', 'billing')->delete();
    };
    $clear();
    $db->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    $db->table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    TransferAccount::tidy('970436', '0123456789', 'CONG TY DEMO')->save();
    $url = 'http://'.ADMIN_PREVIEW_HOST.'/admin/settings/billing';
    $page = static function (string $name, string $path, ?User $as = null) use ($dir, $owner, $url): string {
        test()->flushSession();
        $html = (string) test()->actingAs($as ?? $owner)->get($url.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);

        return $html;
    };
    expect($page('billing-empty', ''))->toContain(e(__('admin.bl.none')))
        ->and($page('billing-invoices-empty', '?tab=invoices'))->toContain(e(__('admin.bl.inv_none')))
        ->and($page('billing-buyer', '?tab=buyer'))->toContain(e(__('admin.bl.buyer_first')));

    $item = (int) $db->table('billing_items')->insertGetId(['code' => 'service.preview', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $db->table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => 'Nhập nội dung', 'status' => 'source']);
    $paid = ['status' => 'paid', 'received_vnd' => 1_100_000, 'paid_at' => now(), 'applied_at' => now()];
    foreach ([
        'K7M2QX9P' => [],
        'K7M2QX8D' => ['expires_at' => now('Asia/Ho_Chi_Minh')->endOfDay()->utc()],
        'K7M2QX7E' => ['expires_at' => now()->addSeconds(30)],
        'H4N8TRW2' => [...$paid, 'gateway_ref' => 'FT26000001'],
        'H4N8TRW3' => [...$paid, 'gateway_ref' => 'FT26000002', 'received_vnd' => 1_200_000, 'attention' => 'overpaid'],
        'C3V6BMZ5' => ['status' => 'cancelled'],
    ] as $code => $with) {
        // an order is born open: what became of it is written after
        $became = array_diff_key($with, ['expires_at' => true]);
        $born = array_intersect_key($with, ['expires_at' => true]);
        $db->transaction(function () use ($db, $code, $born, $item): void {
            $id = $db->table('billing_checkouts')->insertGetId(['ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
                'net_vnd' => 1_000_000, 'vat_vnd' => 100_000, 'amount_vnd' => 1_100_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(7), ...$born]);
            $db->table('billing_checkout_lines')->insert(['checkout_id' => $id, 'item_id' => $item, 'label' => 'Nhập nội dung', 'quantity' => 1, 'unit_price_vnd' => 1_000_000, 'net_vnd' => 1_000_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
        });
        if ($became !== []) {
            $db->table('billing_checkouts')->where('code', $code)->update($became);
        }
    }
    foreach (['H4N8TRW2' => ['status' => 'issued', 'series' => '1C26TBS', 'number' => 1234, 'issued_at' => now(), 'lookup_code' => 'BK7Q2M9XZ', 'lookup_url' => 'https://tracuu.example.test'], 'H4N8TRW3' => []] as $code => $with) {
        $ulid = (string) Str::ulid();
        $db->table('einvoices')->insert(['ulid' => $ulid, 'checkout_id' => $db->table('billing_checkouts')->where('code', $code)->value('id'), 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
            'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'An', 'tax_code' => null, 'address' => null, 'invoice_email' => 'an@example.test'])]);
        if ($with !== []) {
            $db->table('einvoices')->where('ulid', $ulid)->update($with);
        }
    }
    test()->travel(31)->seconds();
    expect($page('billing-orders', ''))->toContain('K7M2QX9P', 'C3V6BMZ5')
        ->and($page('billing-invoices', '?tab=invoices'))->toContain('00001234');
    foreach (['waiting' => 'K7M2QX9P', 'today' => 'K7M2QX8D', 'late' => 'K7M2QX7E', 'paid' => 'H4N8TRW2', 'overpaid' => 'H4N8TRW3', 'cancelled' => 'C3V6BMZ5'] as $standing => $code) {
        expect($page('billing-order-'.str_replace('_', '-', $standing), '/orders/'.$code))->toContain('data-bl-standing="'.$standing.'"');
    }
    test()->travelBack();
    expect($page('billing-locked', '', $member))->toContain('data-bl-locked');

    // the payment band above the list of orders, in each of its states
    $made = now()->subDays(3);
    $before = $db->table('tenants')->where('id', 1)->value('plan_id');
    $free = $db->table('plans')->insertGetId(['key' => 'preview-band-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    $plan = (int) $db->table('billing_items')->insertGetId(['code' => 'plan.preview', 'kind' => 'plan', 'plan_id' => $free, 'recurrence' => 'monthly', 'scope' => 'site']);
    $db->table('billing_item_translations')->insert(['item_id' => $plan, 'locale' => 'vi', 'name' => 'Website doanh nghiệp + Sản phẩm', 'status' => 'source']);
    $running = ['status' => 'active', 'current_period_start' => $made, 'current_period_end' => now()->addMonth()];
    $received = ['status' => 'paid', 'received_vnd' => 548_900, 'paid_at' => now(), 'applied_at' => now(), 'gateway_ref' => 'FT26000003'];
    foreach ([
        'waiting' => [[], []],
        'tomorrow' => [['expires_at' => now('Asia/Ho_Chi_Minh')->addDay()->setTime(12, 0)->utc()], []],
        'today' => [['expires_at' => now('Asia/Ho_Chi_Minh')->endOfDay()->utc()], []],
        'late' => [['status' => 'expired', 'expires_at' => now()->subHour()], []],
        'paid' => [$received, $running],
        'overpaid' => [[...$received, 'received_vnd' => 600_000, 'attention' => 'overpaid'], $running],
        'over' => [['status' => 'cancelled'], ['status' => 'expired']],
        'state' => [[], []],
    ] as $state => [$order, $subscription]) {
        $db->transaction(function () use ($db, $made, $plan, $order, $subscription): void {
            $db->statement('set local session_replication_role = replica');
            $db->table('billing_checkouts')->where('purpose', 'new')->delete();
            $db->table('subscriptions')->delete();
            $id = $db->table('subscriptions')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $plan, 'kind' => 'plan', 'quantity' => 1,
                'cycle' => 'monthly', 'status' => 'pending', 'created_at' => $made, ...$subscription]);
            $checkout = $db->table('billing_checkouts')->insertGetId(['ulid' => (string) Str::ulid(), 'code' => 'K7M2QX9A', 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $id, 'purpose' => 'new', 'cycle' => 'monthly',
                'net_vnd' => 499_000, 'vat_vnd' => 49_900, 'amount_vnd' => 548_900, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
                'created_at' => $made, 'expires_at' => now()->addDays(4), 'opened_xact' => $db->raw("'1'::xid8"), ...$order]);
            // no foreign key acts here: the invoice of the state before goes by hand
            $db->table('einvoices')->whereNotIn('checkout_id', $db->table('billing_checkouts')->select('id'))->delete();
            if (($order['status'] ?? '') === 'paid') {
                $db->table('einvoices')->insert(['ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
                    'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'An', 'tax_code' => null, 'address' => null, 'invoice_email' => 'an@example.test'])]);
            }
        });
        expect($page('payment-band-'.$state, '', $state === 'state' ? $member : null))->toContain('data-payment-state="'.$state.'"');
    }
    $db->table('tenants')->where('id', 1)->update(['plan_id' => $before]);
    $db->transaction(function () use ($db, $free, $plan): void {
        $db->statement('set local session_replication_role = replica');
        $db->table('billing_checkouts')->where('purpose', 'new')->delete();
        $db->table('einvoices')->whereNotIn('checkout_id', $db->table('billing_checkouts')->select('id'))->delete();
        $db->table('subscriptions')->delete();
        $db->table('billing_item_translations')->where('item_id', $plan)->delete();
        $db->table('billing_items')->where('id', $plan)->delete();
        $db->table('plans')->where('id', $free)->delete();
    });

    // the form as it answers: every field refused, and while the save is under way
    Queue::fake();
    $form = (string) file_get_contents($dir.'/billing-buyer.html');
    foreach ([
        'billing-buyer-errors' => [['buyer_kind' => 'company'], 'aria-invalid="true"'],
        'billing-buyer-saving' => [['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Hà Nội', 'invoice_email' => 'ketoan@anvinh.test'], 'wire:poll'],
    ] as $name => [$typed, $shows]) {
        $html = app(Tenancy::class)->enter(1, function () use ($owner, $typed): string {
            $state = Livewire::actingAs($owner->fresh() ?? $owner)->test(CustomerBillingPage::class)->set('tab', 'buyer');
            foreach ($typed as $field => $value) {
                $state->set('form.'.$field, $value);
            }

            return $state->call('save')->html();
        });
        expect(preg_match('~<form wire:submit="save".*?</form>~s', $html, $part))->toBe(1)->and($part[0])->toContain($shows);
        // the browser fills the fields from the page's own stored values, so those are the typed ones too
        $filled = $form;
        foreach ($typed as $field => $value) {
            $was = e((string) json_encode($field === 'buyer_kind' ? 'person' : ''));
            $filled = str_replace('&quot;'.$field.'&quot;:'.$was, '&quot;'.$field.'&quot;:'.e((string) json_encode($value)), $filled, $times);
            expect($times)->toBeGreaterThan(0);
        }
        file_put_contents($dir.'/'.$name.'.html', (string) preg_replace_callback('~<form wire:submit="save".*?</form>~s', static fn (): string => $part[0], $filled, 1));
    }
    $clear();
}

/**
 * The website switcher: the dashboard of a person of two websites (`site-switch-2`) and of seven, with the search
 * (`site-switch-7`). The panel's rows are the ones the server answers, put in the page, so it opens without a server.
 * The websites are taken away again: the other screens show a person of one.
 */
function renderSiteSwitcherPreview(string $dir, User $owner): void
{
    $db = DB::connection('pgsql_admin');
    $role = $db->table('model_has_roles')->where(['site_id' => 1, 'model_id' => $owner->id])->first(['role_id', 'model_type', 'model_id']);
    $own = Arr::except((array) $db->table('roles')->find($role->role_id), 'id');
    $names = ['Green Farm Co.', 'MediLab Clinic', 'Nhà hàng Sen Vàng', 'Thời trang Mộc An', 'Nha khoa Hồng Phúc', 'Trung tâm Anh ngữ Bình Minh — Chi nhánh Thủ Đức'];
    $tenant = $db->table('sites')->where('id', 1)->value('tenant_id');
    $made = [];
    foreach ($names as $n => $name) {
        $made[] = $site = (int) $db->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => $name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('domains')->insert(['site_id' => $site, 'hostname' => Str::slug($name).'.example', 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('model_has_roles')->insert(['site_id' => $site, 'role_id' => $db->table('roles')->insertGetId(['site_id' => $site] + $own)] + (array) $role);
        if ($n !== 0 && $n !== count($names) - 1) {
            continue;
        }
        app('livewire')->flushState();
        $page = (string) test()->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
        $rows = (string) test()->getJson('http://'.ADMIN_PREVIEW_HOST.'/admin/websites/mine')->assertOk()->assertJsonCount(count($made) + 1, 'sites')->getContent();
        $page = (string) preg_replace('/x-data="bsSiteSwitcher\([^"]*\)"/', 'x-data="bsSiteSwitcher({ url: \'data:application/json;base64,'.base64_encode($rows).'\', lang: \'vi\' })"', $page, 1, $put);
        expect($put)->toBe(1);
        file_put_contents($dir.'/site-switch-'.(count($made) + 1).'.html', $page);
    }
    $db->table('model_has_roles')->whereIn('site_id', $made)->delete();
    $db->table('roles')->whereIn('site_id', $made)->delete();
    $db->table('domains')->whereIn('site_id', $made)->delete();
    $db->table('sites')->whereIn('id', $made)->delete();
}
