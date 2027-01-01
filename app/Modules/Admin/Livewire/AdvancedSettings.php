<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Errors\OwnAuthenticatorNeeded;
use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\IdleLock;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\MemberAuthenticatorSwitch;
use App\Modules\Admin\Support\Members\MemberDirectory;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\Settings\ChoosablePages;
use App\Modules\Admin\Support\Settings\RefreshWebsite;
use App\Modules\Admin\Support\Settings\SetConsentPolicyPage;
use App\Modules\Admin\Support\Settings\SetTermsPage;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\SettingsStamp;
use App\Modules\Admin\Support\Settings\SettingsWrite;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SiteOwner;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Shared\Support\NetworkAddress;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Support\SiteEmbedCode;
use App\Modules\Storefront\Support\SiteMaintenance;
use App\Modules\Storefront\Support\TermsPageLink;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\MessageBag;
use Illuminate\View\View;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Bảo mật & Nâng cao": the switches that change the whole website for everyone, which only its
 * owner may change. Every holder of settings.manage may open it and reads it «Chỉ xem»; the owner
 * (or a platform operator) changes it. It holds the maintenance mode (SiteMaintenance): one switch,
 * the owner's words per website language, and an optional time the website is expected back, set in
 * the website's time zone and stored in UTC. The website never opens by itself at that time; it only
 * tells visitors when to come back. The network addresses that still see the website meanwhile are
 * typed one per line (NetworkAddress, as the admin's own list below); switched off, they are kept.
 *
 * Then «Làm mới website» (RefreshWebsite): one button that has the website's pages refreshed. It is
 * no part of the draft: it saves nothing, asks nothing first and leaves unsaved edits as they are,
 * and works once in a few minutes for each website.
 *
 * And the extra embed code (SiteEmbedCode): one switch and four boxes of code pasted from a provider,
 * printed raw in the website's pages for visitors without a session. The first save that turns code
 * on asks first (a dialog with «Tôi hiểu…» ticked, then «Bật và lưu»); that acknowledgement is kept
 * with the code, so it is never asked again. Switched off, the code is kept but not printed. Each box
 * holds at most SiteEmbedCode::MAX_BYTES; the audit records the sizes and short hashes of what was
 * saved, never the code itself.
 *
 * And where the admin may be opened from (AdminAddressLimit): one switch and a list of network
 * addresses (one address or a range) with a note each. Turning it on with an empty list starts it
 * with the address in use; a row is checked when it is left and every row on save; a list that is on
 * must hold at least one address and must cover the address the owner saves from, so no save can
 * lock him out (a member in a support session is let in by support itself and is not checked).
 * Switched off, the valid addresses are kept for later. Saving it purges nothing on the edge: the
 * admin is never cached there.
 *
 * And which pages the footer links as the website's privacy page and its terms: two choices among the
 * published pages, saved through SetConsentPolicyPage (the cookie notice's screen saves the same one)
 * and SetTermsPage, and locked like support's.
 *
 * And after how many minutes without use the admin locks its screen (IdleLock): one choice for every member, off
 * by default, saved through IdleLock::set() and locked like support's.
 *
 * And whether its members must have the authenticator app on before they work in its admin
 * (MemberAuthenticatorSwitch): one switch, off by default. Only an owner whose own app is on may turn it
 * on; when other members have no app, a question says how many first («Bắt buộc bật» moves the drafted
 * switch, nothing is saved yet). Turning it off asks nothing and needs no app. It is saved through
 * MemberAuthenticatorSwitch::set() and locked like support's.
 *
 * And whether platform support staff may sign in as a member (SupportAccess): one switch, on by
 * default, saved through SupportAccess::set() (the owner only, recorded only when it changes). Inside
 * a support session it is locked: staff must never switch their own access back on. Switching it off
 * ends an open support session at its next request (EnforceSupportSession).
 *
 * And whether members may sign in with a passkey instead of the password (PasskeyFirstSwitch): one
 * switch, off by default. Switching it on asks first («Cho phép» moves the drafted switch, nothing
 * is saved yet); it is saved through PasskeyFirstSwitch::setWebsite() and locked like support's.
 *
 * The page edits a draft and saves it in one step (the shared save bar). The reopen time is checked
 * when its fields are left and again on save: both a day and an hour, and not already past (a time
 * kept from an earlier save may have passed and still be saved unchanged). Saving writes the
 * site_settings row of each part that changed, which purges the website's pages from the edge
 * (EdgeCachePurges), so visitors see the change at once.
 */
#[Layout('admin::layouts.app')]
final class AdvancedSettings extends Component
{
    use TracksSavedState;

    /** The longest text read as addresses, in bytes: well past the most addresses a list may hold. */
    private const int MAX_ADDRESS_TEXT = 8000;

    /** @var array<string, string> locale → the owner's words, for each website language */
    public array $messages = [];

    /** The day the website is expected back (Y-m-d, the website's time zone), or empty. */
    public string $reopenDate = '';

    /** The hour the website is expected back (H:i, the website's time zone), or empty. */
    public string $reopenTime = '';

    /** The network addresses that still see the website under maintenance, one per line as typed. */
    public string $addresses = '';

    /** @var list<string> the addresses as this tab loaded them: a save writes what it added and took off, not the whole box */
    #[Locked]
    public array $loadedAddresses = [];

    /** The switch as drafted; changed only through toggleMaintenance(). */
    #[Locked]
    public bool $maintenanceOn = false;

    /** The switch as saved: the chip and the line under the title follow it. */
    #[Locked]
    public bool $savedOn = false;

    /** The reopen time as saved ("Y-m-d H:i" local), so a passed one may be kept unchanged. */
    #[Locked]
    public string $savedReopen = '';

    /** @var array<string, string> place (SiteEmbedCode::SLOTS) → the code drafted for it */
    public array $code = ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => ''];

    /** The embed-code switch as drafted; changed only through toggleCode(). */
    #[Locked]
    public bool $codeOn = false;

    /** The embed code as saved runs on the website (on, with some code): the chip follows it. */
    #[Locked]
    public bool $codeRunning = false;

    /** The owner has already confirmed running his own code once: the dialog is not asked again. */
    #[Locked]
    public bool $codeAcknowledged = false;

    /** The «Bật mã nhúng thêm cho website?» dialog is open (entangled: closing it sets it back). */
    public bool $askCode = false;

    /** Counts the dialog's openings, so each one starts with «Tôi hiểu…» unticked. */
    #[Locked]
    public int $askSeq = 0;

    /** The server opened the question this time: only then does save(true) count as the confirmation. */
    #[Locked]
    public bool $codeAsked = false;

    /** @var list<array{id: int, address: string, note: string}> the drafted addresses, each with a stable id */
    public array $ips = [];

    /** @var array<string, string>|null address → note, as this tab loaded them: a save writes what it changed, not the whole list (null: a page opened before this was kept) */
    #[Locked]
    public ?array $loadedIps = null;

    /** The address-limit switch as drafted; changed only through toggleIp(). */
    #[Locked]
    public bool $ipOn = false;

    /** The address limit as saved: its chip follows it. */
    #[Locked]
    public bool $ipSavedOn = false;

    /** @var array{on: bool, entries: list<array{address: string, note: string}>}|null savedLimit(), for this request until a load */
    private ?array $savedLimit = null;

    /** The last row id handed out. */
    #[Locked]
    public int $ipSeq = 0;

    /** @var list<int> the rows left once (their faults show from then on) */
    #[Locked]
    public array $ipTouched = [];

    /** A save was tried: every row's fault, the empty list and the lock-out band show. */
    #[Locked]
    public bool $ipTried = false;

    /** The page chosen as the website's privacy page, as drafted: its ulid, or empty for none. */
    public string $policyPage = '';

    /** The page chosen as the website's terms, as drafted: its ulid, or empty for none. */
    public string $termsPage = '';

    /** The minutes without use before the screen locks, as drafted: the select's value, one of IdleLock::MINUTES (updatingIdle()). */
    public string $idle = '0';

    /** A member has nothing to open a locked screen with, so the screen never locks by itself for them: the hint says it. */
    #[Locked]
    public bool $idleExempt = false;

    /** The authenticator-app switch as drafted; changed only through toggleAuthenticator() and requireAuthenticator(). */
    #[Locked]
    public bool $authenticatorOn = false;

    /** The authenticator-app switch as saved: its chip follows it. */
    #[Locked]
    public bool $authenticatorSavedOn = false;

    /** The «Bắt buộc thành viên bật xác thực 2 lớp?» dialog is open (entangled: closing it sets it back). */
    public bool $askAuthenticator = false;

    /** How many other members had no authenticator app when the switch was pressed: the dialog says it. */
    #[Locked]
    public int $authenticatorMissing = 0;

    /** The support sign-in switch as drafted; changed only through toggleSupport(). */
    #[Locked]
    public bool $supportOn = true;

    /** The support sign-in switch as saved: its chip follows it. */
    #[Locked]
    public bool $supportSavedOn = true;

    /** The passkey switch as drafted; changed only through togglePasskey() and allowPasskey(). */
    #[Locked]
    public bool $passkeyOn = false;

    /** The passkey switch as saved: its chip follows it. */
    #[Locked]
    public bool $passkeySavedOn = false;

    /** The «Cho phép đăng nhập không mật khẩu?» dialog is open (entangled: closing it sets it back). */
    public bool $askPasskey = false;

    /** Set once at mount: the member may look but not change («Chỉ xem»). */
    #[Locked]
    public bool $readOnly = true;

    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    /** @var Collection<int, SiteSetting>|null the rows loaded in this request, for the stamp (not sent to the browser) */
    private ?Collection $stampRows = null;

    public function boot(): void
    {
        // Defense-in-depth: the livewire/update endpoint bypasses route middleware, so
        // re-check the site-settings permission on every request (mount + every action).
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $this->readOnly = ! self::mayChange();
        $this->load();
    }

    #[Authorize('settings.manage')]
    public function toggleMaintenance(): void
    {
        abort_unless(self::mayChange(), 403);

        $this->maintenanceOn = ! $this->maintenanceOn;
    }

    #[Authorize('settings.manage')]
    public function toggleCode(): void
    {
        abort_unless(self::mayChange(), 403);

        $this->codeOn = ! $this->codeOn;
    }

    #[Authorize('settings.manage')]
    public function toggleIp(): void
    {
        abort_unless(self::mayChange(), 403);

        if ($this->cannotLimitHere()) {
            $this->notify($this->unknownText(), 'info');

            return;
        }
        $this->ipOn = ! $this->ipOn;
        // turned on with nothing listed: start with the address in use (never a support desk's)
        $me = self::myEntry();
        if ($this->ipOn && $this->ips === [] && $me !== null && ! self::inSupport()) {
            $this->ips[] = ['id' => ++$this->ipSeq, 'address' => $me, 'note' => Cast::string(__('admin.adv.ip.me_note'))];
        }
        $this->checkIps();
    }

    /** Only the owner moves the two page selects, never inside a support session; which page is taken is asked on save. */
    public function updatingPolicyPage(mixed $value): void
    {
        $this->mayChoosePage($value);
    }

    public function updatingTermsPage(mixed $value): void
    {
        $this->mayChoosePage($value);
    }

    public function updatedPolicyPage(): void
    {
        $this->resetErrorBag('policyPage');
    }

    public function updatedTermsPage(): void
    {
        $this->resetErrorBag('termsPage');
    }

    private function mayChoosePage(mixed $value): void
    {
        abort_unless(self::mayChange(), 403);
        app(SupportSession::class)->forbid();
        abort_unless(is_string($value) && strlen($value) <= 26, 422);
    }

    /** Only the owner moves the select, never inside a support session, and only to a value it offers. */
    public function updatingIdle(mixed $value): void
    {
        abort_unless(self::mayChange(), 403);
        app(SupportSession::class)->forbid();
        abort_unless(in_array($value, array_map(strval(...), IdleLock::MINUTES), true), 422);
    }

    /**
     * Off at once, with or without the owner's own app. On needs that app, and asks first when other members
     * have none. Never inside a support session.
     */
    #[Authorize('settings.manage')]
    public function toggleAuthenticator(MemberDirectory $members): void
    {
        abort_unless(self::mayChange(), 403);
        app(SupportSession::class)->forbid();
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $this->askAuthenticator = false;
        if ($this->authenticatorOn) {
            $this->authenticatorOn = false;
        } elseif ($this->ownAppFirst()) {
            $this->notify(__('admin.adv.app.lock'), 'error');
        } else {
            $this->authenticatorMissing = $members->othersWithoutAuthenticator($user);
            $this->askAuthenticator = $this->authenticatorMissing > 0;
            $this->authenticatorOn = ! $this->askAuthenticator;
        }
    }

    /** The dialog's «Bắt buộc bật»: the drafted switch goes on, for the save bar to save. */
    #[Authorize('settings.manage')]
    public function requireAuthenticator(): void
    {
        abort_unless(self::mayChange(), 403);
        app(SupportSession::class)->forbid();

        $this->askAuthenticator = false;
        if ($this->ownAppFirst()) {
            $this->notify(__('admin.adv.app.lock'), 'error');

            return;
        }
        $this->authenticatorOn = true;
    }

    /** Only the owner opens or closes the authenticator dialog (opening it changes nothing by itself). */
    public function updatedAskAuthenticator(): void
    {
        abort_unless(self::mayChange(), 403);
    }

    /** Never inside a support session: staff would be switching their own access. */
    #[Authorize('settings.manage')]
    public function toggleSupport(): void
    {
        abort_unless(self::mayChange(), 403);
        app(SupportSession::class)->forbid();

        $this->supportOn = ! $this->supportOn;
    }

    /** Off at once; on asks first. Never inside a support session: staff would open a way in for themselves. */
    #[Authorize('settings.manage')]
    public function togglePasskey(): void
    {
        abort_unless(self::mayChange(), 403);
        app(SupportSession::class)->forbid();

        $this->askPasskey = ! $this->passkeyOn;
        $this->passkeyOn = false;
    }

    /** The dialog's «Cho phép»: the drafted switch goes on, for the save bar to save. */
    #[Authorize('settings.manage')]
    public function allowPasskey(): void
    {
        abort_unless(self::mayChange(), 403);
        app(SupportSession::class)->forbid();

        $this->passkeyOn = true;
        $this->askPasskey = false;
    }

    /** «Làm mới ngay»: acts at once; the draft and the save bar stay as they are. */
    #[Authorize('settings.manage')]
    public function refreshWebsite(RefreshWebsite $refresh): void
    {
        abort_unless(self::mayChange(), 403);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $minutes = $refresh->handle($user);
        if ($minutes === null) {
            // read again: maintenance may have been switched since this page was opened
            $closed = SiteMaintenance::shape(self::rows()->where('group_name', SiteMaintenance::GROUP)
                ->where('key', SiteMaintenance::KEY)->first(['value'])?->value)['on'];
            $this->notify(__($closed ? 'admin.adv.rf.sent_closed' : 'admin.adv.rf.sent'));
        } else {
            $this->notify(__('admin.adv.rf.wait', ['n' => $minutes]), 'info');
        }
    }

    /** Only the owner opens or closes the passkey dialog (opening it changes nothing by itself). */
    public function updatedAskPasskey(): void
    {
        abort_unless(self::mayChange(), 403);
    }

    /** «Thêm địa chỉ»: an empty row, focused by the page. */
    #[Authorize('settings.manage')]
    public function addIpRow(): void
    {
        abort_unless(self::mayChange(), 403);

        if (! $this->roomForIp()) {
            return;
        }
        $this->ips[] = ['id' => ++$this->ipSeq, 'address' => '', 'note' => ''];
        $this->checkIps();
        $this->dispatch('adv-ip-focus', id: $this->ipSeq);
    }

    /** «Thêm địa chỉ này» / «Thêm địa chỉ đang dùng»: the address in use, unless a row covers it. */
    #[Authorize('settings.manage')]
    public function addMyIp(): void
    {
        abort_unless(self::mayChange(), 403);

        $me = self::myEntry();
        if ($me === null || AdminAddressLimit::covers($this->validIps(), self::myAddress()) || ! $this->roomForIp()) {
            $this->checkIps();

            return;
        }
        $this->ips[] = ['id' => ++$this->ipSeq, 'address' => $me, 'note' => Cast::string(__('admin.adv.ip.me_note'))];
        $this->checkIps();
    }

    #[Authorize('settings.manage')]
    public function removeIpRow(int $id): void
    {
        abort_unless(self::mayChange(), 403);

        $this->ips = array_values(array_filter($this->ips, static fn (array $row): bool => $row['id'] !== $id));
        $this->ipTouched = array_values(array_diff($this->ipTouched, [$id]));
        $this->checkIps();
    }

    /** A row's address was left: its fault shows from now on. */
    #[Authorize('settings.manage')]
    public function touchIp(int $id): void
    {
        abort_unless(self::mayChange(), 403);

        if (in_array($id, array_column($this->ips, 'id'), true) && ! in_array($id, $this->ipTouched, true)) {
            $this->ipTouched[] = $id;
        }
        $this->checkIps();
    }

    /** An address or a note was typed: only rows of text, as many as the list may hold. */
    public function updatedIps(): void
    {
        abort_unless(self::mayChange(), 403);

        $rows = [];
        $ids = [];
        foreach (self::untrusted($this->ips) as $row) {
            $row = is_array($row) ? $row : [];
            $id = is_int($row['id'] ?? null) ? $row['id'] : ++$this->ipSeq;
            if (isset($ids[$id])) {
                $id = ++$this->ipSeq;
            }
            $ids[$id] = true;
            $this->ipSeq = max($this->ipSeq, $id);
            $rows[] = [
                'id' => $id,
                'address' => mb_substr(is_string($row['address'] ?? null) ? $row['address'] : '', 0, 64),
                'note' => mb_substr(is_string($row['note'] ?? null) ? $row['note'] : '', 0, AdminAddressLimit::MAX_NOTE),
            ];
            if (count($rows) === AdminAddressLimit::MAX_ENTRIES) {
                break;
            }
        }
        $this->ips = $rows;
        $this->checkIps();
    }

    /**
     * A value the browser may have sent in any shape, as a list.
     *
     * @return list<mixed>
     */
    private static function untrusted(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** Code was typed: only the four places, only text, checked for its size. */
    public function updatedCode(mixed $value, ?string $slot = null): void
    {
        abort_unless(self::mayChange(), 403);

        if ($slot === null || str_contains($slot, '.') || ! in_array($slot, SiteEmbedCode::SLOTS, true)) {
            $kept = [];
            foreach (SiteEmbedCode::SLOTS as $known) {
                $kept[$known] = is_string($this->code[$known] ?? null) ? $this->code[$known] : '';
            }
            $this->code = $kept;

            return;
        }
        if (! is_string($value)) {
            $this->code[$slot] = '';
        }
        $this->checkCode($slot);
    }

    /**
     * Only the owner opens or closes the embed-code dialog (opening it changes nothing by itself);
     * once it is closed («Hủy», ✕, Escape), a confirmation needs the question asked again.
     */
    public function updatedAskCode(): void
    {
        abort_unless(self::mayChange(), 403);

        if (! $this->askCode) {
            $this->codeAsked = false;
        }
    }

    /** A message was typed: only the website's languages, only text, checked for its length. */
    public function updatedMessages(mixed $value, ?string $locale = null): void
    {
        abort_unless(self::mayChange(), 403);

        $known = $this->locales();
        if ($locale === null || str_contains($locale, '.') || ! in_array($locale, $known, true)) {
            // words shown for a language switched off since then stay with this tab: it may be switched on again
            $shown = array_filter(array_keys($this->messages), fn (int|string $lc): bool => isset($this->savedState['messages.'.$lc]));
            $kept = [];
            foreach (array_unique([...$known, ...$shown]) as $lc) {
                $kept[$lc] = is_string($this->messages[$lc] ?? null) ? $this->messages[$lc] : '';
            }
            $this->messages = $kept;

            return;
        }
        if (! is_string($value)) {
            $this->messages[$locale] = '';
        }
        $this->checkMessage($locale);
    }

    public function updatedReopenDate(): void
    {
        abort_unless(self::mayChange(), 403);

        // The hour is usually picked right after the day: a day alone is told about once the hour
        // is left, or on save.
        $this->checkWhen($this->reopenTime !== '');
    }

    public function updatedReopenTime(): void
    {
        abort_unless(self::mayChange(), 403);

        $this->checkWhen(true);
    }

    /** The list is one text, set whole: anything else the browser may send is refused. */
    public function updatingAddresses(mixed $value, ?string $key = null): void
    {
        abort_unless(self::mayChange(), 403);
        abort_unless($key === null && is_string($value), 422);
    }

    /** The addresses were left: each line that holds no address is told. */
    public function updatedAddresses(): void
    {
        abort_unless(self::mayChange(), 403);

        $this->checkAddresses();
    }

    /**
     * Save both parts. The first save that turns embed code on opens the confirm dialog instead and
     * answers false; its «Bật và lưu» calls save(true) once «Tôi hiểu…» is ticked.
     */
    #[Authorize('settings.manage')]
    public function save(bool $confirmed = false): bool
    {
        abort_unless(self::mayChange(), 403);

        $this->resetErrorBag();
        $ok = $this->checkWhen(true);
        foreach ($this->locales() as $lc) {
            $ok = $this->checkMessage($lc) && $ok;
        }
        $ok = $this->checkAddresses() && $ok;
        foreach (SiteEmbedCode::SLOTS as $slot) {
            $ok = $this->checkCode($slot) && $ok;
        }
        $this->ipTried = true;
        $ok = $this->checkIps() && $ok;
        if (! $ok) {
            $this->askCode = false;
            $this->codeAsked = false;
            $this->notify(__('admin.adv.toast_invalid'), 'error');
            $this->dispatch('adv-first-error');

            return false;
        }

        // only the parts this tab changed are written: a part left as it was loaded keeps whatever
        // another tab saved since (switching broken code off elsewhere is never undone from here)
        $changed = $this->unsavedFields();
        $codeTouched = array_filter($changed, static fn (string $f): bool => str_starts_with($f, 'code.')) !== [];
        $ipPart = array_filter($changed, static fn (string $f): bool => str_starts_with($f, 'ip.')) !== [];
        $supportPart = array_filter($changed, static fn (string $f): bool => str_starts_with($f, 'support.')) !== [];
        $passkeyPart = in_array('passkey.on', $changed, true);
        $authenticatorPart = in_array('authenticator.on', $changed, true);
        $idlePart = in_array('idle.minutes', $changed, true);
        $policyPart = in_array('legal.policy', $changed, true);
        $termsPart = in_array('legal.terms', $changed, true);
        $mtTouched = array_filter($changed, static fn (string $f): bool => ! str_starts_with($f, 'code.') && ! str_starts_with($f, 'ip.') && ! str_starts_with($f, 'support.') && ! str_starts_with($f, 'passkey.') && ! str_starts_with($f, 'authenticator.') && ! str_starts_with($f, 'idle.') && ! str_starts_with($f, 'legal.')) !== [];

        $confirmed = $confirmed && $this->codeAsked;
        // asked before the confirm dialog, and again under the lock below
        if ($codeTouched && $this->codeRefused(SiteEmbedCode::shape(app(SettingsRepository::class)->get(SiteEmbedCode::GROUP, SiteEmbedCode::KEY)))) {
            $this->askCode = false;
            $this->codeAsked = false;
            $this->notify(__('admin.int.tools_locked'), 'error');

            return false;
        }
        if (! $confirmed && $codeTouched && $this->codeOn && SiteEmbedCode::hasCode($this->draftCode()) && ! $this->codeAcknowledged) {
            $this->askCode = true;
            $this->codeAsked = true;
            $this->askSeq++;

            return false;
        }

        try {
            // read what is saved under the lock: another tab's save is neither lost (the words of a
            // language not shown here) nor miscounted (each switch's audit compares with its row)
            $written = SettingsWrite::run('advanced', function () use ($changed, $confirmed, $mtTouched, $codeTouched, $ipPart, $supportPart, $passkeyPart, $authenticatorPart, $idlePart, $policyPart, $termsPart): array {
                $repository = app(SettingsRepository::class);
                // before any part is written: a refused code part saves nothing
                if ($codeTouched && $this->codeRefused(SiteEmbedCode::shape($repository->get(SiteEmbedCode::GROUP, SiteEmbedCode::KEY)))) {
                    throw new SettingsChangeRejected('plan', 'code');
                }
                // the first part written, as it is refused when the owner's own app was turned off since: nothing is saved then
                if ($authenticatorPart) {
                    $user = Auth::user();
                    abort_unless($user instanceof User, 403);
                    try {
                        app(MemberAuthenticatorSwitch::class)->set($user, $this->authenticatorOn);
                    } catch (OwnAuthenticatorNeeded) {
                        throw new SettingsChangeRejected('own_app', 'authenticator');
                    }
                }

                // the owner only, never inside a support session; each reads its row under the lock, takes
                // only a page every visitor can open, and records a change
                if ($policyPart || $termsPart) {
                    abort_unless(self::mayChange(), 403);
                    app(SupportSession::class)->forbid();
                }
                if ($policyPart) {
                    app(SetConsentPolicyPage::class)->handle($this->policyPage === '' ? null : $this->policyPage);
                }
                if ($termsPart) {
                    app(SetTermsPage::class)->handle($this->termsPage === '' ? null : $this->termsPage);
                }

                // a touched part is written only when it differs from its row (a part never saved
                // compares as its empty value), so saving one part leaves the other's row, stamp and audit alone
                $mtChanged = false;
                $wasMt = SiteMaintenance::shape(null);
                $mt = null;
                $seen = [];
                if ($mtTouched) {
                    $savedMt = $repository->get(SiteMaintenance::GROUP, SiteMaintenance::KEY);
                    $wasMt = SiteMaintenance::shape($savedMt);
                    $mt = $this->stored($wasMt, $changed);
                    $seen = $mt['addresses'] ?? [];
                    if (count($seen) > SiteMaintenance::MAX_ADDRESSES) {
                        throw new SettingsChangeRejected('many', 'addresses'); // with those another tab added since
                    }
                    $mtChanged = ! self::sameValue($mt, $savedMt ?? ['on' => false, 'messages' => [], 'reopens_at' => null]);
                    if ($mtChanged) {
                        $repository->put(SiteMaintenance::GROUP, SiteMaintenance::KEY, $mt);
                    }
                }

                $codeChanged = false;
                $was = null;
                $code = null;
                if ($codeTouched) {
                    $savedCode = $repository->get(SiteEmbedCode::GROUP, SiteEmbedCode::KEY);
                    $was = SiteEmbedCode::shape($savedCode);
                    $code = $this->storedCode($was, $confirmed);
                    $codeChanged = ! self::sameValue($code, $savedCode ?? ['on' => false, 'code' => ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => ''], 'acknowledged_at' => null, 'acknowledged_by' => null]);
                    if ($codeChanged) {
                        $repository->put(SiteEmbedCode::GROUP, SiteEmbedCode::KEY, $code);
                    }
                }

                // the admin is never cached at the edge: this part purges nothing
                $ipWritten = null;
                if ($ipPart) {
                    $savedIp = $repository->get(AdminAddressLimit::GROUP, AdminAddressLimit::KEY);
                    $wasIp = AdminAddressLimit::shape($savedIp);
                    // a switch this tab left alone stays as another tab saved it since
                    $on = in_array('ip.on', $changed, true) ? $this->ipOn : $wasIp['on'];
                    // switched on here while the domain still told who asks
                    if ($on && ! $wasIp['on'] && ! self::addressKnown()) {
                        throw new SettingsChangeRejected('address_unknown', 'ip');
                    }
                    $this->savedLimit = $wasIp;
                    // checkIps() lets anything pass while this tab has the limit off, and judged the switch as it was
                    // stored then: changed since, a row it let pass would be dropped unseen
                    if ($on && $this->hasFaultyIp()) {
                        throw new SettingsChangeRejected('changed_since', 'ip');
                    }
                    $ip = ['on' => $on, 'entries' => $this->mergedIps($wasIp['entries'], $this->storedIps())];
                    // checkIps() saw this tab's list; what is written may hold less or more than that
                    $addresses = array_column($ip['entries'], 'address');
                    if (count($addresses) > AdminAddressLimit::MAX_ENTRIES) {
                        throw new SettingsChangeRejected('many', 'ip');
                    }
                    if ($on && ($addresses === [] || $this->shutsOut($addresses))) {
                        throw new SettingsChangeRejected('changed_since', 'ip');
                    }
                    if (! self::sameValue($ip, $savedIp ?? ['on' => false, 'entries' => []])) {
                        app(EdgeCachePause::class)->during(fn () => $repository->put(AdminAddressLimit::GROUP, AdminAddressLimit::KEY, $ip));
                        $ipWritten = ['value' => $ip, 'was' => $wasIp];
                    }
                }

                // the owner only, never inside a support session; each reads its row under its lock and
                // writes (and records) only a change
                if ($supportPart || $passkeyPart || $idlePart) {
                    $user = Auth::user();
                    abort_unless($user instanceof User, 403);
                    if ($supportPart) {
                        app(SupportAccess::class)->set($user, $this->supportOn);
                    }
                    if ($passkeyPart) {
                        app(PasskeyFirstSwitch::class)->setWebsite($user, $this->passkeyOn);
                    }
                    if ($idlePart) {
                        app(IdleLock::class)->set($user, (int) $this->idle);
                    }
                }

                return [
                    'mt' => $mtChanged && $mt['on'] !== $wasMt['on'] ? $mt['on'] : null,
                    // how many addresses came and went, never which
                    'seen' => ['count' => count($seen), 'added' => count(array_diff($seen, $wasMt['addresses'])), 'removed' => count(array_diff($wasMt['addresses'], $seen))],
                    'code' => $codeChanged ? ['value' => $code, 'was' => $was] : null,
                    'ip' => $ipWritten,
                ];
            });
        } catch (SettingsChangeRejected $e) {
            if ($e->reason === 'plan' || $e->reason === 'own_app') {
                $this->askCode = false;
                $this->codeAsked = false;
                $this->notify(__($e->reason === 'plan' ? 'admin.int.tools_locked' : 'admin.adv.app.lock'), 'error');

                return false;
            }
            if ($e->reason === 'choice_invalid') {
                $this->askCode = false;
                $this->codeAsked = false;
                $this->addError($e->field === TermsPageLink::SETTING_KEY ? 'termsPage' : 'policyPage', Cast::string(__('admin.int.cn.policy_invalid')));
                $this->notify(__('admin.adv.toast_invalid'), 'error');
                $this->dispatch('adv-first-error');

                return false;
            }
            if ($e->reason === 'address_unknown') {
                $this->askCode = false;
                $this->codeAsked = false;
                $this->ipSavedOn = false;   // as it is stored: the chip and the box above say the same as the error
                $this->addError('ip.list', Cast::string(__('admin.adv.ip.unknown_undo')));
                $this->notify(__('admin.adv.toast_invalid'), 'error');
                $this->dispatch('adv-first-error');

                return false;
            }
            if ($e->reason === 'many' || $e->reason === 'changed_since') {
                $this->askCode = false; // the confirm dialog would lie over the fault
                $this->codeAsked = false;
                if ($e->field === 'ip') {
                    $this->ipSavedOn = $this->savedLimit()['on'];   // as it is stored: the chip and the box above say the same as the error
                }
                match (true) {
                    $e->reason === 'changed_since' => $this->addError('ip.list', __('admin.adv.ip.changed_since')),
                    $e->field === 'ip' => $this->addError('ip.list', __('admin.adv.mt.seen_many_since', ['max' => AdminAddressLimit::MAX_ENTRIES])),
                    default => $this->addError('addresses', __('admin.adv.mt.seen_many_since', ['max' => SiteMaintenance::MAX_ADDRESSES])),
                };
                $this->notify(__('admin.adv.toast_invalid'), 'error');
                $this->dispatch('adv-first-error');

                return false;
            }
            if ($e->reason !== 'busy') {
                throw $e;
            }
            $this->notify(__('admin.settings.busy'), 'error');

            return false;
        }
        if ($written['mt'] !== null) {
            Audit::record($written['mt'] ? 'settings.maintenance.on' : 'settings.maintenance.off');
        }
        if ($written['seen']['added'] + $written['seen']['removed'] > 0) {
            Audit::record('settings.maintenance.addresses_changed', ['meta' => $written['seen']]);
        }
        if ($written['code'] !== null) {
            $this->auditCode($written['code']['value'], $written['code']['was']);
        }
        if ($written['ip'] !== null) {
            $on = $written['ip']['value']['on'];
            $wasOn = $written['ip']['was']['on'];
            // which addresses came and went (each as it is kept; never the notes), so a row tells who
            // opened the admin to where; each list stops at the most a list may hold
            $now = array_column($written['ip']['value']['entries'], 'address');
            $before = array_column($written['ip']['was']['entries'], 'address');
            Audit::record(match (true) {
                $on && ! $wasOn => 'settings.admin_ip.on',
                ! $on && $wasOn => 'settings.admin_ip.off',
                default => 'settings.admin_ip.changed',
            }, ['meta' => [
                'on' => $on,
                'count' => count($now),
                'added' => array_slice(array_values(array_diff($now, $before)), 0, AdminAddressLimit::MAX_ENTRIES),
                'removed' => array_slice(array_values(array_diff($before, $now)), 0, AdminAddressLimit::MAX_ENTRIES),
            ]]);
        }

        $this->askCode = false;
        $this->codeAsked = false;
        $this->load();
        $this->notify(__('admin.adv.toast_saved'));

        return true;
    }

    /** Back to the saved setting. */
    #[Authorize('settings.manage')]
    public function resetChanges(): void
    {
        abort_unless(self::mayChange(), 403);

        $this->askCode = false;
        $this->codeAsked = false;
        $this->load();
        $this->resetErrorBag();
        $this->notify(__('admin.adv.toast_reset'));
    }

    #[Authorize('settings.manage')]
    public function dismissToast(?int $seq = null): void
    {
        if ($seq === null || $seq === $this->toastSeq) {
            $this->toast = '';
        }
    }

    public function render(): View
    {
        $siteLocale = app(SiteLocale::class);
        $default = $siteLocale->default();
        $user = Auth::user();

        $view = view('admin::livewire.advanced-settings', [
            'changes' => $this->readOnly ? null : $this->unsavedCount(),
            'locales' => $this->locales(),
            'defaultLocale' => $default,
            'names' => array_combine($this->locales(), array_map(static fn (string $lc): string => Locales::label($lc), $this->locales())),
            'stamp' => $this->stampText(),
            'role' => $user instanceof User ? RoleLabel::topOf($user) : null,
            'whenText' => $this->whenText(),
            'codeKept' => ! $this->codeOn && SiteEmbedCode::hasCode($this->draftCode()),
            'myIp' => self::myAddress(),
            'meIn' => AdminAddressLimit::covers($this->validIps(), self::myAddress()),
            'inSupport' => self::inSupport(),
            'unknownText' => self::addressKnown() ? null : $this->unknownText(),
            'cannotLimitHere' => $this->cannotLimitHere(),
            'pages' => app(ChoosablePages::class)->all($default, [$this->policyPage, $this->termsPage]),
            'idleForPage' => app(IdleLock::class)->forPage($user instanceof User ? $user : null),
            'ipRows' => $this->ipRows(),
            'ipMax' => AdminAddressLimit::MAX_ENTRIES,
            'ownAppFirst' => ! $this->readOnly && $this->ownAppFirst(),
            'appUrl' => RequireWebsiteAuthenticator::accountUrl(),
            'platform' => app(PlatformBrand::class)->name(),
            // the setting every address of the outside connections asks: off, they answer "not found"
            'appsConnect' => config('mcp.connections.enabled') === true,
        ]);
        $view->title(__('admin.adv.title'));

        return $view;
    }

    /** The website's owner, or a platform operator, may change this page; anyone else only reads it. */
    private static function mayChange(): bool
    {
        return SiteOwner::is(Auth::user());
    }

    /**
     * The reader must turn on their own authenticator app before they can ask it of the members. Not while the
     * website asks already: that switch only goes off, and going back to the saved value asks nothing new.
     */
    private function ownAppFirst(): bool
    {
        $user = Auth::user();

        return ! $this->authenticatorSavedOn && ! ($user instanceof User && $user->hasAuthenticatorApp());
    }

    /**
     * The address this request comes from, in the form the list keeps (never a header's say); null when
     * it is not the reader's own (addressKnown()).
     */
    private static function myAddress(): ?string
    {
        return AdminAddressLimit::clientForm(ClientAddress::known(request()));
    }

    /** Not on a domain behind the customer's own Cloudflare: every reader there comes from Cloudflare's addresses. */
    private static function addressKnown(): bool
    {
        return ClientAddress::known(request()) !== null;
    }

    /**
     * Where no reader's address is known the limit cannot tell anyone apart, so it is not switched on there.
     * One that is on already stays as it is saved, and can be switched off (and on again before the save).
     */
    private function cannotLimitHere(): bool
    {
        return ! $this->ipOn && ! $this->ipSavedOn && ! self::addressKnown();
    }

    /** Why this page cannot tell the reader's address, and what that means for the limit as it is. */
    private function unknownText(): string
    {
        $say = ['unknown', $this->ipSavedOn ? 'unknown_on' : 'unknown_off'];
        if ($this->ipSavedOn && ! $this->readOnly && ! self::inSupport()) {
            array_push($say, ...($this->ipOn ? ['unknown_advice', 'unknown_back'] : ['unknown_back']));
        }

        return implode(' ', array_map(static fn (string $key): string => Cast::string(__('admin.adv.ip.'.$key)), $say));
    }

    /**
     * What makes an address one that names no single network: it is Cloudflare's own (`edge`), or a range
     * that takes in some of Cloudflare's (`edge_wide`). Null for any other.
     */
    private static function edgeFault(string $address): ?string
    {
        return match (true) {
            ClientAddress::insideCloudflareEdge($address) => 'edge',
            ClientAddress::isCloudflareEdge(explode('/', $address)[0]), ClientAddress::takesInCloudflareEdge($address) => 'edge_wide',
            default => null,
        };
    }

    /**
     * edgeFault() for the admin limit, whose list keeps those it had when this page opened, or has now (they may
     * be how its owner gets in). Not when the limit is switched on here: nobody gets in by them today, and from
     * then on they would let in everyone who comes through that Cloudflare.
     */
    private function newEdgeFault(string $address): ?string
    {
        $fault = self::edgeFault($address);
        if ($fault === null) {
            return null;
        }
        if ($this->ipOn && in_array('ip.on', $this->unsavedFields(), true) && ! $this->savedLimit()['on']) {
            return $fault;
        }

        return array_key_exists($address, $this->loadedIps ?? []) || in_array($address, array_column($this->savedLimit()['entries'], 'address'), true) ? null : $fault;
    }

    /**
     * Whether the limit with $addresses would shut out the person saving it. Where their own address is unknown
     * each request may come from another of Cloudflare's, so there every one the saved list holds must stay.
     *
     * @param  list<string>  $addresses
     */
    private function shutsOut(array $addresses): bool
    {
        if (self::inSupport()) {
            return false;
        }
        if (! AdminAddressLimit::covers($addresses, request()->ip())) {
            return true;
        }

        return ! self::addressKnown() && $this->edgeTakenOff($addresses) !== [];
    }

    /**
     * The addresses of Cloudflare's in the saved limit that $addresses lacks.
     *
     * @param  list<string>  $addresses
     * @return list<string>
     */
    private function edgeTakenOff(array $addresses): array
    {
        return array_values(array_filter(
            array_diff(array_column($this->savedLimit()['entries'], 'address'), $addresses),
            static fn (string $address): bool => self::edgeFault($address) !== null,
        ));
    }

    /**
     * The limit as it is stored now, whatever this page was opened with. Asked once a request, and only for
     * a list with an address of Cloudflare's, for a list checked from a domain that hides the visitor's own
     * address, or after a refused save.
     *
     * @return array{on: bool, entries: list<array{address: string, note: string}>}
     */
    private function savedLimit(): array
    {
        return $this->savedLimit ??= AdminAddressLimit::shape(SiteSetting::query()->where('group_name', AdminAddressLimit::GROUP)->where('key', AdminAddressLimit::KEY)->first(['id', 'value'])?->value);
    }

    /**
     * What «Thêm địa chỉ này» adds: the IPv4 address in use, or for IPv6 its /64 network, since a
     * device on IPv6 changes its own address within that network every day or so (the board's hint
     * says the same) and a single IPv6 address would lock its owner out tomorrow.
     */
    private static function myEntry(): ?string
    {
        $me = self::myAddress();
        if ($me === null || ! str_contains($me, ':')) {
            return $me;
        }
        $network = AdminAddressLimit::normalize($me.'/64');

        return $network['ok'] ? $network['address'] : null;
    }

    /** A platform staff member in a live support session (support itself is how a locked-out owner gets in). */
    private static function inSupport(): bool
    {
        return app(SupportSession::class)->active();
    }

    /**
     * The drafted addresses that are addresses, as they would be kept.
     *
     * @return list<string>
     */
    private function validIps(): array
    {
        return array_column($this->storedIps(), 'address');
    }

    /**
     * What is saved for the list: each address that is one, once, as normalize() keeps it, with its note;
     * no new one of Cloudflare's, also while the limit is off.
     *
     * @return list<array{address: string, note: string}>
     */
    private function storedIps(): array
    {
        $out = [];
        $seen = [];
        foreach ($this->ips as $row) {
            $address = AdminAddressLimit::normalize($row['address']);
            if (! $address['ok'] || isset($seen[$address['address']]) || $this->newEdgeFault($address['address']) !== null) {
                continue;
            }
            $seen[$address['address']] = true;
            $out[] = ['address' => $address['address'], 'note' => mb_substr(trim($row['note']), 0, AdminAddressLimit::MAX_NOTE)];
        }

        return $out;
    }

    /**
     * What this tab changed in the list, applied to what is saved now: an address another tab took off since
     * never comes back with this one's rows, one it added stays, and a note is this tab's only where it wrote it.
     *
     * @param  list<array{address: string, note: string}>  $saved
     * @param  list<array{address: string, note: string}>  $mine  storedIps()
     * @return list<array{address: string, note: string}>
     */
    private function mergedIps(array $saved, array $mine): array
    {
        if ($this->loadedIps === null) {
            return $mine;
        }
        $now = array_column($saved, 'note', 'address');
        $out = [];
        foreach ($mine as ['address' => $address, 'note' => $note]) {
            $loaded = $this->loadedIps[$address] ?? null;
            if ($loaded !== null && ! array_key_exists($address, $now)) {
                continue;
            }
            // added in both tabs: a note left empty here is none of this tab's
            $untouched = $loaded === null ? $note === '' && array_key_exists($address, $now) : $loaded === $note;
            $out[$address] = $untouched ? $now[$address] : $note;
        }
        foreach ($now as $address => $note) {
            if (! array_key_exists($address, $this->loadedIps)) {
                $out[$address] ??= $note;
            }
        }
        if (self::sameValue($out, $now)) {
            return $saved; // the same rows in another order are no change
        }

        return array_map(static fn (string $address, string $note): array => ['address' => $address, 'note' => $note], array_keys($out), array_values($out));
    }

    /**
     * Whether two stored values are the same, whatever the order of their keys (jsonb keeps its own). Text is
     * compared as text: `==` would call «01» and «1», or a phone number with and without its «+», the same.
     */
    private static function sameValue(mixed $a, mixed $b): bool
    {
        if (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }
        if (array_diff_key($a, $b) !== [] || array_diff_key($b, $a) !== []) {
            return false;
        }

        return array_all($a, static fn (mixed $value, int|string $key): bool => self::sameValue($value, $b[$key]));
    }

    /** A drafted row that is no address, or a new one of Cloudflare's: storedIps() leaves it out. */
    private function hasFaultyIp(): bool
    {
        foreach ($this->ips as $row) {
            $address = AdminAddressLimit::normalize($row['address']);
            if (! $address['ok'] || $this->newEdgeFault($address['address']) !== null) {
                return true;
            }
        }

        return false;
    }

    private function errorBag(): MessageBag
    {
        $bag = $this->getErrorBag();

        return $bag instanceof MessageBag ? $bag : new MessageBag;
    }

    /** Below the most addresses a list may hold; otherwise say so on the list. */
    private function roomForIp(): bool
    {
        if (count($this->ips) < AdminAddressLimit::MAX_ENTRIES) {
            return true;
        }
        $this->checkIps();
        $this->addError('ip.list', __('admin.adv.ip.err_many', ['max' => AdminAddressLimit::MAX_ENTRIES]));

        return false;
    }

    /**
     * The address list's faults, told as the board tells them: a row's once it was left (or a save
     * was tried), the empty list and the lock-out only once a save was tried. Answers whether the
     * list may be saved (a list switched off always may: its invalid rows are simply not kept; so may
     * one this tab did not change).
     */
    private function checkIps(): bool
    {
        // only the list's own: an empty list of keys would clear every other fault on the screen
        $own = array_values(array_filter($this->errorBag()->keys(), static fn (mixed $key): bool => str_starts_with(Cast::string($key), 'ip.')));
        if ($own !== []) {
            $this->resetErrorBag($own);
        }
        // a list left as it was loaded is not written: what another tab changed since is no fault of this one
        if (! $this->ipOn || array_intersect(['ip.on', 'ip.rows'], $this->unsavedFields()) === []) {
            return true;
        }

        $ok = true;
        foreach ($this->ips as $i => $row) {
            $text = trim($row['address']);
            $result = AdminAddressLimit::normalize($text);
            $edge = $result['ok'] ? $this->newEdgeFault($result['address']) : null;
            if ($result['ok'] && $edge === null) {
                continue;
            }
            $ok = false;
            if ($this->ipTried || in_array($row['id'], $this->ipTouched, true)) {
                $this->addError('ip.'.$row['id'], __($result['ok'] ? 'admin.adv.mt.seen_'.$edge : 'admin.adv.ip.err_'.$result['error'], ['n' => $i + 1, 'value' => $text]));
            }
        }

        $valid = $this->validIps();
        if ($this->ips === []) {
            $ok = false;
            if ($this->ipTried) {
                $this->addError('ip.list', __('admin.adv.ip.err_list'));
            }
        } elseif (count($this->ips) > AdminAddressLimit::MAX_ENTRIES) {
            $ok = false;
            if ($this->ipTried) {
                $this->addError('ip.list', __('admin.adv.ip.err_many', ['max' => AdminAddressLimit::MAX_ENTRIES]));
            }
        } elseif ($valid !== [] && $this->shutsOut($valid)) {
            $ok = false;
            if ($this->ipTried) {
                $me = self::myAddress();
                if ($me === null && ! $this->savedLimit()['on']) {
                    // switched off in another tab since: it cannot go on again here
                    $this->ipSavedOn = false;   // as it is stored: the chip and the box above say the same as the error
                    $this->addError('ip.list', Cast::string(__('admin.adv.ip.unknown_undo')));
                } else {
                    $this->addError('ip.lock', $me === null ? __('admin.adv.ip.lock_unknown', ['list' => implode(', ', $this->edgeTakenOff($valid))]) : __('admin.adv.ip.lock', ['ip' => $me]));
                }
            }
        }

        return $ok;
    }

    /**
     * The rows as the page draws them: number, fault (when told) and whether it holds the address in use.
     *
     * @return list<array{id: int, no: int, address: string, note: string, error: string|null, isMe: bool}>
     */
    private function ipRows(): array
    {
        $me = self::myAddress();
        $rows = [];
        foreach ($this->ips as $i => $row) {
            $error = $this->errorBag()->first('ip.'.$row['id']);
            $result = AdminAddressLimit::normalize($row['address']);
            $rows[] = [
                'id' => $row['id'],
                'no' => $i + 1,
                'address' => $row['address'],
                'note' => $row['note'],
                'error' => $error !== '' ? $error : null,
                'isMe' => $error === '' && $result['ok'] && AdminAddressLimit::covers([$result['address']], $me),
            ];
        }

        return $rows;
    }

    /**
     * The website's languages, the default first.
     *
     * @return list<string>
     */
    private function locales(): array
    {
        $siteLocale = app(SiteLocale::class);
        $default = $siteLocale->default();

        return array_values(array_unique([$default, ...$siteLocale->enabled()]));
    }

    private function checkMessage(string $locale): bool
    {
        $key = 'messages.'.$locale;
        $this->resetErrorBag($key);
        if (mb_strlen(trim($this->messages[$locale] ?? '')) > SiteMaintenance::MAX_MESSAGE) {
            $this->addError($key, __('admin.adv.mt.msg_long', ['max' => SiteMaintenance::MAX_MESSAGE]));

            return false;
        }

        return true;
    }

    /** The list may be saved: at most as many addresses as it may hold, and every line right; else each fault is told with its line. */
    private function checkAddresses(): bool
    {
        $this->resetErrorBag('addresses');
        $read = $this->readAddresses();
        if ($read['stop'] !== null) {
            $this->addError('addresses', __($read['stop'] === 'long' ? 'admin.adv.mt.seen_long' : 'admin.adv.ip.err_many', ['max' => SiteMaintenance::MAX_ADDRESSES]));

            return false;
        }
        foreach ($read['faults'] as $line => $fault) {
            $why = match ($fault['error']) {
                // what such a line would do here: strangers would see the closed website, or no one would
                'everywhere', 'wide', 'edge', 'edge_wide' => 'admin.adv.mt.seen_'.$fault['error'],
                // characters that show nothing: this box has no row to remove
                'empty' => 'admin.adv.ip.err_invalid',
                default => 'admin.adv.ip.err_'.$fault['error'],
            };
            $this->addError('addresses', __('admin.adv.mt.seen_line', ['n' => $line, 'why' => __($why, ['value' => $fault['text']])]));
        }

        return $read['faults'] === [];
    }

    /**
     * The typed list: each address once, as NetworkAddress keeps it, and the first fault of each line
     * (by its number in the box). Addresses on one line may stand apart by spaces, commas or semicolons.
     * An address of Cloudflare's own, or a range with some of them, is a fault (`edge`, `edge_wide`): on a customer's domain behind their own
     * Cloudflare it is what the app sees in place of the visitor's (ClientAddress::known). One the list
     * held when this page opened is none: it would hold up every later save of the page. Reading stops at too much text (`long`), or too many addresses or lines with a fault (`many`).
     *
     * @return array{kept: list<string>, faults: array<int, array{text: string, error: string}>, stop: 'long'|'many'|null}
     */
    private function readAddresses(): array
    {
        $kept = [];
        $faults = [];
        if (strlen($this->addresses) > self::MAX_ADDRESS_TEXT) {
            return ['kept' => [], 'faults' => [], 'stop' => 'long'];
        }
        foreach (preg_split('/\r\n|\r|\n/', $this->addresses) ?: [] as $i => $line) {
            $parts = preg_split('/[\s,;]+/u', $line, -1, PREG_SPLIT_NO_EMPTY);
            // a line that cannot be split (broken text) is read whole, so it is told as no address
            foreach ($parts === false ? [$line] : $parts as $text) {
                $address = NetworkAddress::normalize($text);
                if (! $address['ok']) {
                    $faults[$i + 1] ??= ['text' => mb_strimwidth($text, 0, 64, '…'), 'error' => $address['error']];
                } elseif (! in_array($address['address'], $this->loadedAddresses, true) && ($edge = self::edgeFault($address['address'])) !== null) {
                    $faults[$i + 1] ??= ['text' => mb_strimwidth($text, 0, 64, '…'), 'error' => $edge];
                } elseif (! in_array($address['address'], $kept, true)) {
                    $kept[] = $address['address'];
                }
                if (count($kept) > SiteMaintenance::MAX_ADDRESSES || count($faults) > SiteMaintenance::MAX_ADDRESSES) {
                    return ['kept' => [], 'faults' => [], 'stop' => 'many'];
                }
            }
        }

        return ['kept' => $kept, 'faults' => $faults, 'stop' => null];
    }

    private function checkCode(string $slot): bool
    {
        $key = 'code.'.$slot;
        $this->resetErrorBag($key);
        if (strlen($this->code[$slot] ?? '') > SiteEmbedCode::MAX_BYTES) {
            $this->addError($key, __('admin.adv.cd.too_long', ['max' => intdiv(SiteEmbedCode::MAX_BYTES, 1024)]));

            return false;
        }

        return true;
    }

    /**
     * Whether this save's embed code is refused by the website's plan: without `tracking.integrations`
     * (the free trial; the tools' key, SiteIntegrations::allowed) the code may only be switched off or
     * emptied. Code already saved is kept as it is and never printed (SiteEmbedCode); none is added or
     * changed, and none is switched on.
     *
     * @param  array{on: bool, code: array<string, string>, acknowledged_at: CarbonImmutable|null, acknowledged_by: int|null}  $saved
     */
    private function codeRefused(array $saved): bool
    {
        if (SiteIntegrations::allowed()) {
            return false;
        }
        $draft = $this->draftCode();
        if ($this->codeOn && SiteEmbedCode::hasCode($draft)) {
            return true;
        }
        foreach (SiteEmbedCode::SLOTS as $slot) {
            if ($draft[$slot] !== '' && $draft[$slot] !== ($saved['code'][$slot] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The code of each place as it would be kept: a box of spaces only is empty.
     *
     * @return array{head: string, body_top: string, body_end: string, foot: string}
     */
    private function draftCode(): array
    {
        $code = ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => ''];
        foreach (SiteEmbedCode::SLOTS as $slot) {
            $text = $this->code[$slot] ?? '';
            $code[$slot] = trim($text) === '' ? '' : $text;
        }

        return $code;
    }

    /**
     * What is saved for the embed code: the switch, the code of each place, and when (and by whom)
     * running it was first confirmed — kept from the saved row, or now when this save is that first
     * confirmed one.
     *
     * @param  array{on: bool, code: array<string, string>, acknowledged_at: CarbonImmutable|null, acknowledged_by: int|null}  $saved
     * @return array{on: bool, code: array{head: string, body_top: string, body_end: string, foot: string}, acknowledged_at: string|null, acknowledged_by: int|null}
     */
    private function storedCode(array $saved, bool $confirmed): array
    {
        $code = $this->draftCode();
        $at = $saved['acknowledged_at']?->toIso8601ZuluString();
        $by = $saved['acknowledged_by'];
        if ($at === null && $confirmed && $this->codeOn && SiteEmbedCode::hasCode($code)) {
            $at = CarbonImmutable::now()->utc()->toIso8601ZuluString();
            $user = Auth::user();
            $by = $user instanceof User ? Cast::int($user->getKey()) : null;
        }

        return ['on' => $this->codeOn, 'code' => $code, 'acknowledged_at' => $at, 'acknowledged_by' => $by];
    }

    /**
     * One audit row for a saved change to the embed code: switched on, switched off, or changed.
     * Who and when are the row's own; it names each place's size and a short hash of its code (to
     * tell versions apart), never the code.
     *
     * @param  array{on: bool, code: array<string, string>, acknowledged_at: string|null, acknowledged_by: int|null}  $value
     * @param  array{on: bool, code: array<string, string>, acknowledged_at: CarbonImmutable|null, acknowledged_by: int|null}  $was
     */
    private function auditCode(array $value, array $was): void
    {
        $bytes = [];
        $hashes = [];
        foreach (SiteEmbedCode::SLOTS as $slot) {
            $text = $value['code'][$slot] ?? '';
            $bytes[$slot] = strlen($text);
            if ($text !== '') {
                $hashes[$slot] = substr(hash('sha256', $text), 0, 12);
            }
        }
        $action = match (true) {
            $value['on'] && ! $was['on'] => 'settings.embed_code.on',
            ! $value['on'] && $was['on'] => 'settings.embed_code.off',
            default => 'settings.embed_code.changed',
        };

        Audit::record($action, ['meta' => [
            'on' => $value['on'],
            'bytes' => $bytes,
            'sha256' => $hashes,
            'acknowledged' => $was['acknowledged_at'] === null && $value['acknowledged_at'] !== null,
        ]]);
    }

    /**
     * Both a day and an hour, or neither; not already past unless it is the time already saved.
     * `complete` false leaves a day without its hour unreported (the hour comes next).
     */
    private function checkWhen(bool $complete): bool
    {
        $this->resetErrorBag('reopen');
        $date = trim($this->reopenDate);
        $time = trim($this->reopenTime);
        if ($date === '' && $time === '') {
            return true;
        }
        if ($date === '' || ! self::isDate($date)) {
            $this->addError('reopen', __('admin.adv.when_need_date'));

            return false;
        }
        if ($time === '' || ! self::isTime($time)) {
            if ($complete || $time !== '') {
                $this->addError('reopen', __('admin.adv.when_need_time'));
            }

            return false;
        }
        $local = $date.' '.$time;
        if ($local !== $this->savedReopen && ! $this->instant($local)->isFuture()) {
            $this->addError('reopen', __('admin.adv.when_past'));

            return false;
        }

        return true;
    }

    private static function isDate(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function isTime(string $time): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
    }

    /** "Y-m-d H:i" in the website's time zone, as a UTC instant. */
    private function instant(string $local): CarbonImmutable
    {
        return app(SiteTime::class)->toStorage($local);
    }

    /**
     * What is saved: the switch, the words of each language (those of a language switched off since
     * are kept, for when it comes back), the reopen time in UTC and the addresses, when there are any.
     * A field this tab left as it was loaded keeps what is saved now: a website another tab closed or
     * opened since is never switched back from here. Of the addresses, what this tab added and took off
     * is applied to what is saved now: one another tab took off since never comes back with the box.
     *
     * @param  array{on: bool, messages: array<string, string>, reopens_at: CarbonImmutable|null, addresses: list<string>}  $was  what is saved now
     * @param  list<string>  $changed  the fields this tab changed
     * @return array{on: bool, messages: array<string, string>, reopens_at: string|null, addresses?: list<string>}
     */
    private function stored(array $was, array $changed): array
    {
        $messages = $was['messages'];
        foreach ($this->locales() as $lc) {
            if (! array_key_exists($lc, $this->messages) || ! in_array('messages.'.$lc, $changed, true)) {
                continue;
            }
            $text = trim($this->messages[$lc]);
            if ($text === '') {
                unset($messages[$lc]);
            } else {
                $messages[$lc] = $text;
            }
        }
        $reopens = $was['reopens_at'];
        if (in_array('reopen', $changed, true)) {
            $date = trim($this->reopenDate);
            $time = trim($this->reopenTime);
            $reopens = $date !== '' && $time !== '' ? $this->instant($date.' '.$time) : null;
        }
        $addresses = $was['addresses'];
        if (in_array('addresses', $changed, true)) {
            $box = $this->readAddresses()['kept'];
            $addresses = array_values(array_unique([
                ...array_diff($box, array_diff($this->loadedAddresses, $was['addresses'])),
                ...array_diff($was['addresses'], $this->loadedAddresses),
            ]));
        }

        return [
            'on' => in_array('on', $changed, true) ? $this->maintenanceOn : $was['on'],
            'messages' => $messages,
            'reopens_at' => $reopens?->toIso8601ZuluString(),
            ...($addresses === [] ? [] : ['addresses' => $addresses]),
        ];
    }

    /** @return array<string, list<string>> */
    protected function storedFields(): array
    {
        $fields = [
            'on' => ['maintenanceOn', 'savedOn'],
            'reopen' => ['reopenDate', 'reopenTime', 'savedReopen'],
            'addresses' => ['addresses', 'loadedAddresses'],
            'code.on' => ['codeOn', 'codeRunning', 'codeAcknowledged'],
            'ip.on' => ['ipOn', 'ipSavedOn'],
            'legal.policy' => ['policyPage'],
            'legal.terms' => ['termsPage'],
            'idle.minutes' => ['idle', 'idleExempt'],
            'authenticator.on' => ['authenticatorOn', 'authenticatorSavedOn'],
            'support.on' => ['supportOn', 'supportSavedOn'],
            'passkey.on' => ['passkeyOn', 'passkeySavedOn'],
        ];
        foreach (SiteEmbedCode::SLOTS as $slot) {
            $fields['code.'.$slot] = ['code.'.$slot];
        }

        return $fields;
    }

    protected function loadStored(): void
    {
        $this->load();
    }

    private function load(): void
    {
        $rows = self::rows()->get(['id', 'group_name', 'key', 'value', 'updated_at', 'updated_by']);
        $shape = SiteMaintenance::shape($rows->first(static fn (SiteSetting $row): bool => $row->group_name === SiteMaintenance::GROUP && $row->key === SiteMaintenance::KEY)?->value);

        $this->maintenanceOn = $shape['on'];
        $this->savedOn = $shape['on'];
        $this->messages = [];
        foreach ($this->locales() as $lc) {
            $this->messages[$lc] = $shape['messages'][$lc] ?? '';
        }
        $local = app(SiteTime::class)->forDisplay($shape['reopens_at']);
        $this->reopenDate = $local?->format('Y-m-d') ?? '';
        $this->reopenTime = $local?->format('H:i') ?? '';
        $this->savedReopen = $local?->format('Y-m-d H:i') ?? '';
        $this->addresses = implode("\n", $shape['addresses']);
        $this->loadedAddresses = $shape['addresses'];

        $code = SiteEmbedCode::shape($rows->first(static fn (SiteSetting $row): bool => $row->group_name === SiteEmbedCode::GROUP && $row->key === SiteEmbedCode::KEY)?->value);
        $this->codeOn = $code['on'];
        $this->code = $code['code'];
        // the storefront prints the code only where the tools' key allows it (the free trial keeps it unprinted)
        $this->codeRunning = $code['on'] && SiteEmbedCode::hasCode($code['code']) && SiteIntegrations::allowed();
        $this->codeAcknowledged = $code['acknowledged_at'] !== null;

        $ip = AdminAddressLimit::shape($rows->first(static fn (SiteSetting $row): bool => $row->group_name === AdminAddressLimit::GROUP && $row->key === AdminAddressLimit::KEY)?->value);
        $this->ipOn = $ip['on'];
        $this->ipSavedOn = $ip['on'];
        $this->savedLimit = null;
        $this->ips = [];
        $this->loadedIps = array_column($ip['entries'], 'note', 'address');
        foreach ($ip['entries'] as $entry) {
            $this->ips[] = ['id' => ++$this->ipSeq, 'address' => $entry['address'], 'note' => $entry['note']];
        }
        $this->ipTouched = [];
        $this->ipTried = false;

        $page = static fn (string $group, string $key): string => Cast::string(Cast::arr($rows->first(static fn (SiteSetting $row): bool => $row->group_name === $group && $row->key === $key)?->value)['ulid'] ?? '');
        $this->policyPage = $page(PrivacyPolicyLink::SETTING_GROUP, PrivacyPolicyLink::SETTING_KEY);
        $this->termsPage = $page(TermsPageLink::SETTING_GROUP, TermsPageLink::SETTING_KEY);

        $this->idle = (string) IdleLock::minutesIn($rows->first(static fn (SiteSetting $row): bool => $row->group_name === IdleLock::GROUP && $row->key === IdleLock::KEY)?->value);
        $this->idleExempt = ! $this->readOnly && ! self::inSupport() && app(MemberDirectory::class)->someCannotUnlock();

        $this->authenticatorOn = MemberAuthenticatorSwitch::enabledIn($rows->first(static fn (SiteSetting $row): bool => $row->group_name === MemberAuthenticatorSwitch::GROUP && $row->key === MemberAuthenticatorSwitch::KEY)?->value);
        $this->authenticatorSavedOn = $this->authenticatorOn;
        $this->askAuthenticator = false;

        $this->supportOn = SupportAccess::enabledIn($rows->first(static fn (SiteSetting $row): bool => $row->group_name === SupportAccess::GROUP && $row->key === SupportAccess::KEY)?->value);
        $this->supportSavedOn = $this->supportOn;

        $this->passkeyOn = PasskeyFirstSwitch::enabledIn($rows->first(static fn (SiteSetting $row): bool => $row->group_name === PasskeyFirstSwitch::SITE_GROUP && $row->key === PasskeyFirstSwitch::KEY)?->value);
        $this->passkeySavedOn = $this->passkeyOn;
        $this->askPasskey = false;

        $this->stampRows = $rows;
        $this->rememberSaved();
    }

    /**
     * The rows this page edits: maintenance, the embed code, the terms and the privacy page, the address limit, support sign-in, and the lock
     * without use, the authenticator and the passkey switches (kept in the address limit's group).
     *
     * @return Builder<SiteSetting>
     */
    private static function rows(): Builder
    {
        return SiteSetting::query()->where(static fn (Builder $q): Builder => $q
            ->where(static fn (Builder $m): Builder => $m->where('group_name', SiteMaintenance::GROUP)->whereIn('key', [SiteMaintenance::KEY, SiteEmbedCode::KEY, TermsPageLink::SETTING_KEY]))
            ->orWhere(static fn (Builder $p): Builder => $p->where('group_name', PrivacyPolicyLink::SETTING_GROUP)->where('key', PrivacyPolicyLink::SETTING_KEY))
            ->orWhere(static fn (Builder $a): Builder => $a->where('group_name', AdminAddressLimit::GROUP)->whereIn('key', [AdminAddressLimit::KEY, IdleLock::KEY, MemberAuthenticatorSwitch::KEY, PasskeyFirstSwitch::KEY]))
            ->orWhere(static fn (Builder $s): Builder => $s->where('group_name', SupportAccess::GROUP)->where('key', SupportAccess::KEY)));
    }

    /**
     * "Cập nhật lần cuối 14:05 · Ngọc Anh" (today) or "… 12/11/2026 · …" (another day, in the site's
     * date format and time zone); null when it was never saved.
     */
    private function stampText(): ?string
    {
        $rows = $this->stampRows ?? self::rows()->get(['id', 'updated_at', 'updated_by']);
        $stamp = app(SettingsStamp::class)->of($rows);
        if ($stamp === null) {
            return null;
        }
        $time = app(SiteTime::class);
        $local = $time->forDisplay($stamp['at']);
        $when = $local !== null && $local->isSameDay($time->now()) ? $local->format('H:i') : $time->day($stamp['at'], app()->getLocale());

        return $stamp['by'] !== null
            ? Cast::string(__('admin.set.stamp', ['when' => $when, 'name' => $stamp['by']]))
            : Cast::string(__('admin.set.stamp_anon', ['when' => $when]));
    }

    /** The reopen time as visitors will read it, while the fields hold a day and an hour. */
    private function whenText(): ?string
    {
        $date = trim($this->reopenDate);
        $time = trim($this->reopenTime);
        if (! self::isDate($date) || ! self::isTime($time)) {
            return null;
        }

        return SiteMaintenance::format($this->instant($date.' '.$time), app(SiteTime::class)->zone());
    }

    /**
     * Every switch and choice, each language's words, the reopen time, the lines of the addresses that see the
     * website under maintenance, each place's code and the address rows as they would be kept, for the save bar.
     *
     * @return array<string, bool|string|list<array{0: string, 1: string}>>
     */
    protected function trackedState(): array
    {
        $state = ['on' => $this->maintenanceOn];
        foreach ($this->locales() as $lc) {
            // an empty box is a change only where words were shown: a language switched on since this page
            // was opened may have words this tab never showed
            $text = trim($this->messages[$lc] ?? '');
            if ($text !== '' || isset($this->savedState['messages.'.$lc])) {
                $state['messages.'.$lc] = $text;
            }
        }
        $state['reopen'] = trim($this->reopenDate).' '.trim($this->reopenTime);
        // line endings, blank lines and spaces around a line change nothing that would be kept
        $state['addresses'] = implode("\n", array_filter(array_map(trim(...), explode("\n", str_replace("\r", "\n", $this->addresses))), static fn (string $line): bool => $line !== ''));
        $state['code.on'] = $this->codeOn;
        foreach ($this->draftCode() as $slot => $text) {
            $state['code.'.$slot] = $text;
        }
        $state['ip.on'] = $this->ipOn;
        $state['ip.rows'] = array_map(static fn (array $row): array => [trim($row['address']), trim($row['note'])], $this->ips);
        $state['legal.policy'] = $this->policyPage;
        $state['legal.terms'] = $this->termsPage;
        $state['idle.minutes'] = $this->idle;
        $state['authenticator.on'] = $this->authenticatorOn;
        $state['support.on'] = $this->supportOn;
        $state['passkey.on'] = $this->passkeyOn;

        return $state;
    }

    private function notify(string $message, string $tone = 'success'): void
    {
        $this->toast = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }
}
