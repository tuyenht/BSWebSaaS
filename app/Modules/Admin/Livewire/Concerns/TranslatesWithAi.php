<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Json;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * «Dịch sang N ngôn ngữ» and «Dịch bản X» on an editor's language bar (board 07 for posts and pages,
 * board 09 for products, board 15 for forms), with the month's AI words beside them («Còn N từ AI»).
 *
 * On the source version (the site's default language) the button names every EMPTY version; on an
 * empty version it names that one. On a version that holds text it is «Dịch lại bản X» (owner's decision
 * of 07/12): the browser asks the plan, then the editor's usual confirmation ($bsConfirm) saying that the
 * version's text is replaced and how many AI words it uses, and only once confirmed sends aiTranslate()
 * with `replace` and the plan's fingerprint of that version (refused without them, and when the version
 * changed since: another tab translated or saved it, or the same confirmation was sent twice); the item
 * writes it as this member's own save would (AiTranslatable::write). The browser first asks aiTranslatePlan() for the whole run (the
 * languages still empty, the words one language sends, how many to send at once; refused in plain
 * words when the month's words cannot cover them all), then shows the job card of board 07 («Dịch sang
 * N ngôn ngữ · Xong X/Y ngôn ngữ · ~N từ AI», with «Hủy») and sends one PART per language:
 *  - several languages: aiTranslatePart() for up to `parts` languages at once (a JSON action: it runs
 *    beside the others and changes nothing of the component), and after each finished one
 *    aiTranslateShow() reads the bar again, so a version shows up as soon as it exists. «Hủy» sends no
 *    further part: what finished stays, and only what finished is charged (Ai\AiTranslationRun);
 *  - one language: aiTranslate(), which also reads the bar again, or opens the version again when it
 *    was the one open.
 * A version made this way is marked «AI vừa dịch — chưa kiểm» until it is saved (Ai\AiTranslationRun).
 *
 * An editor whose versions are filled text by text (the form editor, an Ai\AiFillsMissing item) gives
 * readAiBar() the words each version misses: the button then fills what is missing in any version, a half
 * filled one too, says the words it uses, and never becomes «Dịch lại bản X». What AI writes there is on the
 * website at once, so its privacy line asks to read it right after, not before publishing.
 *
 * Synchronous on purpose, not a queued job: one language is one AI call of at most
 * bs-ai.translate.budget seconds, under Octane's 30 s request limit, and the member sees each version
 * as soon as it exists with no polling. A page too long for one call is refused before the call
 * (bs-ai.translate.max_words), charging nothing. Because each call holds a worker, at most
 * bs-ai.translate.concurrent parts of one website and bs-ai.translate.platform across the platform
 * run at once (Shared\Ai\AiGateway): a busy moment is refused in plain words.
 *
 * Every endpoint asks aiAuthorize() first (the editor's own gate: EntryPolicy / ProductPolicy update of
 * the stored item, the module's entitlement for products), takes languages only among the site's enabled
 * ones other than its default, and refuses while the form holds unsaved changes (AI translates the
 * SAVED source). Without the provider's key the button is drawn disabled with the reason and the
 * endpoints refuse. An editor that draws the plan's lock (aiLockable(): the product editor, board 09, and the form editor, board 15)
 * shows «Dịch — đang khóa» while its plan gives no AI words and no paid lot is live, and its endpoints
 * refuse then too. Used by the content editor (Entries\Editor), the product editor (Catalog\Editor) and
 * the form editor (Forms\FormEditor), whose properties (`ulid`, `locale`, `multiLocale`) and hooks below
 * it reads.
 *
 * @phpstan-import-type Result from AiTranslationRun
 * @phpstan-import-type Plan from AiTranslationRun
 */
trait TranslatesWithAi
{
    /**
     * aiWordsOut(), read once a request: who is offered to buy costs a permission read.
     *
     * @var array{may: bool, url: string|null}|null
     */
    private ?array $aiOutFacts = null;

    /**
     * The AI button of the language bar (readAiBar), read with the bar; empty: no button.
     *
     * @var array{label?: string, targets?: list<string>, names?: array<string, string>, why?: string|null, tip?: string, quota?: string|null, quotaTip?: string|null, low?: bool, left?: int|null, busy?: string, privacy?: string, many?: bool, replace?: bool, ask?: array<string, bool|string>, job?: array<string, string>, out?: array{may: bool, url: string|null}|null}
     */
    #[Locked]
    public array $aiBar = [];

    /**
     * The «AI vừa dịch» marks of this item's versions, by language (AiTranslationRun::marks).
     *
     * @var array<string, array{from: string, lines: list<string>}>
     */
    #[Locked]
    public array $aiMarks = [];

    /**
     * The run before any part is sent: the languages still empty among $codes, the words one sends, and
     * how many to send at once (AiTranslationRun::plan); with $replace («Dịch lại bản X», one language),
     * the words of translating that version again and its fingerprint (`version`), which the confirmed
     * run sends back. Charges nothing.
     *
     * @return Plan
     */
    #[Json]
    public function aiTranslatePlan(mixed $codes, mixed $replace = false): array
    {
        $this->aiAuthorize();
        $codes = is_array($codes) ? array_values(array_unique(array_filter($codes, is_string(...)))) : [];
        $replace = $replace === true;
        $why = $codes === [] || ($replace && count($codes) !== 1) ? 'entries.ai.err_language' : null;
        foreach ($codes as $code) {
            $why ??= $this->aiRefusal($code);
        }
        if ($why !== null) {
            return ['ok' => false, 'tone' => 'error', 'message' => Cast::string(__($why)), 'codes' => [], 'words' => 0, 'parts' => 0, 'version' => ''];
        }

        return app(AiTranslationRun::class)->plan($this->aiItem(), app(SiteLocale::class)->default(), $codes, $replace);
    }

    /**
     * One language of a run of several, sent beside the others: the saved source translated into the
     * empty version in $code. Changes nothing of the component (aiTranslateShow() reads the bar after);
     * an error is reported and answered in plain words, since a JSON action would swallow it.
     *
     * @return Result
     */
    #[Json]
    public function aiTranslatePart(mixed $code): array
    {
        $this->aiAuthorize();
        $why = $this->aiRefusal($code);
        if ($why !== null || ! is_string($code)) {
            return self::aiRefused(Cast::string(__($why ?? 'entries.ai.err_language')));
        }
        try {
            return app(AiTranslationRun::class)->run($this->aiItem(), app(SiteLocale::class)->default(), $code);
        } catch (Throwable $e) {
            report($e);

            return self::aiRefused(Cast::string(__('entries.ai.err_failed')));
        }
    }

    /** A part of the run finished: the bar is read again, or the version open is opened again when it was $code. */
    public function aiTranslateShow(mixed $code): void
    {
        $this->aiAuthorize();
        if ($this->ulid === null) {
            return;
        }
        if (is_string($code) && $code === $this->locale && $code !== app(SiteLocale::class)->default()) {
            $this->redirect($this->aiEditUrl($code), navigate: true);

            return;
        }
        $this->aiRefreshBar();
    }

    /**
     * Translate the saved source version into the empty version in $code (a run of one language); with
     * $replace true and the fingerprint of the version the member confirmed «Dịch lại bản X» of
     * ($version, from the plan), also over the text that version holds, while it is still that one.
     * Without both a version that holds text is refused as for a fill.
     *
     * @return Result
     */
    public function aiTranslate(mixed $code, mixed $replace = false, mixed $version = null): array
    {
        $this->aiAuthorize();
        $why = $this->aiRefusal($code);
        if ($why !== null || ! is_string($code)) {
            $message = Cast::string(__($why ?? 'entries.ai.err_language'));
            $this->dispatch('bs-toast', text: $message, icon: 'error', stay: true, close: __('admin.close'));

            return self::aiRefused($message);
        }

        $confirmed = $replace === true && is_string($version) && $version !== '' ? $version : null;
        $result = app(AiTranslationRun::class)->run($this->aiItem(), app(SiteLocale::class)->default(), $code, $confirmed);
        if (! $result['ok']) {
            $this->dispatch('bs-toast', text: $result['message'], icon: 'error', stay: true, close: __('admin.close'));

            return $result;
        }

        if ($confirmed !== null) {
            // «Đã dịch lại bản X…» (board 07/09): the words of a translation over text, not of a fill
            $result['message'] = Cast::string(__($this->aiLockable() ? 'catalog.ai.done_again' : 'entries.ai.done_again', [
                'lang' => LangBar::name($code),
                'words' => number_format($result['words'], 0, ',', '.'),
                'left' => number_format(Cast::int($result['left']), 0, ',', '.'),   // null only in a refused result
            ])).$this->aiAgainNote(true, $this->aiAgainEffect($code));
        }
        $this->dispatch('bs-toast', text: $result['message']);
        if ($code === $this->locale) {
            // the version open was the empty one: it opens again with what was just written
            $this->redirect($this->aiEditUrl($code), navigate: true);
        } else {
            $this->aiRefreshBar();
        }

        return $result;
    }

    /**
     * Why $code cannot be translated into now (a lang key), or null: an item saved, a site in several
     * languages, $code one of its enabled ones other than the default, the item open to changes under the
     * website's plan (aiClosed()), AI on, the plan or a paid lot giving AI
     * words where the editor draws its lock, and no unsaved change.
     */
    private function aiRefusal(mixed $code): ?string
    {
        $languages = app(SiteLocale::class);
        if ($this->ulid === null || ! $this->multiLocale || ! is_string($code)
            || $code === $languages->default() || ! in_array($code, $languages->enabled(), true)) {
            return 'entries.ai.err_language';
        }
        $closed = $this->aiClosed();
        if ($closed !== null) {
            return $closed;
        }
        if (! AiGateway::enabled(AiTask::Translate)) {
            return 'entries.ai.off';
        }
        if ($this->aiLockable() && self::aiNoWords(app(AiWordQuota::class)->state())) {
            return 'catalog.ai.locked';
        }

        return $this->aiUnsaved() ? 'entries.ai.err_unsaved' : null;
    }

    /** @return Result */
    private static function aiRefused(string $message): array
    {
        return ['ok' => false, 'tone' => 'error', 'message' => $message, 'lines' => [], 'words' => 0, 'left' => null];
    }

    /**
     * The button as the bar draws it: its words, the versions it fills, why it is off, and the month's
     * AI words (one query, only while AI is on). Empty for a member who may not edit this item
     * ($mayEdit, asked only while AI is on). Where the editor draws the plan's lock (aiLockable()) and
     * the plan gives no AI words and no paid lot does, `locked` (boards 09 and 15 «Dịch — đang khóa»), with no quota.
     *
     * $missing: the AI words each version still needs, by language, from an editor whose versions are filled
     * text by text (board 15); null for one that fills whole empty versions. `targets` then names every
     * version the button may ever fill from here, whatever each misses now: the plan leaves out the complete
     * ones, so a bar drawn before a save made a text missing still asks for the right versions.
     *
     * @param  Closure(): bool  $mayEdit
     * @param  list<array{code: string, label: string, kind: string, done: int, total: int, href: string, current: bool, source: bool, public: bool, live: bool}>  $items
     * @param  array<string, int>|null  $missing
     * @return array{label?: string, targets?: list<string>, names?: array<string, string>, why?: string|null, tip?: string, quota?: string|null, quotaTip?: string|null, low?: bool, left?: int|null, busy?: string, privacy?: string, many?: bool, replace?: bool, ask?: array<string, bool|string>, job?: array<string, string>, locked?: bool, out?: array{may: bool, url: string|null}|null}
     */
    private function readAiBar(Closure $mayEdit, array $items, ?Model $owner = null, ?array $missing = null): array
    {
        // AI off: the button is drawn disabled with the reason, at no cost (no query); on, it is drawn
        // only for a member who may edit this item, with the month's words read beside it
        $on = AiGateway::enabled(AiTask::Translate);
        if ($items === [] || ($on && ! $mayEdit())) {
            return [];
        }
        $current = null;
        $empty = [];
        $names = [];
        foreach ($items as $item) {
            $names[$item['code']] = $item['label'];
            if ($item['current']) {
                $current = $item;
            }
            if (! $item['source'] && ($missing === null ? $item['kind'] === 'empty' : ($missing[$item['code']] ?? 0) > 0)) {
                $empty[] = $item['code'];
            }
        }
        if ($current === null) {
            return [];
        }

        if ($current['source']) {
            $targets = $empty;
            $label = Cast::string(__('entries.ai.to_many', ['count' => count($items) - 1]));
            if ($targets !== []) {
                $label = Cast::string(__('entries.ai.to_many', ['count' => count($targets)]));
            }
        } else {
            // an empty version is filled; one that holds text is translated again once confirmed
            $targets = [$current['code']];
            $label = Cast::string(__($missing !== null || $current['kind'] === 'empty' ? 'entries.ai.to_one' : 'entries.ai.again_one', ['lang' => $current['label']]));
        }
        $replace = $missing === null && ! $current['source'] && $current['kind'] !== 'empty';
        $cost = 0;
        if ($missing !== null) {
            $cost = array_sum($current['source'] ? array_intersect_key($missing, array_flip($empty)) : [$missing[$current['code']] ?? 0]);
            $targets = $current['source'] ? array_values(array_diff(array_column($items, 'code'), [$current['code']])) : $targets;
        }
        $effect = $replace ? $this->aiAgainEffect($current['code'], $owner) : '';
        $note = $replace ? $this->aiAgainNote(false, $effect) : '';

        $why = null;
        $quota = null;
        $quotaTip = null;
        $low = false;
        $locked = false;
        $state = null;
        $out = null;
        if (! $on) {
            $why = Cast::string(__('entries.ai.off'));
        } else {
            $state = app(AiWordQuota::class)->state();
            $locked = $this->aiLockable() && self::aiNoWords($state);
        }
        if ($locked) {
            $why = Cast::string(__('catalog.ai.lock_tip'));
        } elseif ($state !== null) {
            ['quota' => $quota, 'quotaTip' => $quotaTip, 'low' => $low] = self::aiQuotaWords($state);
            if ($state['left'] <= 0) {
                $out = $this->aiWordsOut();
                $why = $this->aiOutWords($out['may']);
            }
        }
        if ($why === null && $targets === []) {
            $why = Cast::string(__('entries.ai.none_empty'));
        }
        $left = $state['left'] ?? 0;
        if ($why === null && $missing !== null && ($cost === 0 || $cost > $left)) {
            $why = Cast::string($cost === 0 ? __('form_builder.ai.none') : __('form_builder.ai.short', self::aiCostWords($cost, $left)));
        }
        $source = LangBar::name(app(SiteLocale::class)->default());
        $tip = $replace
            ? 'entries.ai.tip_again'
            : ($this->aiLockable() ? 'catalog.ai.tip' : 'entries.ai.tip');

        return [
            'label' => $label,
            'targets' => $targets,
            'names' => $names,
            'why' => $why,
            'tip' => Cast::string($missing !== null
                ? __('form_builder.ai.tip', self::aiCostWords($cost, max(0, $left - $cost)))
                : __($tip, ['source' => $source, 'lang' => $current['label']])),
            'quota' => $quota,
            'quotaTip' => $quotaTip,
            'low' => $low,
            // the month's words whenever they were read (locked too), so the editor never reads them twice
            'left' => $state['left'] ?? null,
            'busy' => Cast::string(__($replace ? 'entries.ai.busy_again' : 'entries.ai.busy')),
            'privacy' => Cast::string(__($missing !== null ? 'form_builder.ai.privacy' : 'entries.ai.privacy')),
            // on the source version a run fills every empty version, one part per language, side by side
            'many' => $current['source'],
            // «Dịch lại bản X»: asked first (the editor's confirmation), `:words` filled in from the plan
            'replace' => $replace,
            'ask' => $replace ? [
                'title' => Cast::string(__('entries.ai.again_title', ['lang' => $current['label']])),
                'text' => Cast::string(__('entries.ai.again_text', ['lang' => $current['label'], 'source' => $source])),
                // the line under it (board 09: a product's draft; board 07: a change waiting for approval, or visitors seeing it at once)
                'note' => $note,
                // drawn beside the line when the editor's confirmation carries it on its own line (board 07)
                'noteIcon' => $note === '' ? '' : $this->aiAgainNoteIcon($effect),
                // board 09: the shared `.sx-ud` dialog; board 07: the editor's confirmation
                'panel' => $this->aiLockable(),
                'ok' => Cast::string(__('entries.ai.again_ok')),
                'cancel' => Cast::string(__('admin.cancel')),
            ] : [],
            // the words of the run's job card and toasts (board 07), filled in by the browser
            'job' => array_map(static fn (string $key): string => Cast::string(__($key)), [
                'unitMany' => 'entries.ai.job_unit_many',
                'unitOne' => 'entries.ai.job_unit_one',
                'note' => $replace ? 'entries.ai.job_note_again' : 'entries.ai.job_note',
                'cancel' => 'admin.cancel',
                'startMany' => 'entries.ai.start_many',
                'startOne' => 'entries.ai.start_one',
                'cancelSome' => 'entries.ai.cancel_some',
                'cancelNone' => 'entries.ai.cancel_none',
                'doneMany' => 'entries.ai.done_many',
                'failed' => 'entries.ai.err_failed',
            ]),
            'locked' => $locked,
            // no word left: what the line under the bar says, and where its link leads
            'out' => $out,
        ];
    }

    /** @return array{words: string, left: string} */
    private static function aiCostWords(int $cost, int $left): array
    {
        return ['words' => number_format($cost, 0, ',', '.'), 'left' => number_format($left, 0, ',', '.')];
    }

    /**
     * The plan has no AI assistant and no paid lot stands in for it: a customer who bought words uses them.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     */
    private static function aiNoWords(array $state): bool
    {
        return AiWordQuota::none($state);
    }

    /**
     * The month's words as the bar says them: the chip, its tooltip, and whether few are left. The
     * tooltip's «đã dùng» is what the month's allowance paid, beside the allowance; the paid words left
     * stand on their own while there are some. The chip counts both.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     * @return array{quota: string, quotaTip: string, low: bool}
     */
    private static function aiQuotaWords(array $state): array
    {
        return AiWordQuota::labels($state);
    }

    /**
     * Another AI job of this editor just read the month's words: a bar that shows them says the same.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     */
    private function aiQuotaShown(array $state): void
    {
        if (($this->aiBar['quota'] ?? null) === null) {
            return;
        }
        $out = $state['left'] <= 0 ? $this->aiWordsOut() : null;
        if ($out === null && ($this->aiBar['out'] ?? null) !== null) {
            // words again: the button may run once more, or has another reason not to
            $this->aiRefreshBar();

            return;
        }
        $this->aiBar = ['left' => $state['left'], 'out' => $out, ...self::aiQuotaWords($state)] + $this->aiBar;
        if ($out !== null) {
            $this->aiBar['why'] = $this->aiOutWords($out['may']);
        }
    }

    /**
     * No word left: whether this member may buy more, and the page that sells them, which a buyer without
     * `settings.manage` cannot open.
     *
     * @return array{may: bool, url: string|null}
     */
    private function aiWordsOut(): array
    {
        if ($this->aiOutFacts === null) {
            $may = AiWordsShort::mayBuy();
            $this->aiOutFacts = ['may' => $may, 'url' => $may && Gate::allows('settings.manage') ? route('admin.settings.plan-usage').'#pu-words' : null];
        }

        return $this->aiOutFacts;
    }

    /** No word left, as the bar's line and its button say it; an editor whose board has its own sentence says that one. */
    private function aiOutWords(bool $may): string
    {
        return AiWordsShort::out($may);
    }

    /**
     * What the version in $code becomes when this member translates it again: `pending` a change waiting for
     * approval, `live` on the website at once, `draft` a product's draft; '' none of these (not on the website).
     *
     * @return 'pending'|'live'|'draft'|''
     */
    abstract private function aiAgainEffect(string $code, ?Model $item = null): string;

    /**
     * The extra line of «Dịch lại bản X» for that effect. In the confirmation it stands alone; after the
     * run it follows the done notice (a leading space).
     */
    abstract private function aiAgainNote(bool $done, string $effect): string;

    /** The icon beside that line in the editor's confirmation; empty where the line is drawn another way. */
    abstract private function aiAgainNoteIcon(string $effect): string;

    /** The editor's gate of a change to the stored item (403 / 404 otherwise). */
    abstract private function aiAuthorize(): void;

    /** Why the website's plan takes no change to this item (a lang key), so no AI word is spent on it; null when it does. */
    abstract private function aiClosed(): ?string;

    /** The stored item the editor shows, as the AI run fills it. */
    abstract private function aiItem(): AiTranslatable;

    /** Whether the form holds changes not saved yet. */
    abstract private function aiUnsaved(): bool;

    /** The editor's address of the item's version in $code. */
    abstract private function aiEditUrl(string $code): string;

    /** Read the language bar (and the AI button) again after a version was written. */
    abstract private function aiRefreshBar(): void;

    /** Whether the editor draws the plan's lock while its plan gives no AI words and no paid lot is live (boards 09 and 15). */
    abstract private function aiLockable(): bool;
}
