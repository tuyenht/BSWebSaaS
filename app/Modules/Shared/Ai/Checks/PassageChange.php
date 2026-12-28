<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * One change to a text: at which passage (its place and the mark it was read with), and the new text, either
 * plain words (one line per paragraph or entry) or markup. The markup of a replacement is the INSIDE of the
 * element (Passage::$markup), so the element itself stays; that of an insertion is whole elements.
 */
final readonly class PassageChange
{
    private function __construct(
        public PassageAction $action,
        public ?string $place,
        public ?string $mark,
        public string $text,
        public bool $isMarkup,
    ) {}

    public static function replace(string $place, string $mark, string $text, bool $isMarkup = false): self
    {
        return new self(PassageAction::Replace, $place, $mark, $text, $isMarkup);
    }

    public static function insertAfter(string $place, string $mark, string $text, bool $isMarkup = false): self
    {
        return new self(PassageAction::InsertAfter, $place, $mark, $text, $isMarkup);
    }

    public static function append(string $text, bool $isMarkup = false): self
    {
        return new self(PassageAction::Append, null, null, $text, $isMarkup);
    }
}
