<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Admin\Support\Locales;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Support\Cast;
use Closure;
use Livewire\Attributes\Locked;

/**
 * «Gợi ý tiêu đề & mô tả» on the editor's Google card (board 07): the AI reads what the form holds now,
 * saved or not, and gives one title and description for the language open, shown as a preview
 * ($seoProposal). Only «Dùng gợi ý này» puts them in the form's two fields (not saved), with «Hoàn tác»
 * when that replaced something; «Gợi ý khác» asks again (a new charge), «Bỏ qua» drops the preview. The
 * preview belongs to one language: another one is another page load, which starts without it.
 *
 * Every endpoint asks seoAuthorize() first (the save path's gate: `update` of the stored entry, `create`
 * for one not saved yet) and takes no argument: the pair accepted is always the one the server kept, never
 * one the browser sends. Asking and accepting are refused while the entry takes no edit (seoLocked()).
 * Used beside TranslatesWithAi, whose reading of the month's words it shares.
 */
trait SuggestsSeoPair
{
    /**
     * The pair the AI suggested, not in the form yet.
     *
     * @var array{locale: string, title: string, description: string}|null
     */
    #[Locked]
    public ?array $seoProposal = null;

    /**
     * What the two fields held before «Dùng gợi ý này».
     *
     * @var array{locale: string, title: string, description: string}|null
     */
    #[Locked]
    public ?array $seoUndo = null;

    /** The AI was asked and gave no usable pair (the red box with «Thử lại»). */
    #[Locked]
    public bool $seoAiFailed = false;

    /** The AI words left this month, as last read; null: not read (AI off, or before the first draw). */
    #[Locked]
    public ?int $seoAiLeft = null;

    /** The tooltip of those words, as the language bar says it (TranslatesWithAi::aiQuotaWords), read with them. */
    #[Locked]
    public ?string $seoAiQuotaTip = null;

    /**
     * What the button says of the month's words, read by the browser beside what is typed, and whether the
     * form holds no text the AI would read (`blank`, seoBlank()) as the server last drew it.
     *
     * @var array{off: string|null, short: string|null, shortTip: string, fill: string, again: string, quota: string|null, quotaTip: string|null, blank: bool, out: array{may: bool, url: string|null}|null}
     */
    #[Locked]
    public array $seoAi = ['off' => null, 'short' => null, 'shortTip' => '', 'fill' => '', 'again' => '', 'quota' => null, 'quotaTip' => null, 'blank' => false, 'out' => null];

    /** «Gợi ý tiêu đề & mô tả», «Gợi ý khác», «Thử lại». */
    public function suggestSeo(): void
    {
        $answer = $this->seoAsk();
        if (! $answer['failed']) {
            $this->seoSay($answer['said'], error: ! $answer['ok']);
        }
    }

    /**
     * Ask the AI for a pair and keep it as the preview. ok: there is a new one, charged; failed: the AI was asked and
     * gave none; said: the sentence for the person. A refusal before the call leaves a preview already there.
     * $given and $keep: AiSeoRun::run.
     *
     * @param  (Closure(): bool)|null  $given
     * @param  (Closure(SeoPair, int): void)|null  $keep
     * @return array{ok: bool, failed: bool, said: string}
     */
    private function seoAsk(?Closure $given = null, ?Closure $keep = null): array
    {
        $this->seoAuthorize();
        $locked = $this->seoLocked();
        if ($locked !== null) {
            return ['ok' => false, 'failed' => false, 'said' => $locked];
        }
        $result = app(AiSeoRun::class)->run($this->seoSource(), $this->locale, $this->seoJob(), $this->seoNoContent(), $given, $keep);
        if ($result['state'] !== null) {
            $this->seoWordsRead($result['state']);
            $this->aiQuotaShown($result['state']);
        }
        if ($result['pair'] === null && ! $result['failed']) {
            // refused before the call: a preview already paid for stays
            $this->seoAiFailed = false;

            return ['ok' => false, 'failed' => false, 'said' => $result['message']];
        }
        $this->seoAiFailed = $result['failed'];
        $this->seoProposal = $result['pair'] === null ? null
            : ['locale' => $this->locale, 'title' => $result['pair']->title, 'description' => $result['pair']->description];

        return ['ok' => $result['pair'] !== null, 'failed' => $result['failed'], 'said' => $result['message']];
    }

    /** «Dùng gợi ý này»: the preview into the two fields, not saved. Nothing without a preview. */
    public function acceptSeo(): void
    {
        $why = $this->seoUse();
        if ($why !== null && $why !== '') {
            $this->seoSay($why, error: true);
        }
    }

    /** The preview into the two fields. Null: done; else why not, '' when there is no preview. */
    private function seoUse(): ?string
    {
        $this->seoAuthorize();
        $proposal = $this->seoProposal;
        if ($proposal === null || $proposal['locale'] !== $this->locale) {
            $this->seoProposal = null;

            return '';
        }
        $locked = $this->seoLocked();
        if ($locked !== null) {
            return $locked;
        }
        $this->seoUndo = trim($this->seoTitle.$this->seoDescription) === '' ? null
            : ['locale' => $this->locale, 'title' => $this->seoTitle, 'description' => $this->seoDescription];
        $this->seoPut($proposal);
        $this->seoProposal = null;
        $this->seoSay(Cast::string(__('entries.seo_ai.filled', ['lang' => Locales::label($this->locale)])));

        return null;
    }

    /** «Hoàn tác bản AI»: what the two fields held before. */
    public function undoSeo(): void
    {
        $this->seoAuthorize();
        $undo = $this->seoUndo;
        $this->seoUndo = null;
        if ($undo === null || $undo['locale'] !== $this->locale) {
            return;
        }
        $this->seoPut($undo);
        $this->seoSay(Cast::string(__('entries.seo_ai.undone')));
    }

    /** «Bỏ qua». */
    public function dropSeo(): void
    {
        $this->seoAuthorize();
        $this->seoProposal = null;
    }

    /** @param  array{locale: string, title: string, description: string}  $pair */
    private function seoPut(array $pair): void
    {
        $this->seoTitle = $pair['title'];
        $this->seoDescription = $pair['description'];
        $this->resetErrorBag(['seoTitle', 'seoDescription']);
    }

    private function seoSay(string $text, bool $error = false): void
    {
        $error ? $this->dispatch('bs-toast', text: $text, icon: 'error', stay: true, close: __('admin.close')) : $this->dispatch('bs-toast', text: $text);
    }

    /**
     * Before each draw: the month's words for the button, as the language bar read them, else (one
     * language, an entry not saved yet) read here once and kept, and whether the form holds no text yet.
     * AI off: no query.
     */
    private function readSeoAi(): void
    {
        $words = ['doc' => $this->docNoun()];
        $blank = $this->seoBlank();
        $on = AiGateway::enabled(AiTask::SeoPair);
        if (! $on) {
            $this->seoAi = ['off' => Cast::string(__('entries.seo_ai.off')), 'short' => null, 'shortTip' => '', 'fill' => '', 'again' => '', 'quota' => null, 'quotaTip' => null, 'blank' => $blank, 'out' => null];

            return;
        }
        if ($this->seoAiLeft === null) {
            $this->seoWordsRead(app(AiWordQuota::class)->state());
        }
        $left = (int) $this->seoAiLeft;
        $units = AiSeoRun::units();
        $short = $left < $units ? AiSeoRun::short($left) : null;
        // no word at all: the line that says so takes the place of the reason under the button, and its tip says the same
        $out = $left <= 0 ? $this->aiWordsOut() : null;
        $tip = Cast::string(__('entries.seo_ai.tip', ['need' => AiSeoRun::number($units), 'left' => AiSeoRun::number(max(0, $left - $units))]));
        $this->seoAi = [
            'off' => null,
            'short' => $short,
            'shortTip' => match (true) {
                $short === null => '',
                $out !== null => AiWordsShort::out($out['may']),
                default => $short.' '.Cast::string(__('entries.seo_ai.buy')),
            },
            'fill' => $tip.' '.Cast::string(__('entries.seo_ai.tip_fill', $words)),
            'again' => $tip.' '.Cast::string(__('entries.seo_ai.tip_again')),
            'quota' => Cast::string(__('entries.ai.quota', ['left' => AiSeoRun::number($left)])),
            'quotaTip' => $this->seoAiQuotaTip,
            'blank' => $blank,
            'out' => $out,
        ];
    }

    /** @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state */
    private function seoWordsRead(array $state): void
    {
        $this->seoAiLeft = $state['left'];
        $this->seoAiQuotaTip = self::aiQuotaWords($state)['quotaTip'];
    }

    private function seoNoContent(): string
    {
        return Cast::string(__('entries.seo_ai.no_body', ['doc' => $this->docNoun()]));
    }

    /**
     * TranslatesWithAi::aiWordsOut, shared so that the card and the language bar ask once.
     *
     * @return array{may: bool, url: string|null}
     */
    abstract private function aiWordsOut(): array;

    /** The editor's gate of a change to the item (403 / 404 otherwise). */
    abstract private function seoAuthorize(): void;

    /** Why the stored item takes no edit now, in plain words, or null. */
    abstract private function seoLocked(): ?string;

    /** The form's text now. */
    abstract private function seoSource(): SeoSource;

    /** Whether the form holds no text the AI would read, so that suggestSeo() would refuse it (no query). */
    abstract private function seoBlank(): bool;

    /** One piece of work: this item in this language (AiGateway::acquire). */
    abstract private function seoJob(): string;
}
