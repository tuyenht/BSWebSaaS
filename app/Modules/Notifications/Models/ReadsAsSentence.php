<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Modules\Notifications\Contracts\NoticeWording;

/**
 * A stored notice read as a sentence: `data` holds the facts, the sentence is built from them when it is
 * shown, in the reader's language.
 */
trait ReadsAsSentence
{
    /** The sentence the reader sees, e.g. "Anh Nam giao bài «Bàn giao dây chuyền» cho bạn". */
    public function summary(): string
    {
        $placeholders = $this->missingFacts();
        foreach ($this->data as $key => $value) {
            if (is_scalar($value)) {
                $placeholders[$key] = (string) $value;
            }
        }

        // facts stored as codes (a role, a screen) are worded now, in the reader's language
        $placeholders = [...$placeholders, ...app(NoticeWording::class)->words($this->data), ...$this->sentenceFacts()];

        // A notice about a pending change to a subject (rather than the subject itself) reads its
        // own sentence: "a change to «…»", since the subject stays as it was until approved. A
        // kind with several sentences (a domain failing, lost, back…) names the one it reads.
        $sentence = $this->data['sentence'] ?? null;
        $key = 'notifications.'.$this->kind.match (true) {
            is_string($sentence) && $sentence !== '' => '.'.$sentence,
            ($this->data['change'] ?? false) === true => '.change',
            default => '',
        };
        $line = __($key, $placeholders);

        return is_string($line) ? $line : $key;
    }

    /**
     * What stands in for a fact the notice was stored without, placeholder => words: any real one replaces it.
     *
     * @return array<string, string>
     */
    protected function missingFacts(): array
    {
        return [];
    }

    /**
     * Facts worded by the notice itself at reading time (a day, for one), placeholder => words.
     *
     * @return array<string, string>
     */
    protected function sentenceFacts(): array
    {
        return [];
    }
}
