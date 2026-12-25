<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The kind «Chỉ tiêu đề & mô tả SEO» of the writing panel (AiPostWriter): the editor's own suggestion for Google
 * (SuggestsSeoPair), asked for and used from the panel. One suggestion for both places: its run, its price, its
 * preview ($seoProposal), its guards and its undo are those of the Google card, and what the panel shows is what
 * the card shows.
 *
 * Both endpoints answer with a sentence for the panel, which stands over the card. What the browser sends is a mark
 * of what the person was shown, never a text.
 */
trait SuggestsSeoInWriter
{
    /** How long a suggestion is kept for the press whose answer never came. */
    private const int SEO_KEPT_SECONDS = 3600;

    /**
     * «Gợi ý tiêu đề & mô tả SEO» and «Gợi ý khác» in the panel. $at: the mark of the suggestion shown at the press
     * (null: none). When there is another one now, an earlier press was answered already: it is shown, and no word
     * is spent again. $press: the press's own name, which the browser keeps until it hears of a suggestion: when one
     * was made and charged for that press already and its answer was lost, that one is shown, and no word is spent.
     *
     * @return array{ok: bool, said: string}
     */
    public function suggestSeoInWriter(mixed $at = null, mixed $press = null): array
    {
        $this->seoAuthorize();
        if ($at !== $this->seoPairMark()) {
            return ['ok' => $this->seoProposal !== null, 'said' => ''];
        }
        $key = $this->seoPressKey($press);
        $kept = $key === null ? null : self::seoKept($key, $at);
        if ($kept !== null) {
            return $this->seoShowKept($kept);
        }
        // the first press may still be at work: its suggestion is looked for once more when no other run holds the job
        $answer = $key === null ? $this->seoAsk() : $this->seoAsk(
            static function () use ($key, $at, &$kept): bool {
                return ($kept = self::seoKept($key, $at)) !== null;
            },
            static fn (SeoPair $pair, int $words) => self::seoKeep($key, $at, $pair, $words),
        );
        if ($kept !== null) {
            return $this->seoShowKept($kept);
        }
        if ($answer['ok']) {
            $this->seoSay($answer['said']);
        }

        return ['ok' => $answer['ok'], 'said' => $answer['ok'] ? '' : $answer['said']];
    }

    /**
     * «Dùng gợi ý này» in the panel. $saw: the mark of the two fields as the panel knew them. Fields that hold
     * something else since stay as they are, and the suggestion too.
     *
     * @return array{ok: bool, said: string}
     */
    public function acceptSeoInWriter(mixed $saw = null): array
    {
        $this->seoAuthorize();
        if ($this->seoProposal !== null && ! in_array($this->seoFieldsMark(), ['', $saw], true)) {
            return ['ok' => false, 'said' => Cast::string(__('entries.write_ai.seo_kept'))];
        }
        $why = $this->seoUse();

        return ['ok' => $why === null, 'said' => $why ?? ''];
    }

    /**
     * What the panel is handed. why: the sentence the suggestion is off with, whatever words are left (the panel
     * reads those itself); pair: the suggestion that waits, at: its mark; saw: the mark of the two fields, '' when
     * both are empty. No query.
     *
     * @return array{why: string|null, pair: array{title: string, description: string}|null, at: string|null, saw: string}
     */
    private function writerSeo(): array
    {
        $pair = $this->seoProposal;

        return [
            'why' => match (true) {
                $this->seoAi['off'] !== null => $this->seoAi['off'],
                $this->seoAi['blank'] => $this->seoNoContent(),
                trim($this->title) === '' => Cast::string(__('entries.seo_ai.err_title')),
                default => null,
            },
            'pair' => $pair === null ? null : ['title' => $pair['title'], 'description' => $pair['description']],
            'at' => $this->seoPairMark(),
            'saw' => $this->seoFieldsMark(),
        ];
    }

    /**
     * Where the suggestion of one press is kept: for this person, website, language and title only; a text renamed since
     * may be about something else, and asks anew. One whose body alone changed is shown what was paid for: the person
     * reads it before using it, and may ask for another. Null: a press with no name.
     */
    private function seoPressKey(mixed $press): ?string
    {
        return is_string($press) && $press !== ''
            ? implode(':', ['admin:writer-seo', app(CurrentSite::class)->id(), $this->user()->id, $this->locale, hash('sha256', $press."\n".trim($this->title))])
            : null;
    }

    /**
     * The suggestion kept for a press. None when another one stands there now than at that press: it was asked for in
     * the Google card since, and is not replaced unseen.
     *
     * @return array<array-key, mixed>|null
     */
    private static function seoKept(string $key, mixed $at): ?array
    {
        $kept = Cache::get($key);

        return is_array($kept) && ($at === null || $at === ($kept['at'] ?? null)) ? $kept : null;
    }

    /** Keep a suggestion under its press, with the mark of the one that stood there; best effort. */
    private static function seoKeep(string $key, mixed $at, SeoPair $pair, int $words): void
    {
        try {
            Cache::put($key, ['title' => $pair->title, 'description' => $pair->description, 'words' => $words, 'at' => $at], self::SEO_KEPT_SECONDS);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Show a kept suggestion as its own answer would have, with the words left as they are now. A post that takes no
     * edit any more is refused, as it is for a new one.
     *
     * @param  array<array-key, mixed>  $kept
     * @return array{ok: bool, said: string}
     */
    private function seoShowKept(array $kept): array
    {
        $locked = $this->seoLocked();
        if ($locked !== null) {
            return ['ok' => false, 'said' => $locked];
        }
        $this->seoProposal = ['locale' => $this->locale, 'title' => Cast::string($kept['title'] ?? null), 'description' => Cast::string($kept['description'] ?? null)];
        $this->seoAiFailed = false;
        $state = app(AiWordQuota::class)->state();
        $this->seoWordsRead($state);
        $this->aiQuotaShown($state);
        $this->seoSay(Cast::string(__('entries.seo_ai.done', ['words' => AiSeoRun::number(Cast::int($kept['words'] ?? null, 0)), 'left' => AiSeoRun::number($state['left'])])));

        return ['ok' => true, 'said' => ''];
    }

    private function seoPairMark(): ?string
    {
        return $this->seoProposal === null ? null : md5($this->seoProposal['title']."\n".$this->seoProposal['description']);
    }

    private function seoFieldsMark(): string
    {
        return trim($this->seoTitle.$this->seoDescription) === '' ? '' : md5($this->seoTitle."\n".$this->seoDescription);
    }
}
