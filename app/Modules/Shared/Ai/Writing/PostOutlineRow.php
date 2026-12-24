<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * One row of an outline: its heading, the question it answers, its sub-points, the words planned and the
 * ticked part it carries, if any. $own holds what the customer wrote of it (PostOutline::edited fills it):
 * those words are the customer's own material, as the brief's are, and no other word of the row is. $unsure
 * are the numbers blanked out of them: the AI wrote them too, so they may be the customer's or not. Holds
 * values only.
 */
final readonly class PostOutlineRow
{
    /**
     * @param  list<string>  $points
     * @param  list<string>  $own
     * @param  list<string>  $unsure
     */
    public function __construct(
        public string $heading,
        public string $question,
        public array $points,
        public int $words,
        public ?PostExtra $extra = null,
        public array $own = [],
        public array $unsure = [],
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
        return new self($this->heading, $this->question, $this->points, $words, $this->extra, $this->own, $this->unsure);
    }

    /**
     * @param  list<string>  $own
     * @param  list<string>  $unsure
     */
    public function withOwn(array $own, array $unsure = []): self
    {
        return new self($this->heading, $this->question, $this->points, $this->words, $this->extra, $own, $unsure);
    }

    /**
     * The row as it is sent to the provider.
     *
     * @return array{heading: string, question: string, points: list<string>, words: int, part: string}
     */
    public function payload(): array
    {
        return ['heading' => $this->heading, 'question' => $this->question, 'points' => $this->points, 'words' => $this->words, 'part' => $this->extra->value ?? 'none'];
    }

    /**
     * The row as it is stored, the customer's own words and the unsure numbers with it.
     *
     * @return array{heading: string, question: string, points: list<string>, words: int, extra: string|null, own: list<string>, unsure: list<string>}
     */
    public function toStorage(): array
    {
        return ['heading' => $this->heading, 'question' => $this->question, 'points' => $this->points, 'words' => $this->words, 'extra' => $this->extra?->value, 'own' => $this->own, 'unsure' => $this->unsure];
    }

    /**
     * The row toStorage() gave.
     *
     * @throws PostStorageException
     */
    public static function fromStorage(mixed $value): self
    {
        $fields = StoredValue::fields($value, 'a row of the outline', ['heading', 'question', 'points', 'words', 'extra', 'own', 'unsure']);

        return new self(
            StoredValue::text($fields['heading'], 'a heading'),
            StoredValue::text($fields['question'], 'a question'),
            StoredValue::texts($fields['points'], 'the points of a row'),
            StoredValue::number($fields['words'], 'the words of a row'),
            $fields['extra'] === null ? null : StoredValue::choice($fields['extra'], 'the part of a row', PostExtra::class),
            StoredValue::texts($fields['own'], 'the own words of a row'),
            StoredValue::texts($fields['unsure'], 'the unsure numbers of a row'),
        );
    }
}
