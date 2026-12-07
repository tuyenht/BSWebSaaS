<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Entries\EntryAiTranslation;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Livewire\Attributes\Json;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * «Dịch sang N ngôn ngữ» and «Dịch bản X» on the content editor's language bar (board 07), with the
 * month's AI words beside them («Còn N từ AI»).
 *
 * On the source version (the site's default language) the button names every EMPTY version; on an
 * empty version it names that one. The browser first asks aiTranslatePlan() for the whole run (the
 * languages still empty, the words one language sends, how many to send at once; refused in plain
 * words when the month's words cannot cover them all), then shows the job card of board 07 («Dịch sang
 * N ngôn ngữ · Xong X/Y ngôn ngữ · ~N từ AI», with «Hủy») and sends one PART per language:
 *  - several languages: aiTranslatePart() for up to `parts` languages at once (a JSON action: it runs
 *    beside the others and changes nothing of the component), and after each finished one
 *    aiTranslateShow() reads the bar again, so a version shows up as soon as it exists. «Hủy» sends no
 *    further part: what finished stays, and only what finished is charged (EntryAiTranslation);
 *  - one language: aiTranslate(), which also reads the bar again, or opens the version again when it
 *    was the one open.
 * A version made this way is a draft («AI vừa dịch — chưa kiểm», EntryAiTranslation).
 *
 * Synchronous on purpose, not a queued job: one language is one AI call of at most
 * bs-ai.translate.budget seconds, under Octane's 30 s request limit, and the member sees each version
 * as soon as it exists with no polling. A page too long for one call is refused before the call
 * (bs-ai.translate.max_words), charging nothing. Because each call holds a worker, at most
 * bs-ai.translate.concurrent parts of one website and bs-ai.translate.platform across the platform
 * run at once (Shared\Ai\AiGateway): a busy moment is refused in plain words.
 *
 * Every endpoint asks authorizeEditing() first (EntryPolicy update of this entry), takes languages only
 * among the site's enabled ones other than its default, and refuses while the form holds unsaved
 * changes (AI translates the SAVED source). Without the provider's key the button is drawn disabled
 * with the reason and the endpoints refuse. Used by the content editor only (Entries\Editor), whose
 * properties and private methods it reads.
 *
 * @phpstan-import-type Result from EntryAiTranslation
 * @phpstan-import-type Plan from EntryAiTranslation
 */
trait TranslatesWithAi
{
    /**
     * The AI button of the language bar (readAiBar), read with the bar; empty: no button.
     *
     * @var array{label?: string, targets?: list<string>, names?: array<string, string>, why?: string|null, tip?: string, quota?: string|null, quotaTip?: string|null, low?: bool, busy?: string, privacy?: string, many?: bool, job?: array<string, string>}
     */
    #[Locked]
    public array $aiBar = [];

    /**
     * The «AI vừa dịch» marks of this entry's versions, by language (EntryAiTranslation::marks).
     *
     * @var array<string, array{from: string, lines: list<string>}>
     */
    #[Locked]
    public array $aiMarks = [];

    /**
     * The run before any part is sent: the languages still empty among $codes, the words one sends, and
     * how many to send at once (EntryAiTranslation::plan). Charges nothing.
     *
     * @return Plan
     */
    #[Json]
    public function aiTranslatePlan(mixed $codes): array
    {
        $this->authorizeEditing();
        $codes = is_array($codes) ? array_values(array_unique(array_filter($codes, is_string(...)))) : [];
        $why = $codes === [] ? 'entries.ai.err_language' : null;
        foreach ($codes as $code) {
            $why ??= $this->aiRefusal($code);
        }
        if ($why !== null) {
            return ['ok' => false, 'tone' => 'error', 'message' => Cast::string(__($why)), 'codes' => [], 'words' => 0, 'parts' => 0];
        }

        return app(EntryAiTranslation::class)->plan($this->resolveOrFail(Cast::string($this->ulid)), app(SiteLocale::class)->default(), $codes);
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
        $this->authorizeEditing();
        $why = $this->aiRefusal($code);
        if ($why !== null || ! is_string($code)) {
            return self::aiRefused(Cast::string(__($why ?? 'entries.ai.err_language')));
        }
        try {
            return app(EntryAiTranslation::class)->run($this->resolveOrFail(Cast::string($this->ulid)), app(SiteLocale::class)->default(), $code);
        } catch (Throwable $e) {
            report($e);

            return self::aiRefused(Cast::string(__('entries.ai.err_failed')));
        }
    }

    /** A part of the run finished: the bar is read again, or the version open is opened again when it was $code. */
    public function aiTranslateShow(mixed $code): void
    {
        $this->authorizeEditing();
        if ($this->ulid === null) {
            return;
        }
        $entry = $this->resolveOrFail($this->ulid);
        if (is_string($code) && $code === $this->locale && $code !== app(SiteLocale::class)->default()) {
            $this->redirect(route('admin.entries.edit', ['ulid' => $entry->ulid, 'locale' => $code]), navigate: true);

            return;
        }
        $this->readLangBar($entry);
    }

    /**
     * Translate the saved source version into the empty version in $code (a run of one language).
     *
     * @return Result
     */
    public function aiTranslate(mixed $code): array
    {
        $this->authorizeEditing();
        $why = $this->aiRefusal($code);
        if ($why !== null || ! is_string($code)) {
            $message = Cast::string(__($why ?? 'entries.ai.err_language'));
            $this->dispatch('bs-toast', text: $message, icon: 'error', stay: true);

            return self::aiRefused($message);
        }

        $entry = $this->resolveOrFail(Cast::string($this->ulid));
        $result = app(EntryAiTranslation::class)->run($entry, app(SiteLocale::class)->default(), $code);
        if (! $result['ok']) {
            $this->dispatch('bs-toast', text: $result['message'], icon: 'error', stay: true);

            return $result;
        }

        $this->dispatch('bs-toast', text: $result['message']);
        if ($code === $this->locale) {
            // the version open was the empty one: it opens again with what was just written
            $this->redirect(route('admin.entries.edit', ['ulid' => $entry->ulid, 'locale' => $code]), navigate: true);
        } else {
            $this->readLangBar($entry);
        }

        return $result;
    }

    /**
     * Why $code cannot be translated into now (a lang key), or null: an entry saved, a site in several
     * languages, $code one of its enabled ones other than the default, AI on, and no unsaved change.
     */
    private function aiRefusal(mixed $code): ?string
    {
        $languages = app(SiteLocale::class);
        if ($this->ulid === null || ! $this->multiLocale || ! is_string($code)
            || $code === $languages->default() || ! in_array($code, $languages->enabled(), true)) {
            return 'entries.ai.err_language';
        }
        if (! AiGateway::enabled(AiTask::Translate)) {
            return 'entries.ai.off';
        }
        $this->blocksChanged = $this->blocksHash() !== ($this->saved['blocks'] ?? '') ? 1 : 0;

        return $this->changeCount() > 0 ? 'entries.ai.err_unsaved' : null;
    }

    /** @return Result */
    private static function aiRefused(string $message): array
    {
        return ['ok' => false, 'tone' => 'error', 'message' => $message, 'lines' => [], 'words' => 0, 'left' => null];
    }

    /**
     * The button as the bar draws it: its words, the versions it fills, why it is off, and the month's
     * AI words (one query, only while AI is on). Empty for a member who may not edit this entry.
     *
     * @param  list<array{code: string, label: string, kind: string, done: int, total: int, href: string, current: bool, source: bool, public: bool, live: bool}>  $items
     * @return array{label?: string, targets?: list<string>, names?: array<string, string>, why?: string|null, tip?: string, quota?: string|null, quotaTip?: string|null, low?: bool, busy?: string, privacy?: string, many?: bool, job?: array<string, string>}
     */
    private function readAiBar(Entry $entry, array $items): array
    {
        // AI off: the button is drawn disabled with the reason, at no cost (no query); on, it is drawn
        // only for a member who may edit this entry, with the month's words read beside it
        $on = AiGateway::enabled(AiTask::Translate);
        if ($items === [] || ($on && ! $this->user()->can('update', $entry))) {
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
            if (! $item['source'] && $item['kind'] === 'empty') {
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
            $targets = $current['kind'] === 'empty' ? [$current['code']] : [];
            $label = Cast::string(__('entries.ai.to_one', ['lang' => $current['label']]));
        }

        $why = null;
        $quota = null;
        $quotaTip = null;
        $low = false;
        if (! $on) {
            $why = Cast::string(__('entries.ai.off'));
        } else {
            $state = app(AiWordQuota::class)->state();
            $quota = Cast::string(__($state['left'] > 0 ? 'entries.ai.quota' : 'entries.ai.quota_out', ['left' => number_format($state['left'], 0, ',', '.')]));
            $quotaTip = Cast::string(__('entries.ai.quota_tip', [
                'limit' => number_format($state['limit'], 0, ',', '.'),
                'used' => number_format($state['used'], 0, ',', '.'),
                'left' => number_format($state['left'], 0, ',', '.'),
            ]));
            $low = $state['left'] <= 0 || $state['limit'] >= $state['left'] * 5;
            if ($state['left'] <= 0) {
                $why = Cast::string(__('entries.ai.err_out'));
            }
        }
        if ($why === null && $targets === []) {
            $why = Cast::string(__($current['source'] ? 'entries.ai.none_empty' : 'entries.ai.filled_here', ['lang' => $current['label']]));
        }

        return [
            'label' => $label,
            'targets' => $targets,
            'names' => $names,
            'why' => $why,
            'tip' => Cast::string(__('entries.ai.tip', ['source' => LangBar::name(app(SiteLocale::class)->default())])),
            'quota' => $quota,
            'quotaTip' => $quotaTip,
            'low' => $low,
            'busy' => Cast::string(__('entries.ai.busy')),
            'privacy' => Cast::string(__('entries.ai.privacy')),
            // on the source version a run fills every empty version, one part per language, side by side
            'many' => $current['source'],
            // the words of the run's job card and toasts (board 07), filled in by the browser
            'job' => array_map(static fn (string $key): string => Cast::string(__($key)), [
                'unitMany' => 'entries.ai.job_unit_many',
                'unitOne' => 'entries.ai.job_unit_one',
                'note' => 'entries.ai.job_note',
                'cancel' => 'admin.cancel',
                'startMany' => 'entries.ai.start_many',
                'startOne' => 'entries.ai.start_one',
                'cancelSome' => 'entries.ai.cancel_some',
                'cancelNone' => 'entries.ai.cancel_none',
                'doneMany' => 'entries.ai.done_many',
                'failed' => 'entries.ai.err_failed',
            ]),
        ];
    }
}
