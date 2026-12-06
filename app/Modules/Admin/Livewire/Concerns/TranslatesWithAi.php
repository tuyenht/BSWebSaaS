<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Entries\EntryAiTranslation;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Livewire\Attributes\Locked;

/**
 * «Dịch sang N ngôn ngữ» and «Dịch bản X» on the content editor's language bar (board 07), with the
 * month's AI words beside them («Còn N từ AI»).
 *
 * On the source version (the site's default language) the button names every EMPTY version; on an
 * empty version it names that one. The browser asks aiTranslate() for one language at a time (each
 * a request of its own, bounded by the AI call's time limit: config bs-ai.translate) and shows
 * «Đang dịch… 2/3 — bản X» meanwhile; each answer is a toast and the bar read again. A version made
 * this way is a draft («AI vừa dịch — chưa kiểm», EntryAiTranslation); the one open is reloaded.
 *
 * Synchronous on purpose, not a queued job: one language is one AI call of at most
 * bs-ai.translate.budget seconds, under Octane's 30 s request limit, and the member sees each version
 * as soon as it exists with no polling. A page too long for one call is refused before the call
 * (bs-ai.translate.max_words), charging nothing. Because each call holds a worker, at most
 * bs-ai.translate.concurrent run at once across the platform and one per website: a busy moment is
 * refused in plain words (EntryAiTranslation).
 *
 * aiTranslate() asks authorizeEditing() first (EntryPolicy update of this entry), takes the language
 * only as one of the site's enabled ones other than its default, and refuses while the form holds
 * unsaved changes (AI translates the SAVED source). Without the provider's key the button is drawn
 * disabled with the reason and the endpoint refuses. Used by the content editor only
 * (Entries\Editor), whose properties and private methods it reads.
 */
trait TranslatesWithAi
{
    /**
     * The AI button of the language bar (readAiBar), read with the bar; empty: no button.
     *
     * @var array{label?: string, targets?: list<string>, names?: array<string, string>, why?: string|null, tip?: string, quota?: string|null, quotaTip?: string|null, low?: bool, busy?: string, privacy?: string}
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
     * Translate the saved source version into the empty version in $code.
     *
     * @return array{ok: bool, tone: string, message: string, lines: list<string>}
     */
    public function aiTranslate(mixed $code): array
    {
        $this->authorizeEditing();
        $refuse = function (string $key): array {
            $message = Cast::string(__($key));
            $this->dispatch('bs-toast', text: $message, icon: 'error', stay: true);

            return ['ok' => false, 'tone' => 'error', 'message' => $message, 'lines' => []];
        };

        $languages = app(SiteLocale::class);
        $default = $languages->default();
        if ($this->ulid === null || ! $this->multiLocale || ! is_string($code)
            || $code === $default || ! in_array($code, $languages->enabled(), true)) {
            return $refuse('entries.ai.err_language');
        }
        if (! AnthropicTextTranslator::configured()) {
            return $refuse('entries.ai.off');
        }
        $this->blocksChanged = $this->blocksHash() !== ($this->saved['blocks'] ?? '') ? 1 : 0;
        if ($this->changeCount() > 0) {
            return $refuse('entries.ai.err_unsaved');
        }

        $entry = $this->resolveOrFail($this->ulid);
        $result = app(EntryAiTranslation::class)->run($entry, $default, $code);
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
     * The button as the bar draws it: its words, the versions it fills, why it is off, and the month's
     * AI words (one query, only while AI is on). Empty for a member who may not edit this entry.
     *
     * @param  list<array{code: string, label: string, kind: string, done: int, total: int, href: string, current: bool, source: bool, public: bool, live: bool}>  $items
     * @return array{label?: string, targets?: list<string>, names?: array<string, string>, why?: string|null, tip?: string, quota?: string|null, quotaTip?: string|null, low?: bool, busy?: string, privacy?: string}
     */
    private function readAiBar(Entry $entry, array $items): array
    {
        // AI off: the button is drawn disabled with the reason, at no cost (no query); on, it is drawn
        // only for a member who may edit this entry, with the month's words read beside it
        $on = AnthropicTextTranslator::configured();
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
        ];
    }
}
