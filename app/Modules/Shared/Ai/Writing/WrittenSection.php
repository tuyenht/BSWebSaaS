<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostText;

/** The accepted blocks of one row, and the figures in them to be read again (PostFigure::$place is the block, from 0). */
final readonly class WrittenSection
{
    /**
     * @param  list<PostBlock>  $blocks
     * @param  list<PostFigure>  $toRead
     */
    public function __construct(public array $blocks, public array $toRead = []) {}

    /** @return array{blocks: list<array<string, mixed>>, to_read: list<array{kind: string, words: string, place: int, doubt: string}>} */
    public function toStorage(): array
    {
        return [
            'blocks' => array_map(static fn (PostBlock $block): array => $block->toStorage(), $this->blocks),
            'to_read' => array_map(static fn (PostFigure $figure): array => $figure->toStorage(), $this->toRead),
        ];
    }

    /** @throws PostStorageException */
    public static function fromStorage(mixed $value): self
    {
        $fields = StoredValue::fields($value, 'a section', ['blocks', 'to_read']);

        return new self(StoredValue::list($fields['blocks'], 'the blocks', PostBlock::fromStorage(...)), StoredValue::list($fields['to_read'], 'the figures to read', PostFigure::fromStorage(...)));
    }

    /** Every text of the section, in order, one per line. */
    public function text(): string
    {
        return implode("\n", array_merge(...array_map(static fn (PostBlock $block): array => $block->texts(), $this->blocks)));
    }

    public function words(): int
    {
        return PostText::words($this->text());
    }

    /** The last $chars characters, from the start of a word: what the next section follows on from. */
    public function ending(int $chars): string
    {
        $text = $this->text();
        if (mb_strlen($text) <= $chars) {
            return $text;
        }
        $end = mb_substr($text, -$chars);

        return trim(preg_replace('/\A\S*\s+/u', '', $end) ?? $end);
    }
}
