<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/**
 * One passage of a text as it is sent to be edited or judged: the number it is known by in the request and in
 * the answer, and its text, which may hold inline tags.
 */
final readonly class Passage
{
    public function __construct(public int $number, public string $text, public PassageKind $kind = PassageKind::Text) {}

    /** @return array{number: int, kind: string, text: string} */
    public function payload(): array
    {
        return ['number' => $this->number, 'kind' => $this->kind->value, 'text' => $this->text];
    }
}
