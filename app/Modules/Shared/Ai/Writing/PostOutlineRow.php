<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * One row of an outline: its heading, the question it answers, its sub-points, the words planned and the
 * ticked part it carries, if any. $edited says the customer wrote or changed the row: its words are then
 * the customer's own material, as the brief's are. Holds values only.
 */
final readonly class PostOutlineRow
{
    /** @param  list<string>  $points */
    public function __construct(
        public string $heading,
        public string $question,
        public array $points,
        public int $words,
        public ?PostExtra $extra = null,
        public bool $edited = false,
    ) {}

    /** Whether the row holds the post's own content: a plain row, or the one that carries the table. */
    public function isContent(): bool
    {
        return $this->extra === null || $this->extra === PostExtra::Table;
    }

    /** @return list<string> */
    public function texts(): array
    {
        return array_values(array_filter([$this->heading, $this->question, ...$this->points], static fn (string $text): bool => $text !== ''));
    }

    public function withWords(int $words): self
    {
        return new self($this->heading, $this->question, $this->points, $words, $this->extra, $this->edited);
    }

    /** @return array{heading: string, question: string, points: list<string>, words: int, part: string} */
    public function toArray(): array
    {
        return ['heading' => $this->heading, 'question' => $this->question, 'points' => $this->points, 'words' => $this->words, 'part' => $this->extra->value ?? 'none'];
    }
}
