<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Shared\Ai\Checks\DraftPassages;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageChange;
use App\Modules\Shared\Ai\Checks\PassageResult;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Support\Cast;

/**
 * A text as the server holds it, of one of three shapes, read and changed by passage: the body a form holds
 * (HTML), the blocks of a layout, or the rows of a draft of the panel. Holds values only.
 *
 * @phpstan-type Row array{heading: string, blocks: list<PostBlock>}
 */
final readonly class AiTextSource
{
    public const string WRITTEN = 'written';

    public const string LAYOUT = 'layout';

    public const string DRAFT = 'draft';

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<Row>  $rows
     */
    private function __construct(public string $shape, public string $html = '', public array $blocks = [], public array $rows = []) {}

    public static function written(string $html): self
    {
        return new self(self::WRITTEN, html: $html);
    }

    /** @param  list<array<string, mixed>>  $blocks */
    public static function layout(array $blocks): self
    {
        return new self(self::LAYOUT, blocks: $blocks);
    }

    /** @param  list<Row>  $rows */
    public static function draft(array $rows): self
    {
        return new self(self::DRAFT, rows: $rows);
    }

    /** @return list<Passage> */
    public function passages(EntryPassages $reader): array
    {
        return match ($this->shape) {
            self::LAYOUT => $reader->layout($this->blocks),
            self::DRAFT => DraftPassages::read($this->rows),
            default => $reader->written($this->html),
        };
    }

    /**
     * @param  list<PassageChange>  $changes
     * @return array{self, PassageResult<string|array<array-key, mixed>>} the text with every change that can be made, and what became of each
     */
    public function change(EntryPassages $reader, array $changes): array
    {
        if ($this->shape === self::LAYOUT) {
            $result = $reader->changeLayout($this->blocks, $changes);

            return [self::layout($result->content), $result];
        }
        if ($this->shape === self::DRAFT) {
            $result = DraftPassages::change($this->rows, $changes);

            return [self::draft($result->content), $result];
        }
        $result = $reader->changeWritten($this->html, $changes);

        return [self::written($result->content), $result];
    }

    /** @return array<string, mixed> */
    public function toStorage(): array
    {
        return ['shape' => $this->shape, 'content' => match ($this->shape) {
            self::LAYOUT => $this->blocks,
            self::DRAFT => array_map(static fn (array $row): array => [
                'heading' => $row['heading'], 'blocks' => array_map(static fn (PostBlock $block): array => $block->toStorage(), $row['blocks']),
            ], $this->rows),
            default => $this->html,
        }];
    }

    /**
     * @param  array<array-key, mixed>  $stored
     *
     * @throws PostStorageException
     */
    public static function fromStorage(array $stored): self
    {
        $content = $stored['content'] ?? null;
        if (($stored['shape'] ?? null) === self::WRITTEN) {
            return self::written(Cast::string($content));
        }
        $rows = [];
        foreach (Cast::arr($content) as $row) {
            /** @var array<string, mixed> $row */
            $row = Cast::arr($row);
            $rows[] = $row;
        }

        return ($stored['shape'] ?? null) === self::LAYOUT ? self::layout($rows) : self::draft(array_map(static fn (array $row): array => [
            'heading' => Cast::string($row['heading'] ?? null),
            'blocks' => array_values(array_map(PostBlock::fromStorage(...), Cast::arr($row['blocks'] ?? null))),
        ], $rows));
    }
}
