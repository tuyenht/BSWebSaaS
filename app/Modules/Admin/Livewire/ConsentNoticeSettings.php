<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\ConsentNoticeAiRun;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Settings\SetConsentPolicyPage;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Tracking\Consent\ConsentChoiceTally;
use App\Modules\Storefront\Tracking\Consent\ConsentNoticeConflict;
use App\Modules\Storefront\Tracking\Consent\ConsentNoticeDraft;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * «Thông báo cookie» in Cài đặt › Tích hợp & theo dõi (board c-dong-y-cookie, sections 5 and 5b): the
 * words of the website's cookie bar per language, its privacy page, «Xem trước trên website», «Dịch từ
 * <ngôn ngữ mặc định> (AI)», «Xuất bản bản mới» (ConsentNotices::publishAll, every changed language
 * under one number), the published versions and the visitors' choices of the last 30 days (the daily
 * tally, ConsentChoiceTally::shares — never a live count).
 *
 * The words typed are kept per language in the form and as the member's draft (ConsentNoticeDraft, for
 * the preview) until published; switching languages loses nothing. A blank field is valid: the bar
 * shows the platform's words for it. Every request needs settings.manage (boot()); publishing, the
 * privacy page and the AI are refused to a support session (read only). Publishing names the number the
 * member confirmed: another publish meanwhile is refused with its author and time, the typed words kept.
 */
final class ConsentNoticeSettings extends Component
{
    /** The parts the block edits, with the most characters each may hold (the bar's layout, see the report). */
    public const array FIELDS = ['title' => 60, 'body' => 280, 'options' => 20, 'reject' => 20, 'accept' => 20];

    /** How many versions the list shows. */
    public const int VERSIONS = 10;

    /** The days of the choices' shares. */
    public const int SHARE_DAYS = 30;

    /** @var list<string> the website's languages, its default first */
    #[Locked]
    public array $langs = [];

    #[Locked]
    public string $source = '';

    public string $tab = '';

    /** @var array<string, array<string, string>> the words typed, by language then part */
    public array $text = [];

    /** @var array<string, array<string, string>> the newest published words, by language then part */
    #[Locked]
    public array $published = [];

    /** The number «Xuất bản bản N» publishes under. */
    #[Locked]
    public string $next = '2';

    public string $policy = '';

    /** @var array{version: string, time: string, author: string}|null */
    #[Locked]
    public ?array $conflict = null;

    #[Locked]
    public string $done = '';

    /** How many fields refused the last publish (the red strip). */
    #[Locked]
    public int $invalid = 0;

    /** @var array{total: int, accepted: int, rejected: int, customized: int}|null null: not read yet */
    #[Locked]
    public ?array $shares = null;

    #[Locked]
    public bool $sharesFailed = false;

    /** The AI words left this month, read once; null with the AI off. */
    #[Locked]
    public ?int $aiLeft = null;

    /** The line under the AI button after a run (a refusal or a failure). */
    #[Locked]
    public string $aiNote = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $locales = app(SiteLocale::class);
        $this->source = $locales->default();
        $this->langs = array_values(array_unique([$this->source, ...$locales->enabled()]));
        $this->tab = $this->source;
        $this->policy = app(PrivacyPolicyLink::class)->chosen() ?? '';
        $this->readPublished();
        $drafts = app(ConsentNoticeDraft::class);
        foreach ($this->langs as $locale) {
            $draft = $drafts->get($locale);
            $this->text[$locale] = $draft === null ? $this->published[$locale] : self::fields($draft);
        }
        if (AiGateway::enabled(AiTask::Translate) && count($this->langs) > 1) {
            $this->aiLeft = app(AiWordQuota::class)->state()['left'];
        }
    }

    #[Authorize('settings.manage')]
    public function selectTab(string $locale): void
    {
        if (in_array($locale, $this->langs, true)) {
            $this->tab = $locale;
            $this->aiNote = '';
        }
    }

    /** A field left: checked, and the language's words kept as the member's draft (the preview reads it). */
    public function updatedText(mixed $value, ?string $key = null): void
    {
        [$locale, $part] = array_pad(explode('.', (string) $key, 2), 2, '');
        if (! in_array($locale, $this->langs, true)) {
            unset($this->text[$locale]);

            return;
        }
        $this->text[$locale] = self::fields($this->text[$locale]);
        if (! array_key_exists($part, self::FIELDS)) {
            return;
        }
        $this->done = '';
        $this->checkField($locale, $part);
        $this->keepDraft($locale);
    }

    /** The website's privacy page, saved on choice (SetConsentPolicyPage: only a page every visitor can open). */
    public function updatedPolicy(mixed $value): void
    {
        app(SupportSession::class)->forbid();
        $this->resetErrorBag('policy');
        $ulid = is_string($value) && $value !== '' ? $value : null;
        try {
            app(SetConsentPolicyPage::class)->handle($ulid);
        } catch (SettingsChangeRejected) {
            $this->policy = app(PrivacyPolicyLink::class)->chosen() ?? '';
            $this->addError('policy', Cast::string(__('admin.int.cn.policy_invalid')));
        }
    }

    /** «Tải lại» of the choices' shares, and their first read (wire:init). */
    #[Authorize('settings.manage')]
    public function loadShares(): void
    {
        try {
            $this->shares = DB::transaction(fn (): array => app(ConsentChoiceTally::class)->shares(self::SHARE_DAYS));
            $this->sharesFailed = false;
        } catch (Throwable $e) {
            report($e);
            $this->shares = null;
            $this->sharesFailed = true;
        }
    }

    /**
     * «Xuất bản bản N» (after the confirmation): every changed language — every language when none
     * changed — under the number the member confirmed. Refused, nothing written, when a field is too
     * long (the first one gets the focus) or another publish came first (its author and time shown).
     */
    #[Authorize('settings.manage')]
    public function publish(): void
    {
        app(SupportSession::class)->forbid();
        $this->done = '';
        $this->conflict = null;
        $this->text = $this->cleanText();
        $this->resetErrorBag();
        $first = null;
        $this->invalid = 0;
        foreach ($this->langs as $locale) {
            foreach (array_keys(self::FIELDS) as $part) {
                if (! $this->checkField($locale, $part)) {
                    $first ??= $locale;
                    $this->invalid++;
                }
            }
        }
        if ($first !== null) {
            $this->tab = $first;
            $this->dispatch('cn-first-error');

            return;
        }

        $changed = array_values(array_filter($this->langs, fn (string $l): bool => $this->changed($l)));
        $byLocale = [];
        foreach ($changed === [] ? $this->langs : $changed as $locale) {
            $byLocale[$locale] = $this->text[$locale];
        }
        try {
            $version = app(ConsentNotices::class)->publishAll($byLocale, $this->next);
        } catch (ConsentNoticeConflict $e) {
            $this->conflict = ['version' => $e->version, 'time' => $this->clock($e->at), 'author' => $e->author ?? ''];

            return;
        }
        $drafts = app(ConsentNoticeDraft::class);
        foreach (array_keys($byLocale) as $locale) {
            $drafts->forget($locale);
        }
        $this->readPublished();
        $this->done = Cast::string(__('admin.int.cn.published', ['n' => $version]));
        $this->dispatch('cn-clean');
    }

    /** «Tải lại bản mới nhất»: the newest versions and number; the words typed stay in the fields. */
    #[Authorize('settings.manage')]
    public function reloadLatest(): void
    {
        $this->conflict = null;
        $this->readPublished();
    }

    /** «Bỏ thay đổi» of the leave dialog: the published words back, the drafts dropped. */
    #[Authorize('settings.manage')]
    public function discard(): void
    {
        $drafts = app(ConsentNoticeDraft::class);
        foreach ($this->langs as $locale) {
            $this->text[$locale] = $this->published[$locale] ?? self::fields([]);
            $drafts->forget($locale);
        }
        $this->resetErrorBag();
        $this->invalid = 0;
    }

    /**
     * «Dịch từ <ngôn ngữ mặc định> (AI)» on another language's tab: the default language's words, for
     * that language's blank fields only (ConsentNoticeAiRun). Nothing is published.
     */
    #[Authorize('settings.manage')]
    public function translate(): void
    {
        app(SupportSession::class)->forbid();
        $this->aiNote = '';
        $to = $this->tab;
        if ($to === $this->source || ! in_array($to, $this->langs, true)) {
            return;
        }
        $this->text = $this->cleanText();
        $source = [];
        foreach ($this->text[$this->source] as $part => $value) {
            if (trim($value) !== '' && trim($this->text[$to][$part] ?? '') === '') {
                $source[$part] = $value;
            }
        }
        $result = app(ConsentNoticeAiRun::class)->run($source, $this->source, $to);
        if ($result['left'] !== null) {
            $this->aiLeft = $result['left'];
        }
        if ($result['texts'] === []) {
            $this->aiNote = $result['message'];

            return;
        }
        foreach ($result['texts'] as $part => $value) {
            if (trim($this->text[$to][$part] ?? '') === '') {
                $this->text[$to][$part] = $value;
                $this->checkField($to, $part);
            }
        }
        $this->keepDraft($to);
    }

    public function render(): View
    {
        $notices = app(ConsentNotices::class);
        $versions = $notices->versions(self::VERSIONS + 1);
        $older = 0;
        if (count($versions) > self::VERSIONS) {
            $versions = array_slice($versions, 0, self::VERSIONS);
            $older = Cast::int(DB::scalar(
                'select count(distinct version) from consent_notices where site_id = ? and version not like ?',
                [app(CurrentSite::class)->id(), ConsentNotices::DEFAULT_PREFIX.'%'],
            )) - self::VERSIONS;
        }
        $rows = [];
        foreach ($versions as $v) {
            $rows[] = ['version' => $v['version'], 'when' => $this->stamp($v['published_at']), 'author' => $v['author'] ?? ''];
        }

        return view('admin::livewire.consent-notice-settings', [
            'versions' => $rows,
            'older' => max(0, $older),
            'dirty' => array_values(array_filter($this->langs, fn (string $l): bool => $this->changed($l))),
            'pages' => $this->pages(),
            'ai' => $this->aiState(),
            'sourceName' => Locales::label($this->source),
        ]);
    }

    /** Whether the words of $locale differ from its newest published ones. */
    private function changed(string $locale): bool
    {
        return self::fields($this->text[$locale] ?? []) !== ($this->published[$locale] ?? self::fields([]));
    }

    /** The AI button's state: off · paused · out of words · ready (null). */
    private function aiState(): ?string
    {
        if (count($this->langs) < 2) {
            return null;
        }
        if (! AiGateway::enabled(AiTask::Translate)) {
            return 'off';
        }
        if ($this->aiLeft !== null && $this->aiLeft <= 0) {
            return 'quota';
        }
        $paused = app(AiGateway::class)->pausedFor(AiTask::Translate, app(CurrentSite::class)->id());

        return $paused === null || $paused > 0 ? 'paused' : null;
    }

    /**
     * The pages the privacy link may point at (published, open to every visitor in the default
     * language), by title, at most 100, the chosen one always among them.
     *
     * @return list<array{ulid: string, label: string}>
     */
    private function pages(): array
    {
        $locale = $this->source;
        $entries = Entry::query()
            ->where('type', 'page')
            ->where(fn ($query) => PrivacyPolicyLink::showable($query, [$locale]))
            ->with(['translations' => fn ($query) => $query->select(['id', 'entry_id', 'locale', 'title', 'slug'])->where('locale', $locale)])
            ->orderByRaw('ulid = ? desc', [$this->policy])
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'ulid']);
        $pages = [];
        foreach ($entries as $entry) {
            $t = $entry->translations->first();
            if ($t !== null) {
                $pages[] = ['ulid' => (string) $entry->ulid, 'label' => $t->title.' · /'.$t->slug];
            }
        }
        usort($pages, fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $pages;
    }

    /** Reads the newest published words of every language and the next number. */
    private function readPublished(): void
    {
        $notices = app(ConsentNotices::class);
        $current = $notices->currentMany($this->langs);
        foreach ($this->langs as $locale) {
            $this->published[$locale] = self::fields(isset($current[$locale]) ? $current[$locale]->text : []);
            $this->text[$locale] ??= $this->published[$locale];
        }
        $this->next = $notices->nextVersion();
    }

    /** Checks one field's length; true when it fits (its error cleared). */
    private function checkField(string $locale, string $part): bool
    {
        $key = 'text.'.$locale.'.'.$part;
        $this->resetErrorBag($key);
        $value = $this->text[$locale][$part] ?? '';
        $max = self::FIELDS[$part];
        if (mb_strlen($value) <= $max) {
            return true;
        }
        $this->addError($key, Cast::string(__('admin.int.cn.too_long', [
            'field' => __('admin.int.cn.f_'.$part), 'max' => $max, 'count' => mb_strlen($value),
        ])));

        return false;
    }

    private function keepDraft(string $locale): void
    {
        try {
            app(ConsentNoticeDraft::class)->put($locale, $this->text[$locale]);
        } catch (InvalidArgumentException) {
            // too long to keep: the field's own error says so; the form still holds the words
        }
    }

    /** @return array<string, array<string, string>> */
    private function cleanText(): array
    {
        $clean = [];
        foreach ($this->langs as $locale) {
            $clean[$locale] = self::fields($this->text[$locale] ?? []);
        }

        return $clean;
    }

    /**
     * Exactly the edited parts of $text, as strings ('' for a part not there).
     *
     * @param  array<mixed>  $text
     * @return array<string, string>
     */
    private static function fields(array $text): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $part) {
            $value = $text[$part] ?? '';
            $out[$part] = is_string($value) ? $value : '';
        }

        return $out;
    }

    /** «12/12/2026 21:40» in the website's timezone. */
    private function stamp(CarbonInterface $at): string
    {
        return $at->setTimezone(app(SiteTime::class)->zone())->format('d/m/Y H:i');
    }

    /** «14:03» in the website's timezone. */
    private function clock(CarbonInterface $at): string
    {
        return $at->setTimezone(app(SiteTime::class)->zone())->format('H:i');
    }
}
