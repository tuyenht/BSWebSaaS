<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/**
 * A figure or named standard of a written text that the customer's own texts do not hold, to be read again
 * by a person: its exact words as they stand in the text, and which of the texts holds them (from 0).
 */
final readonly class PostFigure
{
    public function __construct(public FigureKind $kind, public string $words, public int $place) {}
}
