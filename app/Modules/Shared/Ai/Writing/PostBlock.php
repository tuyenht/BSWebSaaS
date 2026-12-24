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
     * The block as it is stored: its kind and the fields that kind has.
     *
     * @return array<string, mixed>
     */
    public function toStorage(): array
    {
        $values = [
            'text' => $this->text,
            'items' => $this->items,
            'head' => $this->head,
            'rows' => $this->rows,
            'pairs' => $this->pairs,
            'links' => array_map(static fn (PostLink $link): array => $link->toStorage(), $this->links),
        ];

        return ['kind' => $this->kind->value, ...array_intersect_key($values, array_flip($this->kind->fields()))];
    }

    /**
     * The block toStorage() gave.
     *
     * @throws PostStorageException
     */
    public static function fromStorage(mixed $value): self
    {
        $kind = StoredValue::choice(is_array($value) ? $value['kind'] ?? null : null, 'a block', PostBlockKind::class);
        $fields = StoredValue::fields($value, 'a block', ['kind', ...$kind->fields()]);
        // the fields its kind has not are empty; one its kind has is read as it stands, null included
        $of = static fn (string $name, string|array $empty): mixed => array_key_exists($name, $fields) ? $fields[$name] : $empty;
        $block = new self(
            $kind,
            text: StoredValue::text($of('text', ''), 'the text of a block'),
            items: StoredValue::texts($of('items', []), 'the entries of a block'),
            head: StoredValue::texts($of('head', []), 'the columns of a table'),
            rows: StoredValue::list($of('rows', []), 'the rows of a table', static fn (mixed $row): array => StoredValue::texts($row, 'a row of a table')),
            pairs: StoredValue::list($of('pairs', []), 'the questions of a block', static function (mixed $pair): array {
                $pair = StoredValue::fields($pair, 'a question', ['question', 'answer']);

                return ['question' => StoredValue::text($pair['question'], 'a question'), 'answer' => StoredValue::text($pair['answer'], 'an answer')];
            }),
            links: StoredValue::list($of('links', []), 'the links of a block', PostLink::fromStorage(...)),
        );
        foreach ($block->rows as $row) {
            if (count($row) !== count($block->head)) {
                throw new PostStorageException('a row of a table');
            }
        }

        return $block;
    }
}
