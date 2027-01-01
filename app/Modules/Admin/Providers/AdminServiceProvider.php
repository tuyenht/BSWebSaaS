<?php

namespace App\Modules\Admin\Providers;

use App\Modules\Admin\Console\CheckSocialApps;
use App\Modules\Admin\Console\EnsureAiUsageMonths;
use App\Modules\Admin\Console\EnsureMailMonths;
use App\Modules\Admin\Console\FillPdfPages;
use App\Modules\Admin\Console\GiveAccountAddress;
use App\Modules\Admin\Console\ListHiddenBlocks;
use App\Modules\Admin\Console\MeasureSiteLimits;
use App\Modules\Admin\Console\MediaRefsById;
use App\Modules\Admin\Console\NotifyStorageNearLimit;
use App\Modules\Admin\Console\PruneAiUsage;
use App\Modules\Admin\Console\PruneEmailChangeReversals;
use App\Modules\Admin\Console\PruneMailLogs;
use App\Modules\Admin\Console\PurgeAiPostDrafts;
use App\Modules\Admin\Console\PurgeTemporaryUploads;
use App\Modules\Admin\Console\ReconcileBlockUsage;
use App\Modules\Admin\Console\ReconcileContentUsage;
use App\Modules\Admin\Console\RecoverSiteOwnerCommand;
use App\Modules\Admin\Console\RekeySiteMedia;
use App\Modules\Admin\Console\SetGooglePictureKeys;
use App\Modules\Admin\Console\SetWritingGuide;
use App\Modules\Admin\Console\SliderSlideButtons;
use App\Modules\Admin\Http\Controllers\BuilderPreviewController;
use App\Modules\Admin\Http\Controllers\EditPresenceController;
use App\Modules\Admin\Http\Controllers\FacebookDataDeletionController;
use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Http\Middleware\AddServerTiming;
use App\Modules\Admin\Http\Middleware\AuthenticateUpdateSession;
use App\Modules\Admin\Http\Middleware\EnforceSupportSession;
use App\Modules\Admin\Http\Middleware\RequireConsoleAuthenticator;
use App\Modules\Admin\Http\Middleware\RequireUnlockedScreen;
use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Http\Middleware\ResolveLivewireContext;
use App\Modules\Admin\Http\Middleware\RestrictAdminAddress;
use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Admin\Listeners\EndOlderSessionsOfNewStaff;
use App\Modules\Admin\Listeners\EndRemovedStaffSessions;
use App\Modules\Admin\Listeners\MailPausedSiteOwners;
use App\Modules\Admin\Listeners\NoteAutomaticPrimaryDomain;
use App\Modules\Admin\Listeners\NoteMoveForGoogle;
use App\Modules\Admin\Listeners\RecordTenantMail;
use App\Modules\Admin\Listeners\ReserveMailQuota;
use App\Modules\Admin\Listeners\RingStaffForAiTopup;
use App\Modules\Admin\Listeners\RingStaffForPromotion;
use App\Modules\Admin\Listeners\SendLeadAcknowledgement;
use App\Modules\Admin\Listeners\SetTenantReplyTo;
use App\Modules\Admin\Listeners\TellAiTopupAsker;
use App\Modules\Admin\Listeners\TellSiteAboutDomain;
use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\Activity\Index as ActivityIndex;
use App\Modules\Admin\Livewire\AdminUiSettings;
use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Blocks\Library as BlockLibrary;
use App\Modules\Admin\Livewire\Blocks\Places as BlockPlaces;
use App\Modules\Admin\Livewire\Catalog\Editor as CatalogEditor;
use App\Modules\Admin\Livewire\Catalog\Index as CatalogIndex;
use App\Modules\Admin\Livewire\CatalogSettings;
use App\Modules\Admin\Livewire\Categories\Index as CategoriesIndex;
use App\Modules\Admin\Livewire\ComponentGallery;
use App\Modules\Admin\Livewire\ConsentNoticeSettings;
use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\EmailDnsStatus;
use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\EmailRecentMail;
use App\Modules\Admin\Livewire\EmailSettings;
use App\Modules\Admin\Livewire\EmailTemplates;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Livewire\Entries\AiTextUpgrade;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index as EntriesIndex;
use App\Modules\Admin\Livewire\Entries\ReviewChanges;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\LoginSecuritySettings;
use App\Modules\Admin\Livewire\Menus\Index as MenusIndex;
use App\Modules\Admin\Livewire\NotificationBell;
use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\PaymentBand;
use App\Modules\Admin\Livewire\Placeholder;
use App\Modules\Admin\Livewire\Platform\Ai\Index as PlatformAiIndex;
use App\Modules\Admin\Livewire\Platform\Audit\CleanupDialog as PlatformAuditCleanupDialog;
use App\Modules\Admin\Livewire\Platform\Audit\Index as PlatformAuditIndex;
use App\Modules\Admin\Livewire\Platform\NotificationBell as PlatformNotificationBell;
use App\Modules\Admin\Livewire\Platform\Overview as PlatformOverview;
use App\Modules\Admin\Livewire\Platform\Payments\Index as PlatformPaymentsIndex;
use App\Modules\Admin\Livewire\Platform\Payments\Invoices as PlatformPaymentsInvoices;
use App\Modules\Admin\Livewire\Platform\Plans\Edit as PlatformPlansEdit;
use App\Modules\Admin\Livewire\Platform\Plans\Index as PlatformPlansIndex;
use App\Modules\Admin\Livewire\Platform\Pricing\Index as PlatformPricingIndex;
use App\Modules\Admin\Livewire\Platform\Promotions\Edit as PlatformPromotionsEdit;
use App\Modules\Admin\Livewire\Platform\Promotions\Index as PlatformPromotionsIndex;
use App\Modules\Admin\Livewire\Platform\Promotions\Show as PlatformPromotionsShow;
use App\Modules\Admin\Livewire\Platform\SearchResults as PlatformSearchResults;
use App\Modules\Admin\Livewire\Platform\Settings\Branding as PlatformBrandingSettings;
use App\Modules\Admin\Livewire\Platform\Settings\General as PlatformGeneralSettings;
use App\Modules\Admin\Livewire\Platform\Sites\ConnectionsDialog as PlatformSiteConnectionsDialog;
use App\Modules\Admin\Livewire\Platform\Sites\Detail as PlatformSitesDetail;
use App\Modules\Admin\Livewire\Platform\Sites\Index as PlatformSitesIndex;
use App\Modules\Admin\Livewire\Platform\Sites\ReopenDialog as PlatformSiteReopenDialog;
use App\Modules\Admin\Livewire\Platform\Staff\Accept as PlatformStaffAccept;
use App\Modules\Admin\Livewire\Platform\Staff\Index as PlatformStaffIndex;
use App\Modules\Admin\Livewire\Platform\Support\Index as PlatformSupportIndex;
use App\Modules\Admin\Livewire\Platform\Support\StartDialog as PlatformSupportStartDialog;
use App\Modules\Admin\Livewire\Platform\Tenants\ChangePlanDialog as PlatformChangePlanDialog;
use App\Modules\Admin\Livewire\Platform\Tenants\Detail as PlatformTenantsDetail;
use App\Modules\Admin\Livewire\Platform\Tenants\Index as PlatformTenantsIndex;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Livewire\Roles\Index as RolesIndex;
use App\Modules\Admin\Livewire\SocialSettings;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Livewire\Users\Index as UsersIndex;
use App\Modules\Admin\Livewire\Websites\Create as NewWebsite;
use App\Modules\Admin\Models\PlatformSetting;
use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Navigation\MenuPlace;
use App\Modules\Admin\Navigation\PlatformNav;
use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\AdminSignedInSession;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\CatalogPriceFloor;
use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Admin\Support\Ai\StoredModelPrices;
use App\Modules\Admin\Support\Builder\CategoryPicker;
use App\Modules\Admin\Support\Builder\EntryPicker;
use App\Modules\Admin\Support\Builder\FormPicker;
use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Admin\Support\Builder\ProductPicker;
use App\Modules\Admin\Support\CompactListHtml;
use App\Modules\Admin\Support\IdleLock;
use App\Modules\Admin\Support\Mail\MailLogWriter;
use App\Modules\Admin\Support\Mail\MailSendContext;
use App\Modules\Admin\Support\Mail\MailTemplateMail;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Admin\Support\Mail\SiteSmtpTransport;
use App\Modules\Admin\Support\Mail\TimedSmtpTransport;
use App\Modules\Admin\Support\Mail\UnsentTransport;
use App\Modules\Admin\Support\MemberAuthenticatorSwitch;
use App\Modules\Admin\Support\NoticeWords;
use App\Modules\Admin\Support\ScreenLock;
use App\Modules\Admin\Support\SecretCipherBox;
use App\Modules\Admin\Support\SecurityReminder;
use App\Modules\Admin\Support\SentInvitations;
use App\Modules\Admin\Support\Settings\BranchList;
use App\Modules\Admin\Support\Settings\FloatingContactInput;
use App\Modules\Admin\Support\Settings\HeadingDecorInput;
use App\Modules\Admin\Support\Sites\MemberWebsites;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Billing\Events\AiTopupClosed;
use App\Modules\Billing\Events\AiTopupRequested;
use App\Modules\Billing\Events\IdleSitesPaused;
use App\Modules\Billing\Events\PromotionDecided;
use App\Modules\Billing\Events\PromotionSubmitted;
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Import\Support\ImportedPublicationDate;
use App\Modules\Notifications\Contracts\NoticeWording;
use App\Modules\Rbac\Events\PlatformStaffJoined;
use App\Modules\Rbac\Events\PlatformStaffRemoved;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Contracts\AdminAddressRule;
use App\Modules\Shared\Contracts\AiKeySource;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Contracts\MailFailureRecorder;
use App\Modules\Shared\Contracts\ModelPrices;
use App\Modules\Shared\Contracts\OriginalPublicationDate;
use App\Modules\Shared\Contracts\PriceFloor;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Shared\Contracts\SignedInSession;
use App\Modules\Shared\Contracts\SupportStaffRule;
use App\Modules\Shared\Contracts\TenantMailConfigurator;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Events\DomainMadePrimary;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Events\PrimaryDomainMoved;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Rendering\LayoutSlots;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Login as SignedIn;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Transport\LogTransport;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire\Blaze\Blaze;
use Livewire\Livewire;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

use function Livewire\on;

/**
 * Tenant admin shell (Livewire). Registers the admin view namespace + Livewire
 * components, supplies the dynamic nav to the layout, and re-homes Livewire's AJAX
 * update endpoint under the tenant middleware. The admin runs on the tenant's own
 * domain under /admin (P0.8 plane).
 */
final class AdminServiceProvider extends ServiceProvider
{
    /** Livewire's upload endpoint (config/livewire.php `temporary_file_upload.middleware`). */
    public const string UPLOAD_LIMITER = 'livewire-uploads';

    /** Files one member (or, signed out, one address) may send to it a minute, and an hour. */
    public const int UPLOADS_PER_MINUTE = 5;

    public const int UPLOADS_PER_HOUR = 30;

    public function register(): void
    {
        // Feature modules (Forms' lead notice) send tenant mail through the Shared contract; the
        // settings, secrets and OAuth transport behind it stay here.
        $this->app->bind(TenantMailConfigurator::class, TenantMailer::class);
        // Storefront's tracking keeps its tokens through the Shared contract; the key stays here.
        $this->app->bind(SecretBox::class, SecretCipherBox::class);
        // The key of an AI call: the console's stored keys; scoped, it keeps the providers' state for one request
        $this->app->scoped(StoredAiKeys::class);
        $this->app->bind(AiKeySource::class, StoredAiKeys::class);
        // What an AI call costs: the console's dated prices; scoped, it keeps the prices it read for one request or job
        $this->app->scoped(ModelPrices::class, StoredModelPrices::class);

        // Per request (Octane-safe): where the website's admin may be opened from, read once.
        $this->app->scoped(AdminAddressLimit::class);
        $this->app->scoped(MemberAuthenticatorSwitch::class);
        $this->app->scoped(IdleLock::class);
        // Mcp asks the same rule for the applications connected to a website, through Shared.
        $this->app->bind(AdminAddressRule::class, RestrictAdminAddress::class);
        $this->app->bind(SupportStaffRule::class, SupportAccess::class);

        // What TenantMailer::apply() set up for the mail about to leave: per request / per job.
        $this->app->scoped(MailSendContext::class);
        // The «Mẫu thư» on/off list, read once per website for the request / job.
        $this->app->scoped(MailTemplates::class);
        // The categories a grid block's field lists, read once per kind and language for the request.
        $this->app->scoped(CategoryPicker::class);
        // A block form's chosen products and forms, read once for the page it draws.
        $this->app->scoped(ProductPicker::class);
        $this->app->scoped(EntryPicker::class);
        $this->app->scoped(FormPicker::class);
        // How many items the page draws in each list block, read once for the panel that says it.
        $this->app->scoped(ListCount::class);
        // Where the open screen sits in the side menu, said by the screen and read by the layout.
        $this->app->scoped(MenuPlace::class);
        // Feature modules record a mail that failed in the website's mail log through Shared.
        $this->app->bind(MailFailureRecorder::class, MailLogWriter::class);
        // The storefront asks whether a signed-in session still holds by the admin's rules, through Shared.
        $this->app->bind(SignedInSession::class, AdminSignedInSession::class);
        // Shared\Ai\AiGateway holds, settles and releases AI units through Shared; the pooled
        // ledger behind it (ai_usage_monthly / ai_usage_holds) stays here.
        $this->app->bind(AiUsageBook::class, AiQuotaBook::class);
        // Billing's SchedulePrice refuses a price under the floor; the costs behind it are read here.
        $this->app->bind(PriceFloor::class, CatalogPriceFloor::class);
        $this->app->bind(NoticeWording::class, NoticeWords::class);
        // Cms asks when an imported entry was first published through Shared; the imported rows stay in Import.
        $this->app->bind(OriginalPublicationDate::class, ImportedPublicationDate::class);
    }

    public function boot(): void
    {
        View::addNamespace('admin', $this->app->basePath('app/Modules/Admin/resources/views'));

        if ($this->app->runningInConsole()) {
            $this->commands([CheckSocialApps::class, FillPdfPages::class, GiveAccountAddress::class, ListHiddenBlocks::class, MeasureSiteLimits::class, MediaRefsById::class, ReconcileBlockUsage::class, ReconcileContentUsage::class, RecoverSiteOwnerCommand::class, RekeySiteMedia::class, EnsureMailMonths::class, PruneMailLogs::class, EnsureAiUsageMonths::class, PruneAiUsage::class, PurgeAiPostDrafts::class, PruneEmailChangeReversals::class, PurgeTemporaryUploads::class, SetGooglePictureKeys::class, SetWritingGuide::class, SliderSlideButtons::class, NotifyStorageNearLimit::class]);
        }

        // Meta's data-deletion callback and its status page: per IP, a burst Meta never needs.
        RateLimiter::for(FacebookDataDeletionController::LIMITER, static fn (Request $request): Limit => Limit::perMinute(30)->by((string) $request->ip()));
        // Livewire's upload endpoint: its signed address can be sent again while it lasts (5 minutes),
        // so each member (or address) may store only a few files a minute and an hour; every file is
        // at most 1 MB (config/livewire.php) and gone after a day (`uploads:purge-temporary`).
        RateLimiter::for(self::UPLOAD_LIMITER, static function (Request $request): array {
            $who = Cast::int($request->user()?->getAuthIdentifier());
            $key = $who > 0 ? 'user:'.$who : 'ip:'.$request->ip();

            return [
                Limit::perMinute(self::UPLOADS_PER_MINUTE)->by('minute:'.$key),
                Limit::perHour(self::UPLOADS_PER_HOUR)->by('hour:'.$key),
            ];
        });
        // The page builder's preview frame: per member and website (the browser already batches what it
        // sends, so normal use stays well under it).
        RateLimiter::for(BuilderPreviewController::LIMITER, static function (Request $request): Limit {
            $site = app(CurrentSite::class);

            return Limit::perMinute(BuilderPreviewController::PER_MINUTE)
                ->by(Cast::int($request->user()?->getAuthIdentifier()).':'.($site->hasId() ? $site->id() : 0));
        });

        // An open editor's sign of life: per member, over every website (the throttle runs before the
        // website is resolved), in a count of its own that uses up no other limit.
        RateLimiter::for(EditPresenceController::LIMITER, static fn (Request $request): Limit => Limit::perMinute(EditPresenceController::PER_MINUTE)
            ->by((string) Cast::int($request->user()?->getAuthIdentifier())));

        // The top-bar search's quick results (and the results page): per member, over every website. The throttle
        // runs before the website is resolved, so the key's site part is always 0.
        RateLimiter::for(QuickSearchController::LIMITER, static function (Request $request): Limit {
            $site = app(CurrentSite::class);

            return Limit::perMinute(QuickSearchController::PER_MINUTE)
                ->by(Cast::int($request->user()?->getAuthIdentifier()).':'.($site->hasId() ? $site->id() : 0));
        });

        // The block slots setting, the footer (its branch pictures) and the floating contact (its
        // channels' icon pictures) own "in use" rows in the
        // library (polymorphic, no FK cascade): a deleted row takes them with it. app(), not
        // $this->app: under Octane each request runs in a clone of the booted app.
        // Where the admin may be opened from is kept in the shared cache per website
        // (AdminAddressLimit): a write drops that copy once committed.
        $forgetAddresses = function (SiteSetting $setting): void {
            if ($setting->group_name === AdminAddressLimit::GROUP && $setting->key === AdminAddressLimit::KEY) {
                app(AdminAddressLimit::class)->forget(Cast::int($setting->site_id));
            }
        };
        SiteSetting::saved($forgetAddresses);
        SiteSetting::deleted($forgetAddresses);
        // So is whether its members must have the authenticator app (MemberAuthenticatorSwitch).
        SiteSetting::saved(MemberAuthenticatorSwitch::written(...));
        SiteSetting::deleted(MemberAuthenticatorSwitch::written(...));
        // And after how long without use its admin locks the screen (IdleLock).
        SiteSetting::saved(IdleLock::written(...));
        SiteSetting::deleted(IdleLock::written(...));

        // The platform's name and support channels are kept in the shared cache as well (PlatformBrand).
        $forgetBrand = function (PlatformSetting $setting): void {
            if ($setting->group_name === PlatformBrand::GROUP && $setting->key === PlatformBrand::KEY) {
                app(PlatformBrand::class)->forget();
            }
        };
        PlatformSetting::saved($forgetBrand);
        PlatformSetting::deleted($forgetBrand);

        SiteSetting::deleted(function (SiteSetting $setting): void {
            if ($setting->group_name === LayoutSlots::SETTING_GROUP && $setting->key === LayoutSlots::SETTING_KEY) {
                app(BlockMediaUsage::class)->forget('site_setting', [Cast::int($setting->getKey())]);
            }
            if ($setting->group_name === 'storefront' && $setting->key === 'footer') {
                BranchList::syncUsage(Cast::int($setting->getKey()), []);
            }
            if ($setting->group_name === 'storefront' && $setting->key === 'floating_contact') {
                FloatingContactInput::syncIconUsage(Cast::int($setting->getKey()), []);
            }
            if ($setting->group_name === 'theme' && $setting->key === 'heading_decor') {
                HeadingDecorInput::syncMaskUsage(Cast::int($setting->getKey()), null);
            }
        });

        // Admin UI primitives as anonymous Blade components: <x-bs-admin::icon />, etc.
        // Blaze compiles each of them into a plain PHP function call instead of Blade's component
        // pipeline: a list page draws hundreds of them (icons, row menus, status pills), and the
        // pipeline cost dominated the render (the Pages list: 775 components, ~0.4 s of PHP).
        // Same HTML out; it resets its state on every Octane request itself.
        $components = $this->app->basePath('app/Modules/Admin/resources/views/components');
        Blade::anonymousComponentPath($components, 'bs-admin');
        Blaze::optimize()->in($components);

        Livewire::component('admin.login', Login::class);
        Livewire::component('admin.forgot-password', ForgotPassword::class);
        Livewire::component('admin.reset-password', ResetPassword::class);
        Livewire::component('admin.not-me', NotMe::class);
        Livewire::component('admin.two-factor-challenge', TwoFactorChallenge::class);
        Livewire::component('admin.otp-challenge', EmailOtpChallenge::class);
        Livewire::component('admin.account', Account::class);
        Livewire::component('admin.email-settings', EmailSettings::class);
        Livewire::component('admin.email-recent-mail', EmailRecentMail::class);
        Livewire::component('admin.consent-notice-settings', ConsentNoticeSettings::class);
        Livewire::component('admin.email-templates', EmailTemplates::class);
        Livewire::component('admin.email-dns-status', EmailDnsStatus::class);
        Livewire::component('admin.login-security-settings', LoginSecuritySettings::class);
        Livewire::component('admin.social-settings', SocialSettings::class);
        Livewire::component('admin.admin-ui-settings', AdminUiSettings::class);
        Livewire::component('admin.dashboard', Dashboard::class);
        Livewire::component('admin.component-gallery', ComponentGallery::class);
        Livewire::component('admin.placeholder', Placeholder::class);
        Livewire::component('admin.notification-bell', NotificationBell::class);
        Livewire::component('admin.payment-band', PaymentBand::class);
        Livewire::component('admin.platform.notification-bell', PlatformNotificationBell::class);
        Livewire::component('admin.catalog.index', CatalogIndex::class);
        Livewire::component('admin.catalog.editor', CatalogEditor::class);
        Livewire::component('admin.catalog-settings', CatalogSettings::class);
        Livewire::component('admin.entries.index', EntriesIndex::class);
        // the long lists and the two heaviest editors (pages and posts, menus) are sent again on every
        // click (and whole on every page opened): the same page in fewer bytes, each repeated icon drawn once
        on('render', static fn (object $component): ?\Closure => $component instanceof EntriesIndex
            || $component instanceof CatalogIndex || $component instanceof UsersIndex
            || $component instanceof Editor || $component instanceof MenusIndex
            ? static fn (string $html): string => CompactListHtml::apply($html)
            : null);
        Livewire::component('admin.entries.editor', Editor::class);
        Livewire::component('admin.entries.ai-post-writer', AiPostWriter::class);
        Livewire::component('admin.entries.ai-text-upgrade', AiTextUpgrade::class);
        Livewire::component('admin.entries.review-changes', ReviewChanges::class);
        Livewire::component('admin.users.index', UsersIndex::class);
        Livewire::component('admin.websites.create', NewWebsite::class);
        Livewire::component('admin.roles.index', RolesIndex::class);
        Livewire::component('admin.activity.index', ActivityIndex::class);
        Livewire::component('admin.menus.index', MenusIndex::class);
        Livewire::component('admin.blocks.library', BlockLibrary::class);
        Livewire::component('admin.blocks.editor', BlockEditor::class);
        Livewire::component('admin.categories.index', CategoriesIndex::class);
        Livewire::component('admin.blocks.places', BlockPlaces::class);
        Livewire::component('admin.platform.overview', PlatformOverview::class);
        Livewire::component('admin.platform.settings.general', PlatformGeneralSettings::class);
        Livewire::component('admin.platform.settings.branding', PlatformBrandingSettings::class);
        Livewire::component('admin.platform.tenants.index', PlatformTenantsIndex::class);
        Livewire::component('admin.platform.tenants.detail', PlatformTenantsDetail::class);
        Livewire::component('admin.platform.tenants.change-plan-dialog', PlatformChangePlanDialog::class);
        Livewire::component('admin.platform.sites.index', PlatformSitesIndex::class);
        Livewire::component('admin.platform.sites.detail', PlatformSitesDetail::class);
        Livewire::component('admin.platform.sites.connections-dialog', PlatformSiteConnectionsDialog::class);
        Livewire::component('admin.platform.sites.reopen-dialog', PlatformSiteReopenDialog::class);
        Livewire::component('admin.platform.audit.index', PlatformAuditIndex::class);
        Livewire::component('admin.platform.audit.cleanup-dialog', PlatformAuditCleanupDialog::class);
        Livewire::component('admin.platform.staff.index', PlatformStaffIndex::class);
        Livewire::component('admin.platform.ai.index', PlatformAiIndex::class);
        Livewire::component('admin.platform.staff.accept', PlatformStaffAccept::class);
        Livewire::component('admin.platform.support.index', PlatformSupportIndex::class);
        Livewire::component('admin.platform.support.start-dialog', PlatformSupportStartDialog::class);
        Livewire::component('admin.platform.plans.index', PlatformPlansIndex::class);
        Livewire::component('admin.platform.plans.edit', PlatformPlansEdit::class);
        Livewire::component('admin.platform.pricing.index', PlatformPricingIndex::class);
        Livewire::component('admin.platform.payments.index', PlatformPaymentsIndex::class);
        Livewire::component('admin.platform.payments.invoices', PlatformPaymentsInvoices::class);
        Livewire::component('admin.platform.promotions.index', PlatformPromotionsIndex::class);
        Livewire::component('admin.platform.promotions.edit', PlatformPromotionsEdit::class);
        Livewire::component('admin.platform.promotions.show', PlatformPromotionsShow::class);
        Livewire::component('admin.platform.search-results', PlatformSearchResults::class);

        // Password-reset mail is NOT the framework default notification: ForgotPassword dispatches
        // the queued ResetPasswordLinkNotification with a request-built URL (plane + host resolve
        // only in the request; a worker has neither).

        // Branded, i18n email-verification link (signed; verified BEFORE login completes). The link
        // alone verifies the account (no session is asked), so on a website it points at the
        // platform's own address for the site, like the reset link.
        VerifyEmail::createUrlUsing(fn (User $notifiable): string => AdminPlane::accountSignedRoute(
            'verification.verify',
            now()->addMinutes(Cast::int(config('auth.verification.expire'), 60)),
            ['id' => $notifiable->ulid, 'hash' => sha1($notifiable->getEmailForVerification())],
        ));
        // Through the platform's shared outbox (the link verifies the account on every website, so a
        // website's own mail server must never see it), still in the website's mail log.
        VerifyEmail::toMailUsing(function (mixed $notifiable, string $url): MailMessage {
            app(TenantMailer::class)->applyPlatform();

            // The website's (or the platform's) wording of «Xác minh địa chỉ email» when it has one.
            $templated = app(MailTemplateMail::class)->message('verify', [
                '{customer_name}' => Cast::string(data_get($notifiable, 'name')),
                '{customer_email}' => Cast::string(data_get($notifiable, 'email')),
                '{verify_url}' => $url,
            ]);
            if ($templated !== null) {
                return $templated;
            }

            return (new MailMessage)
                ->subject(__('auth.verify_email_subject'))
                ->greeting(__('rbac.invitation.mail_greeting'))
                ->line(__('auth.verify_email_intro'))
                ->action(__('auth.verify_email_action'), $url)
                ->line(__('auth.verify_email_outro'));
        });

        // XOAUTH2 SMTP transport for OAuth2 email senders (Gmail/MS/Yahoo). TenantMailer
        // stashes host/port/username + a freshly-minted access token into this mailer's
        // config at apply time; under XOAUTH2 the access token IS the SMTP password.
        Mail::extend('admin_xoauth2', function (array $config): EsmtpTransport {
            $transport = new TimedSmtpTransport(
                Cast::string($config['host'] ?? null),
                Cast::int($config['port'] ?? null, 587),
                ($config['encryption'] ?? null) === 'ssl',
            );
            $transport->setAuthenticators([new XOAuth2Authenticator]);
            $transport->setUsername(Cast::string($config['username'] ?? null));
            $transport->setPassword(Cast::string($config['access_token'] ?? null));

            return $transport->limitedBy($config);
        });

        // Any other server (the platform's own, the operator notices'), held to the limits of its mailer's config.
        Mail::extend('smtp', fn (array $config): TimedSmtpTransport => TimedSmtpTransport::fromMailer($config));

        // The server a website typed in, reached only at the address TenantMailer checked.
        Mail::extend('site_smtp', fn (array $config): SiteSmtpTransport => SiteSmtpTransport::fromConfig($config));

        // The mailer of a mail no outbox could be set up for (TenantMailer): it sends nothing and writes
        // nothing the mail says to any log. A developer's machine keeps the framework's log transport,
        // so mails can be read in the application log there.
        Mail::extend('log', function (array $config): TransportInterface {
            $channel = $config['channel'] ?? null;

            return app()->environment('local')
                ? new LogTransport(Log::channel(is_string($channel) ? $channel : null))
                : new UnsentTransport;
        });

        // Stamp the tenant's reply-to onto outgoing mail so replies reach the customer, not the
        // shared platform inbox (stateless per-message — no Octane reply-to leak).
        Event::listen(MessageSending::class, SetTenantReplyTo::class);
        // The website's mail log and daily limit of the shared outbox (MailQuotaGate).
        Event::listen(MessageSending::class, ReserveMailQuota::class);
        Event::listen(MessageSent::class, RecordTenantMail::class);

        // A website's own domain needs its managers (design.md §28): bell + mail.
        Event::listen(PlatformStaffRemoved::class, EndRemovedStaffSessions::class);
        Event::listen(PlatformStaffJoined::class, EndOlderSessionsOfNewStaff::class);
        Event::listen(DomainNeedsAttention::class, TellSiteAboutDomain::class);
        // A primary the platform chose on its own goes on the site's trail like one chosen by hand.
        Event::listen(DomainMadePrimary::class, NoteAutomaticPrimaryDomain::class);
        // A website that moved to another domain of its own is asked to tell Google, in the same transaction.
        // Made in the running request: one built by the dispatcher comes from the booted application, which knows
        // no website.
        Event::listen(static fn (PrimaryDomainMoved $event) => app(NoteMoveForGoogle::class)->handle($event));
        // A visitor's form reached the website: their «Xác nhận đã nhận liên hệ» mail (template `contact`).
        Event::listen(LeadReceived::class, SendLeadAcknowledgement::class);
        Event::listen(IdleSitesPaused::class, MailPausedSiteOwners::class);
        Event::listen(AiTopupRequested::class, RingStaffForAiTopup::class);
        Event::listen(AiTopupClosed::class, TellAiTopupAsker::class);
        Event::listen(PromotionSubmitted::class, [RingStaffForPromotion::class, 'submitted']);
        Event::listen(PromotionDecided::class, [RingStaffForPromotion::class, 'decided']);

        // When and on which host each session signed in: an ended session the index may have forgotten is
        // told apart by the time, and a session holds on its own host only (SessionHost).
        Event::listen(SignedIn::class, TrackSignedInDevice::signedIn(...));
        // A sign-in ends what the browser could still do for an account it took back without one.
        Event::listen(SignedIn::class, SentInvitations::close(...));
        // A sign-in taken back with its request's transaction leaves no entry in the index.
        Event::listen(CurrentDeviceLogout::class, TrackSignedInDevice::signedOutHere(...));
        // Signing out ends the lock of the screen with the session.
        Event::listen(Logout::class, ScreenLock::signedOut(...));

        // The dynamic menu (content_sections ∩ permissions) for every admin layout render.
        View::composer('admin::layouts.app', function (ViewContract $view): void {
            $view->with('navSections', app(AdminNav::class)->sections(Auth::user()));
            // The website switcher's button: null, and nothing is drawn, for who has one website or acts in a support
            // session. Read with the passkey the security reminder asks about, which the composer below takes from here.
            $user = Auth::user();
            $frame = $user instanceof User && app(CurrentSite::class)->hasId() && ! app(SupportSession::class)->active()
                ? MemberWebsites::frame($user, app(CurrentSite::class)->id(), request()->getHost()) : null;
            $view->with('siteSwitch', $frame['switch'] ?? null)->with('hasPasskey', $frame['passkey'] ?? null);
        });

        // Operator console nav (platform plane) — data-driven by platform permissions.
        View::composer('admin::layouts.platform', function (ViewContract $view): void {
            $user = Auth::user();
            $view->with('platformNav', app(PlatformNav::class)->sections($user, Route::currentRouteName()));
            // The top-bar search shows to whoever the results page (platform.search) lets in: an operator
            // with the authenticator app on. Both answers are already known here (no query of their own).
            $view->with('consoleSearch', $user instanceof User && $user->two_factor_confirmed_at !== null
                && app(PlatformAccess::class)->isOperator($user));
        });

        // The platform's admin brand colour (one table, resources/admin-brands.json) as the :root
        // tokens each admin layout prints in its head, the sign-in one included.
        View::composer(['admin::layouts.app', 'admin::layouts.platform', 'admin::layouts.auth'], function (ViewContract $view): void {
            $view->with('brandTokens', AdminBrandColor::cssVariables(app(PlatformBrand::class)->color()));
        });

        // Resolved admin-chrome theme (app → site → user) as <html data-*> attributes,
        // once per request per layout. Stateless resolver — Octane-safe by construction.
        View::composer(['admin::layouts.app', 'admin::layouts.platform'], function (ViewContract $view): void {
            $user = Auth::user();
            $user = $user instanceof User ? $user : null;
            $chrome = app(AdminChromeResolver::class)->attributes($user);
            // A settings page folds a wide menu to its icon rail for that page only (settings-shell);
            // the member's saved size is not touched.
            if (request()->attributes->get('admin.sidebar_fold') === true && ($chrome['data-sidebar-size'] ?? null) !== 'sm') {
                $chrome['data-sidebar-fold'] = '';
            }
            $view->with('chrome', $chrome);

            // Primary-role label (highest level) for the topbar user area, in the reader's
            // language. Roles are team-scoped (current site, or platform team 0) and already
            // warmed by the nav build.
            $view->with('roleLabel', $user ? RoleLabel::topOf($user) : null);

            // The account menu's security reminder (one indexed passkey lookup, already read for a website's
            // admin; the rest is on the user row).
            $hasPasskey = $view->name() === 'admin::layouts.app' ? ($view->getData()['hasPasskey'] ?? null) : null;
            $view->with('securityReminder', $user ? app(SecurityReminder::class)->forShell($user, is_bool($hasPasskey) ? $hasPasskey : null) : null);
        });

        // Livewire's AJAX update endpoint must run inside the tenant context so component
        // interactions stay RLS-isolated (SetCurrentSite resolves the site by host —
        // the admin is on the tenant's own domain). Auth stays at the component/page
        // level: the guest login and the authed admin share this single route. AuthenticateUpdateSession (a no-op
        // for a guest) signs out a session whose password changed elsewhere, as on the admin pages.
        // On the console, staff without an authenticator app may update only their account page;
        // so may a member without it on a website that asks for it. A session whose screen is locked may update nothing.
        // The address limit and those checks of the sign-in let the account recovery pages through (AccountRecoveryPages).
        Livewire::setUpdateRoute(fn (array $handle) => Route::post('/livewire/update', $handle)
            ->middleware([AddServerTiming::class, 'web', ResolveLivewireContext::class, EnforceSupportSession::class, RestrictAdminAddress::class, AuthenticateUpdateSession::class, TrackSignedInDevice::class, RequireUnlockedScreen::class, RequireConsoleAuthenticator::class, RequireWebsiteAuthenticator::class]));

        // A website that stops being open (paused, suspended, archived, being set up) also stops the tabs opened
        // before: for each component of an update Livewire runs these two again, when the route of the page it was
        // drawn on has them and with that route's own parameters, before the component is rebuilt or any action
        // runs. So no list of screens is kept here: the sign-in pages let a paused website through, the account
        // recovery pages and the console have neither check.
        // The page is the one the server wrote into the component's snapshot (memo: path, method, host, route) when
        // it drew it. The browser sends the snapshot back, but the checksum over it (all but its list of child
        // components, keyed with the app key) is verified first, so naming another page is refused as corrupt. A real
        // snapshot of a page without the checks can be sent at any time, and then runs that page's own component
        // and nothing else; beside one of another page, each is judged by its own. Another host's is not found.
        // Livewire skips the checks for a component drawn on the same page as the one before it, and keeps that
        // page in the worker's memory: Octane's PrepareLivewireForNextOperation (config/octane.php) clears it for
        // each request.
        // Livewire's upload and preview addresses stay outside: they are signed and run out, are given out only by
        // a page or an update, and hold a temporary file of the sender. No website's data is read or changed there,
        // and only an update, which passes here, can put the file to use.
        Livewire::addPersistentMiddleware([EnsureSiteActive::class, ResumePausedSite::class]);
    }
}
