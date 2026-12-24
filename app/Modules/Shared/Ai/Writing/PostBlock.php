<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * One block of a written section: plain text in the field its kind has (PostBlockKind::fields), the
 * others empty. Holds values only; PostAnswerReader makes them from an answer.
 */
final readonly class PostBlock
{
    /**
     * @param  list<string>  $items
     * @param  list<string>  $head  a table's column names
     * @param  list<list<string>>  $rows  a table's rows, one cell per column
     * @param  list<array{question: string, answer: string}>  $pairs
     * @param  list<PostLink>  $links
     */
    public function __construct(
        public PostBlockKind $kind,
        public string $text = '',
        public array $items = [],
        public array $head = [],
        public array $rows = [],
        public array $pairs = [],
        public array $links = [],
    ) {}

    /**
     * Every text a reader sees, in order (a source by its title, not its address).
     *
     * @return list<string>
     */
    public function texts(): array
    {
        $texts = [$this->text, ...$this->items, ...$this->head, ...array_merge(...$this->rows)];
        foreach ($this->pairs as $pair) {
            $texts[] = $pair['question'];
            $texts[] = $pair['answer'];
        }
        foreach ($this->links as $link) {
            $texts[] = $link->title;
        }

        return array_values(array_filter($texts, static fn (string $text): bool => $text !== ''));
    }

    /**
     * The block as plain values: its kind and the fields that kind has.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $values = [
            'text' => $this->text,
            'items' => $this->items,
            'head' => $this->head,
            'rows' => $this->rows,
            'pairs' => $this->pairs,
            'links' => array_map(static fn (PostLink $link): array => ['title' => $link->title, 'url' => $link->url], $this->links),
        ];

        return ['kind' => $this->kind->value, ...array_intersect_key($values, array_flip($this->kind->fields()))];
    }
}
