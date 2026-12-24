<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Ai\Writing\StoredValue;

/**
 * A figure, certificate or standard of a written text to be read again by a person: its exact words as they
 * stand in the text, which of the texts holds them (from 0), and why (FigureDoubt).
 */
final readonly class PostFigure
{
    public function __construct(public FigureKind $kind, public string $words, public int $place, public FigureDoubt $doubt = FigureDoubt::Invented) {}

    /** @return array{kind: string, words: string, place: int, doubt: string} */
    public function toStorage(): array
    {
        return ['kind' => $this->kind->value, 'words' => $this->words, 'place' => $this->place, 'doubt' => $this->doubt->value];
    }

    /** @throws PostStorageException */
    public static function fromStorage(mixed $value): self
    {
        $fields = StoredValue::fields($value, 'a figure', ['kind', 'words', 'place', 'doubt']);

        return new self(
            StoredValue::choice($fields['kind'], 'a figure', FigureKind::class),
            StoredValue::text($fields['words'], 'a figure'),
            StoredValue::number($fields['place'], 'a figure'),
            StoredValue::choice($fields['doubt'], 'a figure', FigureDoubt::class),
        );
    }
}
