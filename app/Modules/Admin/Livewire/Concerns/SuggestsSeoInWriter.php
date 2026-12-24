<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Shared\Support\Cast;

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
    /**
     * «Gợi ý tiêu đề & mô tả SEO» and «Gợi ý khác» in the panel. $at: the mark of the suggestion shown at the press
     * (null: none). When there is another one now, an earlier press was answered already: it is shown, and no word
     * is spent again.
     *
     * @return array{ok: bool, said: string}
     */
    public function suggestSeoInWriter(mixed $at = null): array
    {
        $this->seoAuthorize();
        if ($at !== $this->seoPairMark()) {
            return ['ok' => $this->seoProposal !== null, 'said' => ''];
        }
        $answer = $this->seoAsk();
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

    private function seoPairMark(): ?string
    {
        return $this->seoProposal === null ? null : md5($this->seoProposal['title']."\n".$this->seoProposal['description']);
    }

    private function seoFieldsMark(): string
    {
        return trim($this->seoTitle.$this->seoDescription) === '' ? '' : md5($this->seoTitle."\n".$this->seoDescription);
    }
}
