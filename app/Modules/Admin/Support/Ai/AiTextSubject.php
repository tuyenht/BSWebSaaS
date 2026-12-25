<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/** Which text a run is over: a saved post or page, or a draft of the writing panel, in one language. Numbers for the server only. */
final readonly class AiTextSubject
{
    private function __construct(public ?int $entryId, public ?int $draftId, public ?string $draftUlid, public string $locale) {}

    public static function entry(int $id, string $locale): self
    {
        return new self($id, null, null, $locale);
    }

    /** @param  string  $ulid  the draft's as its text was read: one started over since has another, and is another text */
    public static function draft(int $id, string $ulid, string $locale): self
    {
        return new self(null, $id, $ulid, $locale);
    }

    /** One name for the text on its website, for the counters of what may be asked only so often. */
    public function key(): string
    {
        return ($this->entryId !== null ? 'entry:'.$this->entryId : 'draft:'.$this->draftUlid).':'.$this->locale;
    }
}
