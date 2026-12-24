<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Ai\Writing\StoredValue;

/**
 * A figure, certificate or standard of a written text to be read again by a person: its exact words as they
 * stand in the text, and which of the texts holds them (from 0).
 */
final readonly class PostFigure
{
    public function __construct(public FigureKind $kind, public string $words, public int $place) {}

    /** @return array{kind: string, words: string, place: int} */
    public function toStorage(): array
    {
        return ['kind' => $this->kind->value, 'words' => $this->words, 'place' => $this->place];
    }

    /** @throws PostStorageException */
    public static function fromStorage(mixed $value): self
    {
        $fields = StoredValue::fields($value, 'a figure', ['kind', 'words', 'place']);

        return new self(
            StoredValue::choice($fields['kind'], 'a figure', FigureKind::class),
            StoredValue::text($fields['words'], 'a figure'),
            StoredValue::number($fields['place'], 'a figure'),
        );
    }
}
