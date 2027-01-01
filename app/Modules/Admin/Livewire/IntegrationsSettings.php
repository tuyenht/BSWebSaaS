<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\RestoresSettingsSection;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Notifications\TrackingHelpRequestNotification;
use App\Modules\Admin\Support\Settings\PrivacyPageReminder;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterTake;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Storefront\Tracking\AdPixels;
use App\Modules\Storefront\Tracking\ChatWidget;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TestEvent;
use App\Modules\Storefront\Tracking\TestEventOutcome;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Storefront\Tracking\Webhook\WebhookAddress;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\SiteVerification;
use App\Modules\Theme\Chrome\WebAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * "Tích hợp & Theo dõi" (board c-integrations-panel): the website's tracking tools, its consent mode
 * and server-side switch, and the ownership codes it gives Google Search Console, Bing Webmaster and
 * Facebook.
 *
 *  - Ownership codes: site_settings storefront/verification, one switch and one code each; only the
 *    code is stored, never markup, and a whole pasted meta tag is reduced to its content value.
 *  - Tracking tools (TrackingProviders): one site_integrations row each through SiteIntegrations — the
 *    switch, the id (a pasted snippet is reduced to the id, with a notice), the load strategy, tag
 *    scope and sample share the tool offers, and a server-side token. A token is write-only: the page
 *    only knows whether one is stored; what is typed is cleared once saved.
 *  - Cloudflare Web Analytics: site_settings storefront/web_analytics, the token alone (WebAnalytics). It
 *    sets no cookie, so it waits for no consent and offers no load choice. The setting has no switch of
 *    its own: a stored token is «on», and switching it off removes the token.
 *  - Website-wide: site_settings tracking/config — `consent_mode` (off · mode · strict), `server_side`
 *    (switchable on only while the website's plan has `tracking.server_side`) and `consent_off_at`,
 *    when «Tắt hỏi» was chosen (kept while it stays chosen).
 *
 * The page edits a draft and saves it in one step; a field is checked when it is left and again on
 * save. Writes are settings.manage-gated like every site-wide settings tab, and each save that
 * changes something is audited (never a token).
 *
 * Every tracking tool needs the plan's `tracking.integrations` (off on the free trial): without it a tool
 * is not switched on, given an id, token or address, nor tested, and the website prints none
 * (SiteIntegrations::FEATURE_INTEGRATIONS); a tool may still be switched off, and what was stored while
 * the plan had it stays. The ownership codes and the consent mode stay open on every plan. While the
 * plan lacks it the page says so above the tools, shows each saved tool as paused and leaves them all
 * out of the summary; while the platform invites upgrades, «Xem gói nâng cấp» is for who handles the
 * website's payments and any other member is told whom to ask. A plan that has the tools but not
 * `tracking.server_side` locks the server switch in the same way, with the reason under it; one that is
 * still on may be switched off.
 *
 * «Gửi sự kiện thử» on a connected tool checks the SAVED tool through Storefront\Tracking\TestEvent
 * (nothing is written into the customer's account), a few times a minute per member and website.
 *
 * The webhook («Gửi khách liên hệ sang phần mềm khác») takes an address instead of an id. The address
 * works like a password: it is typed into `ids.webhook` and checked there (WebhookAddress), saved
 * encrypted with its signing key (SiteIntegrations::saveWebhook()), and never read back into the page:
 * once saved the field is emptied and the row shows «Đã lưu» with «Thay», as a stored token does.
 * Its test sends a sample lead marked as a test to the member's own address.
 *
 * The webhook's signing key: the page knows only its last four characters ($webhookKeyEnd). The whole
 * key leaves the server only as the return value of showWebhookKey() / copyWebhookKey(), never in a
 * property or in HTML; both work on any plan, as the key is the member's own. renewWebhookKey() needs
 * what saving an address needs. Each writes one audit line without any part of the key, and none is
 * open to support staff signed in as a member: the key is the customer's, for the customer's software.
 */
#[Layout('admin::layouts.app')]
final class IntegrationsSettings extends Component
{
    use RestoresSettingsSection;
    use TracksSavedState;

    /** The consent modes the page offers, and the one a website starts with. */
    public const array CONSENT_MODES = ['off', 'mode', 'strict'];

    public const string CONSENT_DEFAULT = 'mode';

    public const string FEATURE_SERVER_SIDE = SiteIntegrations::FEATURE_SERVER_SIDE;

    /** The plan feature every tracking tool needs: off (the free trial), none is switched on, saved, tested or printed. */
    public const string FEATURE_INTEGRATIONS = SiteIntegrations::FEATURE_INTEGRATIONS;

    /**
     * «Gửi sự kiện thử» each member may press per website and minute (each may call a platform); for the
     * webhook, the whole website shares this many, as its test waits on the member's own address.
     */
    public const int TESTS_PER_MINUTE = 5;

    /** How often a member may show or copy the webhook's signing key per website and minute, and renew it. */
    public const int KEY_READS_PER_MINUTE = 20;

    public const int KEY_RENEWALS_PER_MINUTE = 5;

    /**
     * Per tool that takes a server-side token: the provider's own name for it, and whether its field
     * shows only while «Thu thập phía máy chủ» is on (a secret that only the server copy uses).
     */
    public const array TOKEN_NAMES = [
        'ga4' => ['API Secret', true],
        'meta' => ['Access Token (CAPI)', false],
        'gads' => ['Conversion Label / Secret', true],
        'tiktok' => ['Access Token', false],
        'pinterest' => ['Access Token', false],
        'snapchat' => ['Access Token', false],
    ];

    /**
     * Per tool, as on the board: an example id (the field's placeholder and the format message), the
     * provider's help article, and the pages «Mở đúng trang» / «Chưa có? Tạo mới» open ('' = none).
     */
    public const array LINKS = [
        'ga4' => ['G-XXXXXXXXXX', 'https://support.google.com/analytics/answer/9539598', 'https://analytics.google.com/', 'https://analytics.google.com/analytics/web/#/provision'],
        'clarity' => ['abcdefghij', 'https://learn.microsoft.com/clarity/setup-and-installation/clarity-setup', 'https://clarity.microsoft.com/', 'https://clarity.microsoft.com/'],
        'meta' => ['0000000000000000', 'https://www.facebook.com/business/help/952192354843755', 'https://business.facebook.com/events_manager2/', 'https://www.facebook.com/business/tools/meta-pixel'],
        'gads' => ['AW-XXXXXXXXX', 'https://support.google.com/google-ads/answer/15107467', 'https://ads.google.com/', 'https://ads.google.com/'],
        'tiktok' => ['CXXXXXXXXXXXXXXXXX', 'https://ads.tiktok.com/help/article/get-started-pixel', 'https://ads.tiktok.com/', 'https://ads.tiktok.com/'],
        'zalo' => ['1234567890123', 'https://business.zalo.me', 'https://business.zalo.me/', 'https://business.zalo.me/'],
        'zalo_oa' => ['1234567890', 'https://oa.zalo.me', 'https://oa.zalo.me/', 'https://oa.zalo.me/'],
        'tawk' => ['xxxxxxxxxxxxxxxxxxxxxxxx/1abcde', 'https://help.tawk.to', 'https://dashboard.tawk.to/', 'https://www.tawk.to/'],
        'gtm' => ['GTM-XXXXXXX', 'https://support.google.com/tagmanager/answer/6103696', 'https://tagmanager.google.com/', 'https://tagmanager.google.com/'],
        'webhook' => ['https://hooks.zapier.com/…', 'https://zapier.com/apps/webhook/integrations', '', 'https://zapier.com/apps/webhook/integrations'],
        'pinterest' => ['2612345678901', 'https://help.pinterest.com/en/business/article/install-the-pinterest-tag', 'https://ads.pinterest.com/', 'https://ads.pinterest.com/'],
        'linkedin' => ['1234567', 'https://www.linkedin.com/help/lms/answer/a418880', 'https://www.linkedin.com/campaignmanager/', 'https://www.linkedin.com/campaignmanager/'],
        'x_ads' => ['o1abc', 'https://business.x.com/en/help/campaign-measurement-and-analytics/conversion-tracking-for-websites', 'https://ads.x.com/', 'https://ads.x.com/'],
        'snapchat' => ['xxxxxxxx-xxxx-xxxx', 'https://businesshelp.snapchat.com/s/article/snap-pixel-about', 'https://ads.snapchat.com/', 'https://ads.snapchat.com/'],
        'reddit' => ['t2_xxxxxxxx', 'https://business.reddithelp.com/s/article/Install-the-Reddit-Pixel-on-your-website', 'https://ads.reddit.com/', 'https://ads.reddit.com/'],
    ];

    /** @var array<string, bool> provider or tool → switched on; changed only through toggle() */
    #[Locked]
    public array $on = [];

    /** @var array<string, string> ownership provider → the code as typed */
    public array $tokens = [];

    /** @var array<string, string> tool → the id as typed (the webhook: a new address being typed, never the stored one) */
    public array $ids = [];

    /** Cloudflare Web Analytics is switched on; changed only through toggleCloudflare(). */
    #[Locked]
    public bool $cloudflareOn = false;

    /** Its token as typed; every page of the website prints the saved one, so it is no secret. */
    public string $cloudflareToken = '';

    /** @var array<string, string> tool → a token being typed (never a stored one) */
    public array $secrets = [];

    /** @var array<string, bool> tool → a token (the webhook: an address) is stored and can still be read on the server */
    #[Locked]
    public array $secretSaved = [];

    /** The last four characters of the webhook's signing key; '' while no readable address is saved. */
    #[Locked]
    public string $webhookKeyEnd = '';

    /** @var array<string, bool> tool → «Thay» was pressed: the field for a new token is open */
    #[Locked]
    public array $secretReplace = [];

    /** @var array<string, string> switched-on tool → its load strategy */
    public array $strategy = [];

    /** @var array<string, string> switched-on tool → its tag scope */
    public array $scope = [];

    /** @var array<string, int|string> switched-on replay tool → its sample share */
    public array $sample = [];

    public string $consentMode = self::CONSENT_DEFAULT;

    #[Locked]
    public bool $serverSide = false;

    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    /**
     * What «Khôi phục mặc định» removed, for «Hoàn tác» (kept on the server side of the component).
     *
     * @var array<array-key, mixed>|null
     */
    #[Locked]
    public ?array $undo = null;

    /** Whether the plan has the tools, for what this request draws; not sent to the browser, so it cannot be set there. */
    private ?bool $allowed = null;

    /** serverSideAllowed() for drawing the page, read in the same statement as $allowed. */
    private ?bool $serverAllowed = null;

    /** @var list<string> the tools whose test found no own domain to run on */
    #[Locked]
    public array $needsDomain = [];

    /** @var array<string, 'ready'|'both'> live chat → what its test found, said in its own row */
    #[Locked]
    public array $chatFound = [];

    /** @var list<string> the measuring and advertising tools saved as on with an id of their own */
    #[Locked]
    public array $liveTools = [];

    public function boot(): void
    {
        // Defense-in-depth: the livewire/update endpoint bypasses route middleware, so
        // re-check the site-settings permission on every request (mount + every action).
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $this->load();
    }

    #[Authorize('settings.manage')]
    public function toggle(string $provider): void
    {
        if (isset(SiteVerification::PROVIDERS[$provider])) {
            $this->on[$provider] = ! ($this->on[$provider] ?? false);
            // Switching on re-checks the code already typed, so a stale field never shows as valid.
            $this->check($provider);

            return;
        }

        if (! TrackingProviders::exists($provider)) {
            return;
        }

        $on = ! ($this->on[$provider] ?? false);
        if ($on && ! $this->integrationsAllowed()) {
            $this->notify(__('admin.int.tools_locked'), 'error');

            return;
        }
        $this->on[$provider] = $on;
        if (in_array($provider, ChatWidget::TOOLS, true)) {
            $this->chatFound = [];   // only one chat shows, so switching either changes what is true of both
        }
        // Switching on starts at the recommended choices; off forgets them, as the board does.
        unset($this->strategy[$provider], $this->scope[$provider], $this->sample[$provider]);
        if ($on) {
            $this->recommend($provider);
            $this->checkId($provider);
        } else {
            $this->resetErrorBag(['ids.'.$provider, 'secrets.'.$provider]);
            // the fields hide: a token typed into them is forgotten, and an id that does not fit goes back
            // to the saved one, so nothing hidden can hold up the save or be dropped behind «Đã lưu»
            unset($this->secretReplace[$provider], $this->secrets[$provider]);
            $id = trim((string) ($this->ids[$provider] ?? ''));
            if ($id !== '' && ! TrackingProviders::accepts($provider, $id)) {
                $saved = (string) (app(SiteIntegrations::class)->all()[$provider]->public_id ?? '');
                $this->ids[$provider] = TrackingProviders::accepts($provider, $saved) ? $saved : '';
            }
        }
    }

    /** Cloudflare Web Analytics on or off: like every tool here, it is switched on only when the plan has them. */
    #[Authorize('settings.manage')]
    public function toggleCloudflare(): void
    {
        if (! $this->cloudflareOn && ! $this->integrationsAllowed()) {
            $this->notify(__('admin.int.tools_locked'), 'error');

            return;
        }
        $this->cloudflareOn = ! $this->cloudflareOn;
        $this->checkCloudflare();
    }

    /** «Thu thập phía máy chủ» (also the «Đo lường nâng cao (máy chủ)» row): on only when the plan has it. */
    #[Authorize('settings.manage')]
    public function toggleServerSide(): void
    {
        if (! $this->serverSide && ! $this->integrationsAllowed()) {
            $this->notify(__('admin.int.tools_locked'), 'error');

            return;
        }
        if (! $this->serverSide && ! $this->serverSideAllowed()) {
            $this->notify(__('admin.int.server_locked'), 'error');

            return;
        }
        $this->serverSide = ! $this->serverSide;
        if (! $this->serverSide) {
            $this->forgetServerTokens();
        }
    }

    /** The server-only token fields hide with server-side: forget what was typed into them. */
    private function forgetServerTokens(): void
    {
        foreach (self::TOKEN_NAMES as $tool => $token) {
            if ($token[1]) {
                unset($this->secrets[$tool], $this->secretReplace[$tool]);
                $this->resetErrorBag('secrets.'.$tool);
            }
        }
    }

    /** «Thay»: open the field for a new token in place of the stored one. */
    #[Authorize('settings.manage')]
    public function replaceSecret(string $tool): void
    {
        if ((isset(self::TOKEN_NAMES[$tool]) || $tool === TrackingProviders::WEBHOOK) && ($this->secretSaved[$tool] ?? false)) {
            $this->secretReplace[$tool] = true;
        }
    }

    /**
     * «Hiện»: the whole signing key, for this one answer.
     *
     * @return array{key: string}|array{problem: 'wait'|'none'}
     */
    #[Authorize('settings.manage')]
    #[Renderless]
    public function showWebhookKey(): array
    {
        return $this->readWebhookKey('settings.integrations.webhook_key_shown');
    }

    /**
     * «Chép»: the same answer, told apart in the audit.
     *
     * @return array{key: string}|array{problem: 'wait'|'none'}
     */
    #[Authorize('settings.manage')]
    #[Renderless]
    public function copyWebhookKey(): array
    {
        return $this->readWebhookKey('settings.integrations.webhook_key_copied');
    }

    /**
     * «Làm khóa mới»: the old key stops at once. The answer never holds the new key: the page shows its
     * last four characters ($webhookKeyEnd) and the member presses «Chép».
     *
     * @return array{renewed: true}|array{problem: 'wait'|'plan'|'none'}
     */
    #[Authorize('settings.manage')]
    #[Renderless]
    public function renewWebhookKey(): array
    {
        app(SupportSession::class)->forbid();
        if ($this->tooManyKeyCalls('renew', self::KEY_RENEWALS_PER_MINUTE)) {
            return ['problem' => 'wait'];
        }
        if (! $this->integrationsAllowed()) {
            return ['problem' => 'plan'];
        }
        $end = app(SiteIntegrations::class)->renewWebhookKey();
        if ($end === null) {
            return ['problem' => 'none'];
        }
        $this->webhookKeyEnd = $end;
        Audit::recordOrFail('settings.integrations.webhook_key_renewed');   // an entry that fails takes the renewal back

        return ['renewed' => true];
    }

    /** @return array{key: string}|array{problem: 'wait'|'none'} */
    private function readWebhookKey(string $action): array
    {
        app(SupportSession::class)->forbid();
        if ($this->tooManyKeyCalls('read', self::KEY_READS_PER_MINUTE)) {
            return ['problem' => 'wait'];
        }
        $key = app(SiteIntegrations::class)->webhook()['key'] ?? null;
        if ($key === null) {
            $this->webhookKeyEnd = '';   // another member took the address away

            return ['problem' => 'none'];
        }
        $this->webhookKeyEnd = substr($key, -4);   // another member may have renewed it since the page opened
        Audit::recordOrFail($action);   // the page says every look is written down: no entry, no key

        return ['key' => $key];
    }

    /** Counts one press of the signing key's buttons, per member and website. */
    private function tooManyKeyCalls(string $kind, int $most): bool
    {
        $counter = 'webhook-key-'.$kind.':'.app(CurrentSite::class)->id().':'.(int) auth()->id();

        return RateLimiter::increment($counter, 60) > $most;
    }

    /**
     * «Gửi sự kiện thử»: checks the saved $tool (TestEvent) and says what it found. A tool whose draft
     * differs from what is saved asks to be saved first, since the check reads the saved one.
     */
    #[Authorize('settings.manage')]
    public function sendTest(string $tool): void
    {
        if (! TrackingProviders::exists($tool)) {
            return;
        }
        if (! $this->integrationsAllowed()) {
            $this->notify(__('admin.int.tools_locked'), 'error');

            return;
        }
        $name = self::toolName($tool);
        $this->needsDomain = array_values(array_diff($this->needsDomain, [$tool]));
        unset($this->chatFound[$tool]);
        if (array_intersect($this->unsavedFields(), ['tool.'.$tool, 'secret.'.$tool, 'server_side']) !== []) {
            $this->notify(__('admin.int.test_save_first', ['name' => $name]), 'error');

            return;
        }

        // the webhook's test holds a server worker while the member's own address is looked up and
        // answers (TestEvent): its minute is the website's, so more members never mean more waiting
        $key = 'tracking-test:'.app(CurrentSite::class)->id().':'.($tool === TrackingProviders::WEBHOOK ? 'webhook' : (int) auth()->id());
        if (! LimiterTake::one($key, self::TESTS_PER_MINUTE, 60)) {
            $this->notify(__('admin.int.test_wait', ['seconds' => max(1, RateLimiter::availableIn($key))]), 'error');

            return;
        }

        $result = app(TestEvent::class)->run($tool);
        $outcome = $result['outcome'];
        if ($tool === TrackingProviders::WEBHOOK) {
            // the member's own address took (or refused) a real, marked sample: its own words
            $this->notify((string) __('admin.int.test_wh.'.$outcome->value, ['status' => $result['codes'][0] ?? '']), $outcome->passed() ? 'success' : 'error');

            return;
        }
        if ($outcome === TestEventOutcome::NeedsOwnDomain) {
            // said under the tool itself, and it stays there: nothing failed, the address has to change
            $this->needsDomain[] = $tool;

            return;
        }
        // a saved chat that is not the preferred one is missing from the website only because that one is on
        $chat = match (true) {
            ! in_array($tool, ChatWidget::TOOLS, true) => null,
            $outcome === TestEventOutcome::TagPrinted => 'ready',
            $outcome === TestEventOutcome::TagMissing && $tool !== ChatWidget::TOOLS[0] => 'both',
            default => null,
        };
        if ($chat !== null) {
            $this->chatFound[$tool] = $chat;

            return;
        }
        $message = match ($outcome) {
            // what the platform accepted, per tool: nothing is sent into the account, so never «Đã gửi»
            TestEventOutcome::Accepted => __('admin.int.test_accepted.'.$tool, ['name' => $name]),
            TestEventOutcome::Invalid => __('admin.int.test_invalid', ['name' => $name, 'problems' => implode('; ', array_map(
                fn (string $code): string => (string) __('admin.int.test_ga4.'.strtolower($code)),
                $result['codes'],
            ))]),
            TestEventOutcome::BadId => __('admin.int.test_bad_id', ['name' => $name, 'field' => mb_strtolower((string) __('admin.int.t.'.$tool.'.label'))]),
            default => __('admin.int.test_'.$outcome->value, ['name' => $name]),
        };
        $tone = match (true) {
            in_array($outcome, [TestEventOutcome::NotPrinted, TestEventOutcome::WaitingConsent, TestEventOutcome::ConsentOff], true) => 'info',
            $outcome->passed() => 'success',
            default => 'error',
        };
        $this->notify((string) $message, $tone);
    }

    /**
     * «Nhờ cài giúp»: ask the platform's support team to set up tracking for this website. A mail to
     * the support mailbox (blank = the platform's sender address) on the platform's own mail account,
     * naming the website and the member who asked, never an id or key, and a line in the website's
     * trail. Never on someone's behalf (support staff signed in cannot send it), and a few requests an
     * hour per website, as the domain screen's «Nhờ hỗ trợ trỏ giúp».
     */
    #[Authorize('settings.manage')]
    public function requestHelp(): void
    {
        app(SupportSession::class)->forbid();
        $siteId = app(CurrentSite::class)->id();
        $limit = Cast::int(config('support.help_requests_per_hour'), 3);
        if (! RateLimiter::attempt('tracking-help:'.$siteId, $limit, fn (): bool => true, 3600)) {
            $this->notify(__('admin.int.help_wait'), 'error');

            return;
        }

        $member = auth()->user();
        $mailbox = app(PlatformBrand::class)->helpMailbox();
        Notification::route('mail', $mailbox)->notify(new TrackingHelpRequestNotification(
            Cast::string(Site::query()->whereKey($siteId)->value('name')),
            app(SiteResolver::class)->primaryHostFor($siteId) ?? '',
            Cast::string($member?->name),
            Cast::string($member?->email),
        ));
        Audit::record('settings.integrations.help_requested');

        $this->notify(__('admin.int.help_sent', ['platform' => app(PlatformBrand::class)->name()]));
    }

    /** A code was typed or pasted: reduce a pasted tag to its code, then check it. */
    public function updatedTokens(mixed $value, ?string $provider = null): void
    {
        if ($provider === null) {
            // The whole array was replaced: keep only known providers' string codes.
            $kept = [];
            foreach (array_keys(SiteVerification::PROVIDERS) as $known) {
                $kept[$known] = is_string($this->tokens[$known] ?? null) ? $this->tokens[$known] : '';
            }
            $this->tokens = $kept;

            return;
        }

        if (str_contains($provider, '.')) {
            // A nested key under an unknown name (tokens.x.y) arrives as an array: drop it. Under a
            // known provider the value is a string and Livewire refuses the update before this hook.
            unset($this->tokens[strstr($provider, '.', true)]);

            return;
        }

        if (! isset(SiteVerification::PROVIDERS[$provider])) {
            unset($this->tokens[$provider]);

            return;
        }

        if (! is_string($value)) {
            $this->tokens[$provider] = '';

            return;
        }

        $typed = $value;
        if (SiteVerification::foreign($provider, $typed)) {
            $this->tokens[$provider] = $typed;   // what was pasted stays; the field says why it is refused
            $this->check($provider);

            return;
        }

        $code = SiteVerification::extract($typed);
        if ($code !== trim($typed)) {
            $this->notify(__('admin.int.detected', ['code' => $code]));
        }
        $this->tokens[$provider] = $code;
        $this->check($provider);
    }

    /** A tool's id was typed or pasted: a pasted snippet becomes the id (with a notice), then it is checked. */
    public function updatedIds(#[\SensitiveParameter] mixed $value, ?string $tool = null): void
    {
        if ($tool === null || str_contains($tool, '.') || ! TrackingProviders::exists($tool)) {
            $this->ids = self::strings($this->ids, array_keys(TrackingProviders::all()));

            return;
        }

        if (! is_string($value)) {
            $this->ids[$tool] = '';

            return;
        }

        $found = TrackingProviders::extractId($tool, $value);
        if ($found !== null) {
            $this->ids[$tool] = $found;
            $this->notify(__('admin.int.detected', ['code' => $found]));
        } else {
            $other = TrackingProviders::foreignOwner($tool, $value);
            if ($other !== null) {
                $this->notify(__('admin.int.foreign_toast', ['other' => $other, 'name' => self::toolName($tool)]), 'info');
            }
        }
        $this->checkId($tool);
    }

    /**
     * Cloudflare's token was typed or pasted: a pasted snippet becomes the token (with a notice). Any other
     * markup is dropped rather than kept in the field, and the message says what belongs there.
     */
    public function updatedCloudflareToken(string $value): void
    {
        $typed = trim($value);
        $found = WebAnalytics::extract($typed);
        if ($found !== null) {
            $this->cloudflareToken = $found;
            if ($found !== $typed) {
                $this->notify(__('admin.int.detected', ['code' => $found]));
            }
            $this->checkCloudflare();

            return;
        }

        $markup = preg_match('/[<>"\'{}]/', $typed) === 1;
        $this->cloudflareToken = $markup ? '' : $typed;
        $this->checkCloudflare();
        if ($markup && $this->cloudflareOn) {
            $this->addError('cloudflareToken', $this->cloudflareFormat());
        }
    }

    /** A token was typed: only a tool that takes one keeps it, and it is checked when the field is left. */
    public function updatedSecrets(mixed $value, ?string $tool = null): void
    {
        if ($tool === null || str_contains($tool, '.') || ! isset(self::TOKEN_NAMES[$tool])) {
            $this->secrets = self::strings($this->secrets, array_keys(self::TOKEN_NAMES), keepEmpty: false);
            // only the fields that are drawn keep what was sent
            $this->secrets = array_filter($this->secrets, fn (string $tool): bool => $this->secretShown($tool), ARRAY_FILTER_USE_KEY);

            return;
        }

        // a token for a field that is not drawn (its tool or server-side is off) is not kept
        if (! is_string($value) || ! $this->secretShown($tool)) {
            unset($this->secrets[$tool]);

            return;
        }
        $this->checkSecret($tool);
    }

    /** A load strategy, tag scope or sample share was chosen: anything the tool does not offer falls back. */
    public function updated(string $name): void
    {
        $field = strstr($name, '.', true);
        if (in_array($field === false ? $name : $field, ['strategy', 'scope', 'sample'], true)) {
            $this->keepOfferedChoices();
        }
    }

    public function updatedConsentMode(mixed $value): void
    {
        if (! in_array($value, self::CONSENT_MODES, true)) {
            $this->consentMode = self::CONSENT_DEFAULT;
        }
    }

    #[Authorize('settings.manage')]
    public function save(): bool
    {
        $this->resetErrorBag();
        $this->keepOfferedChoices();
        if ($this->lockedToolChange()) {
            $this->notify(__('admin.int.tools_locked'), 'error');

            return false;
        }
        $bad = [];
        foreach (array_keys(SiteVerification::PROVIDERS) as $provider) {
            if (! $this->check($provider)) {
                $bad[] = (string) __('admin.int.p.'.$provider.'.name');
            }
        }
        foreach (array_keys(TrackingProviders::all()) as $tool) {
            $idOk = $this->checkId($tool, onSave: true);
            if (! $idOk || ! $this->checkSecret($tool)) {
                $bad[] = self::toolName($tool);
            }
        }

        if (! $this->checkCloudflare(onSave: true)) {
            $bad[] = 'Cloudflare Web Analytics';
        }

        if ($bad !== []) {
            $bad = array_values(array_unique($bad));
            $this->notify(count($bad) > 1
                ? __('admin.int.toast_invalid_many', ['count' => count($bad), 'names' => implode(', ', $bad)])
                : __('admin.int.toast_invalid_one', ['name' => $bad[0]]), 'error');
            $this->dispatch('int-first-error');

            return false;
        }

        $saved = $this->savedTracking();
        if ($this->serverSide && ! $saved['server_side'] && ! $this->serverSideAllowed()) {
            $this->serverSide = false;
            $this->forgetServerTokens();
            $this->notify(__('admin.int.server_locked'), 'error');

            return false;
        }

        $changed = $this->unsavedCount() > 0;
        $cloudflare = in_array('cloudflare', $this->unsavedFields(), true);
        try {
            $tools = (new SiteSetting)->getConnection()->transaction(function () use ($saved, $cloudflare): array {
                app(SettingsRepository::class)->put('storefront', 'verification', $this->stored());
                app(SettingsRepository::class)->put('tracking', 'config', $this->trackingValue($saved));
                if ($cloudflare) {
                    $this->writeCloudflare();
                }

                return $this->writeTools();
            });
        } catch (InvalidArgumentException) {
            // Everything was checked above; a refusal here means the catalog and the page disagree.
            $this->notify(__('admin.int.toast_failed'), 'error');

            return false;
        }

        if ($changed || $tools !== []) {
            Audit::record('settings.integrations.changed', ['meta' => [
                'verification' => array_intersect_key($this->on, SiteVerification::PROVIDERS),
                'tools' => $tools,
                'consent_mode' => $this->consentMode,
                'server_side' => $this->serverSide,
                'web_analytics' => $this->cloudflareOn,
            ]]);
        }

        $this->load();
        $this->notify(__('admin.int.toast_saved'));

        return true;
    }

    /** Back to the saved setting. */
    #[Authorize('settings.manage')]
    public function resetChanges(): void
    {
        $this->load();
        $this->resetErrorBag();
        $this->notify(__('admin.int.toast_reset'));
    }

    #[Authorize('settings.manage')]
    public function dismissToast(?int $seq = null): void
    {
        if ($seq === null || $seq === $this->toastSeq) {
            $this->toast = '';
            $this->undo = null;
        }
    }

    public function render(): View
    {
        $paused = ! $this->planAllows();
        $serverLocked = ! $this->serverSide && ! $this->planAllowsServer();
        // a lock offers the higher plan to who handles the payments and tells anyone else whom to ask, both only
        // while the platform invites to one (UpgradeInvitation)
        $invites = ($paused || $serverLocked) && app(UpgradeInvitation::class)->isOn();
        $planOffer = $invites && UpgradeInvitation::mayTake();
        $view = view('admin::livewire.integrations-settings', [
            'paused' => $paused,
            'serverLocked' => $serverLocked,
            'planOffer' => $planOffer,
            'planAsk' => $invites && ! $planOffer,
            'changes' => $this->unsavedCount(),
            'stamp' => $this->stampText(),
            'board' => $this->board(),
            'supportVisit' => app(SupportSession::class)->active(),
            'policyNote' => $paused || $this->liveTools === [] ? null : app(PrivacyPageReminder::class)->for($this->actingUser()),
        ]);
        $view->title(__('admin.int.title'));

        return $view;
    }

    /**
     * What the page draws from the draft: per tool its state and badges, and the summary column —
     * the data groups collected, the script weight estimate against the 30 KB budget and the hosts
     * the website lets scripts load from. The weights are the catalog's estimates, as on the board. A tool
     * that also sends from the server leaves the browser when the website's server switch is on, except Meta
     * Pixel and TikTok Pixel: a page that carries them loads them either way, and they count only there.
     * Without the plan's tools nothing of theirs runs: a connected one is held, and none is summed. A pixel
     * that no visitor gets (AdPixels::waitsFor()) says why and counts neither as data collected nor as weight.
     * A live chat weighs nothing: it loads only when a visitor presses its button. Of two switched on, the
     * second says that only one shows.
     *
     * @return array{tools: array<string, array<string, mixed>>, cats: list<string>, kb: int, over: bool, hint: string|null, origins: list<string>, dupGtm: bool, pixelsOff: list<string>, pixelsSent: list<string>, adsSaved: bool}
     */
    private function board(): array
    {
        $kb = 0;
        $shared = false;
        $origins = [];
        $cats = [];
        $running = $this->planAllows();
        $serverSide = $running && $this->serverSide;
        $heavyNow = 0;
        $serverSavings = 0;
        $ownDomain = null;   // whether the main address can run a pixel, asked once and only for a switched-on one
        $pixelKb = 0;
        $pixelsSent = [];   // the pixels the weight counts
        $pixelsOff = [];   // the switched-on pixels and Google Ads, which nobody gets while the website does not ask
        $adsSaved = false;   // an advertising tool is connected (the tag manager is not one)
        $tools = [];
        if ($serverSide) {
            $cats['marketing'] = true;
        }
        foreach (TrackingProviders::all() as $key => $tool) {
            $on = (bool) ($this->on[$key] ?? false);
            $id = trim((string) ($this->ids[$key] ?? ''));
            $connected = $on && $id !== '' && TrackingProviders::accepts($key, $id);
            // an id the switched-on tool still needs; the webhook's saved address counts though the field is empty
            $needsInput = $on && $id === '';
            if ($key === TrackingProviders::WEBHOOK) {
                $saved = (bool) ($this->secretSaved[$key] ?? false);
                $connected = $on && ($id === '' ? $saved : WebhookAddress::problem($id) === null);
                $needsInput = $on && $id === '' && ! $saved;
            }
            $serverRun = $this->serverSide && $tool['server'];
            $strategy = (string) ($this->strategy[$key] ?? TrackingProviders::recommendedStrategy($key) ?? '');
            $token = self::TOKEN_NAMES[$key] ?? null;
            $held = $connected && ! $running;
            $connected = $connected && $running;
            $pixel = in_array($key, AdPixels::TOOLS, true);
            $waits = $pixel && $on && $running
                ? AdPixels::waitsFor($this->consentMode, function () use (&$ownDomain): bool {
                    return $ownDomain ??= AdPixels::runsOnMainAddress();
                })
                : null;
            $unasked = $key === 'gads' && $this->consentMode === 'off' ? 'consent' : null;   // Google Ads needs asking too, no own domain
            $tools[$key] = [
                'waits' => $connected ? $waits ?? $unasked : null,   // without its id the row asks for that first
                'on' => $on,
                'connected' => $connected,
                'held' => $held,
                'needsInput' => $needsInput,
                'serverRun' => $serverRun,
                'strategy' => $strategy,
                'scope' => (string) ($this->scope[$key] ?? TrackingProviders::recommendedScope($key) ?? ''),
                'sample' => (int) ($this->sample[$key] ?? TrackingProviders::SAMPLE_RATE_RECOMMENDED),
                'showSecret' => $on && $token !== null && (! $token[1] || $this->serverSide),
                // «Gửi sự kiện thử», as the board draws it: on every connected tool (none of them is verification-only)
                'canTest' => $connected,
            ];
            if (! $on || ! $running) {
                continue;
            }
            if (($pixel && $this->consentMode === 'off') || $unasked !== null) {
                $pixelsOff[] = $tool['name'];
            }
            $adsSaved = $adsSaved || ($connected && $tool['consent'] === 'marketing' && $key !== 'gtm');
            if ($tool['consent'] !== null && $waits === null) {
                $cats[$tool['consent']] = true;
            }
            if ($pixel && ! ($connected && $waits === null)) {
                continue;
            }
            if ($tool['server'] && ! $pixel) {
                $serverSavings += $tool['kb'];
            }
            if (in_array($key, ChatWidget::TOOLS, true)) {
                continue;
            }
            $deferrable = ! $tool['heavy'] && TrackingProviders::strategies($key) !== [];
            if ($deferrable && $strategy === 'now') {
                $heavyNow += (int) round($tool['kb'] * 0.65);
            }
            if ($tool['heavy'] && $strategy === 'now') {
                $heavyNow += $tool['kb'] - 2;
            }
            if ($serverRun && ! $pixel) {
                $shared = true;

                continue;
            }
            $before = $kb;
            if ($tool['heavy']) {
                $kb += $strategy === 'now' ? $tool['kb'] : 2;
            } else {
                $base = $strategy === 'idle' ? (int) round($tool['kb'] * 0.35) : $tool['kb'];
                if ($tool['replay']) {
                    $base = max(3, (int) round($base * $tools[$key]['sample'] / 100));
                }
                if (TrackingProviders::scopable($key) && $tools[$key]['scope'] === 'campaign') {
                    $base = max(1, (int) round($base * 0.15));
                }
                $kb += $base;
            }
            if ($pixel) {
                $pixelKb += $kb - $before;
                $pixelsSent[] = $tool['name'];
            }
            foreach ($tool['csp'] as $host) {
                $origins[$host] = true;
            }
        }
        $chatOn = false;
        foreach (ChatWidget::TOOLS as $key) {
            $connected = $tools[$key]['connected'] ?? false;
            // what the test found on the website itself comes before what this page would save
            $tools[$key]['chat'] = $this->chatFound[$key] ?? ($chatOn && $connected ? 'both' : '');
            if ($connected && ! $chatOn) {
                $chatOn = true;
                $origins += array_fill_keys(TrackingProviders::all()[$key]['csp'], true);   // the pages name the hosts of the one that shows
            }
        }
        if ($serverSide) {
            $shared = true;
        }
        if ($shared) {
            $kb += 8;
        }
        $over = $kb > 30;
        $hint = match (true) {
            ! $over => null,
            $pixelKb > 0 && $kb - $pixelKb <= 30 => (string) __('admin.int.cwv_over_ads'),
            $heavyNow > 0 => (string) __('admin.int.cwv_over_click', ['kb' => $heavyNow]),
            ! $this->serverSide && $serverSavings > 0 && $this->planAllowsServer() => (string) __('admin.int.cwv_over_server', ['kb' => max(1, $serverSavings - 8)]),
            default => (string) __('admin.int.cwv_over_fc'),
        };

        return [
            'tools' => $tools,
            'cats' => array_values(array_filter(['analytics', 'marketing'], fn (string $cat): bool => isset($cats[$cat]))),
            'kb' => $kb,
            'over' => $over,
            'hint' => $hint,
            'origins' => array_keys($origins),
            'pixelsOff' => $pixelsOff,
            'pixelsSent' => $pixelsSent,
            'adsSaved' => $adsSaved,
            'dupGtm' => ($this->on['gtm'] ?? false) && (($this->on['ga4'] ?? false) || ($this->on['meta'] ?? false) || ($this->on['gads'] ?? false)),
        ];
    }

    /** Whether a provider's code is fine to save; a bad one on a switched-on provider gets a message on its field. */
    private function check(string $provider): bool
    {
        $raw = (string) ($this->tokens[$provider] ?? '');
        $code = SiteVerification::extract($raw);
        $this->resetErrorBag('tokens.'.$provider);

        if (($this->on[$provider] ?? false) && SiteVerification::foreign($provider, $raw)) {
            $this->addError('tokens.'.$provider, __('admin.int.wrong_tag', ['name' => __('admin.int.p.'.$provider.'.name')]));

            return false;
        }

        if (! ($this->on[$provider] ?? false) || $code === '' || SiteVerification::valid($provider, $code)) {
            return true;
        }

        $this->addError('tokens.'.$provider, __('admin.int.bad_format', [
            'field' => mb_strtolower(__('admin.int.p.'.$provider.'.field')),
            'example' => __('admin.int.p.'.$provider.'.ph'),
        ]));

        return false;
    }

    /** Whether Cloudflare's token is fine to save: switched on it must fit, and on save there must be one. */
    private function checkCloudflare(bool $onSave = false): bool
    {
        $this->resetErrorBag('cloudflareToken');
        $token = trim($this->cloudflareToken);
        if (! $this->cloudflareOn || WebAnalytics::token(['cloudflare_token' => $token]) !== null || ($token === '' && ! $onSave)) {
            return true;
        }
        $this->addError('cloudflareToken', $token === ''
            ? __('admin.int.need_on', ['field' => mb_strtolower((string) __('admin.int.cfwa.label'))])
            : $this->cloudflareFormat());

        return false;
    }

    private function cloudflareFormat(): string
    {
        return (string) __('admin.int.bad_format', [
            'field' => mb_strtolower((string) __('admin.int.cfwa.label')),
            'example' => '0123456789abcdef0123456789abcdef',
        ]);
    }

    /** Only the token's own key is written or, switched off, removed; what else the setting holds stays. */
    private function writeCloudflare(): void
    {
        $token = $this->cloudflareOn ? trim($this->cloudflareToken) : null;
        app(SettingsRepository::class)->change('storefront', 'web_analytics', static function (?array $stored) use ($token): ?array {
            if ($token === null) {
                return isset($stored['cloudflare_token']) ? array_diff_key($stored, ['cloudflare_token' => true]) : null;
            }

            return ['cloudflare_token' => $token] + ($stored ?? []);
        });
    }

    /**
     * Whether a tool's id is fine to save: on a switched-on tool it must fit the tool (another tool's
     * id is named as such); on save a switched-on tool also needs one. A switched-off tool draws no
     * field, so it is never refused: an id that fits is kept, one that does not leaves the saved id as it was.
     */
    private function checkId(string $tool, bool $onSave = false): bool
    {
        $this->resetErrorBag('ids.'.$tool);
        $id = trim((string) ($this->ids[$tool] ?? ''));
        if (! ($this->on[$tool] ?? false)) {
            return true;
        }
        $field = mb_strtolower((string) __('admin.int.t.'.$tool.'.label'));
        if ($tool === TrackingProviders::WEBHOOK) {
            return $this->checkWebhook($id, $field, $onSave);
        }
        if ($id === '') {
            if ($onSave) {
                $this->addError('ids.'.$tool, __('admin.int.need_on', ['field' => $field]));

                return false;
            }

            return true;
        }
        if (TrackingProviders::accepts($tool, $id)) {
            return true;
        }

        $other = TrackingProviders::foreignOwner($tool, $id);
        $example = self::LINKS[$tool][0] ?? '';
        $this->addError('ids.'.$tool, $other !== null
            ? __('admin.int.foreign_msg', ['other' => $other, 'name' => self::toolName($tool), 'field' => $field, 'example' => $example])
            : __('admin.int.bad_format', ['field' => $field, 'example' => $example]));

        return false;
    }

    /**
     * The webhook's address on its switched-on row: an empty field keeps the saved address (on save,
     * with none saved, one is needed); a typed one must meet WebhookAddress, each refusal in its words.
     */
    private function checkWebhook(#[\SensitiveParameter] string $url, string $field, bool $onSave): bool
    {
        if ($url === '') {
            if ($onSave && ! ($this->secretSaved[TrackingProviders::WEBHOOK] ?? false)) {
                $this->addError('ids.'.TrackingProviders::WEBHOOK, __('admin.int.need_on', ['field' => $field]));

                return false;
            }

            return true;
        }
        $problem = WebhookAddress::problem($url);
        if ($problem === null) {
            return true;
        }
        $this->addError('ids.'.TrackingProviders::WEBHOOK, $problem === 'format'
            ? __('admin.int.bad_format', ['field' => $field, 'example' => self::LINKS[TrackingProviders::WEBHOOK][0]])
            : __('admin.int.wh_'.$problem, ['max' => WebhookAddress::MAX]));

        return false;
    }

    /** Whether a typed token is fine to keep: one line of TOKEN_MIN–TOKEN_MAX characters (only where its field shows). */
    private function checkSecret(string $tool): bool
    {
        $this->resetErrorBag('secrets.'.$tool);
        $typed = trim((string) ($this->secrets[$tool] ?? ''));
        if ($typed === '' || ! $this->secretShown($tool)) {
            return true;
        }
        if (mb_strlen($typed) >= SiteIntegrations::TOKEN_MIN && strlen($typed) <= SiteIntegrations::TOKEN_MAX && preg_match('/\p{Cc}/u', $typed) === 0) {
            return true;
        }
        $this->addError('secrets.'.$tool, __('admin.int.secret_bad', ['min' => SiteIntegrations::TOKEN_MIN]));

        return false;
    }

    private function secretShown(string $tool): bool
    {
        $token = self::TOKEN_NAMES[$tool] ?? null;

        return $token !== null && ($this->on[$tool] ?? false) && (! $token[1] || $this->serverSide);
    }

    /** The recommended strategy, scope and share of a tool being switched on. */
    private function recommend(string $tool): void
    {
        $strategy = TrackingProviders::recommendedStrategy($tool);
        if ($strategy !== null) {
            $this->strategy[$tool] = $strategy;
        }
        $scope = TrackingProviders::recommendedScope($tool);
        if ($scope !== null) {
            $this->scope[$tool] = $scope;
        }
        if (TrackingProviders::get($tool)['replay'] ?? false) {
            $this->sample[$tool] = TrackingProviders::SAMPLE_RATE_RECOMMENDED;
        }
    }

    /** Keeps only the strategies, scopes and shares the switched-on tools offer; anything else is the recommended one. */
    private function keepOfferedChoices(): void
    {
        $strategy = [];
        $scope = [];
        $sample = [];
        foreach (TrackingProviders::all() as $tool => $def) {
            if (! ($this->on[$tool] ?? false)) {
                continue;
            }
            $s = $this->strategy[$tool] ?? null;
            $rs = TrackingProviders::recommendedStrategy($tool);
            if ($rs !== null) {
                $strategy[$tool] = is_string($s) && in_array($s, TrackingProviders::strategies($tool), true) ? $s : $rs;
            }
            $c = $this->scope[$tool] ?? null;
            $rc = TrackingProviders::recommendedScope($tool);
            if ($rc !== null) {
                $scope[$tool] = is_string($c) && in_array($c, ['all', 'campaign'], true) ? $c : $rc;
            }
            if ($def['replay']) {
                $r = $this->sample[$tool] ?? null;
                $r = is_numeric($r) ? (int) $r : 0;
                $sample[$tool] = in_array($r, TrackingProviders::SAMPLE_RATES, true) ? $r : TrackingProviders::SAMPLE_RATE_RECOMMENDED;
            }
        }
        $this->strategy = $strategy;
        $this->scope = $scope;
        $this->sample = $sample;
    }

    /**
     * Writes each tool whose draft differs from its row (or that gets a new token), and returns what
     * changed per tool for the audit: never a token, only whether one was set.
     *
     * @return array<string, array<string, mixed>>
     */
    private function writeTools(): array
    {
        $box = app(SiteIntegrations::class);
        $rows = $box->all();
        $changed = $this->writeWebhook($box, $rows[TrackingProviders::WEBHOOK] ?? null);
        foreach (array_keys(TrackingProviders::all()) as $tool) {
            if ($tool === TrackingProviders::WEBHOOK) {
                continue;
            }
            $on = (bool) ($this->on[$tool] ?? false);
            $id = trim((string) ($this->ids[$tool] ?? ''));
            $row = $rows[$tool] ?? null;
            // an emptied field clears the id; an off tool's id that does not fit (its field is hidden)
            // leaves the saved id as it was
            $id = match (true) {
                $id === '' => null,
                TrackingProviders::accepts($tool, $id) => $id,
                // an untouched off tool keeps even a stored id the rules no longer take (nothing is written);
                // one the switch-off emptied, or one replaced by an id that does not fit, is not written back
                default => ! $on && $row !== null && ($row->public_id === $id || TrackingProviders::accepts($tool, (string) $row->public_id)) ? $row->public_id : null,
            };
            $strategy = $on ? ($this->strategy[$tool] ?? null) : null;
            $scope = $on ? ($this->scope[$tool] ?? null) : null;
            $sample = $on && isset($this->sample[$tool]) ? (int) $this->sample[$tool] : null;
            $typed = trim((string) ($this->secrets[$tool] ?? ''));
            $secret = $typed !== '' && $this->secretShown($tool) ? $typed : null;

            // a saved way to load that the tool no longer offers is nobody's change
            $sameStrategy = $row?->load_strategy === $strategy || ($on && $row?->load_strategy !== null && ! in_array($row->load_strategy, TrackingProviders::strategies($tool), true));
            $same = $row instanceof SiteIntegration
                ? $row->enabled === $on && $row->public_id === $id && $sameStrategy && $row->tag_scope === $scope && $row->sample_rate === $sample
                : ! $on && $id === null;
            if ($same && $secret === null) {
                continue;
            }

            $box->save($tool, $on, $id, $secret, $strategy, $scope, $sample);
            $changed[$tool] = [
                'enabled' => $on,
                'public_id' => $id,
                'load_strategy' => $strategy,
                'tag_scope' => $scope,
                'sample_rate' => $sample,
                'token_set' => $secret !== null,
            ];
        }

        return $changed;
    }

    /**
     * Writes the webhook when its switch changed or a new address that meets the rules was typed (an
     * address typed on a switched-off row that does not meet them is not kept). For the audit: the
     * switch and whether an address was set, never the address.
     *
     * @return array<string, array<string, mixed>>
     */
    private function writeWebhook(SiteIntegrations $box, ?SiteIntegration $row): array
    {
        $tool = TrackingProviders::WEBHOOK;
        $on = (bool) ($this->on[$tool] ?? false);
        $typed = trim((string) ($this->ids[$tool] ?? ''));
        $url = $typed !== '' && WebhookAddress::problem($typed) === null ? $typed : null;
        if ($url === null && ($row instanceof SiteIntegration ? $row->enabled === $on : ! $on)) {
            return [];
        }
        $box->saveWebhook($on, $url);

        return [$tool => ['enabled' => $on, 'address_set' => $url !== null]];
    }

    /**
     * The tracking setting as stored, with the defaults for a website that never saved it.
     *
     * @return array{consent_mode: string, server_side: bool, consent_off_at: string|null}
     */
    private function savedTracking(): array
    {
        return self::trackingShape(app(SettingsRepository::class)->get('tracking', 'config'));
    }

    /**
     * @param  array<array-key, mixed>|null  $saved
     * @return array{consent_mode: string, server_side: bool, consent_off_at: string|null}
     */
    private static function trackingShape(?array $saved): array
    {
        $mode = $saved['consent_mode'] ?? null;
        $at = $saved['consent_off_at'] ?? null;

        return [
            'consent_mode' => is_string($mode) && in_array($mode, self::CONSENT_MODES, true) ? $mode : self::CONSENT_DEFAULT,
            'server_side' => ($saved['server_side'] ?? false) === true,
            'consent_off_at' => is_string($at) && $at !== '' ? $at : null,
        ];
    }

    /**
     * @param  array{consent_mode: string, server_side: bool, consent_off_at: string|null}  $saved
     * @return array{consent_mode: string, server_side: bool, consent_off_at: string|null}
     */
    private function trackingValue(array $saved): array
    {
        $off = $this->consentMode === 'off';

        return [
            'consent_mode' => $this->consentMode,
            'server_side' => $this->serverSide,
            // when «Tắt hỏi» was chosen: kept while it stays chosen, gone once another mode is
            'consent_off_at' => $off ? ($saved['consent_mode'] === 'off' && $saved['consent_off_at'] !== null ? $saved['consent_off_at'] : CarbonImmutable::now('UTC')->toIso8601String()) : null,
        ];
    }

    private function serverSideAllowed(): bool
    {
        return app(Entitlement::class)->featureEnabled(self::FEATURE_SERVER_SIDE);
    }

    private function integrationsAllowed(): bool
    {
        return SiteIntegrations::allowed();
    }

    /** integrationsAllowed() for drawing the page: opening it reads it with the settings (loadSettings()). */
    private function planAllows(): bool
    {
        if ($this->allowed !== null) {
            return $this->allowed;
        }
        if (! app(CurrentSite::class)->hasId()) {
            return false;
        }
        [$columns, $bindings] = $this->planColumns();
        $this->readPlan((array) DB::selectOne("select {$columns}", $bindings));

        return $this->allowed ?? false;
    }

    /** serverSideAllowed() for drawing the page, read together with planAllows(). */
    private function planAllowsServer(): bool
    {
        $this->planAllows();

        return $this->serverAllowed ?? false;
    }

    /**
     * What the plan says of the tools and of sending from the server, as two columns of one query.
     *
     * @return array{0: literal-string, 1: list<int|string>} the SQL and its bindings
     */
    private function planColumns(): array
    {
        [$tools, $toolsBindings] = SiteIntegrations::allowedColumn();
        [$server, $serverBindings] = app(Entitlement::class)->featureValueExpression(self::FEATURE_SERVER_SIDE);
        /** @var literal-string $columns built from constants only; the keys and the website go in the bindings */
        $columns = "{$tools}, ({$server}) as server_side_allowed";

        return [$columns, [...$toolsBindings, ...$serverBindings]];
    }

    /** @param  array<array-key, mixed>  $row  holds the columns of planColumns() */
    private function readPlan(array $row): void
    {
        $this->allowed = SiteIntegrations::allowedFrom($row['integrations_allowed'] ?? null);
        $this->serverAllowed = (bool) app(Entitlement::class)->valueFrom($row['server_side_allowed'] ?? null, self::FEATURE_SERVER_SIDE);
    }

    private function actingUser(): User
    {
        $user = auth()->user();
        assert($user instanceof User);

        return $user;
    }

    /**
     * The three stored settings the page opens with, and in the same statement whether the plan has the
     * tools (no row stored yet: planAllows() asks on its own).
     *
     * @return array{verification: array<array-key, mixed>, tracking: array<array-key, mixed>|null, web_analytics: array<array-key, mixed>|null}
     */
    private function loadSettings(): array
    {
        $this->allowed = null;
        $this->serverAllowed = null;
        $query = SiteSetting::query()->select(['id', 'group_name', 'key', 'value']);
        if (app(CurrentSite::class)->hasId()) {
            $query->selectRaw(...$this->planColumns());
        }
        $rows = $query->where(function ($where): void {
            $where->where(fn ($pair) => $pair->where('group_name', 'storefront')->whereIn('key', ['verification', 'web_analytics']))
                ->orWhere(fn ($pair) => $pair->where('group_name', 'tracking')->where('key', 'config'));
        })->get();

        $first = $rows->first();
        if ($first !== null) {
            $this->readPlan($first->getAttributes());
        }
        $value = static function (string $key) use ($rows): ?array {
            $stored = $rows->firstWhere('key', $key)?->value;

            return is_array($stored) ? $stored : null;
        };

        return ['verification' => $value('verification') ?? [], 'tracking' => $value('config'), 'web_analytics' => $value('web_analytics')];
    }

    /**
     * Whether the draft would switch on or change a tool (or the server copy) on a website whose plan
     * lacks FEATURE_INTEGRATIONS. Switching a tool off, or saving only the ownership codes and the
     * consent mode, is never refused.
     */
    private function lockedToolChange(): bool
    {
        $wanted = [];
        foreach ($this->unsavedFields() as $field) {
            if ($field === 'server_side' || $field === 'cloudflare') {
                $wanted[] = $field === 'cloudflare' ? $this->cloudflareOn : $this->serverSide;

                continue;
            }
            if (str_starts_with($field, 'secret.')) {
                $wanted[] = true;

                continue;
            }
            if (str_starts_with($field, 'tool.')) {
                $tool = substr($field, 5);
                $wanted[] = ($this->on[$tool] ?? false)
                    || ($tool === TrackingProviders::WEBHOOK && trim((string) ($this->ids[$tool] ?? '')) !== '');
            }
        }

        return in_array(true, $wanted, true) && ! $this->integrationsAllowed();
    }

    /**
     * What is saved: per provider the switch and the code. A code that is not well-formed is never
     * kept (it can only be left over on a switched-off provider).
     *
     * @return array<string, array{on: bool, token: string}>
     */
    private function stored(): array
    {
        $out = [];
        foreach (array_keys(SiteVerification::PROVIDERS) as $provider) {
            $raw = (string) ($this->tokens[$provider] ?? '');
            $code = SiteVerification::foreign($provider, $raw) ? '' : SiteVerification::extract($raw);
            $out[$provider] = [
                'on' => (bool) ($this->on[$provider] ?? false),
                'token' => SiteVerification::valid($provider, $code) ? $code : '',
            ];
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    protected function storedFields(): array
    {
        $fields = [
            'cloudflare' => ['cloudflareOn', 'cloudflareToken'],
            'consent_mode' => ['consentMode'],
            'server_side' => ['serverSide'],
        ];
        foreach (array_keys(SiteVerification::PROVIDERS) as $provider) {
            $fields[$provider] = ['on.'.$provider, 'tokens.'.$provider];
        }
        foreach (array_keys(TrackingProviders::all()) as $tool) {
            $fields['tool.'.$tool] = ['on.'.$tool, 'ids.'.$tool, 'strategy.'.$tool, 'scope.'.$tool, 'sample.'.$tool, 'secretSaved.'.$tool];
        }

        return $fields;
    }

    protected function loadStored(): void
    {
        $this->load();
    }

    private function load(): void
    {
        $this->needsDomain = $this->chatFound = [];
        ['verification' => $saved, 'tracking' => $storedTracking, 'web_analytics' => $analytics] = $this->loadSettings();
        $this->cloudflareToken = WebAnalytics::token($analytics) ?? '';
        $this->cloudflareOn = $this->cloudflareToken !== '';
        foreach (array_keys(SiteVerification::PROVIDERS) as $provider) {
            $row = $saved[$provider] ?? null;
            $row = is_array($row) ? $row : [];
            $token = is_string($row['token'] ?? null) ? $row['token'] : '';
            $this->on[$provider] = ($row['on'] ?? false) === true;
            $this->tokens[$provider] = SiteVerification::valid($provider, $token) ? $token : '';
        }

        $box = app(SiteIntegrations::class);
        $rows = $box->all();
        $readable = $box->readableSecrets();
        $this->strategy = $this->scope = $this->sample = $this->secrets = $this->secretReplace = $this->secretSaved = [];
        $this->liveTools = [];
        foreach (TrackingProviders::all() as $tool => $def) {
            $row = $rows[$tool] ?? null;
            $on = $row instanceof SiteIntegration && $row->enabled;
            $this->on[$tool] = $on;
            $this->ids[$tool] = $row instanceof SiteIntegration ? (string) $row->public_id : '';
            if ($on && in_array($def['consent'], ['analytics', 'marketing'], true) && TrackingProviders::accepts($tool, $this->ids[$tool])) {
                $this->liveTools[] = $tool;
            }
            if ($on) {
                $this->recommend($tool);
                if (in_array($row->load_strategy, TrackingProviders::strategies($tool), true)) {
                    $this->strategy[$tool] = $row->load_strategy;
                }
                if ($row->tag_scope !== null) {
                    $this->scope[$tool] = $row->tag_scope;
                }
                if ($row->sample_rate !== null) {
                    $this->sample[$tool] = $row->sample_rate;
                }
            }
            if (isset(self::TOKEN_NAMES[$tool])) {
                // a token that can no longer be decrypted (the key changed) shows as missing, to type again
                $this->secretSaved[$tool] = isset($readable[$tool]);
            }
        }
        // the webhook's address is never read back into the page: only whether one is stored and readable,
        // and the last four characters of its signing key
        $hook = isset($rows[TrackingProviders::WEBHOOK]) ? $box->webhook() : null;
        $this->ids[TrackingProviders::WEBHOOK] = '';
        $this->secretSaved[TrackingProviders::WEBHOOK] = $hook !== null;
        $this->webhookKeyEnd = $hook === null ? '' : substr($hook['key'], -4);

        $tracking = self::trackingShape($storedTracking);
        $this->consentMode = $tracking['consent_mode'];
        $this->serverSide = $tracking['server_side'];
        $this->rememberSaved();
    }

    /**
     * Per provider and tool what would be kept, and the website-wide choices, for the save bar. A
     * token being typed counts as a change (only its fingerprint is kept).
     *
     * @return array<string, mixed>
     */
    protected function trackedState(): array
    {
        $draft = [];
        foreach (array_keys(SiteVerification::PROVIDERS) as $provider) {
            $draft[$provider] = [(bool) ($this->on[$provider] ?? false), SiteVerification::extract($this->tokens[$provider] ?? '')];
        }
        foreach (array_keys(TrackingProviders::all()) as $tool) {
            $on = (bool) ($this->on[$tool] ?? false);
            $draft['tool.'.$tool] = [$on, trim((string) ($this->ids[$tool] ?? '')),
                $on ? ($this->strategy[$tool] ?? null) : null, $on ? ($this->scope[$tool] ?? null) : null,
                $on && isset($this->sample[$tool]) ? (int) $this->sample[$tool] : null];
            $typed = trim((string) ($this->secrets[$tool] ?? ''));
            if ($typed !== '') {
                $draft['secret.'.$tool] = $typed;
            }
        }
        $draft['cloudflare'] = ['on' => $this->cloudflareOn, 'token' => $this->cloudflareOn ? trim($this->cloudflareToken) : ''];
        $draft['consent_mode'] = $this->consentMode;
        $draft['server_side'] = $this->serverSide;

        return $draft;
    }

    /** The tool's name as the page shows it: a brand name, or for the webhook its words in the page's language. */
    public static function toolName(string $tool): string
    {
        if ($tool === TrackingProviders::WEBHOOK) {
            return (string) __('admin.int.t.webhook.name');
        }

        return TrackingProviders::get($tool)['name'] ?? $tool;
    }

    /**
     * The known keys' string values of a replaced array (an unknown key or a value that is not text is dropped).
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $known
     * @return array<string, string>
     */
    private static function strings(array $values, array $known, bool $keepEmpty = true): array
    {
        $kept = [];
        foreach ($known as $key) {
            $value = $values[$key] ?? '';
            $value = is_string($value) ? $value : '';
            if ($keepEmpty || $value !== '') {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    private function notify(string $message, string $tone = 'success'): void
    {
        $this->toast = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
        $this->undo = null;
    }

    protected function settingsSection(): string
    {
        return 'verification';
    }

    protected function reloadSaved(): void
    {
        $this->load();
        $this->resetErrorBag();
    }
}
