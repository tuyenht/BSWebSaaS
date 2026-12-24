<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\PostFigure;

/** Three titles to choose from and one excerpt, and the figures in them to be read again (PostFigure::$place: 0 to 2 the titles, 3 the excerpt). */
final readonly class WrittenFinish
{
    /**
     * @param  list<string>  $titles
     * @param  list<PostFigure>  $toRead
     */
    public function __construct(public array $titles, public string $excerpt, public array $toRead = []) {}

    /** @return array{titles: list<string>, excerpt: string, to_read: list<array{kind: string, words: string, place: int, doubt: string}>} */
    public function toStorage(): array
    {
        return ['titles' => $this->titles, 'excerpt' => $this->excerpt, 'to_read' => array_map(static fn (PostFigure $figure): array => $figure->toStorage(), $this->toRead)];
    }

    /** @throws PostStorageException */
    public static function fromStorage(mixed $value): self
    {
        $fields = StoredValue::fields($value, 'the titles and excerpt', ['titles', 'excerpt', 'to_read']);

        return new self(StoredValue::texts($fields['titles'], 'the titles'), StoredValue::text($fields['excerpt'], 'the excerpt'), StoredValue::list($fields['to_read'], 'the figures to read', PostFigure::fromStorage(...)));
    }
}
