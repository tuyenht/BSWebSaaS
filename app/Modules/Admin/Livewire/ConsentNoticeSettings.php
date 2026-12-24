<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\ConsentNoticeAiRun;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Settings\ConsentNoticeWords;
use App\Modules\Admin\Support\Settings\SetConsentPolicyPage;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Tracking\Consent\ConsentChoiceTally;
use App\Modules\Storefront\Tracking\Consent\ConsentNotice;
use App\Modules\Storefront\Tracking\Consent\ConsentNoticeConflict;
use App\Modules\Storefront\Tracking\Consent\ConsentNoticeDraft;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\Consent\ConsentPreviewHome;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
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
 * Per language and part the block holds two things: the words typed ($text) and their base ($base),
 * the published words they stand on, both compared in one shape, the member's own words
 * (ConsentNoticeWords::own(): trimmed; a blank part, or one holding the platform's own words, reads as '').
 * A part is changed exactly when its own words differ from its base. Wherever newer published words
 * are read (opening, reloading, after publishing) one rule puts them under the typed ones
 * (ConsentNoticeWords::rebase()): a part the member did not change takes them, so a colleague's words
 * are never published again as the member's. A part both changed is a conflict: shown with the
 * colleague's name, and nothing is published until «Tải lại bản mới nhất». The typed words and their
 * base are also the member's draft (ConsentNoticeDraft, for the preview and a fresh open) until
 * published. A blank field is valid: the bar shows the platform's words for it. Every request needs
 * settings.manage (boot()); publishing, the privacy page and the AI are refused to a support session,
 * which neither writes nor drops the member's drafts either (read only). Publishing names the number the
 * member confirmed: another publish meanwhile is refused with its author and time, the typed words kept;
 * with nothing changed it is refused and its button marked locked (still one focusable button: a click
 * first sends the field just typed in).
 */
final class ConsentNoticeSettings extends Component
{
    /** The parts the block edits, with the most characters each may hold. */
    public const array FIELDS = ConsentNoticeWords::FIELDS;

    /** How many versions the list shows. */
    public const int VERSIONS = 10;

    /** The days of the choices' shares. */
    public const int SHARE_DAYS = 30;

    /** @var list<string> the website's languages, its default first */
    #[Locked]
    public array $langs = [];

    #[Locked]
    public string $source = '';

    /** The open language: set by selectTab() only. */
    #[Locked]
    public string $tab = '';

    /** @var array<string, array<string, string>> the words typed, by language then part */
    public array $text = [];

    /** @var array<string, array<string, string>> the published words the typed ones stand on, by language then part */
    #[Locked]
    public array $base = [];

    /** The number «Xuất bản bản N» publishes under, read before the newest words (readNewest()). */
    #[Locked]
    public string $next = '2';

    public string $policy = '';

    /** @var array{version: string, time: string, author: string}|null a colleague's publish in the way, until reloaded */
    #[Locked]
    public ?array $conflict = null;

    #[Locked]
    public string $done = '';

    /**
     * By language then part: the published words of a field both the member and a colleague changed,
     * until published or taken over. `rank` orders the compared versions, 0 the newest.
     *
     * @var array<string, array<string, array{version: string, author: string, time: string, rank: int, words: string}>>
     */
    #[Locked]
    public array $compare = [];

    /** @var array<string, ConsentNotice> the notices readNewest() read, by language: the words and what names them come from this one read */
    private array $read = [];

    /** @var list<string> the languages that read was for: empty until readNewest() ran in this request */
    private array $readFor = [];

    /** The plain-language line of a publish the website refused for another reason than a conflict. */
    #[Locked]
    public string $failed = '';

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
        $this->openWords();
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

    /**
     * Before the words change: only text, in the shape of the form (every language's words, one
     * language's, or one field's), else a field error and nothing changed.
     *
     * @throws ValidationException words that are not text
     */
    public function updatingText(mixed $value, ?string $key = null): void
    {
        $depth = $key === null ? 0 : count(explode('.', $key));
        $fits = match ($depth) {
            // the whole form at once: every language's words
            0 => is_array($value) && array_diff($this->langs, array_keys($value)) === [] && array_all($value, self::isWords(...)),
            1 => self::isWords($value),
            2 => is_string($value),
            default => false,
        };
        if (! $fits) {
            [$locale, $part] = array_pad(explode('.', (string) $key, 2), 2, '');
            throw ValidationException::withMessages([
                rtrim('text.'.$key, '.') => Cast::string(__('validation.string', [
                    'attribute' => __(array_key_exists($part, self::FIELDS) ? 'admin.int.cn.f_'.$part : 'admin.int.cn.title'),
                ])),
            ]);
        }
    }

    /**
     * Words sent (a field left, or a whole language's or every language's words at once, as the browser
     * groups them when all of them changed): checked, and kept as the member's draft.
     */
    public function updatedText(mixed $value, ?string $key = null): void
    {
        [$locale, $part] = array_pad(explode('.', (string) $key, 2), 2, '');
        $this->text = $this->cleanText();
        $this->done = '';
        foreach ($locale === '' ? $this->langs : array_intersect($this->langs, [$locale]) as $lang) {
            foreach ($part === '' ? array_keys(self::FIELDS) : array_intersect(array_keys(self::FIELDS), [$part]) as $field) {
                $this->checkField($lang, $field);
            }
            $this->keepDraft($lang);
        }
        $this->recount();
        $this->dropSettled();
    }

    /**
     * «Xem trước trên website» with something changed: the drafts of every changed language are kept again
     * before the preview reads them, as a draft expires (ConsentNoticeDraft::TTL) and is one per member,
     * so another tab may have replaced or dropped it. A language this form did not change is left alone.
     */
    #[Authorize('settings.manage')]
    public function keepDrafts(): void
    {
        foreach ($this->langs as $locale) {
            if ($this->changed($locale)) {
                $this->keepDraft($locale);
            }
        }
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
     * «Xuất bản bản N» (after the confirmation): only the languages whose words changed, under the
     * number the member confirmed. Refused, nothing written: when nothing changed (the button is locked
     * with its reason), while a colleague's publish is in the way (shown until «Tải lại bản mới nhất»),
     * when a field is too long (the first one gets the focus), while a language to publish holds a
     * colleague's words the member has not had on screen (its tab opens instead, once), when another
     * publish came first (its author and time shown), or when the website refuses it otherwise (a
     * language switched off meanwhile: a plain line). The typed words stay in every refusal, and the last
     * two keep the drafts again, as they tell the member to reload.
     */
    #[Authorize('settings.manage')]
    public function publish(): void
    {
        app(SupportSession::class)->forbid();
        $this->done = '';
        if ($this->conflict !== null) {
            return;   // its author, its time and «Tải lại bản mới nhất» stay on screen
        }
        $this->failed = '';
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

        $byLocale = [];
        foreach ($this->langs as $locale) {
            if ($this->changed($locale)) {
                $byLocale[$locale] = ConsentNoticeWords::own($locale, $this->text[$locale]);
            }
        }
        if ($byLocale === []) {
            return;   // nothing to publish: the locked button says so (render)
        }
        // a language switched off meanwhile has no boxes to open: the website's own refusal below says so
        foreach (array_intersect(array_keys($byLocale), $this->enabledLangs()) as $locale) {
            if ($this->unseen($locale)) {
                $this->selectTab($locale);
                $this->dispatch('cn-compared');

                return;
            }
        }
        try {
            $version = app(ConsentNotices::class)->publishAll($byLocale, $this->next);
        } catch (ConsentNoticeConflict $e) {
            $this->conflict = ['version' => $e->version, 'time' => $this->clock($e->at), 'author' => $e->author ?? ''];
            $this->keepDrafts();

            return;
        } catch (InvalidArgumentException $e) {
            report($e);
            $this->failed = Cast::string(__('admin.int.cn.publish_failed'));
            $this->keepDrafts();

            return;
        }
        $this->standOn($this->readNewest());
        $this->compare = [];
        $changed = array_keys($byLocale);
        $kept = array_values(array_diff($this->enabledLangs(), $changed));
        $this->done = Cast::string($kept === []
            ? __('admin.int.cn.published', ['n' => $version])
            : __('admin.int.cn.published_some', ['n' => $version, 'changed' => $this->names($changed)]));
    }

    /**
     * «Tải lại bản mới nhất»: the newest words and number under the typed ones. A part the member changed
     * keeps the words typed, now over the newest published ones (the member was told about the colleague's
     * publish); every other part takes the newest words. A part both changed is shown beside the words
     * published for it (compare()), and stands on them once they were on screen (render()): until then
     * its old base stays, in the draft until the draft is next kept, so the screen opened again shows the conflict again. The
     * newest version is named: it may be newer than the one the conflict named.
     */
    #[Authorize('settings.manage')]
    public function reloadLatest(): void
    {
        $newest = $this->readNewest();
        $clashes = [];
        foreach ($this->langs as $locale) {
            $clashes[$locale] = ConsentNoticeWords::rebase($locale, $this->text[$locale] ?? [], $this->base[$locale] ?? [], $newest[$locale])['clash'];
        }
        $this->standOn($newest);
        $this->conflict = null;
        $this->failed = '';
        foreach ($this->langs as $locale) {
            $own = ConsentNoticeWords::own($locale, $this->text[$locale]);
            foreach (array_keys(self::FIELDS) as $part) {
                if ($own[$part] === $newest[$locale][$part]) {
                    $this->resetErrorBag('text.'.$locale.'.'.$part);   // not the member's words
                }
            }
        }
        $this->recount();
        $this->compare($clashes, $newest);
        // the version whose words were just loaded, never one published since they were read
        $last = collect($this->read)->sortByDesc('id')->first();
        $this->done = $last === null || $this->compare !== []
            ? ''
            : $this->versionLine($last->version, $this->stamp($last->created_at ?? now()), $this->authors([$last])[$last->published_by ?? 0] ?? '');
        $this->readFor = [];   // the version list is drawn from what is published at that moment
        $this->dispatch('cn-compared');   // the button that asked for this is gone: the focus goes to the line that says what was loaded
    }

    /** «Bỏ thay đổi» of the leave dialog: the newest published words back, the drafts dropped. */
    #[Authorize('settings.manage')]
    public function discard(): void
    {
        $this->base = $this->text = $this->readNewest();
        foreach ($this->langs as $locale) {
            $this->keepDraft($locale);   // nothing changed any more: dropped
        }
        $this->resetErrorBag();
        $this->conflict = null;
        $this->invalid = 0;
        $this->failed = '';
        $this->compare = [];
        $this->readFor = [];   // as after reloadLatest()
    }

    /**
     * «Dịch từ <ngôn ngữ mặc định> (AI)» on another language's tab: the default language's own words
     * (never the platform's), for that language's blank fields only (ConsentNoticeAiRun). Refused, nothing
     * sent or charged, while a field to send is over its length, or when the language was switched off
     * since the screen opened (its words could be neither kept nor published; the screen then asks for a
     * reload, so the drafts are kept again). A field that holds the
     * platform's own words is not blank here: it would be sent and charged again on every press. After a
     * publish or a reload it is blank again (the website has no words of its own there), so a press then
     * sends it once more. Nothing is published.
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
        if (! app(SiteLocale::class)->isEnabled($to)) {
            $this->keepDrafts();   // the block that asks for a reload is drawn from the language's state (render)

            return;
        }
        $this->text = $this->cleanText();
        $target = array_map(ConsentNoticeWords::trim(...), $this->text[$to]);
        $source = [];
        foreach (ConsentNoticeWords::own($this->source, $this->text[$this->source]) as $part => $value) {
            if ($value !== '' && $target[$part] === '') {
                $source[$part] = $value;
            }
        }
        $fits = true;
        foreach (array_keys($source) as $part) {
            $fits = $this->checkField($this->source, $part) && $fits;
        }
        if (! $fits) {
            $this->aiNote = Cast::string(__('admin.int.cn.ai_too_long', ['lang' => Locales::label($this->source)]));

            return;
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
            if (array_key_exists($part, $target) && $target[$part] === '') {
                $this->text[$to][$part] = $value;
                $this->checkField($to, $part);
            }
        }
        $this->recount();
        $this->keepDraft($to);
        $this->dropSettled();
    }

    public function render(): View
    {
        $notices = app(ConsentNotices::class);
        // the languages as they are now: one switched on or off since the screen opened counts
        $live = $this->enabledLangs();
        $multi = count(array_unique([...$this->langs, ...$live])) > 1;
        // the version each enabled language is shown now; a language without one shows the platform's
        // (read once a request, except while a comparison stands: it says «đang dùng», so it is held against what
        // is published at this moment)
        $current = $this->compare === [] && $this->readFor !== [] && array_diff($live, $this->readFor) === []
            ? array_intersect_key($this->read, array_flip($live))
            : $notices->currentMany($live);
        $liveVersions = array_values(array_unique(array_map(fn (ConsentNotice $n): string => $n->version, $current)));
        // the newest ones, and any older one a language is still shown
        $all = $notices->versions(self::VERSIONS + 1, $liveVersions);
        $versions = array_values(array_filter(
            $all,
            fn (array $v, int $i): bool => $i < self::VERSIONS || in_array($v['version'], $liveVersions, true),
            ARRAY_FILTER_USE_BOTH,
        ));
        $older = 0;
        if (count($all) > self::VERSIONS) {
            $older = Cast::int(DB::scalar(
                'select count(distinct version) from consent_notices where site_id = ? and version not like ?',
                [app(CurrentSite::class)->id(), ConsentNotices::DEFAULT_PREFIX.'%'],
            )) - count($versions);
        }
        $rows = [];
        foreach ($versions as $v) {
            $locales = $this->inOrder($v['locales']);
            $used = array_values(array_filter($locales, fn (string $l): bool => isset($current[$l]) && $current[$l]->version === $v['version']));
            $when = $this->stamp($v['published_at']);
            $author = $v['author'] ?? '';
            $rows[] = [
                'version' => $v['version'],
                'line' => $multi ? $this->languagesLine($v['version'], $locales, $when, $author) : $this->versionLine($v['version'], $when, $author),
                ...$this->usage($used, ! $multi || count($used) === count($locales)),
            ];
        }
        $onPlatform = array_values(array_filter($live, fn (string $l): bool => ! isset($current[$l])));
        $dirty = array_values(array_filter($this->langs, fn (string $l): bool => $this->changed($l)));
        $kept = array_values(array_diff($live, $dirty));
        // a comparison says «đang dùng»: once a colleague published over its version, that publish is shown
        // as a conflict in its place, never a box that just goes
        $compared = array_intersect_key($this->compare, $current);
        $overtaken = false;
        foreach ($compared as $l => $parts) {
            $overtaken = $overtaken || array_any($parts, fn (array $e): bool => $e['version'] !== ($current[$l] ?? null)?->version);
        }
        if ($this->conflict === null && $all !== [] && $overtaken) {
            $this->conflict = ['version' => $all[0]['version'], 'time' => $this->clock($all[0]['published_at']), 'author' => $all[0]['author'] ?? ''];
            $this->done = '';
        }
        $compared = $this->conflict !== null ? [] : $compared;
        if (isset($compared[$this->tab]) && $this->unseen($this->tab)) {
            // its boxes go to the page now: the words typed stand on the colleague's. Not in the draft: an
            // answer that never arrives must not count as shown. The draft follows when it is next kept.
            foreach ($compared[$this->tab] as $part => $entry) {
                $this->base[$this->tab][$part] = $entry['words'];
            }
        }
        // the other languages are not the source's: switched off since the screen opened, not «no Home page»
        $off = ! in_array($this->tab, $live, true);
        if ($off) {
            $previewLock = $this->tab === $this->source ? null : 'off';
        } else {
            $home = app(ConsentPreviewHome::class)->find($this->tab);
            $previewLock = $home === null ? 'home' : (Gate::allows('preview', $home) ? null : 'perm');
        }
        $ai = $this->aiState();

        // the open language's empty fields where the website still shows an earlier default
        $old = array_filter(
            isset($current[$this->tab]) ? ConsentNoticeWords::outdated($this->tab, $current[$this->tab]->text) : [],
            fn (string $part): bool => ConsentNoticeWords::trim($this->text[$this->tab][$part] ?? '') === '',
            ARRAY_FILTER_USE_KEY,
        );

        return view('admin::livewire.consent-notice-settings', [
            'old' => $old,
            'versions' => $rows,
            'older' => max(0, $older),
            'many' => $multi,
            'platform' => $this->usage($onPlatform, ! $multi || count($onPlatform) === count($live)),
            'onPlatform' => $onPlatform !== [],
            'dirty' => $dirty,
            'confirmText' => Cast::string($multi && $dirty !== [] && $kept !== []
                ? __('admin.int.cn.confirm_text_some', ['changed' => $this->names($dirty), 'kept' => $this->names($kept)])
                : __('admin.int.cn.confirm_text')),
            'cmp' => $compared[$this->tab] ?? [],
            // the line names the version in the open tab's boxes, else the newest one compared
            'loaded' => $this->newestCompared(isset($compared[$this->tab]) ? [$compared[$this->tab]] : $compared),
            'previewLock' => $previewLock,
            'pages' => $this->pages(),
            'ai' => $ai,
            'aiOut' => $ai === 'quota' ? ConsentNoticeAiRun::outMessage() : '',
            'sourceName' => Locales::label($this->source),
        ]);
    }

    /**
     * A version's state from the languages it is still shown in: none, all of its own, or only some.
     *
     * @param  list<string>  $used
     * @return array{state: 'used'|'part'|'replaced', label: string}
     */
    private function usage(array $used, bool $all): array
    {
        if ($used === []) {
            return ['state' => 'replaced', 'label' => Cast::string(__('admin.int.cn.ver_replaced'))];
        }

        return $all
            ? ['state' => 'used', 'label' => Cast::string(__('admin.int.cn.ver_in_use'))]
            : ['state' => 'part', 'label' => Cast::string(__('admin.int.cn.ver_in_use_for', ['langs' => $this->names($used)]))];
    }

    /** @return list<string> the website's languages switched on now, also one added after the screen opened */
    private function enabledLangs(): array
    {
        return app(SiteLocale::class)->enabled();
    }

    /**
     * $codes in the website's order of languages, any it no longer has last.
     *
     * @param  array<string>  $codes
     * @return list<string>
     */
    private function inOrder(array $codes): array
    {
        return array_values([...array_intersect($this->langs, $codes), ...array_diff($codes, $this->langs)]);
    }

    /**
     * «Tiếng Việt và English».
     *
     * @param  array<string>  $codes
     */
    private function names(array $codes): string
    {
        return collect($this->inOrder($codes))->map(Locales::label(...))->join(', ', ' '.Cast::string(__('admin.domains_and')).' ');
    }

    /**
     * After a reload: each field both the member and a colleague changed keeps the published words of its
     * language beside it, with their version, author and time, also across a later reload while the typed
     * words still differ from them. All of it comes from the notices readNewest() read.
     *
     * @param  array<string, list<string>>  $clashes
     * @param  array<string, array<string, string>>  $newest
     */
    private function compare(array $clashes, array $newest): void
    {
        $found = [];
        foreach ($this->langs as $locale) {
            $own = ConsentNoticeWords::own($locale, $this->text[$locale]);
            foreach (array_keys(self::FIELDS) as $part) {
                $held = isset($this->compare[$locale][$part]) && $own[$part] !== $newest[$locale][$part];
                if (isset($this->read[$locale]) && ($held || in_array($part, $clashes[$locale], true))) {
                    $found[$locale][] = $part;
                }
            }
        }
        $notices = array_intersect_key($this->read, $found);
        $names = $this->authors($notices);
        uasort($notices, fn (ConsentNotice $a, ConsentNotice $b): int => $b->id <=> $a->id);
        // notices of one publish share a version, so a rank
        $ranks = array_flip(array_values(array_unique(array_map(fn (ConsentNotice $n): string => $n->version, $notices))));
        $compare = [];
        foreach ($found as $locale => $parts) {
            $notice = $notices[$locale];
            foreach ($parts as $part) {
                $compare[$locale][$part] = [
                    'version' => $notice->version,
                    'author' => $names[$notice->published_by ?? 0] ?? '',
                    'time' => $this->clock($notice->created_at ?? now()),
                    'rank' => $ranks[$notice->version],
                    'words' => $newest[$locale][$part],
                ];
            }
        }
        $this->compare = $compare;
    }

    /**
     * The names of those who published $notices, by user id.
     *
     * @param  array<ConsentNotice>  $notices
     * @return array<int, string>
     */
    private function authors(array $notices): array
    {
        $names = [];
        foreach (DB::table('users')->whereIn('id', array_filter(array_map(fn (ConsentNotice $n): ?int => $n->published_by, $notices)))->pluck('name', 'id') as $id => $name) {
            $names[Cast::int($id)] = Cast::string($name);
        }

        return $names;
    }

    /** Whether $locale holds a colleague's words the member has not had on screen: a compared field still on its old base. */
    private function unseen(string $locale): bool
    {
        return array_any($this->compare[$locale] ?? [], fn (array $e, string $part): bool => ($this->base[$locale][$part] ?? '') !== $e['words']);
    }

    /** A compared field whose own words are now the published ones has nothing left to compare. */
    private function dropSettled(): void
    {
        foreach ($this->compare as $locale => $parts) {
            $own = ConsentNoticeWords::own($locale, $this->text[$locale] ?? []);
            $left = array_filter($parts, fn (array $e, string $part): bool => $own[$part] !== $e['words'], ARRAY_FILTER_USE_BOTH);
            if ($left === []) {
                unset($this->compare[$locale]);
            } else {
                $this->compare[$locale] = $left;
            }
        }
    }

    /**
     * The newest version among the compared fields of $compared, for the «Đã tải bản …» line.
     *
     * @param  array<array<string, array{version: string, author: string, time: string, rank: int, words: string}>>  $compared
     * @return array{version: string, author: string, time: string, rank: int, words: string}|null
     */
    private function newestCompared(array $compared): ?array
    {
        $newest = null;
        foreach ($compared as $parts) {
            foreach ($parts as $entry) {
                if ($newest === null || $entry['rank'] < $newest['rank']) {
                    $newest = $entry;
                }
            }
        }

        return $newest;
    }

    /**
     * «Bản 3 · Tiếng Việt, English · 12/12/2026 21:40 · Nguyễn Văn An».
     *
     * @param  list<string>  $locales
     */
    private function languagesLine(string $version, array $locales, string $when, string $author): string
    {
        $langs = implode(', ', array_map(Locales::label(...), $locales));

        return Cast::string($author !== ''
            ? __('admin.int.cn.ver_row_langs', ['n' => $version, 'langs' => $langs, 'when' => $when, 'author' => $author])
            : __('admin.int.cn.ver_row_langs_anon', ['n' => $version, 'langs' => $langs, 'when' => $when]));
    }

    /** Whether the member's own words of $locale differ from the published ones they stand on. */
    private function changed(string $locale): bool
    {
        return ConsentNoticeWords::own($locale, $this->text[$locale] ?? []) !== ($this->base[$locale] ?? ConsentNoticeWords::fields([]));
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

    /**
     * The newest published words of every language, as the member's own words (the platform's words a
     * snapshot holds for a blank part, today's or those of the day it was published, read as ''). The
     * next number is read first: a colleague's publish
     * between the two reads then makes the number too old, so publishing is refused, never an overwrite.
     *
     * @return array<string, array<string, string>>
     */
    private function readNewest(): array
    {
        $notices = app(ConsentNotices::class);
        $this->next = $notices->nextVersion();
        $current = $this->read = $notices->currentMany($this->langs);
        $this->readFor = $this->langs;
        $newest = [];
        foreach ($this->langs as $locale) {
            $newest[$locale] = ConsentNoticeWords::own($locale, isset($current[$locale]) ? $current[$locale]->text : []);
        }

        return $newest;
    }

    /**
     * Puts $newest under the typed words of every language (ConsentNoticeWords::rebase()) and keeps the
     * drafts in step. A part a colleague published differently keeps its old base, and the publish is
     * shown as a conflict.
     *
     * @param  array<string, array<string, string>>  $newest
     */
    private function standOn(array $newest): void
    {
        $clash = false;
        foreach ($this->langs as $locale) {
            $words = ConsentNoticeWords::rebase($locale, $this->text[$locale] ?? [], $this->base[$locale] ?? [], $newest[$locale]);
            $this->text[$locale] = $words['text'];
            $this->base[$locale] = $words['base'];
            $clash = $clash || $words['clash'] !== [];
            $this->keepDraft($locale);
        }
        if ($clash) {
            $last = app(ConsentNotices::class)->versions(1)[0] ?? null;
            $this->conflict = [
                'version' => $last === null ? $this->next : $last['version'],
                'time' => $this->clock($last === null ? now() : $last['published_at']),
                'author' => $last['author'] ?? '',
            ];
        }
    }

    /** The form on opening: the newest published words under the member's kept drafts (one without its base is none). */
    private function openWords(): void
    {
        $newest = $this->readNewest();
        $drafts = app(ConsentNoticeDraft::class);
        foreach ($this->langs as $locale) {
            $held = $drafts->held($locale);
            $this->text[$locale] = $held === null ? $newest[$locale] : ConsentNoticeWords::fields($held['text']);
            $this->base[$locale] = $held === null ? $newest[$locale] : ConsentNoticeWords::own($locale, $held['base']);
        }
        $this->standOn($newest);
    }

    /** After a publish refused for too-long fields: how many are still too long (the red strip). */
    private function recount(): void
    {
        if ($this->invalid > 0) {
            $bag = $this->getErrorBag();
            $keys = $bag instanceof MessageBag ? $bag->keys() : [];
            $this->invalid = count(array_filter($keys, fn (mixed $key): bool => str_starts_with(Cast::string($key), 'text.')));
        }
    }

    /** Checks one field's length, without the spaces around it; true when it fits (its error cleared). */
    private function checkField(string $locale, string $part): bool
    {
        $key = 'text.'.$locale.'.'.$part;
        $this->resetErrorBag($key);
        $value = ConsentNoticeWords::trim($this->text[$locale][$part] ?? '');
        $max = self::FIELDS[$part];
        if (mb_strlen($value) <= $max) {
            return true;
        }
        $this->addError($key, Cast::string(__('admin.int.cn.too_long', [
            'field' => __('admin.int.cn.f_'.$part), 'max' => $max, 'count' => mb_strlen($value),
        ])));

        return false;
    }

    /**
     * The member's draft of $locale: the typed words with their base while something is changed, else none.
     * The only place a draft is written or dropped; a support session leaves the member's as it is.
     */
    private function keepDraft(string $locale): void
    {
        if (app(SupportSession::class)->active()) {
            return;
        }
        $drafts = app(ConsentNoticeDraft::class);
        if (! $this->changed($locale)) {
            $drafts->forget($locale);

            return;
        }
        try {
            $drafts->put($locale, $this->text[$locale], $this->base[$locale]);
        } catch (InvalidArgumentException) {
            // too long to keep: the field's own error says so; the form still holds the words
        }
    }

    /** @return array<string, array<string, string>> */
    private function cleanText(): array
    {
        $clean = [];
        foreach ($this->langs as $locale) {
            $clean[$locale] = ConsentNoticeWords::fields(is_array($this->text[$locale] ?? null) ? $this->text[$locale] : []);
        }

        return $clean;
    }

    /** Whether $value is one language's words: named parts of text. */
    private static function isWords(mixed $value): bool
    {
        return is_array($value) && array_all($value, fn (mixed $v, int|string $k): bool => is_string($k) && is_string($v));
    }

    /** «Bản 3 · 12/12/2026 21:40 · Nguyễn Văn An», without the name when none is recorded. */
    private function versionLine(string $version, string $when, string $author): string
    {
        return Cast::string($author !== ''
            ? __('admin.int.cn.ver_row', ['n' => $version, 'when' => $when, 'author' => $author])
            : __('admin.int.cn.ver_row_anon', ['n' => $version, 'when' => $when]));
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
